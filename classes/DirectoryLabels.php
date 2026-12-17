<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexLabels;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Throwable;
use function is_array;
use function is_scalar;
use function is_string;

/**
 * The language keys of a collection's labels, with the plain text each one falls back to.
 *
 * Core's {@see FlexLabels} (Grav 2.2.47) derives the keys: `FLEX_<TYPE>.TITLE`, `FLEX_<TYPE>.FIELDS.<FIELD>.LABEL`
 * and so on. This class lists them for a directory, for the Translations section (`onApiTranslationSources`), and
 * works out which option values get a key. On an older Grav every key is null and labels behave as before.
 */
final class DirectoryLabels
{
    /** Field properties that get a key, by the key's last segment. */
    public const FIELD_PARTS = ['label' => 'LABEL', 'help' => 'HELP', 'placeholder' => 'PLACEHOLDER'];

    /** Field types that never show a label. */
    private const UNLABELLED_TYPES = ['hidden'];

    /** Editor containers whose `title` or `label` gets a key, `FLEX_<TYPE>.FIELDS.<NAME>.TITLE` or `.LABEL`. */
    public const CONTAINER_TYPES = ['section', 'tab', 'fieldset'];

    /** Container properties that get a key, by the key's last segment. */
    public const CONTAINER_PARTS = ['title' => 'TITLE', 'label' => 'LABEL'];

