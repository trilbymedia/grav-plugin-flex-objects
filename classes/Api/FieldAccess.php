<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;

/**
 * Which fields of a Flex directory the list endpoints may filter on, sort by, return as columns or export.
 *
 * Filters, `sort=` and `fields=` answer to values the caller may not be allowed to read, so every one of them is
 * checked against this one allowlist:
 *
 *  - data fields with a filter kind (so never password, 2FA, media or editor fields, or `filter: false`), read from
 *    an initialised blueprint so `security@` restrictions of the current user apply,
 *  - the directory's `admin.list.fields` columns,
 *  - for sorting only, the storage and timestamp properties in {@see SORT_PROPERTIES}.
 *
 * A caller with `list` but not `read` is held to the same limit `fields=` has: filters and sort only take the directory's
 * list columns (plus the key and, for sorting, the {@see SORT_PROPERTIES}); every other allowed field needs `read`.
 *
 * Fields of type password or 2fa_secret and the names in {@see forbiddenNames()} are never allowed, at any depth.
 * The built-in account and group directories only ever allow their own list columns.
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
     * @param array<string, string> $kinds Filterable data fields (name => filter kind), without secret or hidden ones.
     * @param list<string> $listColumns The `admin.list.fields` names.
     * @param array<string, true> $secret Data fields of a secret type.
     * @param array<string, true> $hidden Data fields the current user's `security@` rules take away.
     */
    public function __construct(
        private readonly array $kinds,
        private readonly array $listColumns,
        private readonly array $secret = [],
        private readonly array $hidden = [],
    ) {
    }

    /**
     * Account and group directories: their list columns and the key, nothing else.
     *
     * @param list<string> $listColumns
     */
    public static function listColumnsOnly(array $listColumns): self
    {
        return new self([], $listColumns);
    }

    /**
     * Names that are never readable through the list endpoints: the account credentials and tokens, plus whatever
     * Grav's account class calls a secret field.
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
                    // The constant does not exist in this Grav.
                }
            }
            self::$forbidden = array_values(array_unique($names));
        }

        return self::$forbidden;
    }

    /**
     * Whether any part of a dotted name is a forbidden one: `password`, `profile.reset`, `a.password.b`.
     */
    public static function isForbiddenName(string $name): bool
    {
        foreach (explode('.', $name) as $part) {
            if (in_array($part, self::forbiddenNames(), true)) {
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
     * Whether a field's definition was switched off for the current user by `security@` (or `scope@`).
     *
     * @param array<string, mixed>|null $field
     */
    public static function isHiddenField(?array $field): bool
    {
        return is_array($field) && !empty($field['validate']['ignore']);
    }

    /**
     * Build the allowlist of a directory from the fields of its initialised blueprint.
     *
     * @param array<string, array<string, mixed>> $flat Flattened data fields ({@see DirectoryFields::flatten()}).
     * @param list<array<string, mixed>> $described {@see DirectoryFields::describe()}, before any field is blocked.
     * @param callable(string): ?array<string, mixed> $schemaItem The initialised schema item of a field, or null.
     * @param list<string> $listColumns
     */
    public static function fromBlueprint(array $flat, array $described, callable $schemaItem, array $listColumns): self
    {
        $secret = [];
        $hidden = [];
        foreach ($flat as $name => $field) {
            $name = (string) $name;
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            if (in_array($type, self::SECRET_TYPES, true) || self::isForbiddenName($name)) {
                $secret[$name] = true;
            } elseif (self::isHiddenField($field) || self::isHiddenField($schemaItem($name))) {
                $hidden[$name] = true;
            }
        }

        $kinds = [];
        foreach ($described as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if ($name !== '' && is_string($entry['filter'] ?? null) && !isset($secret[$name]) && !isset($hidden[$name])) {
                $kinds[$name] = $entry['filter'];
            }
        }

        return new self($kinds, $listColumns, $secret, $hidden);
    }

    /**
     * Filter kind of a field, or null when it has none or may not be used.
     */
    public function kind(string $name): ?string
    {
        return $this->kinds[$name] ?? null;
    }

    /**
     * `filter` and `sortable` of a described field as the metadata reports it: a secret or hidden field has neither,
     * and a caller without `read` gets them only on the list columns, the fields they can actually filter and sort by.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function restrictEntry(array $entry, bool $mayRead): array
    {
        $name = (string) ($entry['name'] ?? '');
        if (isset($this->secret[$name]) || isset($this->hidden[$name]) || (!$mayRead && !$this->isListColumn($name))) {
            $entry['filter'] = null;
            $entry['sortable'] = false;
        }

        return $entry;
    }

    /**
     * @param bool $mayRead The caller has `read`. Without it only the list columns and the key can be filtered on.
     */
    public function canFilter(string $name, bool $mayRead): bool
    {
        if (in_array($name, ['key', 'id'], true)) {
            return true;
        }

        return $this->isAllowed($name) && ($mayRead || $this->isListColumn($name));
    }

    /**
     * @param bool $mayRead The caller has `read`. Without it only the list columns, the key and the timestamps can be
     *                      sorted by.
     */
    public function canSort(string $name, bool $mayRead): bool
    {
        if (!self::isPlainName($name) || self::isForbiddenName($name)) {
            return false;
        }

        return in_array($name, self::SORT_PROPERTIES, true) || ($this->isAllowed($name) && ($mayRead || $this->isListColumn($name)));
    }

    /**
     * Whether a list column may be asked for with `fields=`; a column outside `admin.list.fields` also takes `read`.
     */
    public function canSelect(string $name, bool $mayRead): bool
    {
        if ($this->isListColumn($name)) {
            return $this->isAllowed($name);
        }

        return $mayRead && isset($this->kinds[$name]);
    }

    public function isListColumn(string $name): bool
    {
        return in_array($name, $this->listColumns, true);
    }

    /**
     * Data fields, dotted, an export must leave out: secret ones and the ones `security@` hides from the user.
     *
     * @return list<string>
     */
    public function excludedFromExport(): array
    {
        return array_keys($this->secret + $this->hidden);
    }

    /**
     * Drop the excluded fields and the forbidden names (at any depth) from an exported row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function stripRow(array $row): array
    {
        foreach ($this->excludedFromExport() as $path) {
            self::unsetPath($row, explode('.', $path));
        }

        return self::stripForbidden($row);
    }

    private function isAllowed(string $name): bool
    {
        if (!self::isPlainName($name) || self::isForbiddenName($name) || isset($this->secret[$name])) {
            return false;
        }

        return isset($this->kinds[$name]) || $this->isListColumn($name);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $path
     */
    private static function unsetPath(array &$data, array $path): void
    {
        $head = array_shift($path);
        if ($head === null || !array_key_exists($head, $data)) {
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
            if (is_string($key) && in_array($key, self::forbiddenNames(), true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::stripForbidden($value);
            }
        }

        return $data;
    }
}
