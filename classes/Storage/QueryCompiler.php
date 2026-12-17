<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Plugin\FlexObjects\Api\ListFilters;
use function array_fill;
use function array_key_exists;
use function array_key_first;
use function array_slice;
use function is_bool;
use function strtolower;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function mb_strtolower;
use function preg_match;
use function str_replace;
use function strlen;
use function trim;

/**
 * Turns a {@see FlexStorageQuery} into SQL on the `objects` and `values` tables of database storage, or into nothing when the query can't be answered exactly (then {@see compile()} returns null and {@see reason()} says why).
 *
 * The SQL only compares columns with bound values: every value form a filter, a search or a sort needs is in the values table already, worked out in PHP by {@see QueryValues} with the helpers the in-memory path uses. Field names are bound values too (`v.field = ?`). The only identifiers are the two table names (the validated prefix plus a fixed suffix) and fixed column names; the only other text that varies is a sort direction from a two-word whitelist, LIMIT and OFFSET as integers, and fixed per-engine fragments (byte-order text sorting, and on SQLite a range test kept off its index).
 *
 * Exact matches become `o.obj_key IN (SELECT v.obj_key ...)`, read once through the `(type, field, val_t)` index; ranges, `contains` and the search are correlated `EXISTS` lookups through the primary key, checked per object once the exact matches have narrowed the objects down. Each form is written so that SQLite, which has no statistics on a fresh database, can only plan it one way. A page carries its total in a `COUNT(*) OVER ()` column.
 *
 * Matching follows the list endpoint (`ListFilters::matches()` and the collection search), term for term:
 * - `eq`/`in`: the exact text of a value or list item, or its boolean form where the scan reads one as a boolean;
 * - `from`/`to`: the number or time of a value, the bound converted as `ListFilters::compare()` converts it;
 * - `contains` and the search: lower-case substring on string values (the search only on a field's own string value);
 * - `not_in`: no value (or list item) of the field is one of the values, as `in` matches them. Only the API sends it, for `untranslated=` on {@see QueryValues::COMPLETE_FIELD};
 * - sort by a field: nulls, then numbers, then text in natural order, ties by key; without a sort the natural order of keys, or the order of the given keys.
 *
 * Every values row has a language: `''` for shared fields and the source language, a language code for the value a translatable field shows in that language. A test, search or sort on one of the `$translated` fields reads the rows of `$lang`, anything else the `''` rows, so a query in the source language reads exactly the rows it always did.
 *
 * @internal
 */
final class QueryCompiler
{
    /** Conditions per query. */
    public const MAX_CONDITIONS = 20;
    /** Values of one `in` condition. */
    public const MAX_IN = 100;
    /** Keys of a `keys` restriction. */
    public const MAX_KEYS = 900;
    /** Largest page. */
    public const MAX_LIMIT = 1000;
    /** Longest text an `eq`/`in` value may be: shorter than the `val_t` column, so a longer stored value can't be equal. */
    public const MAX_TEXT = 190;

    /** Names of the object key in conditions and sorts. */
    private const KEY_NAMES = ['key', 'id'];

    private ?string $reason = null;
    /** @var list<mixed> */
    private array $params = [];
    /** @var array<string, bool> */
    private array $joined = [];

    /**
     * @param string $engine `sqlite`, `mysql` or `pgsql`
     * @param string $objects validated table name
     * @param string $values validated table name
     * @param list<string> $fields query fields whose values are in place
     * @param bool $keyRow whether the key rows are in place ({@see QueryValues::keyRow()})
     * @param array<string, bool> $relations relation fields, `[field => multiple]`
     * @param int $maxParams bound values one statement may have
     * @param list<string> $translated query fields that hold one value per language
     * @param string $lang the language translated fields are read in, '' for the source language
     */
    public function __construct(
        private readonly string $engine,
        private readonly string $objects,
        private readonly string $values,
        private readonly string $type,
        private readonly array $fields,
        private readonly bool $keyRow,
        private readonly array $relations = [],
        private readonly int $maxParams = 900,
        private readonly array $translated = [],
        private readonly string $lang = '',
    ) {
    }

