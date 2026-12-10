<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Common\Utils;
use Grav\Plugin\FlexObjects\Api\DirectoryFields;
use Grav\Plugin\FlexObjects\Api\FieldAccess;
use Grav\Plugin\FlexObjects\Api\ListFilters;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * The rows database storage keeps in its `values` table: one row per queryable value of an object, with every form of the value a filter, a search or a sort compares worked out here in PHP, through the same `ListFilters` helpers the in-memory path uses. SQL then only compares columns with bound values, so a pushed-down query finds what the scan finds.
 *
 * Pure: no database, no Grav services.
 */
final class QueryValues
{
    /** Bump when the rows computed for the same data change, so every directory rebuilds its values. */
    public const VERSION = 1;

    /** Longest `val_t` and `sort_s`, in bytes: the `VARCHAR(191)` columns. */
    public const TEXT_MAX = 191;

    /** Columns of a values row besides `type` and `obj_key`, in table order. */
    public const COLUMNS = ['field', 'pos', 'val_t', 'val_b', 'val_n', 'val_l', 'sort_rank', 'sort_n', 'sort_s'];

    /** Names that mean the object key or its storage timestamp, which live in the objects row. */
    public const KEY_NAMES = ['key', 'id', 'storage_key', 'storage_timestamp', 'flex_key'];

    /** Field types whose children live inside the field's own value: nothing under them is a query field. */
    private const CONTAINER_VALUE_TYPES = ['list', 'array'];

    private const NUMBER_PAD = 20;

    /**
     * The value rows of one object.
     *
     * @param array<string, mixed> $data the stored row, as it reads back from the storage
     * @param list<string> $queryFields dotted field names
     * @param list<string> $booleanFields the query fields the scan compares as booleans (toggles, checkboxes)
     * @return list<array{field: string, pos: int, val_t: ?string, val_b: ?int, val_n: ?float, val_l: ?string, sort_rank: int, sort_n: ?float, sort_s: ?string}>
     */
    public static function rows(array $data, array $queryFields, array $booleanFields): array
    {
        $rows = [];
        foreach ($queryFields as $field) {
            $field = (string)$field;
            $boolean = in_array($field, $booleanFields, true);
            $value = Utils::getDotNotation($data, $field);

            if (is_array($value)) {
                // A list sorts as null; its plain values are its items. An array holding anything else stores nothing.
                $rows[] = self::emptyRow($field);
                if (!ListFilters::isValueList($value)) {
                    continue;
                }
                $pos = 0;
                foreach ($value as $item) {
                    $rows[] = ['field' => $field, 'pos' => $pos++] + self::item($item, $boolean) + ['sort_rank' => 0, 'sort_n' => null, 'sort_s' => null];
                }
                continue;
            }

            if (is_object($value) && !$value instanceof \Stringable) {
                $rows[] = self::emptyRow($field);
                continue;
            }

            $rows[] = ['field' => $field, 'pos' => -1] + self::item($value, $boolean) + self::sort($value);
        }

        return $rows;
    }

    /**
     * The match columns of one value (a scalar field's own value, or one item of a list).
     *
     * @return array{val_t: ?string, val_b: ?int, val_n: ?float, val_l: ?string}
     */
    public static function item(mixed $value, bool $boolean): array
    {
        if ($value instanceof \Stringable) {
            $value = (string)$value;
        }
        $scalar = is_scalar($value);

        $text = null;
        if ($scalar || $value === null) {
            $text = (string)($value ?? '');
            if (strlen($text) > self::TEXT_MAX) {
                $text = null;
            }
        }

        // The scan reads a value as a boolean for a boolean field, or when it is stored as a boolean, 0 or 1.
        $bool = null;
        if ($boolean || is_bool($value) || $value === 0 || $value === 1) {
            $asBool = ListFilters::toBool($value);
            $bool = $asBool === null ? null : (int)$asBool;
        }

        $number = null;
        if ($scalar && !is_bool($value) && $value !== '') {
            $number = ListFilters::toTime($value);
        }

        return [
            'val_t' => $text,
            'val_b' => $bool,
            'val_n' => $number,
            'val_l' => $scalar ? mb_strtolower((string)$value) : null,
        ];
    }

