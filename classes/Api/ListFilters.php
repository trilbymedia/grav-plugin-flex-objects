<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use function in_array;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_scalar;
use function is_string;

/**
 * The `filters[...]` query of the Flex list and export endpoints.
 *
 * Accepted forms, per field:
 *   filters[field]=value              exact match (booleans normalised)
 *   filters[field][]=a&filters[field][]=b   any of the values (as before)
 *   filters[field][in]=a,b,c          any of the values
 *   filters[field][from]=x / [to]=y   inclusive range: numbers, ISO dates or unix seconds
 *   filters[field][contains]=text     case-insensitive substring, text fields
 *
 * Several operators on one field must all match. An array of plain values (tags, a
 * multi-select, checkboxes, whatever its keys) matches when any of its values does;
 * an array that holds another array never matches, and neither does an object that
 * can not be read as a string.
 */
final class ListFilters
{
    private const OPERATORS = ['in', 'from', 'to', 'contains', 'eq'];
    private const TRUE_WORDS = ['1', 'true', 'yes', 'on'];
    private const FALSE_WORDS = ['0', 'false', 'no', 'off'];

    /**
     * Normalise the raw `filters` query value into `field => [operator => value]`.
     * Empty values are dropped, so a cleared filter input does not filter.
     *
     * @param mixed $filters
     * @return array<string, array<string, mixed>>
     */
    public static function parse($filters): array
    {
        if (is_string($filters) && $filters !== '') {
            $decoded = json_decode($filters, true);
            if (is_array($decoded)) {
                $filters = $decoded;
            }
        }

        if (!is_array($filters)) {
            return [];
        }

        $normalized = [];
        foreach ($filters as $field => $value) {
            if (!is_string($field) || $field === '' || $value === null || $value === '') {
                continue;
            }

            $conditions = [];
            if (is_array($value)) {
                // A value list has no operator names for keys; its numeric keys may have gaps (`filters[a][1]=x`).
                if (array_filter(array_keys($value), 'is_string') === []) {
                    $values = self::scalarList($value);
                    if ($values !== []) {
                        $conditions['in'] = $values;
                    }
                } else {
                    foreach ($value as $operator => $operand) {
                        if (!is_string($operator) || !in_array($operator, self::OPERATORS, true)) {
                            continue;
                        }
                        if ($operator === 'in') {
                            $values = is_array($operand) ? self::scalarList($operand) : self::scalarList(explode(',', (string) $operand));
                            if ($values !== []) {
                                $conditions['in'] = $values;
                            }
                        } elseif (is_scalar($operand) && trim((string) $operand) !== '') {
                            $conditions[$operator] = trim((string) $operand);
                        }
                    }
                }
            } elseif (is_scalar($value)) {
                $conditions['eq'] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }

            if ($conditions !== []) {
                $normalized[$field] = $conditions;
            }
        }

        return $normalized;
    }

    /**
     * Whether a stored value passes every condition of one field.
     *
     * @param mixed $actual
     * @param array<string, mixed> $conditions
     * @param bool $boolean The field is a toggle or checkbox: `yes`, `off`, `0`... are read as booleans and an
     *                      unset value counts as false. Other fields only do that for stored booleans, 0 and 1.
     */
    public static function matches($actual, array $conditions, bool $boolean = false): bool
    {
        foreach ($conditions as $operator => $operand) {
            $ok = match ($operator) {
                'eq' => self::any($actual, static fn($item) => self::equals($item, (string) $operand, $boolean)),
                'in' => self::any($actual, static function ($item) use ($operand, $boolean): bool {
                    foreach ((array) $operand as $candidate) {
                        if (self::equals($item, (string) $candidate, $boolean)) {
                            return true;
                        }
                    }

                    return false;
                }),
                'contains' => self::any($actual, static fn($item) => is_scalar($item) && mb_stripos((string) $item, (string) $operand) !== false),
                'from' => self::any($actual, static fn($item) => self::compare($item, (string) $operand, false) >= 0),
                'to' => self::any($actual, static fn($item) => self::compare($item, (string) $operand, true) <= 0),
                default => true,
            };

            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * True/false for a boolean-looking value, null for anything else.
     *
     * @param mixed $value
     */
    public static function toBool($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null) {
            return false;
        }
        if (!is_scalar($value)) {
            return null;
        }

        $word = strtolower(trim((string) $value));
        if ($word === '') {
            return false;
        }
        if (in_array($word, self::TRUE_WORDS, true)) {
            return true;
        }
        if (in_array($word, self::FALSE_WORDS, true)) {
            return false;
        }

        return null;
    }

    /**
     * @param mixed $actual
     */
    private static function equals($actual, string $expected, bool $boolean): bool
    {
        if (is_array($actual) || (is_object($actual) && !$actual instanceof \Stringable)) {
            return false;
        }

        if ((string) ($actual ?? '') === $expected) {
            return true;
        }

        // `published=0` against a stored `false`, `published=yes` against `1`... Only for toggles, or for a value
        // that is stored as a boolean: a country `no` or a priority `0` must not match an empty field.
        $expectedBool = self::toBool($expected);
        if ($expectedBool === null) {
            return false;
        }
        if ($boolean || is_bool($actual) || $actual === 0 || $actual === 1) {
            return self::toBool($actual) === $expectedBool;
        }

        return false;
    }

    /**
     * Compare a stored value with a range bound: numbers as numbers, anything else as a point in time.
     * Returns null-safe -1/0/1; a value that can't be compared fails the bound.
     *
     * @param mixed $actual
     */
    private static function compare($actual, string $bound, bool $upper): int
    {
        if (!is_scalar($actual) || $actual === '' || is_bool($actual)) {
            return $upper ? 1 : -1;
        }

        $isDate = !is_numeric($bound) || !is_numeric($actual);
        if (!$isDate) {
            return (float) $actual <=> (float) $bound;
        }

        $value = self::toTime($actual);
        // A date-only upper bound includes the whole day.
        $limit = $upper && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bound) ? self::toTime($bound . ' 23:59:59') : self::toTime($bound);
        if ($value === null || $limit === null) {
            return $upper ? 1 : -1;
        }

        return $value <=> $limit;
    }

    /**
     * A value as a point in time for a range bound: a number as it is, anything else through `strtotime()`, null when
     * that fails. Database storage keeps this form of each value (`QueryValues`), so both paths convert the same way.
     *
     * @param mixed $value
     */
    public static function toTime($value): ?float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        $time = strtotime((string) $value);

        return $time === false ? null : (float) $time;
    }

    /**
     * Apply a test to a value, or to any value of an array of plain values. An array that holds another array never
     * matches: what it holds is not the field's own value.
     *
     * @param mixed $actual
     */
    private static function any($actual, callable $test): bool
    {
        if (!is_array($actual)) {
            return $test($actual);
        }
        if (!self::isValueList($actual)) {
            return false;
        }
        foreach ($actual as $item) {
            if ($test($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An array of plain values: what a multi-value field (tags, a multiple select, checkboxes keyed by their option)
     * stores. Only its values count, whatever its keys.
     *
     * Database storage keeps the values of such an array as items (`QueryValues`), so both paths use this one rule.
     *
     * @param array<array-key, mixed> $value
     */
    public static function isValueList(array $value): bool
    {
        foreach ($value as $item) {
            if ($item !== null && !is_scalar($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function scalarList(array $values): array
    {
        $list = [];
        foreach ($values as $item) {
            if (is_scalar($item) && ($item = trim((string) $item)) !== '') {
                $list[] = $item;
            }
        }

        return $list;
    }
}
