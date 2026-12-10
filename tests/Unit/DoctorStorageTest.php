<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Common\Flex\Types\Generic\GenericObject;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Trash\TrashStore;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;

/**
 * The doctor's rules for Phase 3: database storage (type, settings, driver, connection, schema, query values),
 * trash, migration locks and leftovers, and the size note for file directories. None of the findings may print a
 * password or a user name.
 */
#[CoversClass(Doctor::class)]
class DoctorStorageTest extends TestCase
{
    private string $dir;
    /** @var array<string, mixed> Services the Grav container answers for (`flex_trash`, `flex_db`). */
    private array $services = [];
    private Doctor $doctor;
    /** @var array<string, string> Storage types core knew before the test. */
    private array $storageTypes = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-doctor-storage-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0775, true);
        MigrationState::useDirectory($this->dir . '/migrate');

        $locator = $this->createMock(UniformResourceLocator::class);
        $locator->method('isStream')->willReturn(false);

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(fn ($key) => isset($this->services[$key]));
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => match ($key) {
            'locator' => $locator,
            'config' => new Config(['groups' => ['all' => ['access' => ['flex' => true]]]]),
            default => $this->services[$key] ?? null,
        });

        $this->doctor = new Doctor($grav);
        $this->storageTypes = $this->registry();
    }

    protected function tearDown(): void
    {
        $this->setRegistry($this->storageTypes);
        MigrationState::useDirectory(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
        Grav::resetInstance();
    }

    // ----------------------------------------------------------------- alias

    /**
     * Loading a blueprint from an array reads the plugin container's form field types; give it a bare one rather than booting Grav.
     */
    private function bareGrav(): void
    {
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'plugins' ? (object) ['formFieldTypes' => []] : null);
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);
    }

    #[Test]
    public function an_unregistered_storage_type_falls_back_to_file_storage_with_an_error(): void
    {
        $this->bareGrav();
        $this->setRegistry([]);
        $blueprint = ['title' => 'Books', 'storage' => 'database', 'form' => ['fields' => ['title' => ['type' => 'text']]]];
        // The bare Grav has no `user-data://` stream for the fallback path; a site has one.
        set_error_handler(static fn (int $no, string $message): bool => str_contains($message, 'Unable to find the wrapper "user-data"'), E_WARNING);
        try {
            // Core falls back to the default file storage for the short form and the site config alike; the doctor
            // names the type it asked for and what to fix.
            foreach ([[$blueprint, []], [['title' => 'Books', 'form' => $blueprint['form']], ['data' => ['storage' => 'database']]]] as [$source, $site]) {
                $items = $this->doctor->checkBlueprintArray('books', $source, $this->dir . '/books.yaml', $site);
                self::assertSame('error', $items[0]['level']);
                self::assertSame('books asks for storage type `database`, which is not registered, so it uses the default file storage `user-data://flex-objects/books.json`.', $items[0]['message']);
                self::assertStringContainsString('flex-objects plugin 2.0 is enabled', $items[0]['hint']);
            }

            $items = $this->doctor->checkBlueprintArray('books', ['storage' => 'databse'] + $blueprint, $this->dir . '/books.yaml');
            self::assertSame('error', $items[0]['level']);
            self::assertStringContainsString('storage type `databse`', $items[0]['message']);
            self::assertStringContainsString('Fix the name', $items[0]['hint']);

            // An empty type is reported too.
            $items = $this->doctor->checkBlueprintArray('books', ['storage' => ['type' => '']] + $blueprint, $this->dir . '/books.yaml');
            self::assertSame('error', $items[0]['level']);
            self::assertStringContainsString('storage type `""`', $items[0]['message']);
        } finally {
            restore_error_handler();
        }

        $this->setRegistry(['database' => DatabaseStorage::class]);
        self::assertSame([], $this->problems($this->doctor->checkBlueprintArray('books', $blueprint, $this->dir . '/books.yaml')));
    }

    #[Test]
    public function a_site_setting_that_names_another_storage_beats_the_blueprint_without_an_error(): void
    {
        $this->setRegistry(['database' => DatabaseStorage::class]);
        $directory = $this->directory(['data.storage' => $this->dir . '/data/books.json'], blueprint: ['storage' => 'database']);

        self::assertSame([], $this->problems($this->doctor->checkDirectory($directory)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownStorageTypes(): iterable
    {
        yield 'accounts' => ['user-accounts'];
        yield 'groups' => ['user-groups'];
        yield 'pages' => ['pages'];
    }

    #[Test]
    #[DataProvider('ownStorageTypes')]
    public function database_storage_on_accounts_groups_and_pages_is_an_error(string $type): void
    {
        $this->bareGrav();
        $this->setRegistry(['database' => DatabaseStorage::class]);
        $blueprint = ['title' => 'Own', 'storage' => 'database', 'form' => ['fields' => ['title' => ['type' => 'text']]]];

        $items = $this->doctor->checkBlueprintArray($type, $blueprint, $this->dir . "/{$type}.yaml");

        self::assertSame('error', $items[0]['level']);
        self::assertStringContainsString("Flex type \"{$type}\" can't use storage type `database`", $items[0]['message']);
        self::assertStringContainsString('keep their own storage', $items[0]['hint']);
    }

    #[Test]
    public function database_storage_with_an_index_class_that_loads_its_own_entries_is_an_error(): void
    {
        $this->bareGrav();
        $this->setRegistry(['database' => DatabaseStorage::class]);
        $blueprint = ['title' => 'Books', 'storage' => 'database', 'form' => ['fields' => ['title' => ['type' => 'text']]]];

        $items = $this->doctor->checkBlueprintArray('books', $blueprint, $this->dir . '/books.yaml', ['data' => ['index' => OwnEntriesIndex::class]]);

        self::assertSame('error', $items[0]['level']);
        self::assertStringContainsString('its index class ' . OwnEntriesIndex::class . ' loads its entries its own way', $items[0]['message']);
        self::assertStringContainsString('can\'t use a registered storage type', $items[0]['hint']);
    }

    #[Test]
    public function a_flex_type_longer_than_64_characters_is_an_error_on_database_storage(): void
    {
        $long = str_repeat('a', 65);
        $directory = $this->directory(['data.storage' => ['class' => DatabaseStorage::class, 'options' => []]], $long);

        $items = $this->doctor->checkDirectory($directory);

        self::assertSame(["error: The flex type `{$long}` is 65 characters long, and database storage keeps at most 64."], $this->lines($items));

        // 64 is fine.
        $fits = $this->directory(['data.storage' => ['class' => DatabaseStorage::class, 'options' => []]], str_repeat('a', 64), storage: $this->storage(str_repeat('a', 64), $this->readyDb()));
        self::assertSame([], $this->problems($this->doctor->checkDirectory($fits)));
    }

    // ---------------------------------------------------- settings and server

    #[Test]
    public function an_invalid_prefix_is_an_error_with_the_value_named(): void
    {
        $db = new FlexDb(['prefix' => 'Shop-']);

        $items = $this->doctor->checkDirectory($this->databaseDirectory($db));

        self::assertCount(1, $items);
        self::assertSame('error', $items[0]['level']);
        self::assertStringContainsString("database.prefix 'Shop-' is not valid", $items[0]['message']);
        self::assertStringContainsString('ending in an underscore', $items[0]['hint']);
        self::assertFalse($db->isConnected(), 'A bad prefix is reported without connecting');
    }

    #[Test]
    public function a_missing_pdo_driver_is_an_error(): void
    {
        $db = new FlexDb(['type' => 'pgsql'], null, ['sqlite', 'mysql']);

        $items = $this->doctor->checkDirectory($this->databaseDirectory($db));

        self::assertSame(['error: Flex: the PHP PDO driver pdo_pgsql is not installed, which database storage on pgsql needs'], $this->lines($items));
        self::assertStringContainsString('database.type', $items[0]['hint']);
        self::assertFalse($db->isConnected());
    }

    #[Test]
    public function a_failing_connection_is_an_error_that_prints_no_credentials(): void
    {
        $db = new FlexDb(
            ['type' => 'mysql', 'connection' => 'shop', 'mysql' => ['host' => 'db.example', 'dbname' => 'shop', 'username' => 'andy', 'password' => 'hunter2']],
            null,
            ['mysql'],
            static fn (): never => throw new RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'andy'@'10.0.0.5' (using password: hunter2)")
        );

        $items = $this->doctor->checkDirectory($this->databaseDirectory($db));

        self::assertCount(1, $items);
        self::assertSame('error', $items[0]['level']);
        self::assertStringStartsWith("Flex: could not connect to the mysql database at connection 'shop' (mysql): ", $items[0]['message']);
        self::assertStringContainsString("Access denied for user '***'@'10.0.0.5' (using password: ***)", $items[0]['message']);
        foreach ($items as $item) {
            self::assertStringNotContainsString('hunter2', $item['message'] . $item['hint']);
            self::assertStringNotContainsString('andy', $item['message'] . $item['hint']);
        }
    }

    #[Test]
    public function pending_schema_steps_the_policy_will_not_apply_are_an_error_with_the_migrate_hint(): void
    {
        // Manual policy: nothing is applied on a request.
        $db = new FlexDb(['auto_migrate' => 'manual']);
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));

        $items = $this->doctor->checkDirectory($this->databaseDirectory($db));
        self::assertCount(1, $items);
        self::assertSame('error', $items[0]['level']);
        self::assertMatchesRegularExpression('/^The flex-objects database has \d+ pending schema step\(s\), and `auto_migrate: manual` does not apply them on sqlite\.$/', $items[0]['message']);
        self::assertSame('Run `bin/plugin flex-objects db migrate`.', $items[0]['hint']);

        // The default policy lets SQLite set itself up on the first request: not a finding.
        $db = new FlexDb();
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        self::assertSame([], $this->problems($this->doctor->checkDirectory($this->databaseDirectory($db))));

        // ... but a server engine under that policy waits for the command.
        $db = new FlexDb(['type' => 'mysql', 'auto_migrate' => 'sqlite']);
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        $items = $this->doctor->checkDirectory($this->databaseDirectory($db));
        self::assertStringContainsString('`auto_migrate: sqlite` does not apply them on mysql', $items[0]['message']);

        // Once migrated, the same database is clean.
        $db = $this->readyDb();
        self::assertSame([], $this->problems($this->doctor->checkDirectory($this->databaseDirectory($db))));
    }

    #[Test]
    public function database_findings_are_worked_out_once_for_all_directories(): void
    {
        $db = new FlexDb(['auto_migrate' => 'manual']);
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));

        $first = $this->doctor->checkDirectory($this->databaseDirectory($db, 'books'));
        // Migrating in between doesn't change what this doctor already knows about the database.
        $db->migrate();
        $second = $this->doctor->checkDirectory($this->databaseDirectory($db, 'authors'));

        self::assertSame($this->lines($first), $this->lines($second));
    }

    #[Test]
    public function query_values_being_rebuilt_are_a_warning_with_progress(): void
    {
        $db = $this->readyDb();
        $first = $this->storage('books', $db, ['fields' => ['title' => ['type' => 'text', 'multiple' => false]], 'search_fields' => ['title']]);
        $first->replaceRows(['a' => ['title' => 'A'], 'b' => ['title' => 'B'], 'c' => ['title' => 'C']]);

        // The blueprint gained an indexed number; requests don't backfill here (reindex_seconds: 0).
        $second = $this->storage('books', $db, [
            'fields' => ['title' => ['type' => 'text', 'multiple' => false], 'year' => ['type' => 'number', 'multiple' => false]],
            'search_fields' => ['title'],
            'index_fields' => ['year'],
            'reindex_seconds' => 0,
        ]);

        $items = $this->doctor->checkDirectory($this->databaseDirectory($db, 'books', $second));

        self::assertSame(['warning: The query values of books are being rebuilt (fields year; 0 of 3 done). Until then filters and sorts on those fields read every object.'], $this->lines($items));
        self::assertSame('Requests rebuild them a little at a time; `bin/plugin flex-objects db reindex books` finishes the job in one go.', $items[0]['hint']);

        // After the backfill nothing is left to say.
        $second->reindex();
        self::assertSame([], $this->problems($this->doctor->checkDirectory($this->databaseDirectory($db, 'books', $second))));
    }

    #[Test]
    public function ordering_by_a_field_that_is_not_an_index_field_is_a_warning(): void
    {
        $db = $this->readyDb();
        $storage = $this->storage('books', $db, ['fields' => ['year' => ['type' => 'number', 'multiple' => false], 'title' => ['type' => 'text', 'multiple' => false]], 'index_fields' => ['year']]);
        $directory = $this->databaseDirectory($db, 'books', $storage, [
            'data.storage' => ['class' => DatabaseStorage::class, 'options' => ['index_fields' => ['year']]],
            'data.ordering' => ['year' => 'ASC', 'title' => 'ASC', 'storage_timestamp' => 'DESC'],
        ]);

        $items = $this->doctor->checkDirectory($directory);

        self::assertSame(['warning: `data.ordering` sorts by `title`, which is not an index field, so every full index load reads every object.'], $this->lines($items));
        self::assertSame('Add `index: true` to `title`, or remove it from `data.ordering`.', $items[0]['hint']);
    }

    #[Test]
    public function a_custom_object_class_on_database_storage_is_an_uncounted_info_note(): void
    {
        $db = $this->readyDb();
        $directory = $this->databaseDirectory($db, 'books', null, [], 'Acme\\Book');

        $items = $this->doctor->checkDirectory($directory);

        self::assertCount(1, $items);
        self::assertSame('info', $items[0]['level']);
        self::assertStringContainsString('uses its own object class on database storage', $items[0]['message']);
        self::assertSame(['errors' => 0, 'warnings' => 0], Doctor::counts($items));
    }

    // ----------------------------------------------------------------- trash

    #[Test]
    #[DataProvider('ownStorageTypes')]
    public function trash_on_accounts_groups_and_pages_is_an_error(string $type): void
    {
        foreach ([['trash' => true], ['trash' => ['days' => 90]]] as $config) {
            $items = $this->doctor->checkDirectory($this->directory($config, $type));
            self::assertSame(["error: `trash` is set on {$type}, which never has a trash, so deletes there stay permanent."], $this->lines($items));
            self::assertSame("Remove `trash` from the blueprint and from user/config/flex/{$type}.yaml.", $items[0]['hint']);
        }

        // A blueprint-level `trash` counts as well, and `trash: false` doesn't.
        self::assertCount(1, $this->doctor->checkDirectory($this->directory([], $type, blueprint: ['trash' => true])));
        self::assertSame([], $this->doctor->checkDirectory($this->directory(['trash' => false], $type)));
        self::assertSame([], $this->doctor->checkDirectory($this->directory([], $type)));
    }

    #[Test]
    public function trash_on_a_normal_directory_is_fine_and_reports_what_it_holds(): void
    {
        $store = new TrashStore($this->dir . '/trash');
        $this->services['flex_trash'] = new TrashManager($store, static fn (): ?FlexDirectory => null);
        $directory = $this->directory(['trash' => ['days' => 90]]);

        self::assertSame([], $this->doctor->checkDirectory($directory), 'An empty trash says nothing');

        foreach ([1_700_000_000, 1_700_500_000] as $i => $when) {
            $id = sprintf('00000000-0000-4000-8000-%012d', $i + 1);
            $store->begin(['id' => $id, 'type' => 'books', 'key' => "b{$i}", 'deleted_at' => $when, 'batch' => $id, 'row' => []]);
            $store->commit('books', $id);
        }
        $items = $this->doctor->checkDirectory($directory);

        self::assertSame(['info: The trash of books holds 2 entries; the oldest was deleted on ' . date('Y-m-d', 1_700_000_000) . '.'], $this->lines($items));
        self::assertSame('Entries are purged 90 days after the delete. `bin/plugin flex-objects trash list books` shows them.', $items[0]['hint']);
        self::assertSame(['errors' => 0, 'warnings' => 0], Doctor::counts($items));

        // Trash switched off: entries stay until someone purges them. (A manager remembers each type's settings.)
        $this->services['flex_trash'] = new TrashManager($store, static fn (): ?FlexDirectory => null);
        $items = $this->doctor->checkDirectory($this->directory([]));
        self::assertStringContainsString('Trash is off for books now', $items[0]['hint']);

        $this->services['flex_trash'] = new TrashManager($store, static fn (): ?FlexDirectory => null);
        $items = $this->doctor->checkDirectory($this->directory(['trash' => ['days' => 0]]));
        self::assertStringStartsWith('Entries stay until purged by hand.', $items[0]['hint']);
        self::assertCount(2, $store->entries('books'), 'The doctor purges nothing');
    }

    // ------------------------------------------------------------- migration

    #[Test]
    public function a_migration_lock_is_a_warning_and_after_an_hour_it_says_how_to_remove_it(): void
    {
        $directory = $this->directory([]);
        self::assertSame([], $this->doctor->checkDirectory($directory));

        $state = MigrationState::forType('books');
        self::assertNotNull($state);
        $state->acquire('database');
        $lock = $state->readLock();
        self::assertIsArray($lock);

        $items = $this->doctor->checkDirectory($directory);
        self::assertCount(1, $items);
        self::assertSame('warning', $items[0]['level']);
        self::assertSame(sprintf(
            'Writes to books are frozen: a move to database storage started %s (process %d on %s) and has not finished.',
            date('Y-m-d H:i', (int) $lock['started']),
            getmypid(),
            gethostname()
        ), $items[0]['message']);
        self::assertStringNotContainsString('--unlock', $items[0]['hint']);

        $lock['started'] = time() - 7200;
        file_put_contents($state->lockPath(), json_encode($lock));
        $items = $this->doctor->checkDirectory($directory);
        self::assertSame('warning', $items[0]['level']);
        self::assertSame('That is over an hour ago. If no run is active, remove the lock with `bin/plugin flex-objects migrate-storage books --unlock`.', $items[0]['hint']);
        self::assertSame(['errors' => 0, 'warnings' => 1], Doctor::counts($items));
    }

    #[Test]
    public function the_source_of_a_finished_move_is_an_info_note_until_it_is_gone(): void
    {
        $old = $this->dir . '/data/books.json';
        file_put_contents($old, '{}');
        $state = MigrationState::forType('books');
        self::assertNotNull($state);
        $state->writeProgress(['status' => 'done', 'direction' => 'database', 'source' => $old, 'target' => 'database books (sqlite, tables flex_*)']);
        // The directory now reads somewhere else (a database has no folder), so the old file is left over.
        $directory = $this->directory([], storageFolder: null);

        $items = $this->doctor->checkDirectory($directory);
        self::assertSame(["info: The data books had before its move to database storage is still at {$old}."], $this->lines($items));
        self::assertSame('It was not deleted. Remove it once the site looks right.', $items[0]['hint']);
        self::assertSame(['errors' => 0, 'warnings' => 0], Doctor::counts($items));

        // A run that was not switched still uses its source: nothing is left over.
        self::assertSame([], $this->doctor->checkDirectory($this->directory([], storageFolder: $old)));

        // An unfinished run or a source that is gone say nothing.
        $state->writeProgress(['status' => 'copying', 'direction' => 'database', 'source' => $old]);
        self::assertSame([], $this->doctor->checkDirectory($directory));
        $state->writeProgress(['status' => 'done', 'direction' => 'database', 'source' => $old]);
        unlink($old);
        self::assertSame([], $this->doctor->checkDirectory($directory));

        // The source of a move out of a database is the database.
        $state->writeProgress(['status' => 'done', 'direction' => 'files', 'source' => 'database books (sqlite, tables flex_*)']);
        self::assertSame([], $this->doctor->checkDirectory($directory));
    }

    // ----------------------------------------------------------------- scale

    #[Test]
    public function a_file_directory_above_5000_objects_gets_the_database_note(): void
    {
        self::assertSame([], $this->doctor->checkDirectory($this->directory([], objects: 5000)));

        $items = $this->doctor->checkDirectory($this->directory([], objects: 5001));
        self::assertSame(['info: books holds 5,001 objects on file storage. Database storage keeps lists fast at this size.'], $this->lines($items));
        self::assertSame('`bin/plugin flex-objects migrate-storage books --to=database --dry-run` shows what the move would do.', $items[0]['hint']);
        self::assertSame(['errors' => 0, 'warnings' => 0], Doctor::counts($items));

        // Directories with their own screens and storage never get it.
        self::assertSame([], $this->doctor->checkDirectory($this->directory([], 'pages', objects: 6000)));

        // Nor does a database directory.
        $db = $this->readyDb();
        self::assertSame([], $this->problems($this->doctor->checkDirectory($this->databaseDirectory($db, objects: 6000))));
    }

    // --------------------------------------------------------------- helpers

    /**
     * @return array<string, string>
     */
    private function registry(): array
    {
        return (new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes'))->getValue();
    }

    /**
     * @param array<string, string> $types
     */
    private function setRegistry(array $types): void
    {
        (new ReflectionProperty(FlexDirectoryConfig::class, 'storageTypes'))->setValue(null, $types);
    }

    private function readyDb(): FlexDb
    {
        $db = new FlexDb();
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        $db->migrate();

        return $db;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function storage(string $type, FlexDb $db, array $options = []): DatabaseStorage
    {
        return new DatabaseStorage(['type' => $type, 'db' => $db, 'media_folder' => 'user-data://flex-doctor-media'] + $options);
    }

    /**
     * A directory on database storage over a given database.
     *
     * @param array<string, mixed> $config
     */
    private function databaseDirectory(FlexDb $db, string $type = 'books', ?DatabaseStorage $storage = null, array $config = [], string $objectClass = GenericObject::class, int $objects = 0): FlexDirectory
    {
        return $this->directory(
            $config + ['data.storage' => ['class' => DatabaseStorage::class, 'options' => []]],
            $type,
            storage: $storage ?? $this->storage($type, $db),
            objectClass: $objectClass,
            objects: $objects,
            storageFolder: null
        );
    }

    /**
     * @param array<string, mixed> $config Flat config by dotted key, as the other doctor tests do.
     * @param array<string, mixed> $blueprint Top-level blueprint keys (`storage`, `trash`).
     * @param string|null $storageFolder What `getStorageFolder()` answers; null for no folder (database).
     */
    private function directory(
        array $config,
        string $type = 'books',
        array $blueprint = [],
        ?FlexStorageInterface $storage = null,
        string $objectClass = GenericObject::class,
        int $objects = 0,
        ?string $storageFolder = '',
    ): FlexDirectory {
        $file = $this->dir . "/{$type}.yaml";
        file_put_contents($file, "title: Books\n");

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('get')->willReturnCallback(static fn (string $name) => $name === 'title' ? ['type' => 'text'] : null);
        $bp = $this->createMock(Blueprint::class);
        $bp->method('schema')->willReturn($schema);
        $bp->method('get')->willReturnCallback(static fn (string $name, $default = null) => $blueprint[$name] ?? $default);

        $entries = [];
        for ($i = 1; $i <= $objects; $i++) {
            $entries["o{$i}"] = ['key' => "o{$i}", 'storage_key' => "o{$i}", 'storage_timestamp' => 1];
        }

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('getBlueprintFile')->willReturn($file);
        $directory->method('getBlueprint')->willReturn($bp);
        $directory->method('getObjectClass')->willReturn($objectClass);
        $directory->method('getStorageFolder')->willReturn($storageFolder === '' ? $this->dir . '/data' : $storageFolder);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === null ? $config : ($config[$key] ?? $default));
        $directory->method('getIndex')->willReturn(new GenericIndex($entries, $directory));
        if ($storage !== null) {
            $directory->method('getStorage')->willReturn($storage);
        }

        return $directory;
    }

    /**
     * @param list<array{level: string, message: string, hint: string}> $items
     * @return list<string>
     */
    private function lines(array $items): array
    {
        return array_map(static fn (array $item): string => "{$item['level']}: {$item['message']}", $items);
    }

    /**
     * @param list<array{level: string, message: string, hint: string}> $items
     * @return list<string> Errors and warnings only.
     */
    private function problems(array $items): array
    {
        return $this->lines(array_values(array_filter($items, static fn (array $item): bool => $item['level'] !== 'info')));
    }
}

/**
 * An index class that loads its entries its own way, which database storage can't serve.
 */
class OwnEntriesIndex extends GenericIndex
{
    public static function loadEntriesFromStorage(FlexStorageInterface $storage): array
    {
        return [];
    }
}
