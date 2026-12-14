<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Migration;

use Grav\Framework\Flex\FlexIndex;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\FlexObjects\Migration\MigrationRefused;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Migration\MigrationTargets;
use Grav\Plugin\FlexObjects\Migration\RowHash;
use Grav\Plugin\FlexObjects\Migration\StorageMigration;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Tests\Unit\Storage\StorageTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../Storage/StorageTestCase.php';

/**
 * `migrate-storage` on SQLite: round trips between SimpleStorage, database and FolderStorage with the data hashes equal at every step, media and times kept, a stop in the middle and a rerun, verify catching a changed row, media file or index value, the refusals, and the lock.
 */
#[CoversClass(StorageMigration::class)]
#[CoversClass(MigrationState::class)]
#[CoversClass(RowHash::class)]
class MigrateStorageTest extends StorageTestCase
{
    private const TYPE = 'things';
    private const OPTIONS = [
        'fields' => [
            'name' => ['type' => 'text', 'multiple' => false],
            'price' => ['type' => 'number', 'multiple' => false],
            'tags' => ['type' => 'selectize', 'multiple' => false],
        ],
        'list_fields' => ['name'],
        'search_fields' => ['name'],
        'index_fields' => ['name'],
    ];

    private function state(): MigrationState
    {
        return new MigrationState($this->root . '/migrate', self::TYPE);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fixture(int $count = 10): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $key = sprintf('thing-%02d', $i);
            $rows[$key] = [
                'name' => "Thing {$i}",
                'price' => $i % 2 ? $i * 3 : $i * 1.5,
                'published' => $i % 3 !== 0,
                'tags' => ['a', "t{$i}"],
                'nested' => ['zeta' => 1, 'alpha' => ['x' => null, 'y' => 'é/ü "q"']],
                'empty' => [],
                'note' => $i === 4 ? null : "note {$i}",
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string> key => row hash
     */
    private function hashes(FlexStorageInterface $storage): array
    {
        $list = [];
        foreach ($storage->readRows(array_fill_keys(array_map('strval', array_keys($storage->getExistingKeys())), null)) as $key => $row) {
            $list[(string)$key] = RowHash::of($row);
        }
        ksort($list);

        return $list;
    }

    private function database(array $extra = []): DatabaseStorage
    {
        $storage = $this->storage('database', self::OPTIONS + $extra);
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        return $storage;
    }

    private function migration(FlexStorageInterface $from, FlexStorageInterface $to, array $options = []): StorageMigration
    {
        return new StorageMigration(self::TYPE, $from, $to, $this->state(), $options + ['batch' => 3]);
    }

    private function folder(string $name = 'folder'): FolderStorage
    {
        return new FolderStorage(['folder' => "{$this->relative}/{$name}/" . self::TYPE]);
    }

    private function simple(string $name = 'simple'): SimpleStorage
    {
        return new SimpleStorage(['folder' => "{$this->relative}/{$name}/" . self::TYPE . '.json']);
    }

    #[Test]
    public function data_hashes_are_the_same_at_every_step_of_a_round_trip(): void
    {
        $a = $this->simple('a');
        $a->replaceRows($this->fixture());
        $expected = $this->hashes($a);
        self::assertCount(10, $expected);

        $db = $this->database();
        $result = $this->migration($a, $db)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame('database', $result['direction']);
        self::assertSame($expected, $this->hashes($this->database()));

        $b = $this->folder('b');
        $result = $this->migration($this->database(), $b)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame('files', $result['direction']);
        self::assertSame($expected, $this->hashes($this->folder('b')));

        $c = $this->simple('c');
        $result = $this->migration($this->folder('b'), $c)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame($expected, $this->hashes($this->simple('c')));

        // The source is never touched.
        self::assertSame($expected, $this->hashes($this->simple('a')));
        self::assertNull($this->state()->readLock(), 'The lock is released');
        self::assertSame('done', $this->state()->readProgress()['status']);
    }

    #[Test]
    public function the_translation_overlay_goes_along_both_ways(): void
    {
        $rows = $this->fixture(4);
        $rows['thing-01'][FlexTranslateConfig::KEY] = ['fr' => ['name' => 'Chose 1'], 'de' => ['name' => 'Ding 1']];
        $rows['thing-03'][FlexTranslateConfig::KEY] = ['fr' => ['name' => 'Chose 3', 'note' => 'remarque']];
        $translate = FlexTranslateConfig::create(['name', 'note'], 'en', ['en', 'fr', 'de']);

        $a = $this->folder('a');
        $a->replaceRows($rows);
        $expected = $this->hashes($a);

        $db = $this->database();
        $db->setTranslateConfig($translate);
        $result = $this->migration($a, $db)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame($expected, $this->hashes($this->database()));
        self::assertSame(['fr' => ['name' => 'Chose 1'], 'de' => ['name' => 'Ding 1']], $this->database()->readRows(['thing-01' => null])['thing-01'][FlexTranslateConfig::KEY]);

        // The moved rows have their French values for queries.
        $french = $this->database();
        $french->setTranslateConfig($translate);
        $french->setQueryLanguage('fr');
        $found = $french->query(new \Grav\Framework\Flex\FlexStorageQuery(conditions: [['field' => 'name', 'op' => 'in', 'value' => ['Chose 1', 'Chose 3', 'Thing 2']]]));
        self::assertNotNull($found, (string)$french->getQueryRefusal());
        self::assertSame(['thing-01', 'thing-02', 'thing-03'], $found->keys);

        $b = $this->folder('b');
        $result = $this->migration($this->database(), $b)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame($expected, $this->hashes($this->folder('b')));
        self::assertSame(['fr' => ['name' => 'Chose 3', 'note' => 'remarque']], $this->folder('b')->readRows(['thing-03' => null])['thing-03'][FlexTranslateConfig::KEY]);
    }

    #[Test]
    public function a_float_and_the_same_number_written_as_an_integer_are_the_same_row(): void
    {
        $db = $this->database();
        $db->replaceRows(['x' => ['price' => 12.0, 'list' => [1.0, 2.5], 'name' => 'X']]);

        $file = $this->simple('f');
        $result = $this->migration($db, $file)->run();

        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame(12, $file->readRows(['x' => null])['x']['price'], 'The JSON file writes 12');
        self::assertSame(12.0, $db->readRows(['x' => null])['x']['price'], 'The database keeps 12.0');
        self::assertSame(RowHash::of(['b' => 1, 'a' => ['z' => 12.0]]), RowHash::of(['a' => ['z' => 12], 'b' => 1]), 'Key order and float form do not matter');
        self::assertNotSame(RowHash::of(['a' => '12']), RowHash::of(['a' => 12]), 'A string is not a number');
        self::assertNotSame(RowHash::of(['a' => true]), RowHash::of(['a' => 1]), 'A boolean is not a number');
        self::assertNotSame(RowHash::of(['a' => [1, 2]]), RowHash::of(['a' => [2, 1]]), 'A list keeps its order');
    }

    #[Test]
    public function created_and_updated_times_are_kept_going_into_the_database_and_out_of_it(): void
    {
        $folder = $this->folder();
        $folder->replaceRows($this->fixture(3));
        touch(GRAV_ROOT . '/' . $folder->getPathFromKey('thing-02'), 1700000000);

        $db = $this->database();
        self::assertTrue($this->migration($folder, $db)->run()['ok']);

        $meta = $db->getMetaData(['thing-02'])['thing-02'];
        self::assertSame(1700000000, $meta['storage_timestamp']);
        $row = $this->flexDb()->connection()->fetchRow("SELECT created_at, updated_at FROM {$db->objectsTable()} WHERE type = ? AND obj_key = ?", [self::TYPE, 'thing-02']);
        self::assertSame(1700000000, (int)$row['updated_at']);
        self::assertSame(1700000000, (int)$row['created_at'], 'A source with no creation time uses the update time');

        // A database row with its own creation time keeps both going out.
        $this->flexDb()->connection()->execute("UPDATE {$db->objectsTable()} SET created_at = ? WHERE type = ? AND obj_key = ?", [1600000000, self::TYPE, 'thing-02']);
        $out = $this->folder('out');
        self::assertTrue($this->migration($this->database(), $out)->run()['ok']);
        self::assertSame(1700000000, (int)filemtime(GRAV_ROOT . '/' . $out->getPathFromKey('thing-02')));

        // And back in again: the creation time came with the row.
        $again = $this->database();
        $this->flexDb()->connection()->execute("DELETE FROM {$db->objectsTable()}");
        $this->flexDb()->connection()->execute("DELETE FROM {$db->valuesTable()}");
        self::assertTrue($this->migration($this->folder('out'), $again, ['restart' => true])->run()['ok']);
        self::assertSame(1700000000, $again->getMetaData(['thing-02'])['thing-02']['storage_timestamp']);
    }

    #[Test]
    public function media_goes_along_and_the_data_file_is_not_media(): void
    {
        $folder = $this->folder();
        $folder->replaceRows($this->fixture(4));
        $path = GRAV_ROOT . '/' . $folder->getMediaPath('thing-02');
        mkdir($path . '/sub', 0775, true);
        file_put_contents($path . '/photo.jpg', 'JPEGDATA');
        file_put_contents($path . '/sub/doc.pdf', 'PDFDATA');

        $db = $this->database();
        $plan = $this->migration($folder, $db)->plan();
        self::assertSame([], $plan['refusals']);
        self::assertSame(1, $plan['media_objects']);
        self::assertSame(2, $plan['media_files']);
        self::assertSame(strlen('JPEGDATA') + strlen('PDFDATA'), $plan['media_bytes']);
        self::assertFalse(is_dir($this->root . '/migrate'), 'A dry run writes nothing');

        $result = $this->migration($folder, $db)->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame(2, $result['media_files']);

        $dbMedia = $this->root . '/data/media/' . self::TYPE . '/thing-02';
        self::assertSame('JPEGDATA', file_get_contents($dbMedia . '/photo.jpg'));
        self::assertSame('PDFDATA', file_get_contents($dbMedia . '/sub/doc.pdf'));
        self::assertFileDoesNotExist($dbMedia . '/item.json', 'The data file is not media');
        self::assertFileExists($path . '/photo.jpg', 'The source keeps its files');

        // Back out into another folder storage.
        $out = $this->folder('out');
        $back = $this->migration($this->database(), $out)->run();
        self::assertTrue($back['ok'], json_encode($back['verify']));
        $outPath = GRAV_ROOT . '/' . $out->getMediaPath('thing-02');
        self::assertSame('JPEGDATA', file_get_contents($outPath . '/photo.jpg'));
        self::assertSame('PDFDATA', file_get_contents($outPath . '/sub/doc.pdf'));
        self::assertFileExists($outPath . '/item.json');
    }

    #[Test]
    public function a_stale_index_file_of_a_file_target_is_removed(): void
    {
        $db = $this->database();
        $db->replaceRows($this->fixture(3));

        $index = 'user-data://flex/indexes/' . self::TYPE . '.json';
        $file = $this->root . '/data/flex/indexes/' . self::TYPE . '.json';
        mkdir(dirname($file), 0775, true);
        file_put_contents($file, '{"version":1,"index":{"thing-01":{"storage_key":"thing-01","storage_timestamp":5}}}');

        $folder = new FolderStorage(['folder' => "{$this->relative}/out/" . self::TYPE, 'indexed' => true, 'index_file' => $index, 'index_fields' => ['name']]);
        self::assertTrue($this->migration($db, $folder)->run()['ok']);

        self::assertFileDoesNotExist($file, 'The index is a cache; it is rebuilt on the next load');
    }

    #[Test]
    public function a_stop_after_a_batch_and_a_rerun_give_the_same_result(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture());
        $expected = $this->hashes($source);

        $stopped = false;
        try {
            $this->migration($this->simple(), $this->database())
                ->afterBatch(static function (int $batch, string $last): void {
                    if ($batch === 2) {
                        throw new \RuntimeException('simulated crash after ' . $last);
                    }
                })
                ->run();
        } catch (\RuntimeException $e) {
            $stopped = true;
            self::assertSame('simulated crash after thing-06', $e->getMessage());
        }
        self::assertTrue($stopped);

        // The crash left the lock and the progress, and six objects in the target.
        self::assertNotNull($this->state()->readLock(), 'A stopped run leaves the type read-only');
        $progress = $this->state()->readProgress();
        self::assertSame('copying', $progress['status']);
        self::assertSame('thing-06', $progress['last_key']);
        self::assertSame(6, $progress['copied']);
        self::assertCount(6, $this->database()->getExistingKeys());
        self::assertSame($expected, $this->hashes($this->simple()), 'The source is intact');

        $plan = $this->migration($this->simple(), $this->database())->plan();
        self::assertSame('thing-06', $plan['resuming']);

        $result = $this->migration($this->simple(), $this->database())->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame('thing-06', $result['resumed_after']);
        self::assertSame(10, $result['copied']);
        self::assertNotNull($result['took_over'], 'The rerun took over the lock the stopped run left');
        self::assertSame($expected, $this->hashes($this->database()));
        self::assertNull($this->state()->readLock());

        // Running the whole move again changes nothing.
        $once = $this->migration($this->simple(), $this->database())->run();
        self::assertTrue($once['ok']);
        self::assertNull($once['resumed_after'], 'A finished run is not resumed');
        self::assertSame($expected, $this->hashes($this->database()));
    }

    #[Test]
    public function restart_copies_everything_again(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(5));
        try {
            $this->migration($this->simple(), $this->database())->afterBatch(static fn (int $b) => throw new \RuntimeException('stop'))->run();
        } catch (\RuntimeException) {
        }

        $result = $this->migration($this->simple(), $this->database(), ['restart' => true])->run();

        self::assertTrue($result['ok']);
        self::assertNull($result['resumed_after']);
        self::assertSame(5, $result['copied']);
    }

