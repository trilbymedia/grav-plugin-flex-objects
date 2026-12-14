<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;

/**
 * Translated content in the API (Flex Objects 2, Phase 5B). A directory whose fields have `translate: true` on a site
 * with more than one language keeps one value per language for those fields, in an overlay inside the object's own
 * record (`_translations.<lang>`, see core's {@see FlexTranslateConfig}). A client never sends or gets that overlay:
 * it reads and writes one language at a time with `?lang=`, and the server merges the values into the overlay.
 *
 * - Every directory loads its objects in the source language unless the request asks for another one, so what the
 *   API answers never depends on the site's active language ({@see pinContentLanguages()}).
 * - `lang` that is malformed or not a site language answers 422 with the supported list. A directory that isn't
 *   translatable ignores it.
 * - In a language other than the source, only translatable fields are written; anything else sent is left alone and
 *   named in `ignored`.
 *
 * @internal
 */
trait ServesTranslations
{
    /** The synthetic list field of database storage holding the languages whose translation is complete. */
    private const COMPLETE_FIELD = '__complete';

    /** A language code as Grav's `system.languages.supported` takes them: `fr`, `pt-br`, `zh_TW`. */
    private const LANGUAGE_CODE = '/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})?$/D';

    private bool $contentLanguagesPinned = false;

    /**
     * Load every directory's objects in its source language for the rest of this request. Core decides the content
     * language per request otherwise, and an API request without an admin session (a public route, an API key) would
     * then load the site's active language. Handlers that take `?lang=` switch their own directory with
     * {@see contentLanguage()}.
     */
    private function pinContentLanguages(iterable $directories): void
    {
        if ($this->contentLanguagesPinned) {
            return;
        }
        $this->contentLanguagesPinned = true;

        foreach ($directories as $directory) {
            if ($directory instanceof FlexDirectory && method_exists($directory, 'setContentLanguage')) {
                // '' is "no language asked for": the directory loads its source language.
                $directory->setContentLanguage('');
            }
        }
    }

    /**
     * The translate settings of a directory, or null when it isn't translatable (or core is older than 2.2.46).
     */
    private function translateConfig(FlexDirectory $directory): ?FlexTranslateConfig
    {
        if (!method_exists($directory, 'getTranslateConfig')) {
            return null;
        }
        try {
            $config = $directory->getTranslateConfig();
        } catch (\Throwable $e) {
            return null;
        }

        return $config->isEnabled() ? $config : null;
    }

    /**
     * The language a request reads or writes, from `?lang=`, and the directory set to load its objects in it.
     *
     * @return string|null The language when it is not the source language; null for the source view, and for a
     *                     directory that isn't translatable (which ignores `lang`). A caller who may read none of the
     *                     translatable fields has nothing to translate: `lang` is ignored for them too, so they read
     *                     and write the source view (its ETag included), as in a directory that isn't translatable.
     * @throws ValidationException 422 for a malformed or unsupported language.
     */
    private function contentLanguage(FlexDirectory $directory, ServerRequestInterface $request): ?string
    {
        $config = $this->translateConfig($directory);
        if ($config === null) {
            return null;
        }
        if ($this->translatablePaths($directory, $this->fieldInfo($directory, $request)['access']) === []) {
            $directory->setContentLanguage($config->getSource());

            return null;
        }

        $lang = $this->requestedLanguage($config, $request->getQueryParams()['lang'] ?? null, 'lang');
        $lang = $lang === $config->getSource() ? null : $lang;
        $directory->setContentLanguage($lang ?? $config->getSource());

        return $lang;
    }

