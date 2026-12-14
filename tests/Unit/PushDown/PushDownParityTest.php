<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\QueryCompiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/PushDownTestCase.php';

/**
 * The parity suite: about 300 objects built to hit every matching rule (nulls, missing fields, empty strings, booleans, 0/1, numeric strings, dates in several formats, unparseable dates, lists, maps, long strings, Unicode, single and multiple relations, keys that sort differently in natural and byte order), stored in a folder directory and a database directory, and well over 150 list requests that must return the same keys in the same order with the same totals:
 *
 * - through the database storage (pushed down) and through the in-memory path over the same database directory;
 * - through the database storage and through the folder directory, except sorts by `storage_timestamp`, which differ between the two by nature.
 *
 * Runs on SQLite, and on MySQL or PostgreSQL with the kit's `GRAVDBKIT_TEST_ENGINE` and `GRAVDBKIT_TEST_*` variables.
 */
#[CoversClass(QueryCompiler::class)]
#[CoversClass(DatabaseStorage::class)]
class PushDownParityTest extends PushDownTestCase
{
    public const FIELDS = <<<'YAML'
    title: { type: text, search: true }
    code: { type: text }
    price: { type: number }
    published: { type: toggle }
    flag: { type: text }
    date: { type: date }
    tags: { type: selectize, multiple: true }
    status: { type: select, options: { open: Open, closed: Closed, waiting: Waiting } }
    meta.isbn: { type: text }
    extra: { type: text }
    notes: { type: textarea }
    author: { type: relation, to: '{type}', inverse: written }
    genres: { type: relation, to: '{type}', multiple: true, inverse: grouped }

YAML;

    protected const LIST_FIELDS = ['title' => ['link' => 'edit'], 'code' => null, 'price' => null, 'published' => null, 'date' => null, 'tags' => null, 'status' => null, 'author' => null];

    /** Keys where natural and byte order disagree, generated keys, and plain ones. */
    protected static array $keys = [];

    public static function setUpBeforeClass(): void
    {
        self::bootSite();
        self::buildItems(self::FIELDS, self::rows());
    }

