<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\Reindexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/StorageTestCase.php';

/**
 * Section 1.6: when the blueprint's query or index fields change, the stored values follow. New fields are backfilled in batches and are neither query nor index fields until they are done; fields that went away lose their rows; a crash loses at most one batch.
 */
#[CoversClass(Reindexer::class)]
#[CoversClass(DatabaseStorage::class)]
class ReindexTest extends StorageTestCase
{
    private const V1 = [
        'fields' => ['title' => ['type' => 'text', 'multiple' => false], 'notes' => ['type' => 'markdown', 'multiple' => false]],
        'search_fields' => ['title', 'notes'],
        'list_fields' => ['title'],
    ];

    /** V1 plus an indexed number and a relation, without the searched notes. */
    private const V2 = [
        'fields' => [
            'title' => ['type' => 'text', 'multiple' => false],
            'notes' => ['type' => 'markdown', 'multiple' => false],
            'year' => ['type' => 'number', 'multiple' => false],
            'author' => ['type' => 'relation', 'multiple' => false],
        ],
        'search_fields' => ['title'],
        'list_fields' => ['title', 'year'],
        'index_fields' => ['author', 'year'],
        'index_relations' => ['author' => false],
    ];

    /**
     * @param array<string, mixed> $blueprint
     * @param array<string, mixed> $extra
     */
    private function db(array $blueprint, array $extra = []): DatabaseStorage
    {
        $storage = $this->storage('database', $blueprint + $extra);
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        return $storage;
    }

