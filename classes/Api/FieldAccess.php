<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use function array_is_list;
use function array_key_exists;
use function array_slice;
use function in_array;
use function is_array;
use function is_string;

/**
 * Which fields of a Flex directory one caller may filter on, sort by, pick as columns or get back. Two rules:
 *
 *  1. Filters and sort take only a **declared scalar leaf**: a dotted path the blueprint declares as a data field
 *     that holds no other fields (not a `list`, `array`, `elements`, `key-value` or `_` type, nothing declared below
 *     it, not inside a `list`), plus the key and, for sorting, the {@see SORT_PROPERTIES}. Anything else is ignored.
 *  2. A path is **blocked** when one of its parts is a forbidden name (any case), or when it is, or lies under, a
 *     password / 2fa_secret field or a field whose `security@` rule (its own or one of the fields around it) the
 *     caller does not pass. One matcher decides "is or lies under", part by part, where a `*` (an entry of a `list`
 *     or an `array: true` field) matches any one part or none, so `connections.*.api_key` blocks
 *     `connections.0.api_key` and `connections.api_key`. Blocked paths are never filtered, sorted, picked or
 *     returned, and every array that is returned is stripped with the same matcher, one stored key per part.
 *  3. The translation overlay (`_translations`, see core's `FlexTranslateConfig`) is never returned as it is stored
 *     nor written as a whole (or one language as a whole), and a path inside it, `_translations.<lang>.<path>`, gets
 *     every decision `<path>` gets, for reading and writing.
 *
 * `validate.ignore` (from `flex-ignore@`, `scope@` and the like) is about saving, not reading, so it blocks nothing.
 * The paths are named the way core's BlueprintSchema names them, plus the names Admin2 stores inside list entries.
 * A list column or a detail relation key the blueprint does not declare at all is a leaf too. A caller without
 * `read` is held to the directory's list columns. When the blueprint can not be initialised the allowlist fails
 * closed ({@see failed()}).
 */
final class FieldAccess
{
    /** Field types that hold a secret. */
    public const SECRET_TYPES = ['password', '2fa_secret'];

    /** Object properties a list may be sorted by besides its fields. */
    public const SORT_PROPERTIES = ['key', 'storage_key', 'storage_timestamp', 'updated_timestamp', 'created_timestamp'];

    /** Field types that can not be a list column: files, editors, containers of other fields and secrets. */
    public const NO_COLUMN_TYPES = [
        'file', 'avatar', 'pagemedia', 'filepicker', 'pagemediaselect', 'media', 'markdown', 'editor', 'frontmatter',
        'list', 'array', 'elements', 'key-value', 'password', '2fa_secret', 'ignore', 'value',
    ];

    /** Names of credentials and one-time tokens on accounts. */
    private const FORBIDDEN_NAMES = ['password', 'hashed_password', 'twofa_secret', 'reset', 'activation_token'];

    /** Data field types whose value holds other values. */
    private const HOLDER_TYPES = ['list', 'array', 'elements', 'key-value'];

