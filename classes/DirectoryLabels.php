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
 * Core's {@see FlexLabels} (Grav 2.2.46) derives the keys: `FLEX_<TYPE>.TITLE`, `FLEX_<TYPE>.FIELDS.<FIELD>.LABEL`
 * and so on. This class lists them for a directory, for the Translations section (`onApiTranslationSources`), and
 * works out which option values get a key. On an older Grav every key is null and labels behave as before.
 */
final class DirectoryLabels
{
    /** Field properties that get a key, by the key's last segment. */
    public const FIELD_PARTS = ['label' => 'LABEL', 'help' => 'HELP', 'placeholder' => 'PLACEHOLDER'];

    /** Field types that never show a label. */
    private const UNLABELLED_TYPES = ['hidden'];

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
     * Every plain-text label of a directory with its derived key, as key => text: the title and description, each
     * data field's label (the humanized name when it has none), help, placeholder and option labels, and the list
     * column labels. Labels that are language keys already are left out: they belong to whoever ships them.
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

        foreach ($columns as $name => $column) {
            if (is_array($column)) {
                $add(FlexLabels::fieldKey($type, (string) $name, 'COLUMN'), $column['field']['label'] ?? null);
            }
        }

        return $out;
    }

    /**
     * Strings of every directory, for the Translations section.
     *
     * @param iterable<FlexDirectory> $directories
     * @return array<string, string>
     */
    public static function stringsFor(iterable $directories): array
    {
        $out = [];
        foreach ($directories as $directory) {
            if ($directory instanceof FlexDirectory && $directory->isEnabled()) {
                $out += self::strings($directory);
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Changes whenever the strings can: the enabled directories, each blueprint file's path and mtime, the
     * `user/config/flex/*.yaml` mtimes and the source language. Stats files only, so it is cheap on every request.
     *
     * @param iterable<FlexDirectory> $directories
     * @param UniformResourceLocator|null $locator Resolves stream paths (`blueprints://…`, `user://config/flex`).
     */
    public static function fingerprint(iterable $directories, string $language, ?UniformResourceLocator $locator = null): string
    {
        $parts = ['v1', $language];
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