    /**
     * Five books, written while the blueprint was V1.
     */
    private function seed(): void
    {
        $rows = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $key) {
            $rows[$key] = ['title' => "Book {$key}", 'notes' => "Notes {$key}", 'year' => 1990 + $i, 'author' => $i % 2 ? 'tolkien' : 'herbert'];
        }
        $this->db(self::V1)->replaceRows($rows);
    }

    /**
     * @return array<string, int> rows in the values table per field
     */
    private function valueRows(): array
    {
        $db = $this->flexDb();
        $counts = [];
        // The key rows (one per object, see QueryValues::keyRow()) don't depend on the blueprint.
        foreach ($db->connection()->fetchAll("SELECT field, COUNT(*) AS n FROM {$db->table('values')} WHERE type = ? AND field <> 'key' GROUP BY field ORDER BY field", ['things']) as $row) {
            $counts[(string)$row['field']] = (int)$row['n'];
        }

        return $counts;
    }

    /**
     * Every values row and index value, to compare two ways of getting there.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshot(): array
    {
        $db = $this->flexDb();
        $values = $db->connection()->fetchAll("SELECT * FROM {$db->table('values')} WHERE type = ? ORDER BY obj_key, field, lang, pos", ['things']);
        foreach ($values as $i => $row) {
            // Every key `a` to `e` reads as a time (a military time zone, so "now"): its number form is the second the row was written, which differs between two writes that cross a second.
            if ($row['field'] === 'key' && in_array($row['obj_key'], ['a', 'b', 'c', 'd', 'e'], true)) {
                $values[$i]['val_n'] = null;
            }
        }
        $index = $db->connection()->fetchAll("SELECT obj_key, index_json FROM {$db->table('objects')} WHERE type = ? ORDER BY obj_key", ['things']);

        return [...$values, ...$index];
    }

    #[Test]
    public function an_added_field_is_neither_a_query_nor_an_index_field_until_it_is_backfilled(): void
    {
        $this->seed();
        self::assertSame(['notes' => 5, 'title' => 5], $this->valueRows());

        $storage = $this->db(self::V2, ['reindex_seconds' => 0]);

        self::assertSame(['title'], $storage->getQueryFields());
        self::assertSame([], $storage->getIndexFields());
        self::assertEqualsCanonicalizing(['author', 'year'], $storage->reindexer()->pendingFields());
        $entry = GenericIndex::loadEntriesFromStorage($storage)['a'];
        self::assertArrayNotHasKey('year', $entry);
        self::assertArrayNotHasKey('author', $entry);
        // The notes are no longer searched or listed: their rows went right away; the title stayed ready.
        self::assertSame(['title' => 5], $this->valueRows());

        self::assertTrue($storage->reindex());

        self::assertSame(['author', 'title', 'year'], $storage->getQueryFields());
        self::assertSame(['author', 'year'], $storage->getIndexFields());
        self::assertSame([], $storage->reindexer()->pendingFields());
        self::assertSame(['author' => 5, 'title' => 5, 'year' => 5], $this->valueRows());
        $entry = GenericIndex::loadEntriesFromStorage($this->db(self::V2))['b'];
        self::assertSame('tolkien', $entry['author']);
        self::assertSame(1991, $entry['year']);
    }

    #[Test]
    public function a_request_backfills_pending_fields_on_its_own(): void
    {
        $this->seed();

        $storage = $this->db(self::V2, ['reindex_batch' => 2]);

        self::assertSame(['author', 'year'], $storage->getIndexFields());
        self::assertSame(['author' => 5, 'title' => 5, 'year' => 5], $this->valueRows());
    }

    #[Test]
    public function a_removed_field_loses_its_rows_and_the_others_are_not_rebuilt(): void
    {
        $this->seed();
        $v1Title = $this->flexDb()->connection()->fetchAll("SELECT * FROM {$this->flexDb()->table('values')} WHERE field = 'title' ORDER BY obj_key");

        $without = self::V1;
        $without['search_fields'] = ['title'];
        $storage = $this->db($without, ['reindex_seconds' => 0]);

        self::assertSame(['title'], $storage->getQueryFields());
        self::assertFalse($storage->reindexer()->isPending());
        self::assertSame(0, $storage->reindexer()->progress()['done'], 'Nothing was rewritten');
        self::assertSame(['title' => 5], $this->valueRows());
        self::assertSame($v1Title, $this->flexDb()->connection()->fetchAll("SELECT * FROM {$this->flexDb()->table('values')} WHERE field = 'title' ORDER BY obj_key"));
    }

    #[Test]
    public function a_field_that_becomes_a_toggle_is_rebuilt(): void
    {
        $this->db(['fields' => ['flag' => ['type' => 'text']], 'list_fields' => ['flag']])->replaceRows(['a' => ['flag' => 'yes']]);
        $db = $this->flexDb();
        self::assertNull($db->connection()->fetchValue("SELECT val_b FROM {$db->table('values')} WHERE field = 'flag'"));

        $storage = $this->db(['fields' => ['flag' => ['type' => 'toggle']], 'list_fields' => ['flag']], ['reindex_seconds' => 0]);
        self::assertSame([], $storage->getQueryFields());

        $storage->reindex();
        self::assertSame(['flag'], $storage->getQueryFields());
        self::assertSame(1, (int)$db->connection()->fetchValue("SELECT val_b FROM {$db->table('values')} WHERE field = 'flag'"));
    }

    #[Test]
    public function a_crash_mid_backfill_resumes_after_the_last_batch_and_ends_as_a_fresh_write_would(): void
    {
        $this->seed();

        $storage = $this->db(self::V2, ['reindex_seconds' => 0, 'reindex_batch' => 2]);
        try {
            $storage->reindex(false, static function (int $done): void {
                throw new \RuntimeException("crash after {$done}");
            });
            self::fail('The crash must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('crash after 2', $e->getMessage());
        }

        // The first batch is committed with its cursor; the fields are still pending.
        $next = $this->db(self::V2, ['reindex_seconds' => 0, 'reindex_batch' => 2]);
        self::assertSame(['done' => 2, 'cursor' => 'b'], $next->reindexer()->progress());
        self::assertSame([], $next->getIndexFields());
        self::assertSame(['author' => 2, 'title' => 5, 'year' => 2], $this->valueRows());

        $batches = [];
        self::assertTrue($next->reindex(false, static function (int $done, ?string $cursor) use (&$batches): void {
            $batches[] = [$done, $cursor];
        }));
        // It went on after `b`, not from the start.
        self::assertSame([[4, 'd']], $batches);
        self::assertSame(['author', 'year'], $next->getIndexFields());
        $resumed = $this->snapshot();

        // The same objects written with V2 from the start.
        $this->db = null;
        $rows = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $key) {
            $rows[$key] = ['title' => "Book {$key}", 'notes' => "Notes {$key}", 'year' => 1990 + $i, 'author' => $i % 2 ? 'tolkien' : 'herbert'];
        }
        $this->db(self::V2)->replaceRows($rows);

        self::assertSame($this->snapshot(), $resumed);
    }

    #[Test]
    public function writes_during_a_backfill_already_write_the_new_fields(): void
    {
        $this->seed();

        $storage = $this->db(self::V2, ['reindex_seconds' => 0]);
        $storage->replaceRows(['f' => ['title' => 'New', 'year' => 2001, 'author' => 'tolkien']]);

        $db = $this->flexDb();
        self::assertSame(2001.0, (float)$db->connection()->fetchValue("SELECT val_n FROM {$db->table('values')} WHERE obj_key = 'f' AND field = 'year'"));
        self::assertSame([], $storage->getIndexFields(), 'Still not an index field: the older objects are not done');
    }

    #[Test]
    public function an_unchanged_blueprint_does_nothing(): void
    {
        $this->seed();
        $storage = $this->db(self::V1, ['reindex_seconds' => 0]);

        self::assertFalse($storage->reindexer()->isPending());
        self::assertSame([], $storage->reindexer()->pendingFields());
        self::assertSame(['notes', 'title'], $storage->getQueryFields());
    }

    #[Test]
    public function a_full_reindex_rewrites_every_object_and_keeps_ready_fields_usable(): void
    {
        $this->seed();
        $storage = $this->db(self::V1, ['reindex_seconds' => 0, 'reindex_batch' => 2]);

        $seen = [];
        self::assertTrue($storage->reindex(true, function () use (&$seen): void {
            $seen[] = $this->db(self::V1, ['reindex_seconds' => 0])->getQueryFields();
        }));

        self::assertSame([['notes', 'title'], ['notes', 'title']], $seen);
        self::assertSame(['done' => 5, 'cursor' => null], $storage->reindexer()->progress());
        self::assertFalse($storage->reindexer()->isPending());
    }

    #[Test]
    public function a_backfill_another_process_took_over_ends_as_one_backfill_would(): void
    {
        $this->seed();
        $storage = $this->db(self::V2, ['reindex_seconds' => 0, 'reindex_batch' => 2]);
        $db = $this->flexDb();
        $lease = $storage->reindexer()->leaseName();

        $batches = 0;
        $finished = $storage->reindex(false, function () use (&$batches, $db, $lease): void {
            if ($batches++ === 0) {
                // The lease ran out during the first batch, and another process took it and did the rest.
                $db->connection()->execute("UPDATE {$db->tables()->locks} SET expires_at = 0 WHERE name = ?", [$lease]);
                self::assertTrue($this->db(self::V2, ['reindex_seconds' => 0, 'reindex_batch' => 2])->reindex());
            }
        });

        self::assertTrue($finished);
        self::assertSame(1, $batches, 'The first process finds the work done');
        self::assertSame([], $storage->reindexer()->pendingFields());
        self::assertSame(['author' => 5, 'title' => 5, 'year' => 5], $this->valueRows());
    }

    #[Test]
    public function a_batch_of_a_process_with_an_older_blueprint_writes_nothing(): void
    {
        $this->seed();
        $old = $this->db(self::V2, ['reindex_seconds' => 0, 'reindex_batch' => 2]);
        $old->reindexer()->sync();

        // Another process with a newer blueprint gets there first.
        $this->db(self::V1, ['reindex_seconds' => 0])->reindexer()->sync();
        $state = $this->flexDb()->kv()->get($old->reindexer()->stateKey());

        self::assertFalse($old->reindexer()->runFor(null));
        self::assertSame($state, $this->flexDb()->kv()->get($old->reindexer()->stateKey()), 'The newer state is left as it was');
    }

    #[Test]
    public function another_process_holding_the_lease_makes_a_request_skip_the_backfill(): void
    {
        $this->seed();
        $holder = $this->db(self::V2, ['reindex_seconds' => 0]);
        $holder->getQueryFields();
        $lease = new \Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Lease($this->flexDb()->connection(), $this->flexDb()->tables(), $this->flexDb()->options());
        self::assertTrue($lease->acquire($holder->reindexer()->leaseName(), 60));

        $request = $this->db(self::V2);
        self::assertSame([], $request->getIndexFields());
        self::assertFalse($request->reindex());

        $lease->release($holder->reindexer()->leaseName());
        self::assertTrue($request->reindex());
        self::assertSame(['author', 'year'], $request->getIndexFields());
    }

    #[Test]
    public function the_state_key_and_lease_name_fit_the_kit_limits_for_the_longest_type(): void
    {
        $storage = $this->storage('database', [], str_repeat('t', 64));
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        self::assertLessThanOrEqual(64, strlen($storage->reindexer()->stateKey()));
        self::assertLessThanOrEqual(64, strlen($storage->reindexer()->leaseName()));
        $storage->replaceRows(['k' => ['x' => 1]]);
        self::assertTrue($storage->hasKey('k'));
    }
}
