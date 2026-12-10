<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/StorageTestCase.php';

/**
 * One set of cases run against SimpleStorage, FolderStorage and DatabaseStorage: each case asserts the same expected values for all three, so a database directory behaves as the file directories do. Create goes through `replaceRows(['@@…' => $row])`, the call `FlexObject::save()` makes. Results are read back as the next request would see them ({@see StorageTestCase::reopen()}).
 *
 * One difference is pinned instead: the JSON files write `12.0` as `12`, database storage keeps the float.
 */
#[CoversClass(DatabaseStorage::class)]
class StorageContractTest extends StorageTestCase
{
    private const ROW = [
        'title' => 'The Hobbit',
        'year' => 1937,
        'price' => 12.5,
        'published' => true,
        'tags' => ['fantasy', 'classic'],
        'meta' => ['isbn' => '978-0', 'pages' => 310, 'nested' => ['a' => null]],
        'unicode' => 'Crème brûlée ✓',
    ];

    /**
     * Save new rows the way FlexObject::save() does and return their keys.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function create(FlexStorageInterface $storage, array $rows): array
    {
        $keys = [];
        foreach ($rows as $i => $row) {
            $result = $storage->replaceRows(["@@{$i}" => $row]);
            $saved = reset($result);
            $keys[] = (string)$saved['__META']['storage_key'];
        }

        return $keys;
    }

    #[Test]
    #[DataProvider('storages')]
    public function create_assigns_a_new_key_and_keeps_every_type(string $kind): void
    {
        $storage = $this->storage($kind);
        [$key] = $this->create($storage, [self::ROW]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        self::assertTrue($storage->hasKey($key));
        self::assertSame(self::plain(self::ROW), self::plain($storage->readRows([$key => null])[$key]));

        // A fresh storage over the same data reads the same row back.
        self::assertSame(self::plain(self::ROW), self::plain($this->storage($kind)->readRows([$key => null])[$key]));
    }

    /**
     * `createRows()` directly. SimpleStorage is left out: core's `SimpleStorage::createRows()` passes the whole list to `saveRow()` for every row, so each new row holds all of them. Nothing in core calls it (saves go through `replaceRows()`).
     *
     * @return iterable<string, array{string}>
     */
    public static function createRowsStorages(): iterable
    {
        yield 'folder' => ['folder'];
        yield 'database' => ['database'];
    }

    #[Test]
    #[DataProvider('createRowsStorages')]
    public function create_rows_saves_each_row_under_a_new_key(string $kind): void
    {
        $result = $this->storage($kind)->createRows([['n' => 1], ['n' => 2]]);

        $keys = array_map(static fn (array $row): string => (string)$row['__META']['storage_key'], $result);
        self::assertCount(2, array_unique($keys));
        $rows = $this->storage($kind)->readRows(array_fill_keys($keys, null));
        self::assertSame([['n' => 1], ['n' => 2]], array_values(array_map(self::plain(...), $rows)));
    }

    #[Test]
    public function database_storage_keeps_a_float_without_fraction_a_float(): void
    {
        $storage = $this->storage('database');
        $storage->replaceRows(['k' => ['price' => 12.0, 'count' => 12]]);

        $row = $this->storage('database')->readRows(['k' => null])['k'];
        self::assertSame(12.0, $row['price']);
        self::assertSame(12, $row['count']);
    }

    #[Test]
    #[DataProvider('storages')]
    public function create_takes_the_key_from_the_key_field(string $kind): void
    {
        $storage = $this->storage($kind, ['key' => 'slug']);
        [$key] = $this->create($storage, [['slug' => 'hobbit', 'title' => 'The Hobbit']]);

        self::assertSame('hobbit', $key);
        self::assertSame(['slug' => 'hobbit', 'title' => 'The Hobbit'], self::plain($this->storage($kind, ['key' => 'slug'])->readRows(['hobbit' => null])['hobbit']));
    }

    #[Test]
    #[DataProvider('storages')]
    public function read_keeps_rows_already_loaded_and_reports_what_it_fetched(string $kind): void
    {
        $storage = $this->storage($kind);
        [$a, $b] = $this->create($storage, [['n' => 1], ['n' => 2]]);

        $fetched = [];
        $rows = $storage->readRows([$a => null, $b => ['n' => 'kept']], $fetched);

        self::assertSame(['n' => 1], self::plain($rows[$a]));
        self::assertSame(['n' => 'kept'], $rows[$b]);
        self::assertSame([$a], array_map('strval', array_keys($fetched)));
        self::assertSame($a, $rows[$a]['__META']['storage_key']);
        self::assertGreaterThan(0, $rows[$a]['__META']['storage_timestamp']);
    }

