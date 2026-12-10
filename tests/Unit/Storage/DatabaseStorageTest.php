<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/StorageTestCase.php';

/**
 * What only database storage does: the rows in its two tables, credentials kept out of the values table, key and type limits, the storage id, counts, and the `database` storage type the plugin registers.
 */
#[CoversClass(DatabaseStorage::class)]
class DatabaseStorageTest extends StorageTestCase
{
    private const OPTIONS = [
        'fields' => [
            'name' => ['type' => 'text', 'multiple' => false],
            'secret' => ['type' => 'password', 'multiple' => false],
            'hashed_password' => ['type' => 'text', 'multiple' => false],
            'twofa_secret' => ['type' => 'text', 'multiple' => false],
            'tags' => ['type' => 'selectize', 'multiple' => false],
            'lines' => ['type' => 'list', 'multiple' => false],
            'lines.label' => ['type' => 'text', 'multiple' => false],
            'enabled' => ['type' => 'toggle', 'multiple' => false],
        ],
        'list_fields' => ['name', 'secret', 'hashed_password', 'lines.label'],
        'search_fields' => ['name', 'twofa_secret'],
        'index_fields' => ['name'],
    ];

    private function db(array $options = self::OPTIONS): DatabaseStorage
    {
        $storage = $this->storage('database', $options);
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        return $storage;
    }

    #[Test]
    public function a_save_writes_one_objects_row_and_its_value_rows(): void
    {
        $this->db()->replaceRows(['ada' => ['name' => 'Ada', 'tags' => ['math', 'code'], 'enabled' => true]]);

        $db = $this->flexDb();
        $object = $db->connection()->fetchRow("SELECT * FROM {$db->table('objects')} WHERE type = ? AND obj_key = ?", ['things', 'ada']);
        self::assertSame(['name' => 'Ada', 'tags' => ['math', 'code'], 'enabled' => true], json_decode($object['data'], true));
        self::assertSame(['name' => 'Ada'], json_decode($object['index_json'], true));
        self::assertSame((int)$object['created_at'], (int)$object['updated_at']);

        $values = $db->connection()->fetchAll("SELECT field, pos, val_t, val_b FROM {$db->table('values')} WHERE obj_key = ? ORDER BY field, pos", ['ada']);
        self::assertSame([
            ['field' => 'enabled', 'pos' => -1, 'val_t' => '1', 'val_b' => 1],
            // The object's own key, for key filters, search and the natural key order.
            ['field' => 'key', 'pos' => -1, 'val_t' => 'ada', 'val_b' => null],
            ['field' => 'name', 'pos' => -1, 'val_t' => 'Ada', 'val_b' => null],
            ['field' => 'tags', 'pos' => -1, 'val_t' => null, 'val_b' => null],
            ['field' => 'tags', 'pos' => 0, 'val_t' => 'math', 'val_b' => null],
            ['field' => 'tags', 'pos' => 1, 'val_t' => 'code', 'val_b' => null],
        ], array_map(static fn (array $r): array => ['field' => $r['field'], 'pos' => (int)$r['pos'], 'val_t' => $r['val_t'], 'val_b' => $r['val_b'] === null ? null : (int)$r['val_b']], $values));
    }

    #[Test]
    public function credentials_and_list_children_never_reach_the_values_table(): void
    {
        $storage = $this->db();
        $storage->replaceRows(['ada' => [
            'name' => 'Ada', 'secret' => 'hunter2', 'hashed_password' => '$2y$hash', 'twofa_secret' => 'OTPSEED',
            'lines' => [['label' => 'first']],
        ]]);

        self::assertNotContains('secret', $storage->getDeclaredQueryFields());

        $db = $this->flexDb();
        $fields = array_column($db->connection()->fetchAll("SELECT DISTINCT field FROM {$db->table('values')} ORDER BY field"), 'field');
        self::assertSame(['enabled', 'key', 'name', 'tags'], $fields);
        foreach ($db->connection()->fetchAll("SELECT val_t, val_l FROM {$db->table('values')}") as $row) {
            foreach (['hunter2', '$2y$hash', 'OTPSEED', 'otpseed'] as $secret) {
                self::assertNotSame($secret, $row['val_t']);
                self::assertNotSame($secret, $row['val_l']);
            }
        }
    }

