<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Migration;

use Grav\Common\Grav;
use Grav\Plugin\Console\MigrateStorageCommand;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Migration\MigrationRefused;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Tests\Unit\Storage\StorageTestCase;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;

require_once __DIR__ . '/../Storage/StorageTestCase.php';
require_once __DIR__ . '/../../../cli/MigrateStorageCommand.php';

/**
 * `migrate-storage --dry-run` writes nothing to the database: no SQLite file, no table, no schema step, no state row.
 * It says what a run would do to the schema first instead.
 */
#[CoversClass(FlexDb::class)]
#[CoversClass(DatabaseStorage::class)]
#[CoversClass(MigrateStorageCommand::class)]
class DryRunTest extends StorageTestCase
{
    private const OPTIONS = [
        'fields' => ['name' => ['type' => 'text', 'multiple' => false]],
        'list_fields' => ['name'],
        'search_fields' => ['name'],
        'index_fields' => ['name'],
    ];

    #[Test]
    public function inspecting_a_sqlite_database_that_is_not_there_creates_nothing(): void
    {
        $path = $this->root . '/db/flex.sqlite';
        $db = new FlexDb(['sqlite' => ['path' => $path]]);

        self::assertSame(['exists' => false, 'pending' => null, 'ready' => false, 'would_apply' => true], $db->inspect());
        self::assertFalse($db->tablesExist());
        self::assertDirectoryDoesNotExist(dirname($path));
        self::assertFalse((new FlexDb(['sqlite' => ['path' => $path], 'auto_migrate' => 'manual']))->inspect()['would_apply']);

        // An empty file: no tracking table yet, every step pending, and no table is made.
        mkdir(dirname($path), 0775, true);
        touch($path);
        $state = $db->inspect();
        self::assertTrue($state['exists']);
        self::assertNull($state['pending']);
        self::assertFalse($state['ready']);
        self::assertSame([], (new \PDO('sqlite:' . $path))->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(), 'No tracking table was made');

        $db->migrate();
        self::assertSame(['exists' => true, 'pending' => 0, 'ready' => true, 'would_apply' => true], (new FlexDb(['sqlite' => ['path' => $path]]))->inspect());
    }

    #[Test]
    public function the_dry_run_check_reports_what_a_run_would_do_to_the_schema(): void
    {
        $path = $this->root . '/db/flex.sqlite';

        $notes = $this->inspectDatabase(new FlexDb(['sqlite' => ['path' => $path]]));
        self::assertCount(1, $notes);
        self::assertStringContainsString('does not exist yet: a run creates it and its tables first', $notes[0]);
        self::assertFileDoesNotExist($path);

        try {
            $this->inspectDatabase(new FlexDb(['sqlite' => ['path' => $path], 'auto_migrate' => 'manual']));
            self::fail('A run would be refused');
        } catch (MigrationRefused $e) {
            self::assertStringContainsString('db migrate', $e->reasons()[0]);
        }
        self::assertFileDoesNotExist($path);

        $db = new FlexDb(['sqlite' => ['path' => $path]]);
        $db->migrate();
        self::assertSame([], $this->inspectDatabase(new FlexDb(['sqlite' => ['path' => $path]])));
    }

    #[Test]
    public function a_read_only_database_storage_writes_no_state_rows_and_has_no_keys_without_tables(): void
    {
        $missing = new FlexDb(['sqlite' => ['path' => $this->root . '/none/flex.sqlite']]);
        $storage = new DatabaseStorage(['type' => 'things', 'db' => $missing] + self::OPTIONS);
        $storage->readOnly();
        self::assertSame([], $storage->getExistingKeys());
        self::assertDirectoryDoesNotExist($this->root . '/none');

        $db = $this->flexDb();
        $kv = $db->tables()->kv;
        $count = static fn (): int => (int) $db->connection()->fetchAll("SELECT COUNT(*) AS n FROM {$kv}")[0]['n'];
        $before = $count();

        $reader = new DatabaseStorage(['type' => 'things', 'db' => $db] + self::OPTIONS);
        $reader->readOnly();
        self::assertSame([], $reader->getExistingKeys());
        self::assertSame(['a' => null], $reader->readRows(['a' => null]));
        self::assertSame($before, $count(), 'A read-only storage keeps no reindex state');

        // A storage that may write keeps its reindex state there.
        (new DatabaseStorage(['type' => 'things', 'db' => $db] + self::OPTIONS))->getExistingKeys();
        self::assertGreaterThan($before, $count());
    }

    /**
     * @return list<string>
     */
    private function inspectDatabase(FlexDb $db): array
    {
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'flex_db' ? $db : null);

        return (new ReflectionMethod(MigrateStorageCommand::class, 'inspectDatabase'))->invoke(new MigrateStorageCommand(), $grav);
    }
}
