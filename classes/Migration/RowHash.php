<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use function array_is_list;
use function hash;
use function is_array;
use function is_float;
use function is_finite;
use function json_encode;
use function ksort;

/**
 * The hash two copies of an object are compared by: sha256 of its canonical JSON, with `__META` and `__ERROR` removed, map keys sorted at every depth (lists keep their order), and floats with no fraction written as integers.
 *
 * The last rule is why a JSON file and the database agree: the database keeps `12.0` as a float, a JSON file writes `12`. Strings stay strings, so `"12"` and `12` differ, as they do everywhere else.
 */
final class RowHash
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param array<string|int, mixed> $row
     * @throws \JsonException when the row can't be written as JSON (invalid UTF-8)
     */
    public static function of(array $row): string
    {
        return hash('sha256', self::canonical($row));
    }

    /**
     * @param array<string|int, mixed> $row
     * @throws \JsonException
     */
    public static function canonical(array $row): string
    {
        unset($row['__META'], $row['__ERROR']);

        return json_encode(self::normalise($row), self::FLAGS);
    }

    private static function normalise(mixed $value): mixed
    {
        if (is_float($value)) {
            return is_finite($value) && $value === floor($value) && abs($value) < 1e15 ? (int)$value : $value;
        }
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::normalise($item);
        }

        return $value;
    }
}