    #[Test]
    public function an_update_keeps_created_and_moves_updated(): void
    {
        $storage = $this->db();
        $storage->replaceRows(['ada' => ['name' => 'Ada']]);
        $db = $this->flexDb();
        $db->connection()->execute("UPDATE {$db->table('objects')} SET created_at = 100, updated_at = 200");

        $saved = $this->db()->replaceRows(['ada' => ['name' => 'Ada L.', '__META' => ['storage_key' => 'ada']]])['ada'];

        $row = $this->db()->readRows(['ada' => null])['ada'];
        self::assertSame(100, $row['__META']['created_timestamp']);
        self::assertGreaterThan(200, $row['__META']['storage_timestamp']);
        self::assertSame($row['__META']['storage_timestamp'], $saved['__META']['storage_timestamp']);
        self::assertSame('ada', $saved['__META']['key']);
    }

    #[Test]
    public function rename_and_copy_rewrite_the_values_of_a_key_field(): void
    {
        $options = ['key' => 'slug', 'fields' => ['slug' => ['type' => 'text'], 'title' => ['type' => 'text']], 'list_fields' => ['slug', 'title'], 'index_fields' => ['slug']];
        $storage = $this->db($options);
        $storage->replaceRows(['old' => ['slug' => 'old', 'title' => 'T']]);

        $storage->renameRow('old', 'new');
        $storage->copyRow('new', 'copy');

        $db = $this->flexDb();
        $slugs = $db->connection()->fetchAll("SELECT obj_key, val_t FROM {$db->table('values')} WHERE field = 'slug' ORDER BY obj_key");
        self::assertSame([['obj_key' => 'copy', 'val_t' => 'copy'], ['obj_key' => 'new', 'val_t' => 'new']], $slugs);
        self::assertSame('copy', $this->db($options)->getExistingKeys()['copy']['slug']);
        self::assertSame(2, (int)$db->connection()->fetchValue("SELECT COUNT(*) FROM {$db->table('values')} WHERE field = 'title'"));
    }

    #[Test]
    public function a_new_object_is_inserted_and_never_replaces_one_created_meanwhile(): void
    {
        $storage = $this->db();
        $storage->replaceRows(['ada' => ['name' => 'Ada', '__META' => ['create' => true]]]);
        self::assertSame('Ada', $this->db()->readRows(['ada' => null])['ada']['name']);
        $db = $this->flexDb();
        self::assertSame(['name' => 'Ada'], json_decode((string)$db->connection()->fetchValue("SELECT index_json FROM {$db->table('objects')} WHERE obj_key = 'ada'"), true));

        // Another request created the key after this one checked it was free.
        try {
            $this->db()->replaceRows(['ada' => ['name' => 'Someone else', '__META' => ['create' => true]]]);
            self::fail('A create onto a taken key must fail');
        } catch (\RuntimeException $e) {
            self::assertSame('Cannot create new object (Already exists)', $e->getMessage());
        }
        self::assertSame('Ada', $this->db()->readRows(['ada' => null])['ada']['name']);
        self::assertSame(1, (int)$db->connection()->fetchValue("SELECT COUNT(*) FROM {$db->table('values')} WHERE obj_key = 'ada' AND field = 'name'"));

        // Without the marker a save still writes over the stored row, as an import or a plain replaceRows expects.
        $this->db()->replaceRows(['ada' => ['name' => 'Ada L.']]);
        self::assertSame('Ada L.', $this->db()->readRows(['ada' => null])['ada']['name']);
    }

