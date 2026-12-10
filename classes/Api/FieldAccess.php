<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use function array_key_exists;
use function array_slice;
use function in_array;
use function is_array;
use function is_string;

/**
 * Which fields of a Flex directory one caller may filter on, sort by or get back. Two rules:
 *
 *  1. Filters and sort take only a declared scalar leaf: a dotted path the blueprint declares as a data field that
 *     holds no other fields (not a `list`, `array`, `elements`, `key-value` or `_` type, nothing declared below it,
 *     not inside a `list`), plus the key and, for sorting, the {@see SORT_PROPERTIES}. Anything else is ignored.
 *  2. A path is blocked when one of its parts is a forbidden name (any case), or when it is, or lies under, a
 *     password / 2fa_secret field or one the caller's `security@` rules take away. A `*` (an entry of a `list`)
 *     matches any one part or none, so `connections.*.api_key` blocks `connections.0.api_key` and
 *     `connections.api_key`. Blocked paths are never filtered, sorted or returned, and every array that is returned
 *     is stripped with the same matcher.
 *
 * A caller without `read` is held to the directory's list columns. When the blueprint can not be initialised the
 * allowlist fails closed ({@see failed()}).
 */
final class FieldAccess
{
    /** Field types that hold a secret. */
    public const SECRET_TYPES = ['password', '2fa_secret'];

    /** Object properties a list may be sorted by besides its fields. */
    public const SORT_PROPERTIES = ['key', 'storage_key', 'storage_timestamp', 'updated_timestamp', 'created_timestamp'];

    /** Names of credentials and one-time tokens on accounts. */
    private const FORBIDDEN_NAMES = ['password', 'hashed_password', 'twofa_secret', 'reset', 'activation_token'];

    /** Data field types whose value holds other values. */
    private const HOLDER_TYPES = ['list', 'array', 'elements', 'key-value'];

