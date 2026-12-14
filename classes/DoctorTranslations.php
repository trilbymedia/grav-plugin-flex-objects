<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Plugin\FlexObjects\Api\FieldAccess;
use Grav\Plugin\FlexObjects\Builder\CandidateDirectory;
use Throwable;
use function class_exists;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Doctor checks for translated content (`translate: true` fields, Grav 2.2.46): fields that can't hold one value per
 * language, the reserved `_translations` name, a source language the site doesn't support, a site with one language,
 * and overlay values nothing reads any more.
 *
 * Errors and the field they belong to carry `code: translate` and `field`, so the collection builder can show them
 * on the field.
 */
trait DoctorTranslations
{
    /**
     * @param array<string, mixed> $formFields The blueprint's `form.fields`.
     * @return list<array<string, mixed>>
     */
    public function checkTranslations(FlexDirectory $directory, array $formFields): array
    {
        if (!class_exists(FlexTranslateConfig::class)) {
            return [];
        }

        $items = [];
        $fields = FlexDirectoryConfig::flattenFields($formFields);
        // Names starting with `_` aren't data fields, so the form fields themselves are searched for this one.
        if (self::hasFieldNamed($formFields, FlexTranslateConfig::KEY)) {
            $items[] = $this->translateError(
                FlexTranslateConfig::KEY,
                '`_translations` is a reserved name: objects keep their translations under it, so it can\'t be a field.',
                'Rename the field.'
            );
        }

        $translate = $directory->getConfig('data.translate');
        $translate = is_array($translate) ? $translate : [];
        $listed = is_array($translate['fields'] ?? null) ? array_map('strval', $translate['fields']) : [];
        $refused = is_array($translate['refused'] ?? null) ? $translate['refused'] : [];

        foreach ($refused as $name => $reason) {
            $name = (string) $name;
            if ($name === FlexTranslateConfig::KEY) {
                continue;
            }
            $type = is_string($fields[$name]['type'] ?? null) ? $fields[$name]['type'] : 'text';
            [$message, $hint] = match ($reason) {
                'type' => ["`{$name}` can't be translatable: {$type} fields hold the same value in every language.", 'Remove `translate: true` from the field.'],
                'index' => ["`{$name}` can't be translatable and indexed: the index keeps one value per object.", 'Remove `translate: true` or `index: true` from the field.'],
                'key' => ["`{$name}` can't be translatable: it is the key of the objects, which is the same in every language.", 'Remove `translate: true` from the field.'],
                default => ["`{$name}` can't be translatable.", 'Remove `translate: true` from the field.'],
            };
            $items[] = $this->translateError($name, $message, $hint);
        }

        foreach ($listed as $name) {
            if (FieldAccess::isForbiddenName($name)) {
                $items[] = $this->translateError(
                    $name,
                    "`{$name}` can't be translatable: fields with that name are never read or written through the API.",
                    'Remove `translate: true` from the field.'
                );
            }
        }

        // A builder candidate has no objects yet: only its blueprint is checked.
        $config = null;
        if (!$directory instanceof CandidateDirectory || $listed !== []) {
            try {
                $config = $directory->getTranslateConfig();
            } catch (Throwable) {
                $config = null;
            }
        }

        if ($listed !== [] && $config !== null) {
            $languages = $this->siteLanguages();
            $source = $config->getSource();
            if (count($languages) < 2) {
                $items[] = $this->info(
                    'Fields marked `translate: true` have no effect yet: the site has one language.',
                    'Add a second language to `system.languages.supported` to translate this collection.'
                );
            } elseif (!$config->isEnabled()) {
                $items[] = $this->info(
                    'Fields marked `translate: true` have no effect: this collection\'s objects can\'t hold translations.',
                    'Accounts, groups, pages and custom object classes that translate themselves keep their own translations.'
                );
            } elseif ($source !== '' && !in_array($source, $languages, true)) {
                $items[] = $this->warning(
                    "The source language `{$source}` is not one of the site's languages (" . implode(', ', $languages) . ').',
                    'Set `translate.source` in the blueprint to the language the stored data is written in, or add that language to `system.languages.supported`.'
                );
            }
        }

        if ($config !== null && !$directory instanceof CandidateDirectory) {
            $items = array_merge($items, $this->checkOrphanedTranslations($directory, $config));
        }

        return $items;
    }

    /**
     * Overlay values nothing reads any more: fields that are no longer translatable, the source language, languages
     * the site no longer supports.
     *
     * @return list<array<string, mixed>>
     */
    private function checkOrphanedTranslations(FlexDirectory $directory, FlexTranslateConfig $config): array
    {
        $type = $directory->getFlexType();
        // Reads every stored object: the `doctor` command only, never a request.
        if ($this->quick || in_array($type, FlexDirectoryConfig::OWN_STORAGE_TYPES, true)) {
            return [];
        }

        $values = 0;
        $objects = 0;
        try {
            foreach (TranslationOverlays::rows($directory) as $row) {
                if (!is_array($row[FlexTranslateConfig::KEY] ?? null)) {
                    continue;
                }
                $n = TranslationOverlays::count($row, TranslationOverlays::orphans($config, $row));
                if ($n > 0) {
                    $values += $n;
                    $objects++;
                }
            }
        } catch (Throwable) {
            return [];
        }

        if ($values === 0) {
            return [];
        }

        return [$this->info(
            sprintf(
                '%d translated %s in %d %s no longer read: %s field is no longer translatable, or %s language is the source language or one the site no longer supports.',
                $values,
                $values === 1 ? 'value' : 'values',
                $objects,
                $objects === 1 ? 'object is' : 'objects are',
                $values === 1 ? 'its' : 'their',
                $values === 1 ? 'its' : 'their'
            ),
            "Run `bin/plugin flex-objects translations prune {$type} --dry-run` to see them, then without `--dry-run` to remove them."
        )];
    }

    /**
     * Whether a form field, at any depth, has this name.
     *
     * @param array<mixed> $fields
     */
    private static function hasFieldNamed(array $fields, string $name): bool
    {
        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            if ((string) $key === $name || ltrim((string) $key, '.') === $name || ($field['name'] ?? null) === $name) {
                return true;
            }
            if (is_array($field['fields'] ?? null) && self::hasFieldNamed($field['fields'], $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The site's supported languages, empty when languages are off.
     *
     * @return list<string>
     */
    private function siteLanguages(): array
    {
        try {
            $language = $this->grav['language'];
            if (!$language || !$language->enabled()) {
                return [];
            }

            return array_values(array_map('strval', (array) $language->getLanguages()));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array{level: string, message: string, hint: string, code: string, field: string}
     */
    private function translateError(string $field, string $message, string $hint): array
    {
        return ['level' => 'error', 'message' => $message, 'hint' => $hint, 'code' => 'translate', 'field' => $field];
    }
}