    /** Field types that only group or decorate other fields and store nothing of their own. */
    private const FORM_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'element', 'spacer', 'display', 'separator', 'divider'];

    /** The reserved key of the translation overlay in stored data (core's `FlexTranslateConfig::KEY`). */
    public const OVERLAY = '_translations';

    /** Names that are always readable, whatever else can not be: the object key. */
    private const KEY_NAMES = ['key', 'id'];

    /** @var list<string>|null */
    private static ?array $forbidden = null;

    /**
     * @param array<string, string|null> $leaves Declared scalar leaves, path => filter kind (null: none).
     * @param list<string> $listColumns The `admin.list.fields` names.
     * @param list<string> $blocked Paths of secret and hidden fields; a `*` stands for the entries of a `list`.
     * @param array<string, true> $selectable Fields a caller with `read` may pick as a column.
     * @param array<string, true> $relationKeys Fields another directory's `admin.list.detail` matches its rows by.
     * @param bool $failed The blueprint could not be initialised: no array value is returned.
     * @param bool $blind Not even the blueprint's fields could be read: everything but the key is blocked.
     * @param array<string, true> $booleans Leaves whose field type stores a yes/no value, whatever their `filter`.
     * @param list<string> $writeBlocked Paths of fields whose `security@` rule the caller fails: never written for it.
     */
    private function __construct(
        private readonly array $leaves,
        private readonly array $listColumns,
        private readonly array $blocked = [],
        private readonly array $selectable = [],
        private readonly array $relationKeys = [],
        private readonly bool $failed = false,
        private readonly bool $blind = false,
        private readonly array $booleans = [],
        private readonly array $writeBlocked = [],
    ) {
    }

    /**
     * The allowlist of a directory, from the form fields of its blueprint as the YAML declares them (not initialised,
     * so nothing a `data-options@` or `flex-ignore@` call does changes it).
     *
     * @param array<array-key, mixed> $fields The blueprint's `fields()`.
     * @param list<array<string, mixed>> $described {@see DirectoryFields::describe()} of the initialised fields.
     * @param list<string> $listColumns
     * @param list<string> $relationKeys
     * @param (callable(mixed): bool)|null $mayAccess Whether the caller passes a `security@` rule; null: nobody does.
     */
    public static function fromFields(array $fields, array $described, array $listColumns, array $relationKeys = [], ?callable $mayAccess = null): self
    {
        [$blocked, $leaves, $declared, $writeBlocked] = self::analyse($fields, $mayAccess);
        $leaves = array_fill_keys(array_keys($leaves), null);

        $selectable = [];
        $booleans = [];
        foreach ($described as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if (array_key_exists($name, $leaves) && is_string($entry['filter'] ?? null)) {
                $leaves[$name] = $entry['filter'];
            }
            if (array_key_exists($name, $leaves) && DirectoryFields::filterKind((string) ($entry['type'] ?? 'text'), [], true) === 'boolean') {
                $booleans[$name] = true;
            }
            if ($name !== '' && !in_array((string) ($entry['type'] ?? 'text'), self::NO_COLUMN_TYPES, true)) {
                $selectable[$name] = true;
            }
        }

        // A list column or a relation key the blueprint does not declare (nothing at, above or below it) is read from
        // the stored data as it is: a leaf, whose array values never match or sort.
        foreach (array_merge($listColumns, $relationKeys) as $name) {
            if (!array_key_exists($name, $leaves) && self::isPlainName($name) && !self::isDeclared($name, $declared)) {
                $leaves[$name] = null;
            }
        }

        return new self($leaves, $listColumns, $blocked, $selectable, array_fill_keys($relationKeys, true), booleans: $booleans, writeBlocked: $writeBlocked);
    }

    /**
     * The allowlist when the blueprint can not be initialised: filters, sort and `fields=` take the configured list
     * columns that are plain names, and nothing but a list column's scalar value is returned. The blocked paths come
     * from the fields as declared, where every `security@` rule counts as one the caller fails. Without even those
     * fields, everything but the key is blocked.
     *
     * @param list<string> $listColumns
     * @param array<array-key, mixed>|null $fields The blueprint's `fields()`, or null when they can not be read.
     */
    public static function failed(array $listColumns, ?array $fields = null): self
    {
        $leaves = [];
        if ($fields !== null) {
            foreach ($listColumns as $name) {
                if (self::isPlainName($name)) {
                    $leaves[$name] = null;
                }
            }
        }

        $analysed = $fields !== null ? self::analyse($fields, null) : [[], [], [], []];

        return new self($leaves, $listColumns, $analysed[0], failed: true, blind: $fields === null, writeBlocked: $analysed[3]);
    }

    /**
     * The same allowlist held to the list columns, for the account and group directories: no other field, and no
     * detail relation, opens a filter or a sort there. The fields in `$keep` (their relation fields, which a group's
     * members panel filters by) stay as they are, still blocked where a rule blocks them.
     *
     * @param list<string> $keep
     */
    public function onlyListColumns(array $keep = []): self
    {
        $columns = array_fill_keys([...$this->listColumns, ...$keep], true);

        return new self(
            array_intersect_key($this->leaves, $columns),
            $this->listColumns,
            $this->blocked,
            array_intersect_key($this->selectable, $columns),
            [],
            $this->failed,
            $this->blind,
            array_intersect_key($this->booleans, $columns),
            $this->writeBlocked,
        );
    }

    /**
     * Whether the blueprint could not be initialised. Nothing but list columns may be returned then.
     */
    public function hasFailed(): bool
    {
        return $this->failed;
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
        return preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/D', $name) === 1;
    }

    /**
     * Whether a field's value must never be read through the list endpoints (rule 2).
     */
    public function isBlocked(string $path): bool
    {
        return $this->isBlockedParts(explode('.', $path));
    }

    /**
     * Rule 2 for a path given part by part, as stored: a stored key that holds a dot is one part.
     *
     * @param list<string> $parts
     */
    private function isBlockedParts(array $parts): bool
    {
        if ($this->blind) {
            return !(count($parts) === 1 && in_array(strtolower($parts[0]), self::KEY_NAMES, true));
        }

        $parts = array_map('strtolower', $parts);
        foreach ($parts as $part) {
            if (self::isForbiddenName($part)) {
                return true;
            }
        }
        // The translation overlay is never returned as stored: a client reads one language at a time with `?lang=`.
        if ($parts === [self::OVERLAY]) {
            return true;
        }
        $parts = self::fieldParts($parts);
        foreach ($this->blocked as $pattern) {
            if (self::covers(explode('.', strtolower($pattern)), $parts)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The field a path names: a path inside the translation overlay (`_translations.<lang>.<path>`) names `<path>`,
     * so every decision about a field is the same decision about its translated values. The overlay itself and a
     * language's whole overlay name no field (an empty list, which no pattern covers).
     *
     * @param list<string> $parts Lower-case parts.
     * @return list<string>
     */
    private static function fieldParts(array $parts): array
    {
        if (($parts[0] ?? null) !== self::OVERLAY) {
            return $parts;
        }

        return array_slice($parts, 2);
    }

    /**
     * Filter kind of a field, or null when it has none.
     */
    public function kind(string $name): ?string
    {
        return $this->leaves[$name] ?? null;
    }

    /**
     * Whether the field's type stores a yes/no value, so `0`/`no` match a stored false and an empty value. Follows the
     * type, not `filter`: a list column with `filter: false` is still matched as database storage matches it.
     */
    public function isBoolean(string $name): bool
    {
        return isset($this->booleans[$name]);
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
        return in_array($name, self::KEY_NAMES, true) || $this->allows($name, $mayRead);
    }

    /**
     * Whether the field may be matched exactly, whatever its filter or the caller's rights: another directory's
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
     * Whether `fields=` may ask for a column: a configured list column, or for a caller with `read` any data field
     * a column can show. Never a blocked one.
     */
    public function canSelect(string $name, bool $mayRead): bool
    {
        if (!self::isPlainName($name) || $this->isBlocked($name)) {
            return false;
        }

        return $this->isListColumn($name) || ($mayRead && isset($this->selectable[$name]));
    }

    /**
     * `filter` and `sortable` of a described field as the metadata reports them: both are off unless the caller can
     * actually filter and sort by the field. A blocked field also loses its `options` and `relation`.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function restrictEntry(array $entry, bool $mayRead): array
    {
        $name = (string) ($entry['name'] ?? '');
        if (!$this->allows($name, $mayRead)) {
            $entry['filter'] = null;
            $entry['sortable'] = false;
        }
        if ($this->isBlocked($name)) {
            // The options of a field the caller can't read are values it can't read either.
            unset($entry['options'], $entry['relation']);
        }

        return $entry;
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

        return $this->failed ? null : $this->strip($value, explode('.', $column));
    }

    /**
     * An object's data without the blocked paths, at any depth.
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    public function stripRow(array $row): array
    {
        return $this->strip($row, []);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $parts The path of `$data`, one stored key per part.
     * @return array<array-key, mixed>
     */
    private function strip(array $data, array $parts): array
    {
        foreach ($data as $key => $value) {
            $path = [...$parts, (string) $key];
            if ($this->isBlockedParts($path)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->strip($value, $path);
            }
        }

        return $data;
    }

    /**
     * Whether the caller may not write a field: a `security@` rule (its own or one of the fields around it) closes it,
     * as reading it is closed. A dotted name is a path, as an update reads it. Secret fields stay writable.
     */
    public function isWriteBlocked(string $path): bool
    {
        return $this->isWriteBlockedParts(explode('.', $path));
    }

    /**
     * A create or update body as it may be written for this caller ({@see writeValue()} for each array in it).
     *
     * Fields the caller may not write are dropped, so writing is never wider than reading. Values the caller is not
     * sent (secrets, fields it may not read) are kept where an array it sends back replaces the stored one: a map gets
     * them back by key, a list entry from the stored entry it matches.
     *
     * @param array<array-key, mixed> $body
     * @param array<array-key, mixed> $stored The object's stored data, empty for a new object.
     * @return array<array-key, mixed>
     * @throws FieldWriteConflict When a changed list holds hidden values and its entries can't be matched.
     */
    public function writable(array $body, array $stored = []): array
    {
        foreach ($body as $key => $value) {
            // An update sets a dotted name as a nested path.
            $parts = explode('.', (string) $key);
            if ($this->isWriteBlockedParts($parts)) {
                unset($body[$key]);
            } elseif (is_array($value) && !$this->isBlockedParts($parts)) {
                $old = self::valueAt($stored, $parts);
                $body[$key] = $this->writeValue($value, is_array($old) ? $old : null, $parts);
            }
        }

        return $body;
    }

    /**
     * The values inside the arrays of a {@see writable()} body that the caller may not write, by their full dotted
     * path. They can only be stored values the merge kept, and core's filter of the update drops them (a failed
     * `security@` rule), so the caller puts them back after it.
     *
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    public function keptValues(array $body): array
    {
        $kept = [];
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $this->collectKept($value, explode('.', (string) $key), $kept);
            }
        }

        return $kept;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $parts
     * @param array<string, mixed> $kept
     */
    private function collectKept(array $data, array $parts, array &$kept): void
    {
        foreach ($data as $key => $value) {
            $path = [...$parts, (string) $key];
            if ($this->isWriteBlockedParts($path)) {
                $kept[implode('.', $path)] = $value;
            } elseif (is_array($value)) {
                $this->collectKept($value, $path, $kept);
            }
        }
    }

    /**
     * One array of a write, merged with the stored one where the caller can not see all of it.
     *
     *  - Nothing in the stored array is hidden from the caller: the sent array, less what it may not write.
     *  - The sent array is the stored one as the caller was shown it: the stored array, as it is.
     *  - A map: the sent keys, and every hidden key of the stored map back (a secret the caller sends is its new value).
     *  - A list: an entry that is a stored entry as shown takes that stored entry, so entries can be moved and removed.
     *    When some sent entries match no stored entry, each stored entry with hidden values that matches no sent entry
     *    is taken as edited in place: only when the list kept its length and the entry at its position matches no
     *    stored entry either. Otherwise the write is refused.
     *
     * @param array<array-key, mixed> $sent
     * @param array<array-key, mixed>|null $stored
     * @param list<string> $parts The path of the array.
     * @return array<array-key, mixed>
     * @throws FieldWriteConflict
     */
    private function writeValue(array $sent, ?array $stored, array $parts): array
    {
        if ($stored === null) {
            return $this->stripWrite($sent, $parts);
        }
        $shown = $this->strip($stored, $parts);
        if ($shown === $stored) {
            return $this->stripWrite($sent, $parts);
        }
        if ($sent == $shown) {
            return $stored;
        }

        if (array_is_list($sent) && array_is_list($stored)) {
            return $this->writeList($sent, $stored, $parts);
        }

        $result = [];
        foreach ($sent as $key => $value) {
            $path = [...$parts, (string) $key];
            if ($this->isWriteBlockedParts($path)) {
                continue;
            }
            if (is_array($value) && !$this->isBlockedParts($path)) {
                $value = $this->writeValue($value, is_array($stored[$key] ?? null) ? $stored[$key] : null, $path);
            }
            $result[$key] = $value;
        }
        foreach ($stored as $key => $value) {
            if (!array_key_exists($key, $result) && $this->isBlockedParts([...$parts, (string) $key])) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param list<mixed> $sent
     * @param list<mixed> $stored
     * @param list<string> $parts
     * @return list<mixed>
     * @throws FieldWriteConflict
     */
    private function writeList(array $sent, array $stored, array $parts): array
    {
        $shown = [];
        foreach ($stored as $j => $entry) {
            $shown[$j] = is_array($entry) ? $this->strip($entry, [...$parts, (string) $j]) : $entry;
        }

        // Entries sent as they were shown: the same position first, then any other.
        $from = [];
        $used = [];
        foreach ($sent as $i => $entry) {
            if (array_key_exists($i, $shown) && $entry == $shown[$i]) {
                $from[$i] = $i;
                $used[$i] = true;
            }
        }
        foreach ($sent as $i => $entry) {
            if (isset($from[$i])) {
                continue;
            }
            foreach ($shown as $j => $view) {
                if (!isset($used[$j]) && $entry == $view) {
                    $from[$i] = $j;
                    $used[$j] = true;
                    break;
                }
            }
        }

        $hiddenLeft = [];
        foreach ($stored as $j => $entry) {
            if (!isset($used[$j]) && $shown[$j] !== $entry) {
                $hiddenLeft[] = $j;
            }
        }
        // Every sent entry is a stored one: the stored entries left over were removed, hidden values and all. Else
        // each one left over must have been edited in place: same length, and the entry at its position matches no
        // stored entry.
        if (count($from) < count($sent)) {
            foreach ($hiddenLeft as $j) {
                if (count($sent) !== count($stored) || !array_key_exists($j, $sent) || isset($from[$j])) {
                    throw new FieldWriteConflict(implode('.', $parts));
                }
            }
        } else {
            $hiddenLeft = [];
        }

        $result = [];
        foreach ($sent as $i => $entry) {
            if (isset($from[$i])) {
                $result[] = $stored[$from[$i]];
            } elseif (is_array($entry)) {
                $result[] = $this->writeValue($entry, in_array($i, $hiddenLeft, true) && is_array($stored[$i]) ? $stored[$i] : null, [...$parts, (string) $i]);
            } else {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * An array without the paths the caller may not write, at any depth.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $parts
     * @return array<array-key, mixed>
     */
    private function stripWrite(array $data, array $parts): array
    {
        foreach ($data as $key => $value) {
            $path = [...$parts, ...explode('.', (string) $key)];
            if ($this->isWriteBlockedParts($path)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->stripWrite($value, $path);
            }
        }

        return $data;
    }

    /**
     * @param list<string> $parts
     */
    private function isWriteBlockedParts(array $parts): bool
    {
        if ($this->blind) {
            return true;
        }
        $parts = self::fieldParts(array_map('strtolower', $parts));
        if ($parts === []) {
            // The overlay, or a language's whole overlay: the server writes it, one field at a time, never a client.
            return true;
        }
        foreach ($this->writeBlocked as $pattern) {
            if (self::covers(explode('.', strtolower($pattern)), $parts)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $parts
     */
    private static function valueAt(array $data, array $parts): mixed
    {
        foreach ($parts as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return null;
            }
            $data = $data[$part];
        }

        return $data;
    }

    /**
     * A declared scalar leaf that is not blocked, used as a filter or sort: one with a filter kind or a list column,
     * and only a list column for a caller without `read`.
     */
    private function allows(string $name, bool $mayRead): bool
    {
        return $this->isLeaf($name)
            && ($this->isListColumn($name) || ($mayRead && $this->kind($name) !== null));
    }

    private function isLeaf(string $name): bool
    {
        return array_key_exists($name, $this->leaves) && self::isPlainName($name) && !$this->isBlocked($name);
    }

    /**
     * The blocked paths, the declared scalar leaves, every declared path of a form and the paths a `security@` rule
     * closes to writes.
     *
     * @param array<array-key, mixed> $fields
     * @param (callable(mixed): bool)|null $mayAccess
     * @return array{0: list<string>, 1: array<string, true>, 2: list<string>, 3: list<string>}
     */
    private static function analyse(array $fields, ?callable $mayAccess): array
    {
        $records = [];
        // Core's names, and the ones Admin2 gives the fields inside a list entry (see walk()).
        self::walk($fields, '', '', false, false, [], $records);
        self::walk($fields, '', '', true, false, [], $records);

        $blocked = [];
        $writeBlocked = [];
        $leaves = [];
        foreach ($records as [$path, $type, $guards, $inEntry, $holds]) {
            // A secret can be written (that is how it is set), never read. A failed `security@` rule closes both.
            $refused = false;
            foreach ($guards as $rule) {
                try {
                    $refused = $mayAccess === null || !$mayAccess($rule);
                } catch (\Throwable $e) {
                    $refused = true;
                }
                if ($refused) {
                    break;
                }
            }
            if ($refused || in_array($type, self::SECRET_TYPES, true)) {
                $blocked[$path] = true;
            }
            if ($refused) {
                $writeBlocked[$path] = true;
            }
            if (!$inEntry && !$holds && $type[0] !== '_' && !in_array($type, self::HOLDER_TYPES, true) && !in_array($type, self::FORM_TYPES, true)) {
                $leaves[$path] = true;
            }
        }
        // A field something else is declared below holds other fields.
        $declared = array_values(array_unique(array_column($records, 0)));
        foreach ($declared as $path) {
            for ($parent = $path; ($dot = strrpos($parent, '.')) !== false;) {
                $parent = substr($parent, 0, $dot);
                unset($leaves[$parent]);
            }
        }

        return [array_keys($blocked), $leaves, $declared, array_keys($writeBlocked)];
    }

    /**
     * Whether a name is declared by the blueprint: a declared path is it, lies above it or lies below it.
     *
     * @param list<string> $declared
     */
    private static function isDeclared(string $name, array $declared): bool
    {
        $parts = explode('.', strtolower($name));
        foreach ($declared as $path) {
            $pattern = explode('.', strtolower($path));
            if (self::covers($pattern, $parts) || self::covers($parts, $pattern)) {
                return true;
            }
        }

        return false;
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
     * Every data path of a form, named as {@see \Grav\Common\Data\BlueprintSchema::parseFormField()} names it: a key
     * that starts with a dot is appended to the name of the field around it, any other key is a name of its own, an
     * `element` sits beside its `elements` field, and the children of a `list` (or of any `array: true` field) sit
     * below a `*` for its entries.
     *
     * With `$entryNames` the fields inside a list entry, or any other field that is not a layout container, are
     * named relative to it instead, the way Admin2 stores them (core's `typeList` validation reads them there too):
     * `connections` + `api_key` is `connections.*.api_key` and not `api_key`.
     *
     * A layout container (a section, a tab...) is a path of its own only when its name is part of its children's
     * names. Each record carries the `security@` / `@security` rules of the field and of every field around it.
     *
     * @param array<array-key, mixed> $fields
     * @param list<mixed> $guards
     * @param list<array{0: string, 1: string, 2: list<mixed>, 3: bool, 4: bool}> $records
     *        Path, type, rules, inside a list entry, declares fields below it.
     */
    private static function walk(array $fields, string $prefix, string $parent, bool $entryNames, bool $inEntry, array $guards, array &$records): void
    {
        foreach ($fields as $key => $field) {
            if (!is_string($key) || $key === '' || !is_array($field)) {
                continue;
            }
            $type = is_string($field['type'] ?? null) && $field['type'] !== '' ? $field['type'] : 'text';
            $dotted = $key[0] === '.';
            $name = $dotted ? ($parent !== '' ? $parent : rtrim($prefix, '.')) . $key : $prefix . $key;
            if ($type === 'element' && !$dotted && ($dot = strrpos($parent, '.')) !== false) {
                $name = substr($parent, 0, $dot + 1) . $key;
            }
            $name = ltrim($name, '.');
            $children = is_array($field['fields'] ?? null) ? $field['fields'] : null;

            $rules = $guards;
            foreach (['security@', '@security'] as $directive) {
                if (array_key_exists($directive, $field)) {
                    $rules[] = $field[$directive];
                }
            }
            $isForm = in_array($type, self::FORM_TYPES, true);
            $isArray = $type === 'list' || !empty($field['array']);

            $names = $isForm ? ($dotted || $type === 'element' || self::hasDottedChild($children)) : $name !== '' && $name[0] !== '_';
            if ($names) {
                $records[] = [$name, $isForm ? '_form' : $type, $rules, $inEntry, $children !== null];
            }

            if ($children !== null) {
                $childParent = $name . ($isArray ? '.*' : '');
                $childPrefix = $prefix;
                if ($entryNames && !$isForm && $type !== 'elements') {
                    $childPrefix = $childParent . '.';
                }
                self::walk($children, $childPrefix, $childParent, $entryNames, $inEntry || $isArray, $rules, $records);
            }
        }
    }

    /**
     * @param array<array-key, mixed>|null $children
     */
    private static function hasDottedChild(?array $children): bool
    {
        foreach (array_keys($children ?? []) as $key) {
            if (is_string($key) && $key !== '' && $key[0] === '.') {
                return true;
            }
        }

        return false;
    }
}