    #[Test]
    public function a_changed_key_is_written_in_one_transaction_and_a_failed_write_keeps_the_old_key(): void
    {
        $options = ['key' => 'slug', 'fields' => ['slug' => ['type' => 'text'], 'title' => ['type' => 'text']], 'list_fields' => ['slug', 'title'], 'index_fields' => ['slug']];
        $storage = $this->db($options);
        $storage->replaceRows(['old' => ['slug' => 'old', 'title' => 'T'], 'taken' => ['slug' => 'taken', 'title' => 'X']]);

        try {
            $this->db($options)->replaceRows(['taken' => ['slug' => 'taken', 'title' => 'T2', '__META' => ['storage_key' => 'old']]]);
            self::fail('A rename onto a taken key must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already taken', $e->getMessage());
        }

        $db = $this->flexDb();
        $values = $db->table('values');
        if ($db->connection()->dialect()->name() !== 'sqlite') {
            return;
        }
        $db->connection()->execute("CREATE TRIGGER refuse_new BEFORE INSERT ON {$values} WHEN NEW.obj_key = 'new' BEGIN SELECT RAISE(ABORT, 'refused'); END");
        try {
            $this->db($options)->replaceRows(['new' => ['slug' => 'new', 'title' => 'T2', '__META' => ['storage_key' => 'old']]]);
            self::fail('The values write was meant to fail');
        } catch (\Throwable $e) {
            self::assertStringContainsString('refused', $e->getMessage());
        }
        $rows = $this->db($options)->readRows(['old' => null, 'new' => null, 'taken' => null]);
        self::assertSame('T', $rows['old']['title']);
        self::assertNull($rows['new']);
        self::assertSame('X', $rows['taken']['title']);
        self::assertSame(['old', 'taken'], array_column($db->connection()->fetchAll("SELECT DISTINCT obj_key FROM {$values} WHERE field = 'title' ORDER BY obj_key"), 'obj_key'));

        $db->connection()->execute('DROP TRIGGER refuse_new');
        $this->db($options)->replaceRows(['new' => ['slug' => 'new', 'title' => 'T2', '__META' => ['storage_key' => 'old']]]);
        $rows = $this->db($options)->readRows(['old' => null, 'new' => null]);
        self::assertNull($rows['old']);
        self::assertSame('T2', $rows['new']['title']);
        self::assertSame(['new', 'taken'], array_column($db->connection()->fetchAll("SELECT DISTINCT obj_key FROM {$values} WHERE field = 'title' ORDER BY obj_key"), 'obj_key'));
    }

    #[Test]
    public function missing_keys_read_as_null_and_are_left_out_of_meta(): void
    {
        $storage = $this->db();
        $storage->replaceRows(['ada' => ['name' => 'Ada']]);

        self::assertSame(['ada', 'nobody'], array_keys($storage->readRows(['ada' => null, 'nobody' => null])));
        self::assertNull($storage->readRows(['nobody' => null])['nobody']);
        self::assertSame(['ada'], array_keys($storage->getMetaData(['nobody', 'ada'])));
        self::assertSame(['nobody' => null], $storage->deleteRows(['nobody' => []]));
    }

    #[Test]
    public function keys_that_cannot_name_a_media_folder_or_fit_the_column_are_refused(): void
    {
        $storage = $this->db();
        foreach (['../escape', 'a/b', '.hidden', str_repeat('k', 192)] as $key) {
            try {
                $storage->replaceRows([$key => ['name' => 'x']]);
                self::fail("Key '{$key}' must be refused");
            } catch (\InvalidArgumentException) {
                self::assertFalse($storage->hasKey($key));
            }
        }

        self::assertNull($storage->getMediaPath('../escape'));
        $storage->replaceRows([str_repeat('k', 191) => ['name' => 'x']]);
        self::assertTrue($storage->hasKey(str_repeat('k', 191)));
    }

    #[Test]
    public function a_media_folder_outside_user_data_is_refused(): void
    {
        foreach (['user://pages', '/var/www/site', 'tmp/media', 'user-data://../pages', 'user-data://a/../../b', 'user-data://'] as $folder) {
            try {
                new DatabaseStorage(['type' => 'cats', 'db' => $this->flexDb(), 'media_folder' => $folder]);
                self::fail("media_folder '{$folder}' must be refused");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('user-data://', $e->getMessage());
            }
        }

        $storage = new DatabaseStorage(['type' => 'cats', 'db' => $this->flexDb(), 'media_folder' => 'user-data://cat-media']);
        self::assertSame($this->root . '/data/cat-media/tom', $storage->getMediaPath('tom'));
    }

    #[Test]
    public function a_type_longer_than_64_characters_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('longer than 64 characters');

