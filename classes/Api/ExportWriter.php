<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Common\Yaml;
use function is_array;
use function is_bool;
use function is_scalar;

/**
 * Writes exported Flex objects as CSV, JSON or YAML.
 */
final class ExportWriter
{
    public const FORMATS = ['csv', 'json', 'yaml'];

    private const CONTENT_TYPES = [
        'csv' => 'text/csv; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'yaml' => 'application/x-yaml',
    ];

    public static function contentType(string $format): string
    {
        return self::CONTENT_TYPES[$format] ?? 'application/octet-stream';
    }

    /**
     * @param array<string, array<string, mixed>> $rows Serialized objects keyed by object key.
     * @param list<string> $columns Data field names (dotted for nested fields), used by CSV only.
     */
    public static function write(string $format, array $rows, array $columns): string
    {
        return match ($format) {
            'csv' => self::csv($rows, $columns),
            'json' => (string) json_encode((object) $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            default => Yaml::dump($rows, 10, 2),
        };
    }

    /**
     * One row per object: the key, then one column per data field. UTF-8 with a BOM so spreadsheet apps read it
     * as UTF-8.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<string> $columns
     */
    public static function csv(array $rows, array $columns): string
    {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_merge(['key'], $columns), ',', '"', '');

        foreach ($rows as $key => $data) {
            $line = [self::cell((string) $key)];
            foreach ($columns as $column) {
                $line[] = self::cell(self::value(self::lookup($data, $column)));
            }
            fputcsv($handle, $line, ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Read a dotted field name from nested data.
     *
     * @param array<string, mixed> $data
     * @return mixed
     */
    public static function lookup(array $data, string $name)
    {
        if (array_key_exists($name, $data)) {
            return $data[$name];
        }

        $current = $data;
        foreach (explode('.', $name) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }

        return $current;
    }

    /**
     * Scalars as text, lists of scalars joined with ", ", anything else JSON-encoded.
     *
     * @param mixed $value
     */
    public static function value($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value) && array_is_list($value) && array_filter($value, static fn($item) => !is_scalar($item) && $item !== null) === []) {
            return implode(', ', array_map(static fn($item) => is_bool($item) ? ($item ? '1' : '0') : (string) $item, $value));
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Keep a spreadsheet from running a cell as a formula (CSV injection). A cell that starts with a formula
     * character, or with a control or space character followed by one (importers strip those before reading the
     * formula), gets a leading apostrophe. Plain numbers such as -5 or 3.2 are left alone.
     */
    private static function cell(string $value): string
    {
        if ($value === '' || is_numeric($value)) {
            return $value;
        }

        if (in_array($value[0], ["\t", "\r", "\n"], true)) {
            return "'" . $value;
        }

        $first = ltrim($value, " \t\r\n\0\x0B\f")[0] ?? '';
        if (in_array($first, ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