    /**
     * The `items` pair with these fields and rows, and the other views over the same rows.
     *
     * @param array<string, array<string, mixed>> $rows
     */
    protected static function buildItems(string $fields, array $rows): void
    {
        $config = [
            'admin' => ['list' => ['fields' => self::LIST_FIELDS], 'permissions' => []],
            'data' => ['search' => ['fields' => ['title', 'notes', 'code']]],
        ];
        self::addPair('items', $fields, $config);
        self::seed('items', $rows);
        self::spreadTimestamps('items_d');

        // Other configs over the same rows: search options, default orders, the key as a search field.
        $views = [
            'starts' => ['data' => ['search' => ['options' => ['starts_with' => 1]]]],
            'ends' => ['data' => ['search' => ['options' => ['ends_with' => 1]]]],
            'same' => ['data' => ['search' => ['options' => ['same_as' => 1]]]],
            'mixed' => ['data' => ['search' => ['options' => ['same_as' => 1, 'starts_with' => 1, 'contains' => 1]]]],
            'weighted' => ['data' => ['search' => ['options' => ['same_as' => 1, 'contains' => 0.5]]]],
            'cased' => ['data' => ['search' => ['options' => ['case_sensitive' => true]]]],
            'byprice' => ['admin' => ['list' => ['options' => ['order' => ['by' => 'price', 'dir' => 'desc']]]]],
            'bytitle' => ['admin' => ['list' => ['options' => ['order' => ['by' => 'title']]]]],
            'bykey' => ['admin' => ['list' => ['options' => ['order' => ['by' => 'key', 'dir' => 'desc']]]]],
            'bytime' => ['admin' => ['list' => ['options' => ['order' => ['by' => 'storage_timestamp', 'dir' => 'desc']]]]],
        ];
        foreach ($views as $name => $extra) {
            self::addView($name, 'items', $fields, array_replace_recursive($config, $extra));
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::shutdownSite();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected static function rows(): array
    {
        mt_srand(20261210);
        $pick = static fn (array $list) => $list[mt_rand(0, count($list) - 1)];

        $keys = ['a1', 'a9', 'a10', 'a100', 'A2', 'b_x', 'bx2', 'Bz', 'k007', 'k7x', '0abc', 'x09', 'x1', 'x10', 'item-2', 'item-10', 'Item-3', 'zeta', 'z_z', 'zz', '9lives', '10lives'];
        for ($i = 0; count($keys) < 120; $i++) {
            $keys[] = 'obj-' . $i;
        }
        while (count($keys) < 300) {
            $keys[] = bin2hex(random_bytes(16));
        }
        self::$keys = $keys;

        $titles = ['Alpha', 'alpha', 'ALPHA beta', 'Beta', 'Item 9', 'item 10', 'Item 100', 'Crème brûlée', 'Éclair', 'éclair', 'Straße', 'naïve café', '', null, '100% sure', 'under_score', 'bang!', 'Zebra', 'zebra 2', 'x09', 'x1', '007', '7', 'a_b', 'aB', str_repeat('Long title ', 25) . 'end', 'Ünïcödé ✓', '  padded  ', 'tab	in', 'Smith', 'smith', 'SMITH', 'Dune', 'The Hobbit', 'the hobbit 2'];
        $codes = ['007', '7', '10', '1e3', ' 5', '5 ', '0', '1', '', null, 'abc', 'ABC', 7, 0, 1, 1.5, true, false, '-3', '3.14', '0x1A', 'yes', 'no', 'off', 'on', 'TRUE', 'False', str_repeat('9', 30)];
        $prices = [0, 1, 2, 2.5, 10, 99.99, -5, 1000000, '12', '12.50', '', null, '0', '1', 'free', 3, 3.0, 0.1, 1e10, '1e3', true, false];
        $published = [true, false, '1', '0', 'yes', 'no', 'on', 'off', 'true', 'false', null, '', 'maybe', 1, 0, 'Yes', ' on '];
        $flags = [true, false, 0, 1, '0', '1', 'no', 'yes', '', null, 'true', 2];
        $dates = ['2024-01-15', '2024-01-15 13:45', '2024-01-15 23:59:59', '15 January 2024', '01/15/2024', 1705312800, '1705312800', 'not a date', '', null, '2023-12-31T23:59:59Z', '2024-02-29', '2025-06-01 08:00', '1999-12-31', 0, '2024-01-16', '@1705312800', 'yesterday noon'];
        $tagsPool = ['php', 'Grav', 'grav', 'cms', 'flex', 'ünï', '', '1', 'true'];
        $statuses = ['open', 'closed', 'waiting', 'Open', '', null, 'other'];
        $notes = ['Some notes here', 'NOTES with CAPS', 'contains 100% of it', 'under_score_text', 'Straße und Weg', 'ǅ title-case digraph', str_repeat('é', 150), str_repeat('x', 300) . 'needle', 'bang!bang', '', null, 'line one' . "\n" . 'line two'];

        $rows = [];
        foreach ($keys as $i => $key) {
            $row = [];
            // Each field is sometimes missing altogether.
            if (mt_rand(0, 9) > 0) {
                $row['title'] = $pick($titles);
            }
            if (mt_rand(0, 9) > 0) {
                $row['code'] = $pick($codes);
            }
            if (mt_rand(0, 9) > 0) {
                $row['price'] = $pick($prices);
            }
            if (mt_rand(0, 9) > 1) {
                $row['published'] = $pick($published);
            }
            if (mt_rand(0, 9) > 0) {
                $row['flag'] = $pick($flags);
            }
            if (mt_rand(0, 9) > 0) {
                $row['date'] = $pick($dates);
            }
            $tags = mt_rand(0, 9);
            if ($tags < 6) {
                $list = [];
                for ($n = mt_rand(0, 3); $n > 0; $n--) {
                    $list[] = $pick($tagsPool);
                }
                $row['tags'] = $list;
            } elseif ($tags === 6) {
                $row['tags'] = ['a' => 'php', 'b' => 'cms'];
            } elseif ($tags === 7) {
                $row['tags'] = [['nested'], 'php'];
            } elseif ($tags === 8) {
                $row['tags'] = 'php';
            } else {
                $row['tags'] = [1, true, null, 'grav'];
            }
            if (mt_rand(0, 9) > 0) {
                $row['status'] = $pick($statuses);
            }
            if (mt_rand(0, 9) > 2) {
                $row['meta'] = ['isbn' => $pick(['978-0', '978-1', '', null, 9780, 'X'])];
            } elseif (mt_rand(0, 1)) {
                $row['meta'] = ['other' => 'thing'];
            }
            $extra = mt_rand(0, 5);
            $row['extra'] = match ($extra) {
                0 => ['map' => 1, 'b' => 'x'],
                1 => [['a'], ['b']],
                2 => 'plain',
                3 => '',
                4 => null,
                default => 42,
            };
            if (mt_rand(0, 9) > 0) {
                $row['notes'] = $pick($notes);
            }
            $author = mt_rand(0, 6);
            if ($author < 4) {
                $row['author'] = $keys[mt_rand(0, 30)];
            } elseif ($author === 4) {
                $row['author'] = 5;
            } elseif ($author === 5) {
                $row['author'] = ' a1 ';
            }
            $genres = mt_rand(0, 5);
            $row['genres'] = match ($genres) {
                0 => [$keys[mt_rand(0, 30)], $keys[mt_rand(0, 30)]],
                1 => $keys[mt_rand(0, 30)] . ',' . $keys[mt_rand(0, 30)],
                2 => [],
                3 => null,
                4 => ['a1', 7, true, ' a9 '],
                default => 'a1',
            };
            $rows[$key] = $row;
        }

        return $rows;
    }

    /**
     * Give the database rows different update times, with ties, so a sort by time has work to do.
     */
    private static function spreadTimestamps(string $type): void
    {
        $c = self::$db->connection();
        $table = self::$db->table('objects');
        foreach (self::$keys as $i => $key) {
            $c->execute("UPDATE {$table} SET updated_at = ? WHERE type = ? AND obj_key = ?", [1700000000 + ($i * 7919) % 97, $type, $key]);
        }
    }

    /**
     * The list requests, each a name and its query.
     *
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function requests(): iterable
    {
        $page = ['per_page' => 1000];

        // Every operator on every kind of field.
        $values = [
            'title' => ['Alpha', 'alpha', 'Item 9', 'Crème brûlée', '7', '007', 'Straße', 'tab	in'],
            'code' => ['007', '7', '1', '0', 'yes', 'true', 'off', '1.5', 'abc', 'TRUE', '1e3', ' 5'],
            'price' => ['0', '1', '12', '12.50', '2.5', 'free', 'false', 'true'],
            'published' => ['1', '0', 'yes', 'no', 'true', 'off', 'maybe', 'on'],
            'flag' => ['1', '0', 'yes', 'no', 'true', '2'],
            'date' => ['2024-01-15', '1705312800', 'not a date'],
            'tags' => ['php', 'grav', 'Grav', '1', 'true', 'cms', 'yes'],
            'status' => ['open', 'Open', 'closed', 'other'],
            'meta.isbn' => ['978-0', '9780', 'X'],
            'extra' => ['plain', '42', '1'],
            'author' => ['a1', '5', 'zeta', 'A2'],
            'genres' => ['a1', 'a9', '7', '1', 'zeta'],
            'key' => ['a1', 'A2', 'zeta', 'nothing'],
            'id' => ['a9', 'x09'],
        ];
        foreach ($values as $field => $list) {
            foreach ($list as $value) {
                yield "eq {$field}={$value}" => ['items', ['filters' => [$field => $value]] + $page];
            }
            yield "in {$field}" => ['items', ['filters' => [$field => ['in' => implode(',', array_slice($list, 0, 3))]]] + $page];
            yield "list {$field}" => ['items', ['filters' => [$field => array_slice($list, -2)]] + $page];
        }

        $ranges = [
            'price' => [['from' => '0'], ['from' => '2.5'], ['to' => '10'], ['from' => '1', 'to' => '12'], ['from' => '-10', 'to' => '0.1'], ['from' => '1e3'], ['to' => 'free'], ['from' => '2024-01-01']],
            'code' => [['from' => '5'], ['to' => '7'], ['from' => '0', 'to' => '1'], ['from' => '1000']],
            'date' => [['from' => '2024-01-15'], ['to' => '2024-01-15'], ['from' => '2024-01-01', 'to' => '2024-01-31'], ['from' => '1705312800'], ['to' => '2000-01-01'], ['from' => 'garbage'], ['from' => '15 January 2024', 'to' => '2024-02-01 12:00']],
            'title' => [['from' => '7'], ['to' => '100']],
            'tags' => [['from' => '1']],
            'key' => [['from' => '9'], ['to' => '10']],
            'published' => [['from' => '0']],
        ];
        foreach ($ranges as $field => $list) {
            foreach ($list as $range) {
                yield 'range ' . $field . ' ' . json_encode($range) => ['items', ['filters' => [$field => $range]] + $page];
            }
        }

        $contains = [
            'title' => ['alpha', 'ALP', 'é', 'É', 'brûl', '100%', '%', '_', 'r_s', '!', 'bang!', 'ss', 'item 1', ' ', 'end'],
            'notes' => ['needle', 'notes', '100%', 'é', 'weg', 'line two', "one\nline"],
            'code' => ['0', '1', 'e', 'abc', 'Tru'],
            'tags' => ['gr', 'p', 'ü'],
            'extra' => ['plain', 'map', '4'],
            'genres' => ['a', 'z'],
            'key' => ['a1', 'X', '-', 'obj-1'],
            'price' => ['.', '1'],
        ];
        foreach ($contains as $field => $list) {
            foreach ($list as $text) {
                yield "contains {$field}~{$text}" => ['items', ['filters' => [$field => ['contains' => $text]]] + $page];
            }
        }

        // Combinations.
        yield 'combo published+price' => ['items', ['filters' => ['published' => '1', 'price' => ['from' => '1']]] + $page];
        yield 'combo tags+status' => ['items', ['filters' => ['tags' => 'php', 'status' => ['in' => 'open,closed']]] + $page];
        yield 'combo title+date' => ['items', ['filters' => ['title' => ['contains' => 'a'], 'date' => ['to' => '2024-12-31']]] + $page];
        yield 'combo range both ends on a list' => ['items', ['filters' => ['tags' => ['from' => '1', 'to' => '1']]] + $page];
        yield 'combo eq and contains' => ['items', ['filters' => ['code' => ['eq' => '7', 'contains' => '7']]] + $page];
        yield 'combo three fields' => ['items', ['filters' => ['published' => 'no', 'flag' => '0', 'genres' => 'a1']] + $page];

        // Search with each option.
        $terms = ['alpha', 'ALPHA', 'item', 'é', 'é', 'brûlée', '100%', '_', 'x', '7', '  ', 'nothing at all', 'smith', 'needle', 'ss', 'a'];
        foreach (['items', 'starts', 'ends', 'same', 'mixed'] as $view) {
            foreach ($terms as $i => $term) {
                yield "search {$view} #{$i} {$term}" => [$view, ['search' => $term] + $page];
            }
        }
        yield 'search weighted, sorted' => ['weighted', ['search' => 'alpha', 'sort' => 'title'] + $page];
        yield 'search weighted, unsorted' => ['weighted', ['search' => 'alpha'] + $page];
        yield 'search case sensitive' => ['cased', ['search' => 'Alpha'] + $page];
        yield 'search and filter' => ['items', ['search' => 'a', 'filters' => ['published' => '1']] + $page];
        yield 'search and sort' => ['items', ['search' => 'i', 'sort' => 'price', 'order' => 'desc'] + $page];

        // Every sort field, both ways.
        foreach (['title', 'code', 'price', 'published', 'flag', 'date', 'status', 'meta.isbn', 'extra', 'notes', 'author', 'key', 'storage_key', 'id', 'tags', 'genres'] as $field) {
            foreach (['asc', 'desc'] as $order) {
                yield "sort {$field} {$order}" => ['items', ['sort' => $field, 'order' => $order] + $page];
            }
        }
        foreach (['asc', 'desc'] as $order) {
            yield "sort storage_timestamp {$order}" => ['items', ['sort' => 'storage_timestamp', 'order' => $order] + $page];
            yield "sort updated_timestamp {$order}" => ['items', ['sort' => 'updated_timestamp', 'order' => $order] + $page];
        }

        // Default orders.
        foreach (['byprice', 'bytitle', 'bykey', 'bytime'] as $view) {
            yield "default order {$view}" => [$view, $page];
            yield "default order {$view}, filtered" => [$view, ['filters' => ['published' => '1']] + $page];
            yield "default order {$view}, reversed" => [$view, ['order' => 'asc'] + $page];
        }

        // Pages.
        foreach ([[1, 1], [2, 1], [1, 7], [3, 7], [43, 7], [44, 7], [1, 50], [6, 50], [7, 50], [1, 300], [2, 300], [99, 10]] as [$number, $size]) {
            yield "page {$number} of {$size}" => ['items', ['page' => $number, 'per_page' => $size]];
            yield "page {$number} of {$size}, sorted" => ['items', ['page' => $number, 'per_page' => $size, 'sort' => 'title', 'order' => 'desc']];
        }
        yield 'page of a filtered search' => ['items', ['page' => 2, 'per_page' => 5, 'search' => 'a', 'filters' => ['published' => '0']]];
        yield 'a page larger than the storage answers' => ['items', ['per_page' => 2000]];

        // keys=
        yield 'keys' => ['items', ['keys' => 'zeta,a10,a1,nothing,A2,x09'] + $page];
        yield 'keys sorted' => ['items', ['keys' => 'zeta,a10,a1,nothing,A2,x09', 'sort' => 'title'] + $page];
        yield 'keys filtered' => ['items', ['keys' => 'zeta,a10,a1,A2,x09,a9,a100', 'filters' => ['published' => '1']] + $page];
        yield 'keys by time' => ['items', ['keys' => 'zeta,a10,a1,A2,x09,a9,a100', 'sort' => 'storage_timestamp'] + $page];
        yield 'keys searched' => ['items', ['keys' => 'zeta,a10,a1,A2,x09,a9,a100', 'search' => 'a'] + $page];
        yield 'keys page' => ['items', ['keys' => 'zeta,a10,a1,A2,x09,a9,a100', 'page' => 2, 'per_page' => 3]];

        // Narrowing: one condition the storage can't answer, the others it can.
        yield 'narrowed: a value longer than the text column' => ['items', ['filters' => ['title' => str_repeat('Long title ', 25) . 'end', 'published' => '1']] + $page];
        yield 'narrowed: too many values' => ['items', ['filters' => ['code' => ['in' => implode(',', range(1, 150))], 'flag' => '1']] + $page];
        yield 'narrowed: unparseable bound' => ['items', ['filters' => ['date' => ['from' => 'garbage'], 'price' => ['from' => '0']]] + $page];
        yield 'narrowed: sort by updated' => ['items', ['filters' => ['published' => '1'], 'sort' => 'updated_timestamp'] + $page];
    }

    /**
     * Requests whose order the two storages can't share: the folder's timestamps are file times.
     */
    private static function comparesWithFolder(string $name): bool
    {
        return !str_contains($name, 'storage_timestamp') && !str_contains($name, 'bytime') && !str_contains($name, 'keys by time') && !str_contains($name, 'updated_timestamp');
    }

    /**
     * Requests the storage is expected to answer whole (no fallback).
     */
    private static function pushedWhole(string $name, string $view): bool
    {
        return !str_starts_with($name, 'narrowed') && !str_contains($name, 'updated_timestamp') && !in_array($view, ['cased'], true)
            && $name !== 'search weighted, unsorted' && $name !== 'a page larger than the storage answers'
            && !in_array($name, ['range date {"from":"garbage"}', 'range price {"to":"free"}'], true)
            && !preg_match('/^sort genres|^sort tags/', $name);
    }

    #[Test]
    #[DataProvider('requests')]
    public function a_list_is_the_same_through_the_storage_and_in_memory(string $view, array $query): void
    {
        $name = (string)$this->dataName();

        // Through the database, pushed down.
        $pushed = $this->list("{$view}_d", $query);
        $asked = SwitchableDatabaseStorage::$asked;
        $existing = SwitchableDatabaseStorage::$existingKeys;

        // The same database directory through the in-memory path.
        SwitchableDatabaseStorage::$answer = false;
        $scanned = $this->list("{$view}_d", $query);
        SwitchableDatabaseStorage::$answer = true;

        self::assertSame(200, $pushed['status'], (string)$pushed['error']);
        self::assertSame($scanned['keys'], $pushed['keys'], 'keys, database pushed down vs in memory');
        self::assertSame($scanned['total'], $pushed['total'], 'total, database pushed down vs in memory');

        if (self::comparesWithFolder($name)) {
            $folder = $this->list("{$view}_f", $query);
            self::assertSame($folder['keys'], $pushed['keys'], 'keys, database vs folder');
            self::assertSame($folder['total'], $pushed['total'], 'total, database vs folder');
        }

        self::assertNotEmpty($asked, 'the storage was asked');
        if (self::pushedWhole($name, $view)) {
            self::assertSame(1, count($asked), 'one query answered the whole list');
            self::assertSame(0, $existing, 'getExistingKeys() was never called');
        }
    }

    /**
     * The export reads the whole view without a page.
     *
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function exports(): iterable
    {
        yield 'everything' => ['items', []];
        yield 'filtered and sorted' => ['items', ['filters' => ['published' => '1'], 'sort' => 'price', 'order' => 'desc']];
        yield 'searched' => ['items', ['search' => 'a']];
        yield 'default order' => ['byprice', []];
    }

    #[Test]
    #[DataProvider('exports')]
    public function the_export_view_is_the_same(string $view, array $query): void
    {
        $pushed = $this->view("{$view}_d", $query);
        SwitchableDatabaseStorage::$answer = false;
        $scanned = $this->view("{$view}_d", $query);
        SwitchableDatabaseStorage::$answer = true;

        self::assertSame($scanned, $pushed);
        self::assertSame($this->view("{$view}_f", $query), $pushed);
    }

    #[Test]
    public function related_lists_keep_the_order_of_their_keys_or_filter_by_the_relation(): void
    {
        $keys = ['zeta', 'a10', 'nothing', 'a1', 'x09', 'A2'];
        foreach ([[], ['sort' => 'title'], ['per_page' => 2, 'page' => 2], ['filters' => ['published' => '1']]] as $query) {
            $pushed = $this->scoped('items_d', $query, ['keys' => $keys, 'keep_order' => true]);
            SwitchableDatabaseStorage::$answer = false;
            $scanned = $this->scoped('items_d', $query, ['keys' => $keys, 'keep_order' => true]);
            SwitchableDatabaseStorage::$answer = true;
            self::assertSame($scanned, $pushed, json_encode($query));
            self::assertSame($this->scoped('items_f', $query, ['keys' => $keys, 'keep_order' => true]), $pushed, json_encode($query));
        }

        foreach (['a1', 'zeta', 'a9'] as $target) {
            $pushed = $this->scoped('items_d', [], ['filter' => ['genres' => $target]]);
            SwitchableDatabaseStorage::$answer = false;
            $scanned = $this->scoped('items_d', [], ['filter' => ['genres' => $target]]);
            SwitchableDatabaseStorage::$answer = true;
            self::assertSame($scanned, $pushed, $target);
            self::assertSame($this->scoped('items_f', [], ['filter' => ['genres' => $target]]), $pushed, $target);
        }
    }

    #[Test]
    public function backlinks_and_counts_come_from_the_storage(): void
    {
        $directory = self::$directories['items_d'];
        $files = self::$directories['items_f'];
        foreach (['a1', 'zeta', 'x09'] as $key) {
            $target = $directory->getObject($key);
            self::assertNotNull($target);
            SwitchableDatabaseStorage::$existingKeys = 0;
            $pushed = $target->referencedBy('grouped');
            self::assertSame(0, SwitchableDatabaseStorage::$existingKeys);
            self::assertSame(
                $files->getObject($key)->referencedBy('grouped')->getKeys(),
                $pushed->getKeys(),
                $key
            );
        }

        $count = $this->controller()->count($this->request([], ['type' => 'items_d']));
        $files = $this->controller()->count($this->request([], ['type' => 'items_f']));
        self::assertSame(json_decode((string)$files->getBody(), true), json_decode((string)$count->getBody(), true));
        self::assertSame(0, SwitchableDatabaseStorage::$existingKeys);
    }
}