    #[Test]
    public function verify_finds_a_row_that_changed_in_the_target(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(5));
        $db = $this->database();
        self::assertTrue($this->migration($source, $db)->run()['ok']);

        $db->replaceRows(['thing-03' => ['name' => 'Changed'] + $db->readRows(['thing-03' => null])['thing-03']]);
        $db->deleteRows(['thing-04' => null]);

        $verify = $this->migration($this->simple(), $this->database())->verify();

        self::assertFalse($verify['ok']);
        self::assertSame(3, $verify['differences']);
        self::assertSame(['thing-03', 'row differs', 'fields: name'], array_values($verify['shown'][0]));
        self::assertSame(['thing-03', 'index values differ'], [$verify['shown'][1]['key'], $verify['shown'][1]['what']], 'The index value of the changed row no longer matches the source either');
        self::assertSame(['thing-04', 'missing in the target', ''], array_values($verify['shown'][2]));
    }

    #[Test]
    public function a_run_whose_copy_does_not_check_out_keeps_the_lock_and_does_not_switch(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(6));
        $db = $this->database();

        $switched = false;
        $result = $this->migration($this->simple(), $db)
            ->afterBatch(function (int $batch) use ($db): void {
                if ($batch === 1) {
                    $row = $db->readRows(['thing-01' => null])['thing-01'];
                    $row['name'] = 'Tampered';
                    $db->replaceRows(['thing-01' => $row]);
                }
            })
            ->run(function () use (&$switched): void {
                $switched = true;
            });

        self::assertFalse($result['ok']);
        self::assertFalse($switched, 'The switch only runs after a clean verify');
        self::assertSame('thing-01', $result['verify']['shown'][0]['key']);
        self::assertNotNull($this->state()->readLock(), 'The lock stays');
        self::assertSame('failed', $this->state()->readProgress()['status']);
    }

    #[Test]
    public function verify_finds_a_media_file_that_differs(): void
    {
        $folder = $this->folder();
        $folder->replaceRows($this->fixture(2));
        $path = GRAV_ROOT . '/' . $folder->getMediaPath('thing-01');
        file_put_contents($path . '/a.txt', 'one');
        $db = $this->database();
        self::assertTrue($this->migration($folder, $db)->run()['ok']);

        $copy = $this->root . '/data/media/' . self::TYPE . '/thing-01/a.txt';
        file_put_contents($copy, 'two');
        $verify = $this->migration($this->folder(), $this->database())->verify();
        self::assertFalse($verify['ok']);
        self::assertSame(['thing-01', 'media', 'a.txt has other content in the target'], array_values($verify['shown'][0]));

        // --quick looks at sizes only, so the same size passes and another size does not.
        self::assertTrue($this->migration($this->folder(), $this->database(), ['quick' => true])->verify()['ok']);
        file_put_contents($copy, 'longer');
        self::assertFalse($this->migration($this->folder(), $this->database(), ['quick' => true])->verify()['ok']);

        unlink($copy);
        $missing = $this->migration($this->folder(), $this->database())->verify();
        self::assertSame('a.txt is missing in the target', $missing['shown'][0]['detail']);
    }

    #[Test]
    public function verify_finds_a_wrong_index_value(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(3));
        $db = $this->database();
        self::assertTrue($this->migration($source, $db)->run()['ok']);
        self::assertSame(['name' => 'Thing 2'], array_intersect_key($db->getMetaData(['thing-02'])['thing-02'], ['name' => 1]));

        $this->flexDb()->connection()->execute("UPDATE {$db->objectsTable()} SET index_json = ? WHERE type = ? AND obj_key = ?", ['{"name":"Stale"}', self::TYPE, 'thing-02']);

        $verify = $this->migration($this->simple(), $this->database())->verify();
        self::assertFalse($verify['ok']);
        self::assertSame(['thing-02', 'index values differ'], [$verify['shown'][0]['key'], $verify['shown'][0]['what']]);
    }

    #[Test]
    public function keys_the_database_cant_take_are_listed_up_front_and_nothing_is_written(): void
    {
        $rows = $this->fixture(2);
        $rows['a/b'] = ['name' => 'slash'];
        $rows['..'] = ['name' => 'dots'];
        $rows['.hidden'] = ['name' => 'hidden'];
        $rows[str_repeat('k', 192)] = ['name' => 'long'];
        $rows['ok-key'] = ['name' => 'fine'];
        $source = $this->simple();
        $source->replaceRows($rows);

        $migration = $this->migration($this->simple(), $this->database());
        $plan = $migration->plan();

        self::assertSame(['..', '.hidden', 'a/b', str_repeat('k', 192)], array_keys($plan['bad_keys']));
        self::assertStringContainsString('character that can\'t be in a folder name', $plan['bad_keys']['a/b']);
        self::assertStringContainsString('contains ..', $plan['bad_keys']['..']);
        self::assertStringContainsString('starts with a dot', $plan['bad_keys']['.hidden']);
        self::assertStringContainsString('192 bytes, at most 191', $plan['bad_keys'][str_repeat('k', 192)]);
        self::assertNotEmpty($plan['refusals']);

        try {
            $migration->run();
            self::fail('A migration with keys the target can\'t take must be refused');
        } catch (MigrationRefused $e) {
            self::assertStringContainsString('4 key(s) can\'t be stored', $e->getMessage());
        }
        self::assertSame([], $this->database()->getExistingKeys(), 'Nothing was copied');
        self::assertNull($this->state()->readLock(), 'No lock was taken');
        self::assertNull($this->state()->readProgress());
    }

    #[Test]
    public function a_target_that_holds_other_rows_is_refused_unless_prune(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(4));
        $db = $this->database();
        $db->replaceRows([
            'thing-01' => ['name' => 'Someone else\'s thing 1'],
            'stranger' => ['name' => 'Not in the source'],
        ]);

        $plan = $this->migration($source, $db)->plan();
        self::assertSame(['stranger'], $plan['target_extra']);
        self::assertSame(1, $plan['target_differs']);
        self::assertStringContainsString('--prune', $plan['refusals'][0]);
        $this->expectRefusal(fn () => $this->migration($this->simple(), $this->database())->run());
        self::assertSame('Someone else\'s thing 1', $this->database()->readRows(['thing-01' => null])['thing-01']['name'], 'Refused: nothing was replaced');

        $result = $this->migration($this->simple(), $this->database(), ['prune' => true])->run();
        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame(1, $result['verify']['pruned']);
        self::assertSame($this->hashes($this->simple()), $this->hashes($this->database()));
        self::assertFalse($this->database()->hasKey('stranger'));
    }

    #[Test]
    public function rows_of_an_earlier_unfinished_run_of_the_same_move_are_replaced_without_prune(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(4));
        try {
            $this->migration($source, $this->database())
                ->afterBatch(static function (): void {
                    throw new \RuntimeException('simulated crash');
                })
                ->run();
            self::fail('The run should have stopped');
        } catch (\RuntimeException) {
        }
        // The stopped run copied thing-01..03; it never finished, so those rows are still its own.
        self::assertSame('copying', $this->state()->readProgress()['status']);

        // The source changes (thing-01 edited, thing-02 deleted, thing-05 added) and the move is run again from the start.
        $rows = $this->fixture(5);
        unset($rows['thing-02']);
        $rows['thing-01']['name'] = 'Edited';
        $again = $this->simple();
        $again->replaceRows($rows);
        $again->deleteRows(['thing-02' => null]);

        $result = $this->migration($this->simple(), $this->database(), ['restart' => true])->run();

        self::assertTrue($result['ok'], json_encode($result['verify']));
        self::assertSame(1, $result['verify']['pruned']);
        self::assertSame($this->hashes($this->simple()), $this->hashes($this->database()));
    }

    #[Test]
    public function a_finished_move_gives_no_right_to_replace_or_remove_target_rows_later(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(4));
        self::assertTrue($this->migration($source, $this->database())->run()['ok']);
        self::assertSame('done', $this->state()->readProgress()['status']);

        // Later, the database gets a row of its own and a changed row; then the same move is run again by mistake.
        $this->database()->replaceRows(['thing-01' => ['name' => 'Edited in the database'], 'thing-99' => ['name' => 'Only in the database']]);

        $plan = $this->migration($this->simple(), $this->database())->plan();
        self::assertSame(['thing-99'], $plan['target_extra']);
        self::assertSame(1, $plan['target_differs']);
        $this->expectRefusal(fn () => $this->migration($this->simple(), $this->database())->run(), '--prune');
        self::assertSame('Edited in the database', $this->database()->readRows(['thing-01' => null])['thing-01']['name']);
        self::assertTrue($this->database()->hasKey('thing-99'));
        self::assertNull($this->state()->readLock(), 'The refused run let go of the lock it took');

        // A plain verify (what `run` does after the copy) doesn't prune either.
        $verify = $this->migration($this->simple(), $this->database())->verify();
        self::assertSame(0, $verify['pruned']);
        self::assertTrue($this->database()->hasKey('thing-99'));
    }

    #[Test]
    public function the_source_is_read_only_after_the_type_is_frozen(): void
    {
        $state = $this->state();
        $source = new class (['folder' => "{$this->relative}/simple/" . self::TYPE . '.json']) extends SimpleStorage {
            /** @var list<bool> */
            public array $frozenOnRead = [];
            public ?MigrationState $state = null;

            public function getExistingKeys(): array
            {
                $this->frozenOnRead[] = $this->state?->readLock() !== null;

                return parent::getExistingKeys();
            }

            public function readRows(array $rows, ?array &$fetched = null): array
            {
                $this->frozenOnRead[] = $this->state?->readLock() !== null;

                return parent::readRows($rows, $fetched);
            }
        };
        $source->replaceRows($this->fixture(4));
        $source->state = $state;
        $source->frozenOnRead = [];

        self::assertTrue($this->migration($source, $this->database())->run()['ok']);

        self::assertNotSame([], $source->frozenOnRead);
        self::assertNotContains(false, $source->frozenOnRead, 'Every read of the source happened under the lock');
    }

    #[Test]
    public function any_media_reads_the_media_folder_and_not_the_objects(): void
    {
        $db = $this->database();
        $db->replaceRows($this->fixture(3));
        self::assertFalse(MigrationTargets::anyMedia($db), 'No media folder at all');

        $folder = (string) $db->getMediaPath('thing-02');
        mkdir($folder, 0775, true);
        self::assertFalse(MigrationTargets::anyMedia($db), 'An empty folder is no media');

        file_put_contents($folder . '/photo.jpg', 'x');
        self::assertTrue(MigrationTargets::anyMedia($db));
    }

    #[Test]
    public function media_for_a_target_without_a_media_folder_is_refused(): void
    {
        $folder = $this->folder();
        $folder->replaceRows($this->fixture(2));
        file_put_contents(GRAV_ROOT . '/' . $folder->getMediaPath('thing-01') . '/photo.jpg', 'x');

        $this->expectRefusal(fn () => $this->migration($folder, $this->simple('one-file'))->run(), 'no media folder');
    }

    #[Test]
    public function a_lock_held_by_a_running_process_refuses_and_unlock_clears_it(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(2));
        $state = $this->state();
        mkdir($this->root . '/migrate', 0775, true);
        file_put_contents($state->lockPath(), json_encode(['type' => self::TYPE, 'direction' => 'database', 'pid' => posix_getppid(), 'host' => gethostname(), 'started_at' => '2026-12-10T01:00:00+00:00']));

        self::assertStringContainsString('holds the lock', $this->migration($source, $this->database())->plan()['refusals'][0]);
        $this->expectRefusal(fn () => $this->migration($this->simple(), $this->database())->run(), 'holds the lock');
        self::assertSame([], $this->database()->getExistingKeys());

        $removed = $state->forceUnlock();
        self::assertSame('2026-12-10T01:00:00+00:00', $removed['started_at']);
        self::assertNull($state->readLock());
        self::assertNull($state->forceUnlock());
        self::assertTrue($this->migration($this->simple(), $this->database())->run()['ok']);
    }

    #[Test]
    public function a_lock_of_a_process_that_is_gone_is_taken_over(): void
    {
        $source = $this->simple();
        $source->replaceRows($this->fixture(2));
        $dead = 4000000;
        while (posix_kill($dead, 0) || posix_get_last_error() === 1) {
            $dead++;
        }
        mkdir($this->root . '/migrate', 0775, true);
        file_put_contents($this->state()->lockPath(), json_encode(['type' => self::TYPE, 'direction' => 'database', 'pid' => $dead, 'host' => gethostname(), 'started_at' => 'yesterday']));

        self::assertTrue(MigrationState::isStale(['pid' => $dead, 'host' => gethostname()]));
        self::assertFalse(MigrationState::isStale(['pid' => $dead, 'host' => 'some-other-host']));
        self::assertFalse(MigrationState::isStale(['pid' => posix_getppid(), 'host' => gethostname()]));

        $result = $this->migration($source, $this->database())->run();

        self::assertTrue($result['ok']);
        self::assertSame('yesterday', $result['took_over']['started_at']);
    }

    #[Test]
    public function the_lock_freezes_writes_to_its_type_only(): void
    {
        MigrationState::assertWritable(self::TYPE);

        $state = MigrationState::forType(self::TYPE);
        $state->acquire('database');

        $this->expectException(\Grav\Plugin\FlexObjects\Migration\StorageMigratingException::class);
        try {
            MigrationState::assertWritable(self::TYPE);
        } finally {
            // Other types stay writable.
            MigrationState::assertWritable('books');
            self::assertNotNull(MigrationState::frozen(self::TYPE));
            self::assertNull(MigrationState::frozen('books'));
            self::assertNull(MigrationState::frozen('../etc'), 'A name that is not a type has no lock');
            $state->release();
            self::assertNull(MigrationState::frozen(self::TYPE));
        }
    }

    #[Test]
    public function the_plugin_refuses_object_saves_and_deletes_while_frozen(): void
    {
        $events = \Grav\Plugin\FlexObjectsPlugin::getSubscribedEvents();
        self::assertSame('onFlexObjectBeforeWrite', $events['onFlexObjectBeforeSave'][0][0]);
        self::assertSame('onFlexObjectBeforeWrite', $events['onFlexObjectBeforeDelete'][0][0]);

        $plugin = (new \ReflectionClass(\Grav\Plugin\FlexObjectsPlugin::class))->newInstanceWithoutConstructor();
        $directory = $this->createMock(\Grav\Framework\Flex\FlexDirectory::class);
        $directory->method('getFlexType')->willReturn(self::TYPE);
        $event = new \RocketTheme\Toolbox\Event\Event(['directory' => $directory]);

        $plugin->onFlexObjectBeforeWrite($event);

        $state = MigrationState::forType(self::TYPE);
        $state->acquire('files');
        try {
            $plugin->onFlexObjectBeforeWrite($event);
            self::fail('A save of a frozen type must throw');
        } catch (\Grav\Plugin\FlexObjects\Migration\StorageMigratingException $e) {
            self::assertSame(503, $e->getCode());
            self::assertStringContainsString('being moved', $e->getMessage());
        } finally {
            $state->release();
        }
    }

    #[Test]
    public function an_unreadable_row_is_listed_and_refused(): void
    {
        $folder = $this->folder();
        $folder->replaceRows($this->fixture(3));
        file_put_contents(GRAV_ROOT . '/' . $folder->getPathFromKey('thing-02'), '[1,2]');

        $plan = $this->migration($this->folder(), $this->database())->plan();

        self::assertSame(['thing-02'], array_keys($plan['bad_rows']));
        self::assertStringContainsString('Broken object file', $plan['bad_rows']['thing-02']);
        self::assertNotEmpty($plan['refusals']);
    }

    private function expectRefusal(\Closure $run, string $contains = ''): void
    {
        try {
            $run();
        } catch (MigrationRefused $e) {
            self::assertStringContainsString($contains, $e->getMessage());

            return;
        }
        self::fail('The migration should have been refused');
    }
}
