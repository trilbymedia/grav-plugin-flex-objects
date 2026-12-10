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

    /** Field types that can not be a list column: files, editors, containers of other fields and secrets. */
    public const NO_COLUMN_TYPES = [
        'file', 'avatar', 'pagemedia', 'filepicker', 'pagemediaselect', 'media', 'markdown', 'editor', 'frontmatter',
        'list', 'array', 'elements', 'key-value', 'password', '2fa_secret', 'ignore', 'value',
    ];

    /** Field types that only group other fields. */
    private const CONTAINER_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'element'];

    /** @var list<string>|null */
    private static ?array $forbidden = null;

    /**
     * @param array<string, string> $kinds Filterable data fields (name => filter kind), without secret or hidden ones.
     * @param list<string> $listColumns The `admin.list.fields` names.
     * @param array<string, true> $secret Data paths of a secret type. A path inside a `list` field has a `*` for the entry.
     * @param array<string, true> $hidden Data paths the current user's `security@` rules take away.
     * @param array<string, true> $selectable Data fields that can be a list column (not secret, hidden or of a type no column can show).
     * @param array<string, true> $relationKeys Fields another directory's `admin.list.detail` matches its rows by.
     */
    public function __construct(
        private readonly array $kinds,
        private readonly array $listColumns,
        private readonly array $secret = [],
        private readonly array $hidden = [],
        private readonly array $selectable = [],
        private readonly array $relationKeys = [],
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
     * @param array<array-key, mixed> $schemaItems Every item of the initialised schema, by dotted name. The fields
     *                                             inside a `list` field are only known from here.
     * @param list<string> $relationKeys Fields another directory's `admin.list.detail` matches its rows by.
     */
    public static function fromBlueprint(array $flat, array $described, callable $schemaItem, array $listColumns, array $schemaItems = [], array $relationKeys = []): self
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

        // Fields the flattened list has no entry for: the ones inside a `list` field. Their data path has a `*` for
        // every entry of the list.
        foreach ($schemaItems as $name => $item) {
            $name = (string) $name;
            if ($name === '' || !is_array($item) || isset($flat[$name])) {
                continue;
            }
            $type = is_string($item['type'] ?? null) ? $item['type'] : 'text';
            if (str_starts_with($type, '_') || in_array($type, self::CONTAINER_TYPES, true)) {
                continue;
            }
            $path = self::dataPath($name, $schemaItems);
            if (in_array($type, self::SECRET_TYPES, true) || self::isForbiddenName($path)) {
                $secret[$path] = true;
            } elseif (self::isHiddenField($item)) {
                $hidden[$path] = true;
            }
        }

        $kinds = [];
        $selectable = [];
        foreach ($described as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if ($name === '' || isset($secret[$name]) || isset($hidden[$name])) {
                continue;
            }
            if (is_string($entry['filter'] ?? null)) {
                $kinds[$name] = $entry['filter'];
            }
            // Whether the column chooser may offer it does not depend on `filter: false`.
            if (!in_array((string) ($entry['type'] ?? 'text'), self::NO_COLUMN_TYPES, true)) {
                $selectable[$name] = true;
            }
        }

        return new self($kinds, $listColumns, $secret, $hidden, $selectable, array_fill_keys($relationKeys, true));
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
     * Whether the field may be matched exactly, whatever its type, `filter: false` or the caller's rights: another
     * directory's `admin.list.detail` finds the rows of a parent row by it. Never for a blocked field.
     */
    public function canFilterExact(string $name): bool
    {
        return isset($this->relationKeys[$name]) && self::isPlainName($name) && !$this->isBlocked($name);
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
     * Whether a list column may be asked for with `fields=`: any data field a column can show, or a configured list
     * column; a field outside `admin.list.fields` also takes `read`. Never a secret, hidden or forbidden one.
     */
    public function canSelect(string $name, bool $mayRead): bool
    {
        if ($this->isListColumn($name)) {
            // A column that holds a secret field is fine: the value is returned without it.
            return self::isPlainName($name) && !$this->isBlocked($name);
        }

        return $mayRead && isset($this->selectable[$name]) && !$this->isBlocked($name);
    }

    public function isListColumn(string $name): bool
    {
        return in_array($name, $this->listColumns, true);
    }

    /**
     * Whether a field's value must never be read through the list endpoints: a forbidden name, a secret field or
     * one the user's `security@` rules take away.
     */
    public function isBlocked(string $name): bool
    {
        return self::isForbiddenName($name) || isset($this->secret[$name]) || isset($this->hidden[$name]);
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
            self::unsetPath($row, explode('.', (string) $path));
        }

        return self::stripForbidden($row);
    }

    /**
     * A list column's value without the secret and hidden fields inside it (the column of a field that holds other
     * fields, such as a `list`).
     */
    public function stripColumnValue(string $column, mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $parts = explode('.', $column);
        $row = [];
        $node = &$row;
        foreach ($parts as $part) {
            $node[$part] = [];
            $node = &$node[$part];
        }
        $node = $value;
        unset($node);

        $row = $this->stripRow($row);
        foreach ($parts as $part) {
            if (!is_array($row) || !array_key_exists($part, $row)) {
                return [];
            }
            $row = $row[$part];
        }

        return $row;
    }

    private function isAllowed(string $name): bool
    {
        if (!self::isPlainName($name) || $this->isBlocked($name) || $this->holdsBlocked($name)) {
            return false;
        }

        return isset($this->kinds[$name]) || $this->isListColumn($name);
    }

    /**
     * Whether a secret or hidden field sits below the name: sorting or filtering the container would compare it.
     */
    private function holdsBlocked(string $name): bool
    {
        foreach ([$this->secret, $this->hidden] as $paths) {
            foreach ($paths as $path => $_) {
                if (str_starts_with((string) $path, $name . '.')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $path A `*` stands for every entry at that level.
     */
    private static function unsetPath(array &$data, array $path): void
    {
        $head = array_shift($path);
        if ($head === null) {
            return;
        }
        if ($head === '*') {
            foreach (array_keys($data) as $key) {
                if ($path === []) {
                    unset($data[$key]);
                } elseif (is_array($data[$key])) {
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