    #[Test]
    #[DataProvider('storages')]
    public function update_changes_existing_rows_only(string $kind): void
    {
        $storage = $this->storage($kind);
        [$key] = $this->create($storage, [self::ROW]);

        $result = $storage->updateRows([$key => ['title' => 'Changed'], 'missing' => ['title' => 'Nope']]);

        self::assertNull($result['missing']);
        self::assertSame(['title' => 'Changed'], self::plain($result[$key]));
        self::assertSame(['title' => 'Changed'], self::plain($this->storage($kind)->readRows([$key => null])[$key]));
        self::assertFalse($storage->hasKey('missing'));
    }

    #[Test]
    #[DataProvider('storages')]
    public function replace_writes_new_and_existing_keys(string $kind): void
    {
        $storage = $this->storage($kind);
        [$key] = $this->create($storage, [self::ROW]);

        $storage->replaceRows([$key => ['title' => 'Replaced'], 'fresh' => ['title' => 'Fresh']]);

        $reread = $this->storage($kind)->readRows([$key => null, 'fresh' => null]);
        self::assertSame(['title' => 'Replaced'], self::plain($reread[$key]));
        self::assertSame(['title' => 'Fresh'], self::plain($reread['fresh']));
    }

    #[Test]
    #[DataProvider('storages')]
    public function delete_removes_the_row(string $kind): void
    {
        $storage = $this->storage($kind);
        [$a, $b] = $this->create($storage, [['n' => 1], ['n' => 2]]);

        $result = $storage->deleteRows([$a => ['n' => 1]]);

        self::assertSame(['n' => 1], $result[$a]);
        $storage = $this->reopen($kind, $storage);
        self::assertFalse($storage->hasKey($a));
        self::assertTrue($storage->hasKey($b));
        self::assertSame([$b], array_map('strval', array_keys($this->storage($kind)->getExistingKeys())));
    }

    #[Test]
    #[DataProvider('storages')]
    public function rename_moves_the_row_to_the_new_key(string $kind): void
    {
        $storage = $this->storage($kind);
        $storage->replaceRows(['old' => ['title' => 'Old'], 'other' => ['title' => 'Other']]);

        self::assertTrue($storage->renameRow('old', 'new'));
        $storage = $this->reopen($kind, $storage);
        self::assertFalse($storage->hasKey('old'));
        self::assertTrue($storage->hasKey('new'));
        self::assertSame(['title' => 'Old'], self::plain($storage->readRows(['new' => null])['new']));

        self::assertFalse($storage->renameRow('missing', 'anything'));
        try {
            $storage->renameRow('new', 'other');
            self::fail('Renaming onto a taken key must throw');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("'other' is already taken", $e->getMessage());
        }
    }

    #[Test]
    #[DataProvider('storages')]
    public function a_changed_key_field_renames_on_save(string $kind): void
    {
        $storage = $this->storage($kind, ['key' => 'slug']);
        $storage->replaceRows(['old' => ['slug' => 'old', 'title' => 'T']]);
        $row = $storage->readRows(['old' => null])['old'];

        $row['slug'] = 'new';
        $storage->replaceRows(['old' => $row]);

        $storage = $this->reopen($kind, $storage, ['key' => 'slug']);
        self::assertFalse($storage->hasKey('old'));
        self::assertSame(['slug' => 'new', 'title' => 'T'], self::plain($storage->readRows(['new' => null])['new']));
    }

    #[Test]
    #[DataProvider('storages')]
    public function copy_duplicates_the_row(string $kind): void
    {
        $storage = $this->storage($kind);
        $storage->replaceRows(['src' => self::ROW, 'taken' => ['x' => 1]]);

        self::assertTrue($storage->copyRow('src', 'dst'));
        $storage = $this->reopen($kind, $storage);
        self::assertTrue($storage->hasKey('src'));
        self::assertTrue($storage->hasKey('dst'));
        self::assertSame(self::plain(self::ROW), self::plain($storage->readRows(['dst' => null])['dst']));

        self::assertFalse($storage->copyRow('missing', 'anything'));
        $this->expectException(\RuntimeException::class);
        $storage->copyRow('src', 'taken');
    }