    /**
     * The sort columns of a field's own value, as the list endpoint's `sortValue()` ranks it: null-like 0, numbers and booleans 1, strings 2.
     *
     * @return array{sort_rank: int, sort_n: ?float, sort_s: ?string}
     */
    public static function sort(mixed $value): array
    {
        if (is_bool($value)) {
            $value = (int)$value;
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        }

        if (is_int($value) || (is_float($value) && !is_nan($value))) {
            return ['sort_rank' => 1, 'sort_n' => (float)$value, 'sort_s' => null];
        }
        if (is_string($value)) {
            return ['sort_rank' => 2, 'sort_n' => null, 'sort_s' => self::naturalKey($value)];
        }

        return ['sort_rank' => 0, 'sort_n' => null, 'sort_s' => null];
    }

    /**
     * A key whose byte order is close to `strnatcasecmp()`: lower case, every run of digits left-padded with zeros to 20 digits (longer runs kept), cut to 191 bytes without splitting a character.
     */
    public static function naturalKey(string $value): string
    {
        $key = mb_strtolower($value);
        $key = (string)preg_replace_callback(
            '/\d+/',
            static fn (array $m): string => str_pad($m[0], self::NUMBER_PAD, '0', STR_PAD_LEFT),
            $key
        );

        return strlen($key) > self::TEXT_MAX ? mb_strcut($key, 0, self::TEXT_MAX, 'UTF-8') : $key;
    }

    /**
     * The query fields of a directory from the storage options the core normaliser passes: the index fields, the search fields, the list columns and every data field the filter bar can filter, minus credentials (`password` and `2fa_secret` fields and names FieldAccess forbids) and anything inside a `list` or `array` field.
     *
     * @param array<string, mixed> $options
     * @return array{fields: list<string>, boolean: list<string>} sorted by name
     */
    public static function queryFields(array $options): array
    {
        $fields = is_array($options['fields'] ?? null) ? $options['fields'] : [];

        $candidates = [];
        foreach (['index_fields', 'search_fields', 'list_fields'] as $option) {
            foreach ((array)($options[$option] ?? []) as $name) {
                if (is_scalar($name)) {
                    $candidates[(string)$name] = true;
                }
            }
        }
        foreach ($fields as $name => $field) {
            $type = is_array($field) && is_string($field['type'] ?? null) ? $field['type'] : 'text';
            if (DirectoryFields::filterKind($type, [], true) !== null) {
                $candidates[(string)$name] = true;
            }
        }

        $list = [];
        $boolean = [];
        foreach (array_keys($candidates) as $name) {
            $name = (string)$name;
            if (!self::isQueryField($name, $fields)) {
                continue;
            }
            $list[] = $name;
            $type = self::fieldType($fields, $name);
            if ($type !== null && DirectoryFields::filterKind($type, [], true) === 'boolean') {
                $boolean[] = $name;
            }
        }

        sort($list, SORT_STRING);
        sort($boolean, SORT_STRING);

        return ['fields' => $list, 'boolean' => $boolean];
    }

    /**
     * Whether a name may have values rows: never a key name, a credential, a forbidden name, or a field inside a list.
     *
     * @param array<string, mixed> $fields
     */
    public static function isQueryField(string $name, array $fields): bool
    {
        if ($name === '' || strlen($name) > self::TEXT_MAX || in_array($name, self::KEY_NAMES, true)) {
            return false;
        }
        if (FieldAccess::isForbiddenName($name) || in_array(self::fieldType($fields, $name), FieldAccess::SECRET_TYPES, true)) {
            return false;
        }

        // `items.title` of a `list` field `items` lives inside the list's own value.
        $parts = explode('.', $name);
        array_pop($parts);
        $parent = '';
        foreach ($parts as $part) {
            $parent = $parent === '' ? $part : "{$parent}.{$part}";
            if (in_array(self::fieldType($fields, $parent), self::CONTAINER_VALUE_TYPES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function fieldType(array $fields, string $name): ?string
    {
        if (!array_key_exists($name, $fields) || !is_array($fields[$name])) {
            return null;
        }
        $type = $fields[$name]['type'] ?? 'text';

        return is_string($type) ? $type : null;
    }

    /**
     * @return array{field: string, pos: int, val_t: null, val_b: null, val_n: null, val_l: null, sort_rank: int, sort_n: null, sort_s: null}
     */
    private static function emptyRow(string $field): array
    {
        return ['field' => $field, 'pos' => -1, 'val_t' => null, 'val_b' => null, 'val_n' => null, 'val_l' => null, 'sort_rank' => 0, 'sort_n' => null, 'sort_s' => null];
    }
}