    /** Field types that only group or decorate other fields and store nothing of their own. */
    private const FORM_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'element', 'spacer', 'display', 'separator', 'divider'];

    /** @var list<string>|null */
    private static ?array $forbidden = null;

    /**
     * @param array<string, true> $leaves Declared scalar leaves.
     * @param list<string> $listColumns The `admin.list.fields` names.
     * @param list<string> $blocked Paths of secret and hidden fields; a `*` stands for the entries of a `list`.
     * @param array<string, true> $relationKeys Fields another directory's `admin.list.detail` matches its rows by.
     * @param bool $failed The blueprint could not be initialised: no array value is returned.
     */
    private function __construct(
        private readonly array $leaves,
        private readonly array $listColumns,
        private readonly array $blocked = [],
        private readonly array $relationKeys = [],
        private readonly bool $failed = false,
    ) {
    }

    /**
     * The allowlist of a directory, from the form fields of its blueprint initialised for the caller (so a field
     * `security@` takes away has `validate.ignore`, and so does everything inside it).
     *
     * @param array<array-key, mixed> $fields The initialised blueprint's `fields()`.
     * @param list<string> $listColumns
     * @param list<string> $relationKeys
     */
    public static function fromFields(array $fields, array $listColumns, array $relationKeys = []): self
    {
        $paths = [];
        self::walk($fields, '', false, $paths);

        $blocked = [];
        $leaves = [];
        foreach ($paths as $path => [$type, $field]) {
            $path = (string) $path;
            if (in_array($type, self::SECRET_TYPES, true) || !empty($field['validate']['ignore'])) {
                $blocked[] = $path;
            }
            if (!str_contains($path, '*') && !str_starts_with($type, '_') && !in_array($type, self::HOLDER_TYPES, true) && !is_array($field['fields'] ?? null)) {
                $leaves[$path] = true;
            }
        }
        // A field something else is declared below holds other fields.
        foreach (array_keys($paths) as $path) {
            for ($parent = (string) $path; ($dot = strrpos($parent, '.')) !== false;) {
                $parent = substr($parent, 0, $dot);
                unset($leaves[$parent]);
            }
        }

        return new self($leaves, $listColumns, $blocked, array_fill_keys($relationKeys, true));
    }

    /**
     * The allowlist when the blueprint can not be initialised: filters and sort take the configured list columns
     * that are plain names, and nothing but a list column's scalar value is returned.
     *
     * @param list<string> $listColumns
     */
    public static function failed(array $listColumns): self
    {
        $leaves = [];
        foreach ($listColumns as $name) {
            if (self::isPlainName($name)) {
                $leaves[$name] = true;
            }
        }

        return new self($leaves, $listColumns, failed: true);
    }

    /**
     * The same allowlist held to the list columns, for the account and group directories.
     */
    public function onlyListColumns(): self
    {
        return new self(array_intersect_key($this->leaves, array_fill_keys($this->listColumns, true)), $this->listColumns, $this->blocked, [], $this->failed);
    }

    /**
     * Whether the blueprint could not be initialised. Nothing but list columns may be returned then.
     */
    public function hasFailed(): bool
    {
        return $this->failed;
    }

    /**
     * Names that are never filtered, sorted or returned: the account credentials and tokens, plus whatever Grav's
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
     * Whether a field's value must never be read through the list endpoints (rule 2).
     */
    public function isBlocked(string $path): bool
    {
        if (self::isForbiddenName($path)) {
            return true;
        }

        $parts = explode('.', strtolower($path));
        foreach ($this->blocked as $pattern) {
            if (self::covers(explode('.', strtolower($pattern)), $parts)) {
                return true;
            }
        }

        return false;
    }

    public function isListColumn(string $name): bool
    {
        return in_array($name, $this->listColumns, true);
    }

    /**
     * @param bool $mayRead The caller has `read`. Without it only the list columns and the key can be filtered on.
     */
    public function canFilter(string $name, bool $mayRead): bool
    {
        return in_array($name, ['key', 'id'], true) || $this->allows($name, $mayRead);
    }

    /**
     * Whether the field may be matched exactly, whatever the caller's rights: another directory's
     * `admin.list.detail` finds the rows of a parent row by it. Still a declared scalar leaf that is not blocked.
     */
    public function canFilterExact(string $name): bool
    {
        return isset($this->relationKeys[$name]) && $this->isLeaf($name);
    }

    /**
     * @param bool $mayRead The caller has `read`. Without it only the list columns, the key and the timestamps can be
     *                      sorted by.
     */
    public function canSort(string $name, bool $mayRead): bool
    {
        return in_array($name, self::SORT_PROPERTIES, true) || $this->allows($name, $mayRead);
    }

    /**
     * A list column's value as it may be returned: null for a blocked column, an array without the blocked paths
     * inside it (no array at all when the blueprint could not be initialised).
     */
    public function columnValue(string $column, mixed $value): mixed
    {
        if ($this->isBlocked($column)) {
            return null;
        }
        if (!is_array($value)) {
            return $value;
        }

        return $this->failed ? null : $this->strip($value, $column);
    }

    /**
     * An object's data without the blocked paths, at any depth.
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    public function stripRow(array $row): array
    {
        return $this->strip($row, '');
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function strip(array $data, string $prefix): array
    {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if ($this->isBlocked($path)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->strip($value, $path);
            }
        }

        return $data;
    }

    /**
     * A declared scalar leaf that is not blocked, and a list column for a caller without `read`.
     */
    private function allows(string $name, bool $mayRead): bool
    {
        return $this->isLeaf($name) && ($mayRead || $this->isListColumn($name));
    }

    private function isLeaf(string $name): bool
    {
        return array_key_exists($name, $this->leaves) && self::isPlainName($name) && !$this->isBlocked($name);
    }

    /**
     * Whether a pattern covers a path: the path is the pattern or lies under it. A `*` in the pattern matches any
     * one part of the path, or none (a list entry left out of the name).
     *
     * @param list<string> $pattern
     * @param list<string> $path
     */
    private static function covers(array $pattern, array $path): bool
    {
        if ($pattern === []) {
            return true;
        }
        if ($path === []) {
            return false;
        }
        if ($pattern[0] === '*') {
            return self::covers(array_slice($pattern, 1), array_slice($path, 1))
                || self::covers(array_slice($pattern, 1), $path);
        }

        return $pattern[0] === $path[0] && self::covers(array_slice($pattern, 1), array_slice($path, 1));
    }

    /**
     * Every data path of a form, with its type and definition. A child named `.x` is appended to its parent's name,
     * containers pass their children through, and the fields of a `list` sit below a `*` for its entries.
     *
     * @param array<array-key, mixed> $fields
     * @param array<string, array{0: string, 1: array<string, mixed>}> $paths
     */
    private static function walk(array $fields, string $parent, bool $inList, array &$paths): void
    {
        foreach ($fields as $key => $field) {
            if (!is_string($key) || $key === '' || !is_array($field)) {
                continue;
            }
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $name = $inList || $key[0] === '.' ? ($parent !== '' ? $parent . '.' . ltrim($key, '.') : ltrim($key, '.')) : $key;
            $children = is_array($field['fields'] ?? null) ? $field['fields'] : null;

            if (in_array($type, self::FORM_TYPES, true)) {
                if ($children !== null) {
                    self::walk($children, $inList ? $parent : $name, $inList, $paths);
                }
                continue;
            }
            if ($name !== '' && $name[0] !== '_') {
                $paths[$name] = [$type, $field];
            }
            if ($children !== null) {
                $type === 'list' ? self::walk($children, $name . '.*', true, $paths) : self::walk($children, $name, false, $paths);
            }
        }
    }
}
