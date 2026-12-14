<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexTranslateConfig;
use function array_keys;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Translated content stored in Flex objects (`_translations.<lang>`, Grav 2.2.46), read straight from the storage
 * rows: the counts `bin/plugin flex-objects translations status` shows, and the overlay values nothing reads any
 * more, which the doctor reports and `translations prune` removes.
 *
 * An overlay value is orphaned when:
 * - its field is no longer translatable (the blueprint dropped `translate: true`, or the field itself);
 * - its language is the source language (an overlay is never stored for it);
 * - its language is no longer supported. Only counted while the site has two or more languages: a site that turns
 *   languages off keeps its translations for when they come back.
 */
final class TranslationOverlays
{
    /** Rows read per storage call. */
    private const CHUNK = 200;

    /**
     * Every stored row of a directory, by storage key, read in chunks.
     *
     * @return iterable<string, array<string, mixed>>
     */
    public static function rows(FlexDirectory $directory): iterable
    {
        $storage = $directory->getStorage();
        $keys = array_map('strval', array_keys($storage->getExistingKeys()));
        foreach (array_chunk($keys, self::CHUNK) as $chunk) {
            $rows = $storage->readRows(array_fill_keys($chunk, null));
            foreach ($rows as $key => $row) {
                if (is_array($row) && !isset($row['__ERROR'])) {
                    yield (string) $key => $row;
                }
            }
        }
    }

    /**
     * Orphaned overlay values of one row: `[lang => [path => reason]]`, where reason is `field`, `source` or
     * `language`. A whole language that is orphaned is listed once, under the path `*`.
     *
     * @param array<string, mixed> $row
     * @param string|null $only Look at this language only.
     * @return array<string, array<string, string>>
     */
    public static function orphans(FlexTranslateConfig $config, array $row, ?string $only = null): array
    {
        $overlay = $config->getOverlay($row);
        $languages = $config->getLanguages();
        $fields = $config->getFields();

        $found = [];
        foreach ($overlay as $lang => $values) {
            $lang = (string) $lang;
            if ($only !== null && $lang !== $only) {
                continue;
            }
            if (!is_array($values) || $values === []) {
                continue;
            }
            if ($lang === $config->getSource()) {
                $found[$lang] = ['*' => 'source'];
                continue;
            }
            if (count($languages) > 1 && !in_array($lang, $languages, true)) {
                $found[$lang] = ['*' => 'language'];
                continue;
            }

            $paths = [];
            self::walk($values, '', $fields, $paths);
            if ($paths !== []) {
                $found[$lang] = array_fill_keys($paths, 'field');
            }
        }

        return $found;
    }

    /**
     * Number of orphaned values in what {@see orphans()} returns; a whole language counts its values.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, string>> $orphans
     */
    public static function count(array $row, array $orphans): int
    {
        $overlay = is_array($row[FlexTranslateConfig::KEY] ?? null) ? $row[FlexTranslateConfig::KEY] : [];
        $n = 0;
        foreach ($orphans as $lang => $paths) {
            if (isset($paths['*'])) {
                $n += self::leaves(is_array($overlay[$lang] ?? null) ? $overlay[$lang] : []);
            } else {
                $n += count($paths);
            }
        }

        return $n;
    }

    /**
     * The overlay without the orphaned values: what `translations prune` stores. Empty languages are removed.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, string>> $orphans
     * @return array<string, mixed>
     */
    public static function pruned(array $row, array $orphans): array
    {
        $overlay = is_array($row[FlexTranslateConfig::KEY] ?? null) ? $row[FlexTranslateConfig::KEY] : [];
        foreach ($orphans as $lang => $paths) {
            if (isset($paths['*'])) {
                unset($overlay[$lang]);
                continue;
            }
            $values = is_array($overlay[$lang] ?? null) ? $overlay[$lang] : [];
            foreach (array_keys($paths) as $path) {
                if (array_key_exists($path, $values)) {
                    unset($values[$path]);
                } else {
                    FlexTranslateConfig::unsetPath($values, (string) $path);
                }
            }
            if ($values === []) {
                unset($overlay[$lang]);
            } else {
                $overlay[$lang] = $values;
            }
        }

        return $overlay;
    }

    /**
     * Translation status counts of a directory: `[lang => [complete => n, partial => n, missing => n]]` for every
     * language other than the source, and the number of objects.
     *
     * @return array{objects: int, languages: array<string, array{complete: int, partial: int, missing: int}>}
     */
    public static function statusCounts(FlexDirectory $directory): array
    {
        $config = $directory->getTranslateConfig();
        $counts = [];
        foreach ($config->getTargetLanguages() as $lang) {
            $counts[$lang] = [FlexTranslateConfig::COMPLETE => 0, FlexTranslateConfig::PARTIAL => 0, FlexTranslateConfig::MISSING => 0];
        }

        $objects = 0;
        foreach (self::rows($directory) as $row) {
            $objects++;
            foreach ($config->getStatus($row) as $lang => $status) {
                if (isset($counts[$lang][$status])) {
                    $counts[$lang][$status]++;
                }
            }
        }

        return ['objects' => $objects, 'languages' => $counts];
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $fields
     * @param list<string> $paths
     */
    private static function walk(array $values, string $prefix, array $fields, array &$paths): void
    {
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (in_array($path, $fields, true)) {
                continue;
            }
            if (is_array($value) && $value !== [] && self::hasFieldUnder($path, $fields)) {
                self::walk($value, $path, $fields, $paths);
                continue;
            }
            if (!FlexTranslateConfig::isEmpty($value)) {
                $paths[] = $path;
            }
        }
    }

    /**
     * @param list<string> $fields
     */
    private static function hasFieldUnder(string $path, array $fields): bool
    {
        foreach ($fields as $field) {
            if (is_string($field) && str_starts_with($field, $path . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $values
     */
    private static function leaves(array $values): int
    {
        $n = 0;
        foreach ($values as $value) {
            $n += is_array($value) && $value !== [] && !array_is_list($value) ? self::leaves($value) : (FlexTranslateConfig::isEmpty($value) ? 0 : 1);
        }

        return $n;
    }
}
