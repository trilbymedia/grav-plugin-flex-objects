<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/PushDownTestCase.php';

/**
 * Field access on a database directory: a filter, sort, search or default order on a field the caller may not use is dropped before the list is built, so it never reaches the storage. Each caller gets the same rows, totals and errors from a database directory as from a folder one.
 */
#[CoversClass(DatabaseStorage::class)]
class PushDownFieldAccessTest extends PushDownTestCase
{
    private const FIELDS = <<<'YAML'
    title: { type: text }
    published: { type: toggle }
    status: { type: select, options: { open: Open, closed: Closed } }
    tax_id: { type: text, 'security@': admin.tax }
    pin: { type: password }
    code: { type: text }
    featured: { type: toggle, filter: false }

YAML;

    /** Fields no caller in these tests may use (`tax_id` only while `admin.tax` is missing). */
    private const BLOCKED = ['tax_id', 'pin', 'hashed_password', 'password'];

    public static function setUpBeforeClass(): void
    {
        self::bootSite();

        $config = [
            'admin' => [
                'permissions' => ['flex.books' => ['type' => 'crudpl']],
                'list' => ['fields' => ['title' => ['link' => 'edit'], 'published' => null, 'featured' => null]],
                'export' => ['enabled' => true],
            ],
            'data' => ['search' => ['fields' => ['title', 'tax_id', 'pin', 'status', 'key']]],
        ];
        self::addPair('books', self::FIELDS, $config);
        foreach (['tax_id', 'pin', 'status'] as $field) {
            self::addView("by{$field}", 'books', self::FIELDS, array_replace_recursive($config, ['admin' => ['list' => ['options' => ['order' => ['by' => $field, 'dir' => 'desc']]]]]));
        }

        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $rows["b{$i}"] = [
                'title' => ['Dune', 'Emma', 'SE-99 report', 'Item ' . $i, 'alpha'][$i % 5],
                'published' => $i % 3 !== 0,
                'status' => ['open', 'closed', 'open', 'waiting'][$i % 4],
                'tax_id' => 'SE-' . (100 - $i),
                'pin' => (string)(9000 + $i),
                'code' => (string)($i % 7),
            ];
            // Set on some rows only: an empty toggle matches `0` as a stored false does.
            if ($i % 4 < 2) {
                $rows["b{$i}"]['featured'] = $i % 4 === 0;
            }
        }
        self::seed('books', $rows);
    }

    public static function tearDownAfterClass(): void
    {
        self::shutdownSite();
    }

    #[Test]
    public function the_overview_and_the_metadata_say_where_a_directory_keeps_its_objects(): void
    {
        $items = json_decode((string)$this->controller()->directories($this->request())->getBody(), true)['data'];
        $storage = array_column($items, 'storage', 'type');
        self::assertSame('files', $storage['books_f']);
        self::assertSame('database', $storage['books_d']);

        $metadata = fn (string $type): array => json_decode((string)$this->controller()->metadata($this->request([], ['type' => $type]))->getBody(), true)['data']['storage'];
        self::assertSame(['type' => 'files'], $metadata('books_f'));
        // The engine is for super admins only.
        self::assertSame(['type' => 'database', 'engine' => self::$engines->engine()], $metadata('books_d'));
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read'];
        $this->controller = null;
        self::assertSame(['type' => 'database'], $metadata('books_d'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function requests(): iterable
    {
        $page = ['per_page' => 7, 'page' => 2];
        yield 'filter on a guarded field' => ['books', ['filters' => ['tax_id' => ['contains' => '9']]] + $page];
        yield 'filter on a password' => ['books', ['filters' => ['pin' => '9001']] + $page];
        yield 'filter on a forbidden name' => ['books', ['filters' => ['hashed_password' => ['contains' => '$'], 'password' => 'x']] + $page];
        yield 'filter on a column and a guarded field' => ['books', ['filters' => ['published' => '1', 'tax_id' => 'SE-99']] + $page];
        yield 'filter on a yes/no column with `filter: false`' => ['books', ['filters' => ['featured' => '0']] + $page];
        yield 'filter on a yes/no column with `filter: false`, as a word' => ['books', ['filters' => ['featured' => ['in' => ['no', 'maybe']]]] + $page];
        yield 'filter on a field that is not a column' => ['books', ['filters' => ['status' => 'open']] + $page];
        yield 'sort by a guarded field' => ['books', ['sort' => 'tax_id', 'order' => 'desc'] + $page];
        yield 'sort by a password' => ['books', ['sort' => 'pin'] + $page];
        yield 'sort by an expression' => ['books', ['sort' => 'length(hashed_password)'] + $page];
        yield 'sort by a field that is not a column' => ['books', ['sort' => 'status'] + $page];
        yield 'sort by a column' => ['books', ['sort' => 'title', 'order' => 'desc'] + $page];
        yield 'search' => ['books', ['search' => 'SE-9'] + $page];
        // `key` is a search field: the object's key matches on file storage as it does in the database.
        yield 'search by key' => ['books', ['search' => 'b3'] + $page];
        yield 'search and filter' => ['books', ['search' => 'e', 'filters' => ['published' => '0', 'pin' => '9003']] + $page];
        yield 'default order on a guarded field' => ['bytax_id', $page];
        yield 'default order on a password' => ['bypin', $page];
        yield 'default order on a field that is not a column' => ['bystatus', $page];
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>|null, list<string>}>
     */
    public static function callers(): iterable
    {
        // name => [kind, granted, scopes, fields blocked for that caller]
        yield 'reader' => ['reader', ['api.access', 'flex.books.list', 'flex.books.read'], null, self::BLOCKED];
        yield 'reader with admin.tax' => ['reader', ['api.access', 'flex.books.list', 'flex.books.read', 'admin.tax'], null, ['pin', 'hashed_password', 'password']];
        yield 'list only' => ['reader', ['api.access', 'flex.books.list'], null, [...self::BLOCKED, 'status']];
        yield 'nothing' => ['reader', ['api.access'], null, self::BLOCKED];
        yield 'scoped key' => ['super', [], ['api.access', 'flex.books.list', 'flex.books.read'], self::BLOCKED];
        yield 'scoped key with admin.tax' => ['super', [], ['api.access', 'flex.books.list', 'flex.books.read', 'admin.tax'], ['pin', 'hashed_password', 'password']];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, list<string>, list<string>|null, list<string>}>
     */
    public static function cases(): iterable
    {
        foreach (self::callers() as $caller => [$kind, $granted, $scopes, $blocked]) {
            foreach (self::requests() as $name => [$view, $query]) {
                yield "{$caller}: {$name}" => [$view, $query, $kind, $granted, $scopes, $blocked];
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $granted
     * @param list<string>|null $scopes
     * @param list<string> $blocked
     */
    #[Test]
    #[DataProvider('cases')]
    public function a_caller_gets_the_same_list_from_a_database_directory_and_no_blocked_field_reaches_it(string $view, array $query, string $kind, array $granted, ?array $scopes, array $blocked): void
    {
        $this->super = $kind === 'super';
        $this->granted = $granted;
        $this->scopes = $scopes;
        // The directory's own default order is the author's: it sorts a list-only caller too, by a field that is not a column.
        if ($view === 'bystatus') {
            $blocked = array_values(array_diff($blocked, ['status']));
        }

        $pushed = $this->list("{$view}_d", $query);
        $asked = SwitchableDatabaseStorage::$asked;

        $this->controller = null;
        $folder = $this->list("{$view}_f", $query);

        self::assertSame($folder, $pushed);
        // Only the caller without the list permission is turned away.
        self::assertSame($granted === ['api.access'] ? 403 : 200, $pushed['status'], (string)$pushed['error']);

        foreach ($asked as $storageQuery) {
            $named = self::namedFields($storageQuery);
            self::assertSame([], array_values(array_intersect($blocked, $named)), 'blocked fields reached the storage: ' . json_encode($named));
        }
        if ($pushed['status'] === 200) {
            self::assertNotEmpty($asked, 'the storage answered the list');
            self::assertSame(0, SwitchableDatabaseStorage::$existingKeys);
        }
    }

    #[Test]
    public function a_guarded_filter_the_caller_passes_does_reach_the_storage(): void
    {
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'admin.tax'];

        $pushed = $this->list('books_d', ['filters' => ['tax_id' => ['contains' => '9']], 'sort' => 'tax_id']);
        $this->controller = null;
        self::assertSame($this->list('books_f', ['filters' => ['tax_id' => ['contains' => '9']], 'sort' => 'tax_id']), $pushed);
        self::assertContains('tax_id', self::namedFields(SwitchableDatabaseStorage::$asked[0]));
        self::assertSame(['b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7', 'b8', 'b9', 'b10', 'b11', 'b21', 'b31'], array_reverse($pushed['keys']));
    }

    /**
     * Every field a storage query names: conditions, search fields and sort.
     *
     * @return list<string>
     */
    private static function namedFields(FlexStorageQuery $query): array
    {
        $names = [];
        foreach ($query->conditions as $condition) {
            $names[] = (string)($condition['field'] ?? $condition[0] ?? '');
        }
        foreach ($query->searchFields as $field) {
            $names[] = (string)$field;
        }
        foreach ($query->orderBy as $field => $dir) {
            $names[] = (string)$field;
        }

        return $names;
    }
}