    #[Test]
    #[DataProvider('storages')]
    public function keys_and_meta_list_every_stored_row(string $kind): void
    {
        $storage = $this->storage($kind);
        $storage->replaceRows(['b' => ['n' => 2], 'a' => ['n' => 1], '10' => ['n' => 10]]);

        $keys = array_map('strval', array_keys($this->storage($kind)->getExistingKeys()));
        sort($keys);
        self::assertSame(['10', 'a', 'b'], $keys);

        $meta = $storage->getMetaData(['a', '10']);
        foreach (['a', '10'] as $key) {
            self::assertSame($key, (string)$meta[$key]['storage_key']);
            self::assertGreaterThan(0, $meta[$key]['storage_timestamp']);
        }

        self::assertSame(['a' => true, 'zz' => false], $storage->hasKeys(['a', 'zz']));
    }

    #[Test]
    #[DataProvider('storages')]
    public function index_entries_carry_the_index_field_values_as_the_file_index_does(string $kind): void
    {
        $options = ['index_fields' => ['author', 'genres', 'year', 'meta'], 'index_relations' => ['author' => false, 'genres' => true]];
        if ($kind === 'folder') {
            // What the normaliser adds for a folder directory with index fields.
            $options += ['indexed' => true, 'index_file' => 'user-data://indexes/things.json'];
        }
        $storage = $this->storage($kind, $options);
        $storage->replaceRows([
            'hobbit' => ['author' => 'tolkien', 'genres' => 'fantasy, classic', 'year' => 1937, 'meta' => ['a' => 1]],
            'anon' => ['title' => 'Anonymous'],
        ]);

        $entries = GenericIndex::loadEntriesFromStorage($this->storage($kind, $options));
        ksort($entries);
        $values = array_map(static function (array $entry): array {
            unset($entry['storage_key'], $entry['storage_timestamp'], $entry['key']);
            ksort($entry);

            return $entry;
        }, $entries);

        self::assertSame([
            'anon' => ['author' => null, 'genres' => null, 'meta' => null, 'year' => null],
            'hobbit' => ['__unindexed' => ['meta'], 'author' => 'tolkien', 'genres' => ['fantasy', 'classic'], 'meta' => null, 'year' => 1937],
        ], $values);
    }

    #[Test]
    #[DataProvider('storages')]
    public function media_path_is_a_folder_per_object_where_the_storage_keeps_media(string $kind): void
    {
        $path = $this->storage($kind)->getMediaPath('abc');

        if ($kind === 'simple') {
            self::assertNull($path, 'A single file has no per-object media');

            return;
        }

        self::assertNotNull($path);
        self::assertStringEndsWith('/things/abc', $path);
    }

    #[Test]
    #[DataProvider('mediaStorages')]
    public function media_follows_rename_copy_and_delete(string $kind): void
    {
        $storage = $this->storage($kind);
        $storage->replaceRows(['one' => ['title' => 'One']]);
        $media = $this->absolute((string)$storage->getMediaPath('one'));
        if (!is_dir($media)) {
            mkdir($media, 0775, true);
        }
        file_put_contents($media . '/photo.jpg', 'jpeg');

        $storage->renameRow('one', 'two');
        $storage = $this->reopen($kind, $storage);
        self::assertFileExists($this->absolute((string)$storage->getMediaPath('two')) . '/photo.jpg');
        self::assertFileDoesNotExist($media . '/photo.jpg');

        $storage->copyRow('two', 'three');
        $storage = $this->reopen($kind, $storage);
        self::assertFileExists($this->absolute((string)$storage->getMediaPath('two')) . '/photo.jpg');
        self::assertFileExists($this->absolute((string)$storage->getMediaPath('three')) . '/photo.jpg');

        $storage->deleteRows(['three' => []]);
        self::assertDirectoryDoesNotExist($this->absolute((string)$storage->getMediaPath('three')));
        self::assertFileExists($this->absolute((string)$storage->getMediaPath('two')) . '/photo.jpg');
    }

    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? $path : GRAV_ROOT . '/' . $path;
    }
}