    /**
     * Why the last {@see compile()} returned null, naming the field when one caused it.
     */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * @return array{sql: string, params: list<mixed>, total: 'window'|'rows'|null, count: ?string, countParams: list<mixed>, slice: ?array{0: int, 1: ?int}}|null
     *         `total`: how the total is read when the query asks for it, `window` from the `flex_total` column of the rows (the `count` statement when there are none), `rows` the number of rows before `slice`; `slice` is set when the page is cut in PHP (an offset without a limit)
     */
    public function compile(FlexStorageQuery $query): ?array
    {
        $this->reason = null;

        try {
            return $this->build($query);
        } catch (Unanswerable $e) {
            $this->reason = $e->getMessage();

            return null;
        }
    }

    /**
     * @return array{sql: string, params: list<mixed>, total: 'window'|'rows'|null, count: ?string, countParams: list<mixed>, slice: ?array{0: int, 1: ?int}}
     */
    private function build(FlexStorageQuery $query): array
    {
        if (count($query->conditions) > self::MAX_CONDITIONS) {
            throw new Unanswerable(sprintf('more than %d conditions', self::MAX_CONDITIONS));
        }

        $keys = null;
        if ($query->keys !== null) {
            $keys = [];
            foreach ($query->keys as $key) {
                if (is_scalar($key)) {
                    $keys[(string)$key] = true;
                }
            }
            $keys = array_map('strval', array_keys($keys));
            if (count($keys) > self::MAX_KEYS) {
                throw new Unanswerable(sprintf('more than %d keys', self::MAX_KEYS));
            }
        }

        // WHERE, shared by the page and the count.
        $this->params = [$this->type];
        $where = ['o.type = ?'];
        if ($keys !== null) {
            if ($keys === []) {
                $where[] = '1 = 0';
            } else {
                $where[] = 'o.obj_key IN (' . self::placeholders(count($keys)) . ')';
                $this->bind(...$keys);
            }
        }
        foreach ($query->conditions as $condition) {
            $where[] = $this->condition($condition);
        }
        $search = $this->search($query);
        if ($search !== null) {
            $where[] = $search;
        }
        $whereSql = implode(' AND ', $where);
        $whereParams = $this->params;

        // ORDER BY, with the joins it reads.
        $this->params = [];
        $this->joined = [];
        [$joins, $order] = $this->order($query, $keys);
        $orderParams = $this->params;

        // A search without a total order keeps the in-memory order of equally relevant objects, which is this order only when every match weighs the same.
        if ($search !== null && !$this->isTotalOrder($query) && !$this->uniformWeights($query->searchOptions)) {
            throw new Unanswerable('search options with different weights and no sort');
        }

        $limit = $query->limit;
        $offset = max(0, $query->offset);
        $slice = null;
        $page = '';
        if ($limit !== null) {
            if ($limit < 0) {
                throw new Unanswerable('a negative limit');
            }
            if ($limit > self::MAX_LIMIT) {
                throw new Unanswerable(sprintf('a page of more than %d', self::MAX_LIMIT));
            }
            $page = $limit === 0 ? ' LIMIT 0' : ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        } elseif ($offset > 0) {
            $slice = [$offset, null];
        }

        // The total of a page comes with its rows (`COUNT(*) OVER ()`, counted before LIMIT), so the matches are worked out once; `count` is only run when the page is empty. Without a LIMIT the total is the number of rows.
        $total = !$query->withTotal ? null : ($page !== '' ? 'window' : 'rows');
        $columns = $total === 'window' ? 'o.obj_key, COUNT(*) OVER () AS flex_total' : 'o.obj_key';
        $sql = "SELECT {$columns} FROM {$this->objects} o{$joins} WHERE {$whereSql} ORDER BY {$order}{$page}";
        $params = [...$this->joinParams($orderParams, 'join'), ...$whereParams, ...$this->joinParams($orderParams, 'order')];
        if (count($params) > $this->maxParams) {
            throw new Unanswerable('too many bound values');
        }

        return [
            'sql' => $sql,
            'params' => $params,
            'total' => $total,
            'count' => $total === 'window' ? "SELECT COUNT(*) FROM {$this->objects} o WHERE {$whereSql}" : null,
            'countParams' => $total === 'window' ? $whereParams : [],
            'slice' => $slice,
        ];
    }