        new DatabaseStorage(['type' => str_repeat('t', 65), 'db' => $this->flexDb()]);
    }

    #[Test]
    public function rows_of_two_types_stay_apart(): void
    {
        $this->storage('database', [], 'cats')->replaceRows(['tom' => ['n' => 'cat']]);
        $this->storage('database', [], 'dogs')->replaceRows(['tom' => ['n' => 'dog']]);

        self::assertSame('cat', $this->storage('database', [], 'cats')->readRows(['tom' => null])['tom']['n']);
        self::assertSame(['tom'], array_keys($this->storage('database', [], 'dogs')->getExistingKeys()));
        $this->storage('database', [], 'cats')->deleteRows(['tom' => []]);
        self::assertTrue($this->storage('database', [], 'dogs')->hasKey('tom'));
    }

    #[Test]
    public function stats_count_the_objects_and_name_the_newest_update(): void
    {
        $storage = $this->db();
        self::assertSame(['count' => 0, 'updated' => null], $storage->stats());

        $storage->replaceRows(['a' => ['name' => 'A'], 'b' => ['name' => 'B']]);
        $stats = $this->db()->stats();
        self::assertSame(2, $stats['count']);
        self::assertGreaterThan(0, $stats['updated']);
    }

    #[Test]
    public function the_storage_id_names_engine_target_prefix_and_type_without_credentials(): void
    {
        $id = $this->db()->getStorageId();

        self::assertSame($id, $this->db()->getStorageId());
        self::assertNotSame($id, $this->storage('database', [], 'others')->getStorageId());
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $id);

        $db = new FlexDb(['type' => 'mysql', 'mysql' => ['host' => 'db', 'dbname' => 'site', 'username' => 'u', 'password' => 'p1']]);
        $other = new FlexDb(['type' => 'mysql', 'mysql' => ['host' => 'db', 'dbname' => 'site', 'username' => 'u', 'password' => 'p2']]);
        self::assertSame(
            (new DatabaseStorage(['type' => 'x', 'db' => $db]))->getStorageId(),
            (new DatabaseStorage(['type' => 'x', 'db' => $other]))->getStorageId(),
            'The password is no part of the id'
        );
    }

    #[Test]
    public function the_storage_answers_queries_on_ready_fields_and_refuses_the_rest(): void
    {
        $storage = $this->db();
        $storage->replaceRows(['ada' => ['name' => 'Ada'], 'bob' => ['name' => 'Bob'], 'cy' => ['name' => 'ada']]);

        $result = $storage->query(new FlexStorageQuery([['field' => 'name', 'op' => 'eq', 'value' => 'Ada']], withTotal: true));
        self::assertNotNull($result);
        self::assertSame(['ada'], $result->keys);
        self::assertSame(1, $result->total);
        self::assertNull($storage->getQueryRefusal());

        self::assertNull($storage->query(new FlexStorageQuery([['field' => 'unknown', 'op' => 'eq', 'value' => 'x']])));
        self::assertStringContainsString('`unknown`', (string)$storage->getQueryRefusal());
    }

    #[Test]
    public function missing_tables_on_a_server_database_name_the_command_and_the_type(): void
    {
        $db = new FlexDb(['auto_migrate' => 'manual']);
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        $storage = new DatabaseStorage(['type' => 'things', 'db' => $db]);

        try {
            $storage->getExistingKeys();
            self::fail('Missing tables must be reported');
        } catch (FlexDbException $e) {
            self::assertStringContainsString('bin/plugin flex-objects db migrate', $e->getMessage());
            self::assertStringContainsString('flex type "things"', $e->getMessage());
        }
    }

    #[Test]
    public function the_plugin_registers_the_database_storage_type(): void
    {
        require_once \dirname(__DIR__, 3) . '/flex-objects.php';
        $plugin = (new \ReflectionClass(\Grav\Plugin\FlexObjectsPlugin::class))->newInstanceWithoutConstructor();
        $grav = \Grav\Common\Grav::instance();
        $config = new \Grav\Common\Config\Config(['plugins' => ['flex-objects' => ['directories' => []]]]);
        $property = new \ReflectionProperty(\Grav\Common\Plugin::class, 'config');
        $property->setValue($plugin, $config);
        $property = new \ReflectionProperty(\Grav\Common\Plugin::class, 'grav');
        $property->setValue($plugin, $grav);

        $plugin->initializeFlex();

        self::assertSame(DatabaseStorage::class, FlexDirectoryConfig::getStorageType('database'));
        $config = FlexDirectoryConfig::normalize('books', ['title' => 'Books', 'storage' => 'database', 'form' => ['fields' => ['title' => ['type' => 'text']]]]);
        self::assertSame(DatabaseStorage::class, $config['data']['storage']['class']);
        self::assertSame('books', $config['data']['storage']['options']['type']);
    }
}
