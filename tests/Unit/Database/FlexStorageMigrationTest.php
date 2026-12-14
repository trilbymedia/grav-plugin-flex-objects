<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Database;

use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * migrations/0001_flex_storage.php and 0002_flex_values_lang.php on SQLite: the tables, columns and indexes of the storage contract, idempotent steps, and the auto_migrate policy.
 */
#[CoversClass(FlexDb::class)]
class FlexStorageMigrationTest extends TestCase
{
    private const OBJECT_COLUMNS = ['type', 'obj_key', 'created_at', 'updated_at', 'data', 'index_json'];
    private const VALUE_COLUMNS = ['type', 'obj_key', 'field', 'lang', 'pos', 'val_t', 'val_b', 'val_n', 'val_l', 'sort_rank', 'sort_n', 'sort_s'];

    private function db(array $config = []): FlexDb
    {
        $db = new FlexDb($config);
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));

        return $db;
    }

    /**
     * @return list<array{name: string, type: string, notnull: int, pk: int}>
     */
    private function columns(Connection $c, string $table): array
    {
        return array_map(
            static fn (array $r): array => ['name' => $r['name'], 'type' => strtoupper((string)$r['type']), 'notnull' => (int)$r['notnull'], 'pk' => (int)$r['pk']],
            $c->fetchAll("PRAGMA table_info({$table})")
        );
    }

    /**
     * @return array<string, list<string>> index name => columns in order
     */
    private function indexes(Connection $c, string $table): array
    {
        $out = [];
        foreach ($c->fetchAll("PRAGMA index_list({$table})") as $index) {
            if (($index['origin'] ?? '') === 'pk') {
                continue;
            }
            $out[$index['name']] = array_map(
                static fn (array $r): string => $r['name'],
                $c->fetchAll("PRAGMA index_info({$index['name']})")
            );
        }

        ksort($out);

        return $out;
    }

    #[Test]
    public function the_migration_creates_the_kv_objects_and_values_tables(): void
    {
        $db = $this->db();

        self::assertGreaterThan(0, $db->migrate());

        $pdo = $db->connection()->pdo();
        $dialect = $db->connection()->dialect();
        foreach (['flex_migrations', 'flex_locks', 'flex_kv', 'flex_objects', 'flex_values'] as $table) {
            self::assertTrue($dialect->tableExists($pdo, $table), "{$table} exists");
        }
    }

    #[Test]
    public function the_objects_table_has_the_documented_columns_and_keys(): void
    {
        $db = $this->db();
        $db->migrate();
        $c = $db->connection();

        $columns = $this->columns($c, 'flex_objects');
        self::assertSame(self::OBJECT_COLUMNS, array_column($columns, 'name'));

        $by = array_column($columns, null, 'name');
        self::assertSame('VARCHAR(64)', $by['type']['type']);
        self::assertSame('VARCHAR(191)', $by['obj_key']['type']);
        self::assertSame('BIGINT', $by['created_at']['type']);
        self::assertSame('BIGINT', $by['updated_at']['type']);
        self::assertSame(1, $by['data']['notnull'], 'The row JSON is required');
        self::assertSame(0, $by['index_json']['notnull'], 'The index values are optional');
        self::assertSame(1, $by['type']['pk']);
        self::assertSame(2, $by['obj_key']['pk']);
        self::assertSame(0, $by['data']['pk']);

        self::assertSame(['ix_flex_objects_updated' => ['type', 'updated_at']], $this->indexes($c, 'flex_objects'));
    }

    #[Test]
    public function the_values_table_has_the_documented_columns_and_indexes(): void
    {
        $db = $this->db();
        $db->migrate();
        $c = $db->connection();

        $columns = $this->columns($c, 'flex_values');
        self::assertSame(self::VALUE_COLUMNS, array_column($columns, 'name'));

        $by = array_column($columns, null, 'name');
        self::assertSame('INTEGER', $by['pos']['type']);
        self::assertSame('VARCHAR(191)', $by['field']['type']);
        self::assertSame('VARCHAR(16)', $by['lang']['type']);
        self::assertSame(1, $by['lang']['notnull']);
        self::assertSame('VARCHAR(191)', $by['val_t']['type']);
        self::assertSame('SMALLINT', $by['val_b']['type']);
        self::assertSame('DOUBLE PRECISION', $by['val_n']['type']);
        self::assertSame('SMALLINT', $by['sort_rank']['type']);
        self::assertSame('DOUBLE PRECISION', $by['sort_n']['type']);
        self::assertSame('VARCHAR(191)', $by['sort_s']['type']);
        self::assertSame(1, $by['sort_rank']['notnull']);
        foreach (['val_t', 'val_b', 'val_n', 'val_l', 'sort_n', 'sort_s'] as $nullable) {
            self::assertSame(0, $by[$nullable]['notnull'], "{$nullable} may be NULL");
        }
        self::assertSame(['type' => 1, 'obj_key' => 2, 'field' => 3, 'lang' => 4, 'pos' => 5], array_filter(array_column($columns, 'pk', 'name')), 'Primary key (type, obj_key, field, lang, pos)');

        self::assertSame([
            'ix_flex_values_bool' => ['type', 'field', 'lang', 'val_b'],
            'ix_flex_values_number' => ['type', 'field', 'lang', 'val_n'],
            'ix_flex_values_sort' => ['type', 'field', 'lang', 'sort_rank', 'sort_n', 'sort_s'],
            'ix_flex_values_text' => ['type', 'field', 'lang', 'val_t'],
        ], $this->indexes($c, 'flex_values'));
    }

    #[Test]
    public function the_primary_keys_refuse_duplicates(): void
    {
        $db = $this->db();
        $db->migrate();
        $c = $db->connection();

        $c->insert('flex_objects', ['type' => 'books', 'obj_key' => 'a', 'created_at' => 1, 'updated_at' => 1, 'data' => '{}']);
        $this->expectException(\PDOException::class);
        $c->insert('flex_objects', ['type' => 'books', 'obj_key' => 'a', 'created_at' => 2, 'updated_at' => 2, 'data' => '{}']);
    }

    #[Test]
    public function the_tables_hold_a_round_trip_of_every_column(): void
    {
        $db = $this->db();
        $db->migrate();
        $c = $db->connection();

        $c->insert('flex_objects', ['type' => 'books', 'obj_key' => 'dune', 'created_at' => 10, 'updated_at' => 20, 'data' => '{"title":"Dune"}', 'index_json' => '{"year":1965}']);
        $c->insert('flex_values', [
            'type' => 'books', 'obj_key' => 'dune', 'field' => 'year', 'pos' => -1,
            'val_t' => '1965', 'val_b' => null, 'val_n' => 1965.0, 'val_l' => '1965',
            'sort_rank' => 1, 'sort_n' => 1965.0, 'sort_s' => null,
        ]);

        self::assertSame('{"year":1965}', $c->fetchValue('SELECT index_json FROM flex_objects WHERE type = ? AND obj_key = ?', ['books', 'dune']));
        $row = $c->fetchRow('SELECT * FROM flex_values WHERE type = ? AND field = ? AND pos = ?', ['books', 'year', -1]);
        self::assertSame('1965', $row['val_t']);
        self::assertEquals(1965.0, $row['val_n']);
        self::assertSame(-1, (int)$row['pos']);
    }

    #[Test]
    public function running_the_migration_again_changes_nothing(): void
    {
        $db = $this->db();
        $first = $db->migrate();
        self::assertSame(14, $first, 'kv, objects and its index, values and its four indexes; then values again with languages');

        self::assertSame(0, $db->migrate());
        self::assertSame([], $db->migrator()->pending());
        self::assertTrue($db->migrator()->isUpToDate());
    }

    #[Test]
    public function every_step_is_idempotent_on_its_own(): void
    {
        $db = $this->db();
        $db->migrate();
        $c = $db->connection();
        $c->insert('flex_objects', ['type' => 'books', 'obj_key' => 'keep', 'created_at' => 1, 'updated_at' => 1, 'data' => '{}']);

        // A crash between a step and its tracking row replays that step: run all of them twice more with no tracking.
        $c->insert('flex_values', ['type' => 'books', 'obj_key' => 'keep', 'field' => 'title', 'lang' => 'fr', 'pos' => -1, 'sort_rank' => 0]);
        foreach ([1, 2] as $_) {
            foreach (['0001_flex_storage', '0002_flex_values_lang'] as $name) {
                foreach ($db->migrator()->migrations()[$name]->steps($c->dialect()) as $step => $run) {
                    $run($c);
                }
            }
        }

        self::assertSame(1, (int)$c->fetchValue('SELECT COUNT(*) FROM flex_objects'), 'Replayed steps never drop or recreate a table');
        self::assertSame(1, (int)$c->fetchValue('SELECT COUNT(*) FROM flex_values'), 'The values table with languages is never dropped again');
        self::assertCount(1, $this->indexes($c, 'flex_objects'));
        self::assertCount(4, $this->indexes($c, 'flex_values'));
    }

    #[Test]
    public function a_step_that_stopped_halfway_is_finished_by_the_next_run(): void
    {
        $db = $this->db();
        $c = $db->connection();
        $db->migrator()->bootstrap();

        // A first run that created the objects table but never got to track it or its index.
        $c->run('CREATE TABLE flex_objects (type VARCHAR(64) NOT NULL, obj_key VARCHAR(191) NOT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, data TEXT NOT NULL, index_json TEXT NULL, PRIMARY KEY (type, obj_key))');

        self::assertGreaterThan(0, $db->migrate());
        self::assertTrue($c->dialect()->tableExists($c->pdo(), 'flex_values'));
        self::assertCount(1, $this->indexes($c, 'flex_objects'));
    }

    #[Test]
    public function a_custom_prefix_names_every_table_and_index(): void
    {
        $db = $this->db(['prefix' => 'shop2_']);
        $db->migrate();
        $c = $db->connection();

        foreach (['shop2_migrations', 'shop2_locks', 'shop2_kv', 'shop2_objects', 'shop2_values'] as $table) {
            self::assertTrue($c->dialect()->tableExists($c->pdo(), $table), "{$table} exists");
        }
        self::assertFalse($c->dialect()->tableExists($c->pdo(), 'flex_objects'));
        self::assertArrayHasKey('ix_shop2_values_sort', $this->indexes($c, 'shop2_values'));
    }

    #[Test]
    public function two_prefixes_share_one_database_without_touching_each_other(): void
    {
        $connection = ConnectionFactory::sqlite(':memory:');
        $a = new FlexDb(['prefix' => 'site_a_']);
        $b = new FlexDb(['prefix' => 'site_b_']);
        $a->useConnection($connection);
        $b->useConnection($connection);

        $a->migrate();
        self::assertFalse($connection->dialect()->tableExists($connection->pdo(), 'site_b_objects'));
        self::assertGreaterThan(0, $b->migrate());

        $connection->insert('site_a_objects', ['type' => 'x', 'obj_key' => 'k', 'created_at' => 1, 'updated_at' => 1, 'data' => '{}']);
        self::assertSame(0, (int)$connection->fetchValue('SELECT COUNT(*) FROM site_b_objects'));
        self::assertSame(0, $a->migrate());
        self::assertSame(0, $b->migrate());
    }

    #[Test]
    public function the_default_policy_migrates_sqlite_on_the_first_request_and_remembers_it(): void
    {
        $db = $this->db();

        $db->assertReady();

        self::assertSame(['policy' => 'sqlite', 'pending' => 0, 'applied' => 14], $db->ensureSchema());
        self::assertNotNull($db->kv()->get('migrations.complete'), 'The fingerprint is stored, so later requests skip the check');

        // A new request: a new service over the same database applies nothing.
        $next = new FlexDb();
        $next->useConnection($db->connection());
        self::assertSame(['policy' => 'sqlite', 'pending' => 0, 'applied' => 0], $next->ensureSchema());
    }

    #[Test]
    public function the_auto_policy_migrates_too(): void
    {
        $db = $this->db(['auto_migrate' => 'auto']);

        $db->assertReady();

        self::assertTrue($db->connection()->dialect()->tableExists($db->connection()->pdo(), 'flex_objects'));
    }

    #[Test]
    public function the_manual_policy_leaves_the_database_alone_and_says_what_to_run(): void
    {
        $db = $this->db(['auto_migrate' => 'manual']);

        try {
            $db->assertReady();
            self::fail('Missing tables must stop database storage');
        } catch (FlexDbException $e) {
            self::assertSame('Flex: the flex-objects database tables are not installed; run bin/plugin flex-objects db migrate', $e->getMessage());
        }

        self::assertFalse($db->connection()->dialect()->tableExists($db->connection()->pdo(), 'flex_objects'));
        self::assertSame(['policy' => 'manual', 'pending' => 14, 'applied' => 0], $db->ensureSchema());

        // The CLI migrates whatever the policy says, and the next check passes.
        self::assertSame(14, $db->migrate());
        $db->assertReady();
    }

    #[Test]
    public function an_unknown_policy_is_refused_instead_of_quietly_meaning_manual(): void
    {
        $db = $this->db(['auto_migrate' => 'sometimes']);

        $this->expectException(FlexDbException::class);
        $db->assertReady();
    }

    #[Test]
    public function status_reports_pending_steps_and_missing_tables(): void
    {
        $db = $this->db(['auto_migrate' => 'manual']);

        $before = $db->status();
        self::assertSame('sqlite', $before['engine']);
        self::assertSame('flex_', $before['prefix']);
        self::assertSame(['flex_objects' => false, 'flex_values' => false], $before['tables']);
        self::assertCount(8, $before['pending']['0001_flex_storage']);
        self::assertCount(6, $before['pending']['0002_flex_values_lang']);

        $db->migrate();

        $after = $db->status();
        self::assertSame(['flex_objects' => true, 'flex_values' => true], $after['tables']);
        self::assertSame([], $after['pending']);
        self::assertSame(14, $after['applied_steps']);
    }

    #[Test]
    public function the_migration_files_name_matches_its_file(): void
    {
        $db = $this->db();

        self::assertSame(['0001_flex_storage', '0002_flex_values_lang'], array_keys($db->migrator()->migrations()));
    }

    #[Test]
    public function migration_0002_rebuilds_a_values_table_without_languages_and_forgets_the_reindex_state(): void
    {
        $db = $this->db();
        $c = $db->connection();
        $db->migrator()->bootstrap();

        // A database migrated by 2.0.0: 0001 only, values written and the reindex state of a directory in the kv table.
        $first = $db->migrator()->migrations()['0001_flex_storage'];
        foreach ($first->steps($c->dialect()) as $run) {
            $run($c);
        }
        $c->insert('flex_objects', ['type' => 'books', 'obj_key' => 'dune', 'created_at' => 1, 'updated_at' => 1, 'data' => '{"title":"Dune"}']);
        $c->insert('flex_values', ['type' => 'books', 'obj_key' => 'dune', 'field' => 'title', 'pos' => -1, 'val_t' => 'Dune', 'sort_rank' => 2]);
        $db->kv()->set('values:' . sha1('books'), '{"fp":"old","ready":{"title":"v2q"},"target":{"title":"v2q"}}');
        $db->kv()->set('other', 'kept');
        self::assertFalse($c->dialect()->columnExists($c->pdo(), 'flex_values', 'lang'));

        $second = $db->migrator()->migrations()['0002_flex_values_lang'];
        foreach ($second->steps($c->dialect()) as $run) {
            $run($c);
        }

        self::assertTrue($c->dialect()->columnExists($c->pdo(), 'flex_values', 'lang'));
        self::assertSame(0, (int)$c->fetchValue('SELECT COUNT(*) FROM flex_values'), 'Derived rows are rebuilt by the reindex, not copied');
        self::assertSame(1, (int)$c->fetchValue('SELECT COUNT(*) FROM flex_objects'), 'Objects are never touched');
        $fresh = new FlexDb();
        $fresh->useConnection($c);
        self::assertNull($fresh->kv()->get('values:' . sha1('books')), 'The reindex state is gone, so every field is backfilled');
        self::assertSame('kept', $fresh->kv()->get('other'));
        self::assertCount(4, $this->indexes($c, 'flex_values'));
    }
}