    /** Field types the API's blueprint serializer names its children through without adding their own name. */
    private const LAYOUT_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'page-exists', 'elements', 'element'];

    public static function available(): bool
    {
        return class_exists(FlexLabels::class);
    }

    /**
     * Whether a label is a language key already (a dot and all uppercase), the test the API applies too.
     */
    public static function isKey(string $text): bool
    {
        return str_contains($text, '.') && strtoupper($text) === $text;
    }

    public static function titleKey(string $type): ?string
    {
        return self::available() ? FlexLabels::titleKey($type) : null;
    }

    public static function descriptionKey(string $type): ?string
    {
        return self::available() ? FlexLabels::descriptionKey($type) : null;
    }

    /**
     * @param string $part `LABEL`, `HELP`, `PLACEHOLDER` or `COLUMN`
     */
    public static function fieldKey(string $type, string $field, string $part): ?string
    {
        return self::available() && $field !== '' ? FlexLabels::fieldKey($type, $field, $part) : null;
    }

    /**
     * The key of each option of a field, by value. An option whose value gives no key segment, or the same segment as
     * another option of the field (`in review` and `in-review`), gets null and keeps its plain label.
     *
     * @param array<int|string> $values
     * @return array<string, string|null>
     */
    public static function optionKeys(string $type, string $field, array $values): array
    {
        $parts = [];
        $count = [];
        foreach ($values as $value) {
            $part = self::available() ? FlexLabels::optionPart($value) : null;
            $parts[(string) $value] = $part;
            if ($part !== null) {
                $count[$part] = ($count[$part] ?? 0) + 1;
            }
        }

        $keys = [];
        foreach ($parts as $value => $part) {
            $keys[(string) $value] = $part !== null && $count[$part] === 1
                ? FlexLabels::typeKey($type) . '.FIELDS.' . FlexLabels::fieldPart($field) . '.OPTIONS.' . $part
                : null;
        }

        return $keys;
    }

    /**
     * The label shown for a field without one: the last segment of its name, `_` and `-` as spaces, first letter up.
     */
    public static function humanize(string $name): string
    {
        $last = strrchr($name, '.');
        $base = $last !== false ? substr($last, 1) : $name;

        return ucfirst(str_replace(['_', '-'], ' ', $base));
    }

    /**
     * A field's static options as value => label, or null when they aren't a flat list of plain values.
     *
     * @param mixed $options
     * @return array<string, string>|null
     */
    public static function staticOptions($options): ?array
    {
        if (!is_array($options) || $options === []) {
            return null;
        }

        $map = [];
        foreach ($options as $value => $label) {
            if (!is_scalar($label)) {
                return null;
            }
            $map[(string) $value] = (string) $label;
        }

        return $map;
    }

    /**
     * The section, tab and fieldset containers of a blueprint's fields, by the name the API's blueprint serializer
     * gives them (the editor receives them under that `name`): a container's own key, under the name of the data
     * field it sits in, if any. Leading-dot keys bind under their parent's name, as they do in the serializer.
     *
     * @param array<mixed> $fields Blueprint fields as written.
     * @return array<string, array<string, mixed>>
     */
    public static function containers(array $fields, string $prefix = '', string $parent = ''): array
    {
        $out = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field) || !is_string($key) || $key === '') {
                continue;
            }

            if ($key[0] === '.') {
                $base = $parent !== '' ? $parent : rtrim($prefix, '.');
                $name = $base !== '' ? $base . $key : substr($key, 1);
            } else {
                $name = $prefix !== '' ? "{$prefix}.{$key}" : $key;
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            if (in_array($type, self::CONTAINER_TYPES, true)) {
                $out[$name] = $field;
            }

            // An `element` group's children are named after the elements field: none of them is a container to key.
            if (is_array($field['fields'] ?? null) && $type !== 'element') {
                $out += self::containers($field['fields'], in_array($type, self::LAYOUT_TYPES, true) ? $prefix : $name, $name);
            }
        }

        return $out;
    }

    /**
     * Every plain-text label of a directory with its derived key, as key => text: the title and description, each
     * data field's label (the humanized name when it has none), help, placeholder and option labels, the titles and
     * labels of its sections, tabs and fieldsets, and the list column labels. Labels that are language keys already
     * are left out: they belong to whoever ships them.
     *
     * @return array<string, string>
     */
    public static function strings(FlexDirectory $directory): array
    {
        if (!self::available()) {
            return [];
        }

        $type = $directory->getFlexType();
        try {
            $blueprint = $directory->getBlueprint();
            $fields = FlexDirectoryConfig::flattenFields($blueprint->fields());
            $columns = (array) ($directory->getConfig('admin.list.fields') ?? []);
        } catch (Throwable) {
            // A broken blueprint has nothing to translate; the doctor reports it.
            return [];
        }

        $out = [];
        $add = static function (?string $key, mixed $text) use (&$out): void {
            if ($key !== null && is_string($text) && trim($text) !== '' && !self::isKey($text)) {
                $out[$key] = $text;
            }
        };

        $add(FlexLabels::titleKey($type), $blueprint->get('title') ?? ucfirst($type));
        $add(FlexLabels::descriptionKey($type), $blueprint->get('description'));

        foreach ($fields as $name => $field) {
            $name = (string) $name;
            if (in_array($field['type'] ?? 'text', self::UNLABELLED_TYPES, true)) {
                continue;
            }

            $label = $field['label'] ?? null;
            $add(FlexLabels::fieldKey($type, $name, 'LABEL'), is_string($label) && $label !== '' ? $label : self::humanize($name));
            $add(FlexLabels::fieldKey($type, $name, 'HELP'), $field['help'] ?? null);
            $add(FlexLabels::fieldKey($type, $name, 'PLACEHOLDER'), $field['placeholder'] ?? null);

            $options = self::staticOptions($field['options'] ?? null);
            if ($options !== null) {
                foreach (self::optionKeys($type, $name, array_keys($options)) as $value => $key) {
                    $add($key, $options[$value]);
                }
            }
        }

        foreach (self::containers($blueprint->fields()) as $name => $container) {
            foreach (self::CONTAINER_PARTS as $prop => $part) {
                $key = FlexLabels::fieldKey($type, $name, $part);
                if (!isset($out[$key])) {
                    $add($key, $container[$prop] ?? null);
                }
            }
        }

        foreach ($columns as $name => $column) {
            if (is_array($column)) {
                $add(FlexLabels::fieldKey($type, (string) $name, 'COLUMN'), $column['field']['label'] ?? null);
            }
        }

        return $out;
    }

    /**
     * The strings of every enabled directory, grouped by the language its labels are written in: the collection's
     * `translate.source` when it names one, else `$default` (the site's default language, see {@see sourceLanguage()}).
     *
     * @param iterable<FlexDirectory> $directories
     * @return array<string, array<string, string>> `[lang => [key => text]]`
     */
    public static function stringsByLanguage(iterable $directories, string $default): array
    {
        $out = [];
        foreach ($directories as $directory) {
            if ($directory instanceof FlexDirectory && $directory->isEnabled()) {
                $lang = self::directorySource($directory, $default);
                $out[$lang] = ($out[$lang] ?? []) + self::strings($directory);
            }
        }
        foreach ($out as &$strings) {
            ksort($strings);
        }
        unset($strings);

        return array_filter($out);
    }

    /**
     * The language a directory's blueprint is written in: `translate.source` (as the normaliser keeps it, or as the
     * blueprint writes it when no field is translatable), else `$default`.
     */
    private static function directorySource(FlexDirectory $directory, string $default): string
    {
        $source = $directory->getConfig('data.translate.source');
        if (!is_string($source) || $source === '') {
            try {
                $top = $directory->getBlueprint()->get('translate');
            } catch (Throwable) {
                $top = null;
            }
            $source = is_array($top) ? ($top['source'] ?? null) : null;
        }

        return is_string($source) && $source !== '' ? $source : $default;
    }

    /**
     * Changes whenever the strings can: the version of what is listed, the enabled directories, each blueprint file's path and mtime, the
     * `user/config/flex/*.yaml` mtimes and the source language. Stats files only, so it is cheap on every request.
     *
     * @param iterable<FlexDirectory> $directories
     * @param UniformResourceLocator|null $locator Resolves stream paths (`blueprints://…`, `user://config/flex`).
     */
    public static function fingerprint(iterable $directories, string $language, ?UniformResourceLocator $locator = null): string
    {
        $parts = ['v2', $language];
        foreach ($directories as $type => $directory) {
            if (!$directory instanceof FlexDirectory || !$directory->isEnabled()) {
                continue;
            }
            $file = $directory->getBlueprintFile();
            $path = self::path($file, $locator);
            $parts[] = $type . '=' . $file . ':' . ($path !== null ? (@filemtime($path) ?: 0) : 0);
        }

        $folder = self::path('user://config/flex', $locator);
        if ($folder !== null && is_dir($folder)) {
            $files = glob($folder . '/*.yaml') ?: [];
            sort($files);
            foreach ($files as $file) {
                $parts[] = basename($file) . ':' . (@filemtime($file) ?: 0);
            }
        }

        return sha1(implode('|', $parts));
    }

    /**
     * The language the blueprints are written in: the site's default language, else `en`.
     */
    public static function sourceLanguage(?Language $language): string
    {
        try {
            $default = $language?->getDefault();
        } catch (Throwable) {
            $default = null;
        }

        return is_string($default) && $default !== '' ? $default : 'en';
    }

    private static function path(string $url, ?UniformResourceLocator $locator): ?string
    {
        if (!str_contains($url, '://')) {
            return $url;
        }
        if ($locator === null) {
            return null;
        }

        try {
            $path = $locator->findResource($url, true, true);
        } catch (Throwable) {
            return null;
        }

        return is_string($path) && $path !== '' ? $path : null;
    }
}