    /**
     * One condition as an SQL test.
     *
     * @param mixed $condition
     */
    private function condition($condition): string
    {
        if (!is_array($condition) || !is_string($condition['field'] ?? null) || !is_string($condition['op'] ?? null) || !array_key_exists('value', $condition)) {
            throw new Unanswerable('a condition that is not {field, op, value}');
        }
        $field = $condition['field'];
        $op = $condition['op'];
        $value = $condition['value'];

        // The key itself, for an exact match: the objects row.
        if (in_array($field, self::KEY_NAMES, true) && ($op === 'eq' || $op === 'in')) {
            $list = $this->texts($field, $op, $value);
            if ($list === []) {
                return '1 = 0';
            }
            $tests = [];
            foreach ($list as $text) {
                $tests[] = $this->equalText('o.obj_key', $text);
            }

            return '(' . implode(' OR ', $tests) . ')';
        }

        $rowField = $this->valueField($field);

        $test = match ($op) {
            'eq', 'in' => $this->equalTest($field, $op, $value),
            'not_in' => $this->equalTest($field, 'in', $value),
            'from', 'to' => $this->rangeTest($field, $op, $value),
            'contains' => $this->containsTest($field, $value),
            default => throw new Unanswerable("operator `{$op}` on `{$field}`"),
        };

        $testParams = $this->takeParamsSince($test['mark']);

        $lang = $this->rowLanguage($rowField);

        // An exact match reads the (type, field, lang, val_t) index once: the keys of the matching rows (the type, the field and the language bound before the test's values).
        if ($op === 'eq' || $op === 'in') {
            $this->bind($this->type, $rowField, $lang, ...$testParams);

            return $this->matchingKeys("v.field = ? AND v.lang = ? AND {$test['sql']}");
        }

        // A range, `contains` or `not_in` is checked per object through the primary key: a range can match most rows of a field, which as a list of keys costs more than looking up each object's own row (the field and the language bound before the test's values).
        $this->bind($rowField, $lang, ...$testParams);
        $exists = "EXISTS (SELECT 1 FROM {$this->values} v WHERE v.type = o.type AND v.obj_key = o.obj_key AND v.field = ? AND v.lang = ? AND {$test['sql']})";

        return $op === 'not_in' ? "NOT {$exists}" : $exists;
    }

    /**
     * The language of the rows a field is read from: the query's language for a translated field, else `''`.
     */
    private function rowLanguage(string $rowField): string
    {
        return $this->lang !== '' && in_array($rowField, $this->translated, true) ? $this->lang : '';
    }

    /**
     * The values-table field a condition reads: a ready query field, or the key row for the key.
     */
    private function valueField(string $field): string
    {
        if (in_array($field, self::KEY_NAMES, true)) {
            if (!$this->keyRow) {
                throw new Unanswerable("`{$field}`: the key values are not in place yet");
            }

            return QueryValues::KEY_FIELD;
        }
        if (!in_array($field, $this->fields, true)) {
            throw new Unanswerable("`{$field}` is not a query field (yet)");
        }

        return $field;
    }

    /**
     * @param mixed $value
     * @return array{sql: string, mark: int}
     */
    private function equalTest(string $field, string $op, $value): array
    {
        $mark = count($this->params);
        $list = $this->texts($field, $op, $value);
        if ($list === []) {
            return ['sql' => '1 = 0', 'mark' => $mark];
        }

        $tests = [];
        foreach ($list as $text) {
            // ListFilters::equals(): the exact text, or the boolean form where the scan reads the stored value as a boolean (val_b is only set there).
            $test = $this->equalText('v.val_t', $text);
            $bool = ListFilters::toBool($text);
            if ($bool !== null) {
                $test = "({$test} OR v.val_b = ?)";
                $this->bind($bool ? 1 : 0);
            }
            $tests[] = $test;
        }

        return ['sql' => '(' . implode(' OR ', $tests) . ')', 'mark' => $mark];
    }