    /**
     * A language named by a query parameter: null when it is missing or empty.
     *
     * @throws ValidationException 422 for a malformed or unsupported language.
     */
    private function requestedLanguage(FlexTranslateConfig $config, mixed $value, string $param): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match(self::LANGUAGE_CODE, $value) !== 1 || !$config->isSupported($value)) {
            $supported = implode(', ', $config->getLanguages());
            $shown = is_string($value) && preg_match(self::LANGUAGE_CODE, $value) === 1 ? "'{$value}'" : 'that value';
            $message = "`{$param}` must be one of the site's languages ({$supported}), not {$shown}.";

            throw new ValidationException($message, [['field' => $param, 'message' => $message, 'supported' => $config->getLanguages()]]);
        }

        return $value;
    }

    /**
     * The object as a language shows it: a translated instance (fallback applied) for a language, the base object for
     * the source view. Objects of a directory that isn't translatable come back as they are.
     */
    private function inLanguage(FlexObjectInterface $object, ?string $lang): FlexObjectInterface
    {
        if (!$object instanceof FlexObject || !method_exists($object, 'withLanguage')) {
            return $object;
        }
        if ($lang === null) {
            return $object->isTranslation() ? $object->getTranslationBase() : $object;
        }
        if ($object->isTranslation() && $object->getLanguage() === $lang) {
            return $object;
        }

        // With the site's fallback setting, as objects load in a language and as the database keeps their values.
        return $object->withLanguage($lang);
    }

    /**
     * Translatable field paths the caller may read, in form order.
     *
     * @return list<string>
     */
    private function translatablePaths(FlexDirectory $directory, FieldAccess $access): array
    {
        $config = $this->translateConfig($directory);
        if ($config === null) {
            return [];
        }

        return array_values(array_filter($config->getFields(), static fn (string $path): bool => !$access->isBlocked($path)));
    }

    /**
     * The translation part of an object's `__meta`: `language`, `source_language`, `translatable` and `translations`
     * (the status of every language but the source). Only `translatable: []` for a directory that isn't translatable,
     * and for a caller who may read none of its translatable fields (the directory has no translations for them).
     *
     * @return array<string, mixed>
     */
    private function translationMeta(FlexDirectory $directory, FlexObjectInterface $object, FieldAccess $access): array
    {
        $config = $this->translateConfig($directory);
        $fields = $this->translatablePaths($directory, $access);
        if ($config === null || $fields === [] || !$object instanceof FlexObject || !method_exists($object, 'getTranslationStatus')) {
            return ['translatable' => []];
        }

        // Over the fields the caller may read: a field hidden from them never makes their translation partial.
        $status = $object->getTranslationStatus($fields);

        return [
            'language' => $object->getLanguage(),
            'source_language' => $config->getSource(),
            'translatable' => $fields,
            'translations' => $status === [] ? new \stdClass() : $status,
        ];
    }

    /**
     * The `translate` block of the directory metadata: the source language and the translatable fields the caller may
     * read (`[]` when it may read none of them), or null when the directory isn't translatable.
     *
     * @return array{source: string, fields: list<string>}|null
     */
    private function translateMetadata(FlexDirectory $directory, FieldAccess $access): ?array
    {
        $config = $this->translateConfig($directory);

        return $config === null ? null : ['source' => $config->getSource(), 'fields' => $this->translatablePaths($directory, $access)];
    }

    /**
     * The ETag of a translated instance: a keyed hash of its language and that language's own stored values only, so
     * a translator in one language never conflicts with one in another, nor with an edit of the shared fields or of
     * the source text. A change to the same language's values still answers 409.
     */
    private function translationEtag(FlexDirectory $directory, FlexObject $object): string
    {
        $lang = $object->getLanguage();
        $json = json_encode([$directory->getFlexType(), (string) $object->getKey(), 'lang', $lang, $object->getTranslationOverlay($lang)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return substr(hash_hmac('sha256', (string) $json, self::etagKey()), 0, 32);
    }

    /**
     * A body split for a translation: the values of translatable fields (nested as the form sends them) and the
     * dotted paths of everything else that was sent, which a translation never writes.
     *
     * @param array<array-key, mixed> $body
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>} Translatable values, their paths, ignored paths.
     */
    private function splitTranslationBody(FlexTranslateConfig $config, array $body): array
    {
        $fields = $config->getFields();
        $values = [];
        $paths = [];
        $ignored = [];

        $walk = static function (array $data, string $prefix) use (&$walk, $config, $fields, &$values, &$paths, &$ignored): void {
            foreach ($data as $key => $value) {
                $path = $prefix . $key;
                if ($config->isField($path)) {
                    FlexTranslateConfig::setPath($values, $path, $value);
                    $paths[] = $path;
                    continue;
                }
                if (is_array($value) && $value !== [] && !array_is_list($value)) {
                    foreach ($fields as $field) {
                        if (str_starts_with($field, $path . '.')) {
                            $walk($value, $path . '.');
                            continue 2;
                        }
                    }
                }
                $ignored[] = $path;
            }
        };
        $walk($body, '');

        return [$values, $paths, $ignored];
    }

    /**
     * Write values sent for a language into an object's translation: only translatable fields the caller may write,
     * validated and filtered by the blueprint, and stored even when a value equals the one the language falls back to
     * (the client sends only what the translator changed). `''` removes the language's own value.
     *
     * @param array<string, mixed> $values Nested translatable values, see {@see splitTranslationBody()}.
     * @param list<string> $paths
     * @return FlexObject The translated instance, saved.
     */
    private function writeTranslation(FlexDirectory $directory, FlexObject $translation, array $values, array $paths, ServerRequestInterface $request): FlexObject
    {
        $write = $this->writableBody($directory, $values, $this->storedData($translation), $request);
        if ($write !== []) {
            $this->updateObject($directory, $translation, $write, [], $request);
        }

        // A path the caller may not write is in $write only as the value the merge kept for it, which in a translation
        // is the resolved one (often the fallback): it is never stored as the language's own value. Neither is a path
        // the blueprint's filter dropped from the update (`disabled`, `validate.ignore`, as `flex-ignore@`, `scope@`
        // and `authorize-*@` set them): the object kept its resolved value there too. The update's own filter decides
        // that, run again on the same data, so the rule (ancestors included) lives in one place.
        $access = $this->fieldInfo($directory, $request)['access'];
        $accepted = $write === [] ? [] : $translation->getBlueprint()->filter($translation->withClearedTranslatedValues($write), true, true);
        $forced = [];
        foreach ($paths as $path) {
            if (!$access->isWriteBlocked($path) && self::hasPath($accepted, $path)) {
                $forced[$path] = $translation->getNestedProperty($path);
            }
        }
        if ($forced !== []) {
            $translation->setTranslatedValues($forced);
        }
        $translation->save();

        return $translation;
    }

    /**
     * Whether nested data holds a dotted path, whatever its value (null included).
     *
     * @param array<array-key, mixed> $data
     */
    private static function hasPath(array $data, string $path): bool
    {
        if (array_key_exists($path, $data)) {
            return true;
        }
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $parent = $parts === [] ? $data : FlexTranslateConfig::getPath($data, implode('.', $parts));

        return is_array($parent) && array_key_exists($last, $parent);
    }

    /**
     * DELETE /flex-objects/{type}/{key}/translations/{lang}: remove one translation of an object. A separate route, so
     * a request that lost its query string can never delete the object itself. Needs `update`; refuses the source
     * language (422), and answers a caller who may read none of the translatable fields as a directory that isn't
     * translatable (422). Values of fields the caller may not read or may not write stay; when nothing else is there,
     * the object isn't saved. Answers the object's new status map.
     */
    public function deleteTranslation(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'update');

        $config = $this->translateConfig($directory);
        $access = $this->fieldInfo($directory, $request)['access'];
        if ($config === null || $this->translatablePaths($directory, $access) === []) {
            throw new ValidationException("'{$type}' has no translations: none of its fields is translatable on this site.");
        }

        $lang = (string) $this->getRouteParam($request, 'lang');
        if (preg_match(self::LANGUAGE_CODE, $lang) !== 1) {
            throw new ValidationException('The language must be a language code such as `fr`.', [['field' => 'lang', 'message' => 'Not a language code.']]);
        }
        if ($lang === $config->getSource()) {
            throw new ValidationException("'{$lang}' is the source language of '{$type}': its values are the item itself, not a translation.", [['field' => 'lang', 'message' => 'The source language has no translation to remove.']]);
        }

        $key = $this->getRouteParam($request, 'key');
        $object = $directory->getObject($key);
        if (!$object instanceof FlexObject) {
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }
        $object = $object->getTranslationBase();

        if ($config->isSupported($lang)) {
            $translation = $object->getTranslation($lang, true);
            if ($translation instanceof FlexObject && $translation->isTranslation()) {
                $this->validateEtag($request, $this->translationEtag($directory, $translation));
            }
        }

        // A field the caller may not read or may not write keeps its translated value: only the rest of the
        // translation goes. The language may be one the site no longer supports, so the base object's overlay is
        // written directly, as `translations prune` does (core writes the languages changed on the base and keeps the
        // others as stored).
        $own = $config->getOwnValues([FlexTranslateConfig::KEY => $object->getTranslationOverlay()], $lang);
        $kept = array_filter(array_keys($own), static fn (string $path): bool => $access->isBlocked($path) || $access->isWriteBlocked($path));
        try {
            if ($kept === []) {
                $saved = $object->removeTranslation($lang);
            } else {
                $values = [];
                foreach ($kept as $path) {
                    FlexTranslateConfig::setPath($values, $path, $own[$path]);
                }
                $overlay = $object->getTranslationOverlay();
                // Nothing of the language is the caller's to remove (the same values, in any order): no save.
                $saved = $values != ($overlay[$lang] ?? null);
                if ($saved) {
                    $overlay[$lang] = $values;
                    $object->setNestedProperty(FlexTranslateConfig::KEY, $overlay);
                    $object->save();
                }
            }
        } catch (\Exception $e) {
            throw $this->saveFailure('Failed to remove the translation: ', $e);
        }

        $status = $object->getTranslationStatus($this->translatablePaths($directory, $access));
        if ($saved) {
            $this->fireAdminEvent('onAdminAfterSave', ['object' => $object]);
        }

        return ApiResponse::create(
            ['translations' => $status === [] ? new \stdClass() : $status],
            200,
            $this->invalidationHeaders(['flex-objects:' . $type . ':list', 'flex-objects:' . $type . ':update:' . $key]),
        );
    }
}
