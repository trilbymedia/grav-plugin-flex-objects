<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;

/**
 * Which fields the list endpoints may filter on or sort by, and what an export leaves out.
 *
 * Filter keys and `sort=` are matched against stored values, so they only take plain dotted field names, never
 * expressions, and never a password or account secret field at any depth.
 */
final class FieldAccess
{
    /** Field types that hold a secret. */
    public const SECRET_TYPES = ['password', '2fa_secret'];

    /** Object properties a list may be sorted by besides its fields. */
    public const SORT_PROPERTIES = ['key', 'storage_key', 'storage_timestamp', 'updated_timestamp', 'created_timestamp'];

    /** Names of credentials and one-time tokens on accounts. */
    private const FORBIDDEN_NAMES = ['password', 'hashed_password', 'twofa_secret', 'reset', 'activation_token'];

    /** @var list<string>|null */
    private static ?array $forbidden = null;

    /**
     * Names that are never filtered, sorted or exported: the account credentials and tokens, plus whatever Grav's
     * account class calls a secret field.
     *
     * @return list<string>
     */
    public static function forbiddenNames(): array
    {
        if (self::$forbidden === null) {
            $names = self::FORBIDDEN_NAMES;
            $class = \Grav\Common\Flex\Types\Users\UserObject::class;
            if (class_exists($class)) {
                try {
                    $constant = (new \ReflectionClassConstant($class, 'SECRET_FIELDS'))->getValue();
                    if (is_array($constant)) {
                        $names = array_merge($names, array_filter($constant, 'is_string'));
                    }
                } catch (\ReflectionException $e) {
                    // This Grav has no such constant.
                }
            }
            self::$forbidden = array_values(array_unique(array_map('strtolower', $names)));
        }

        return self::$forbidden;
    }

    /**
     * Whether any part of a dotted name is a forbidden one: `password`, `profile.reset`, `a.password.b`. Case does not matter.
     */
    public static function isForbiddenName(string $name): bool
    {
        foreach (explode('.', $name) as $part) {
            if (in_array(strtolower($part), self::forbiddenNames(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A plain, optionally dotted, field name: no expressions such as `length(password)`.
     */
    public static function isPlainName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $name) === 1;
    }

    /**
     * Dotted data paths of the fields of a secret type in a blueprint schema's items (`*` stands for any list entry).
     * The schema names a field inside a `list` field `connections.api_key`, while the stored data is
     * `connections[0].api_key`, so the name is mapped to `connections.*.api_key`.
     *
     * @param array<array-key, mixed> $items
     * @return list<string>
     */
    public static function secretFields(array $items): array
    {
        $names = [];
        foreach ($items as $name => $field) {
            if (is_string($name) && $name !== '' && is_array($field) && in_array($field['type'] ?? null, self::SECRET_TYPES, true)) {
                $names[] = self::dataPath($name, $items);
            }
        }

        return $names;
    }

    /**
     * The data path of a schema item: a `*` stands for the entries of every `list` field above it.
     *
     * @param array<array-key, mixed> $items
     */
    private static function dataPath(string $name, array $items): string
    {
        $parts = explode('.', $name);
        $last = count($parts) - 1;
        $path = [];
        $prefix = '';
        foreach ($parts as $i => $part) {
            $path[] = $part;
            $prefix = $prefix === '' ? $part : $prefix . '.' . $part;
            $item = $items[$prefix] ?? null;
            if ($i < $last && is_array($item) && ($item['type'] ?? null) === 'list' && $parts[$i + 1] !== '*') {
                $path[] = '*';
            }
        }

        return implode('.', $path);
    }

    /**
     * Whether a field name is one of the secret fields, sits below one, or holds one (a name above a secret field,
     * whose value contains it).
     *
     * @param list<string> $secret
     */
    public static function isSecretField(string $name, array $secret): bool
    {
        foreach ($secret as $path) {
            // A client names a field inside a list as the schema does, without the `*`.
            $path = str_replace('.*', '', $path);
            if ($name === $path || str_starts_with($name, $path . '.') || str_starts_with($path, $name . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop the secret fields and the forbidden names (at any depth) from an exported row.
     *
     * @param array<string, mixed> $row
     * @param list<string> $secret Dotted names from {@see secretFields()}.
     * @return array<string, mixed>
     */
    public static function stripRow(array $row, array $secret): array
    {
        foreach ($secret as $path) {
            self::unsetPath($row, explode('.', $path));
        }

        return self::stripForbidden($row);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $path
     */
    private static function unsetPath(array &$data, array $path): void
    {
        $head = array_shift($path);
        if ($head === null) {
            return;
        }
        if ($head === '*') {
            foreach ($data as $key => $value) {
                if ($path === []) {
                    unset($data[$key]);
                } elseif (is_array($value)) {
                    self::unsetPath($data[$key], $path);
                }
            }

            return;
        }
        if (!array_key_exists($head, $data)) {
            return;
        }
        if ($path === []) {
            unset($data[$head]);

            return;
        }
        if (is_array($data[$head])) {
            self::unsetPath($data[$head], $path);
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function stripForbidden(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::forbiddenNames(), true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::stripForbidden($value);
            }
        }

        return $data;
    }
}