    /**
     * @param mixed $value
     * @return array{sql: string, mark: int}
     */
    private function rangeTest(string $field, string $op, $value): array
    {
        $mark = count($this->params);
        if (!is_scalar($value) || is_bool($value) || trim((string)$value) === '') {
            throw new Unanswerable("`{$op}` on `{$field}` without a bound");
        }
        $bound = (string)$value;

        // ListFilters::compare(): a number as it is, anything else as a time; a date-only upper bound includes the whole day.
        $limit = $op === 'to' && !is_numeric($bound) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bound)
            ? ListFilters::toTime($bound . ' 23:59:59')
            : ListFilters::toTime($bound);
        $text = QueryValues::numberText($limit);
        if ($text === null) {
            throw new Unanswerable("`{$op}` on `{$field}`: the bound is neither a number nor a time");
        }
        $this->bind($text);
        $compare = $op === 'from' ? '>=' : '<=';

        // On SQLite the unary `+` keeps the `(type, field, val_n)` index out of this per-object lookup, which SQLite, without statistics, can otherwise prefer to the primary key; the bound text is cast because `+val_n` has no column affinity to convert it.
        return ['sql' => $this->engine === 'sqlite' ? "+v.val_n {$compare} CAST(? AS REAL)" : "v.val_n {$compare} ?", 'mark' => $mark];
    }

    /**
     * @param mixed $value
     * @return array{sql: string, mark: int}
     */
    private function containsTest(string $field, $value): array
    {
        $mark = count($this->params);
        if (!is_scalar($value) || (string)$value === '') {
            throw new Unanswerable("`contains` on `{$field}` without text");
        }
        $this->bind('%' . self::escapeLike(mb_strtolower((string)$value)) . '%');

        return ['sql' => "v.val_l LIKE ? ESCAPE '!'", 'mark' => $mark];
    }

    /**
     * The values of an `eq` or `in` condition as text.
     *
     * @param mixed $value
     * @return list<string>
     */
    private function texts(string $field, string $op, $value): array
    {
        $list = $op === 'in' ? (is_array($value) ? $value : [$value]) : [$value];
        if (count($list) > self::MAX_IN) {
            throw new Unanswerable(sprintf('`in` on `%s` with more than %d values', $field, self::MAX_IN));
        }

        $texts = [];
        foreach ($list as $item) {
            if (!is_scalar($item)) {
                throw new Unanswerable("`{$op}` on `{$field}` with a value that is not text");
            }
            $item = is_bool($item) ? ($item ? '1' : '0') : (string)$item;
            if (strlen($item) > self::MAX_TEXT) {
                throw new Unanswerable("`{$op}` on `{$field}` with a value longer than " . self::MAX_TEXT . ' bytes');
            }
            $texts[] = $item;
        }

        return $texts;
    }

    /**
     * Byte-for-byte equality. MySQL's `utf8mb4_bin` pads with spaces for `=`, so there `LIKE` (which doesn't) checks it again.
     */
    private function equalText(string $column, string $text): string
    {
        $this->bind($text);
        if ($this->engine !== 'mysql') {
            return "{$column} = ?";
        }
        $this->bind(self::escapeLike($text));

        return "({$column} = ? AND {$column} LIKE ? ESCAPE '!')";
    }

    /**
     * The search as one test, or null for no search.
     */
    private function search(FlexStorageQuery $query): ?string
    {
        if ($query->search === null || $query->search === '' || $query->searchFields === []) {
            return null;
        }

        $options = $query->searchOptions;
        if (!empty($options['case_sensitive'])) {
            throw new Unanswerable('a case-sensitive search');
        }

        // FlexObject::searchValue() ignores an empty (trimmed) term: nothing matches.
        $term = trim($query->search);
        if ($term === '') {
            return '1 = 0';
        }

        $fields = [];
        foreach ($query->searchFields as $field) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            if (isset($this->relations[$field])) {
                throw new Unanswerable("search on the relation field `{$field}`");
            }
            $fields[$this->valueField($field)] = true;
        }
        if ($fields === []) {
            return '1 = 0';
        }

        $chain = self::searchChain($options);
        foreach ($chain as [$option, $weight]) {
            if ($weight < 0) {
                throw new Unanswerable("search option `{$option}` with a negative weight");
            }
        }

        // FlexObject::searchValue() returns the weight of the first test in its chain that passes, which is 0 for a test
        // whose option is off but that still runs (every test after the first option that is on). A value matches
        // when that weight is positive: one of those tests passes and none before it does.
        $lower = self::escapeLike(mb_strtolower($term));
        $patterns = [
            'same_as' => $lower,
            'starts_with' => $lower . '%',
            'ends_with' => '%' . $lower,
            'contains' => '%' . $lower . '%',
        ];
        $tests = [];
        $params = [];
        $before = [];
        foreach ($chain as [$option, $weight]) {
            if ($weight > 0) {
                $tests[] = '(' . implode(' AND ', [...array_map(static fn (): string => "v.val_l NOT LIKE ? ESCAPE '!'", $before), "v.val_l LIKE ? ESCAPE '!'"]) . ')';
                foreach ($before as $previous) {
                    $params[] = $patterns[$previous];
                }
                $params[] = $patterns[$option];
            }
            $before[] = $option;
        }
        if ($tests === []) {
            return '1 = 0';
        }

        // Only a field's own string value is searched (FlexObject::searchValue()): rank 2 is a string, the empty one never matches a term.
        // A LIKE with a leading `%` can't use an index, so the search is checked per object, after the conditions have narrowed them down: one lookup per field through the primary key (type, obj_key, field, pos), which every equality here fits. One subquery per field rather than `field IN (...)`, which SQLite, without statistics, reads through the `(type, field, sort_rank)` index instead, every row of the field once per object.
        $like = implode(' OR ', $tests);
        $parts = [];
        foreach (array_keys($fields) as $name) {
            $this->bind((string)$name, $this->rowLanguage((string)$name), ...$params);
            $parts[] = "EXISTS (SELECT 1 FROM {$this->values} v WHERE v.type = o.type AND v.obj_key = o.obj_key AND v.field = ? AND v.lang = ? AND v.pos = -1 AND v.sort_rank = 2 AND ({$like}))";
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * The objects with a values row that passes an exact match: `o.obj_key IN (SELECT v.obj_key ... WHERE v.type = ? AND <test>)`, the type bound first.
     *
     * Not a correlated `EXISTS (... v.obj_key = o.obj_key ...)`: with bound values SQLite has no idea how selective a test is, and given the choice between the primary key and the `(type, field, val_t)` index for a correlated subquery it can pick the index, which reads every matching row of the field once per object (minutes on 100,000 objects). The subquery here runs once, through the index that fits the test, on every engine.
     */
    private function matchingKeys(string $test): string
    {
        return "o.obj_key IN (SELECT v.obj_key FROM {$this->values} v WHERE v.type = ? AND {$test})";
    }

    /**
     * The tests `FlexObject::searchValue()` runs, in order, with the weight each returns when it passes: from the first option that is on, every one of `same_as`, `starts_with` and `ends_with` (an option that is off weighs 0), then `contains` when it is on or nothing else is (weight 1 unless given).
     *
     * @param array<string, mixed> $options
     * @return list<array{0: string, 1: float}>
     */
    private static function searchChain(array $options): array
    {
        $chain = [];
        $tested = false;
        foreach (['same_as', 'starts_with', 'ends_with'] as $option) {
            $tested = $tested || !empty($options[$option]);
            if ($tested) {
                $chain[] = [$option, self::weight($options[$option] ?? null)];
            }
        }
        if (!$tested || !empty($options['contains'])) {
            $chain[] = ['contains', self::weight($options['contains'] ?? 1)];
        }

        return $chain;
    }

    private static function weight(mixed $value): float
    {
        return is_scalar($value) || $value === null ? (float)$value : 1.0;
    }

    /**
     * Whether every match weighs the same (`FlexObject::search()` caps the sum at 1, so every passing weight of at least 1 does), and the search keeps the order it was given.
     *
     * @param array<string, mixed> $options
     */
    private function uniformWeights(array $options): bool
    {
        foreach (self::searchChain($options) as [, $weight]) {
            if ($weight > 0 && $weight < 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the sort decides every position by itself (a value sort, which ends with the key), rather than keeping the order of equal values.
     */
    private function isTotalOrder(FlexStorageQuery $query): bool
    {
        $field = (string)array_key_first($query->orderBy);

        return $query->orderBy !== [] && !in_array($field, ['key', 'storage_key', 'storage_timestamp'], true);
    }

    /**
     * The joins and the ORDER BY of the page. Parameters are tagged `join` or `order` by {@see bindTagged()}.
     *
     * @param list<string>|null $keys
     * @return array{0: string, 1: string}
     */
    private function order(FlexStorageQuery $query, ?array $keys): array
    {
        if (count($query->orderBy) > 1) {
            throw new Unanswerable('more than one sort field');
        }

        $joins = '';
        $field = null;
        $direction = 'ASC';
        foreach ($query->orderBy as $name => $dir) {
            $field = (string)$name;
            $dir = strtolower(is_string($dir) ? $dir : '');
            if ($dir !== 'asc' && $dir !== 'desc') {
                throw new Unanswerable("sort direction `{$dir}`");
            }
            $direction = $dir === 'desc' ? 'DESC' : 'ASC';
        }

        // The order objects come in when the sort doesn't decide: the given keys, or the natural order of keys (the index order).
        $base = function () use ($keys, &$joins): string {
            if ($keys !== null) {
                if ($keys === []) {
                    return $this->text('o.obj_key') . ' ASC';
                }
                $cases = '';
                foreach ($keys as $i => $key) {
                    $cases .= ' WHEN ? THEN ' . (int)$i;
                    $this->bindTagged('order', $key);
                }

                return "CASE o.obj_key{$cases} END ASC";
            }
            if (!$this->keyRow) {
                throw new Unanswerable('the key values are not in place yet');
            }
            $joins .= $this->join('k', QueryValues::KEY_FIELD);

            return $this->text('k.sort_s') . ' ASC, ' . $this->text('o.obj_key') . ' ASC';
        };

        if ($field === null) {
            $order = $base();

            return [$joins, $order];
        }

        if ($field === 'key' || $field === 'storage_key') {
            if (!$this->keyRow) {
                throw new Unanswerable("sort by `{$field}`: the key values are not in place yet");
            }
            $joins .= $this->join('k', QueryValues::KEY_FIELD);
            $order = $this->text('k.sort_s') . " {$direction}, " . $base();

            return [$joins, $order];
        }

        if ($field === 'storage_timestamp') {
            $order = "o.updated_at {$direction}, " . $base();

            return [$joins, $order];
        }

        if (isset($this->relations[$field]) && $this->relations[$field]) {
            throw new Unanswerable("sort by the multiple relation `{$field}`");
        }

        // A value: nulls, then numbers and booleans, then text in natural order; equal values by key (the list sort's rules).
        $joins .= $this->join('s', $this->valueField($field));

        return [$joins, "COALESCE(s.sort_rank, 0) {$direction}, s.sort_n {$direction}, " . $this->text('s.sort_s') . " {$direction}, " . $this->text('o.obj_key') . ' ASC'];
    }

    private function join(string $alias, string $field): string
    {
        if (isset($this->joined[$alias])) {
            return '';
        }
        $this->joined[$alias] = true;
        $this->bindTagged('join', $field, $this->rowLanguage($field));

        return " LEFT JOIN {$this->values} {$alias} ON {$alias}.type = o.type AND {$alias}.obj_key = o.obj_key AND {$alias}.field = ? AND {$alias}.lang = ? AND {$alias}.pos = -1";
    }

    /**
     * A text column ordered by bytes: PostgreSQL would use the database's collation, MySQL's `utf8mb4_bin` pads with spaces.
     */
    private function text(string $column): string
    {
        return match ($this->engine) {
            'pgsql' => "{$column} COLLATE \"C\"",
            'mysql' => "CAST({$column} AS BINARY)",
            default => $column,
        };
    }

    /**
     * @param mixed ...$values
     */
    private function bind(...$values): void
    {
        foreach ($values as $value) {
            $this->params[] = $value;
        }
    }

    /**
     * @param mixed ...$values
     */
    private function bindTagged(string $tag, ...$values): void
    {
        foreach ($values as $value) {
            $this->params[] = [$tag, $value];
        }
    }

    /**
     * @param list<mixed> $params
     * @return list<mixed>
     */
    private function joinParams(array $params, string $tag): array
    {
        $list = [];
        foreach ($params as $param) {
            if ($param[0] === $tag) {
                $list[] = $param[1];
            }
        }

        return $list;
    }

    /**
     * Take the values bound since `$mark` off the list, to bind them again after something that comes first in the SQL.
     *
     * @return list<mixed>
     */
    private function takeParamsSince(int $mark): array
    {
        $taken = array_slice($this->params, $mark);
        $this->params = array_slice($this->params, 0, $mark);

        return $taken;
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}

