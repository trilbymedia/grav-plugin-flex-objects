<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Database;

use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The connection service: config defaults, prefix and driver validation, and the promise that nothing opens a connection before a database directory is used.
 */
#[CoversClass(FlexDb::class)]
class FlexDbTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-db-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    #[Test]
    public function a_failed_connection_prints_no_credential_and_keeps_no_original_error(): void
    {
        $fail = static fn (string $message): \Closure => static fn (): never => throw new \RuntimeException($message);

        // A password YAML reads as a number.
        $db = new FlexDb(['type' => 'mysql', 'connection' => 'shop', 'mysql' => ['username' => 'flexuser', 'password' => 12345678]], null, ['mysql'],
            $fail("SQLSTATE[HY000] [1045] Access denied for user 'flexuser'@'10.0.0.5' (using password 12345678)"));
        $error = $this->connectError($db);
        self::assertStringNotContainsString('12345678', $error->getMessage());
        self::assertStringNotContainsString('flexuser', $error->getMessage());
        self::assertNull($error->getPrevious(), 'The original error, with its message as it was, is not attached');

        // The credentials of a named connection live in the Database plugin's config.
        $db = new FlexDb(['type' => 'pgsql', 'connection' => 'shop'], null, ['pgsql'],
            $fail('could not connect: Tr0ub4dor rejected; FATAL: password authentication failed for user "someone"; dsn pgsql:host=db;user=shopkeeper;password=other'),
            ['user' => 'shopkeeper', 'password' => 'Tr0ub4dor']);
        $message = $this->connectError($db)->getMessage();
        foreach (['Tr0ub4dor', 'shopkeeper', 'someone', 'other'] as $secret) {
            self::assertStringNotContainsString($secret, $message);
        }
        self::assertStringContainsString('for user "***"', $message);
        self::assertStringContainsString('user=***;password=***', $message);
    }

    private function connectError(FlexDb $db): FlexDbException
    {
        try {
            $db->connection();
        } catch (FlexDbException $e) {
            return $e;
        }
        self::fail('The connection was meant to fail');
    }

    #[Test]
    public function defaults_match_the_plugin_config(): void
    {
        $db = new FlexDb();

        self::assertSame('sqlite', $db->engine());
        self::assertSame('flex_', $db->prefix());
        self::assertSame('sqlite', $db->policy());
        self::assertNull($db->namedConnection());
        self::assertNull($db->configError());
        self::assertSame('user-data://flex-objects/flex.sqlite', $db->target());

        $yaml = \Symfony\Component\Yaml\Yaml::parseFile(\dirname(__DIR__, 3) . '/flex-objects.yaml');
        self::assertEquals($yaml['database'], FlexDb::DEFAULTS, 'flex-objects.yaml and FlexDb::DEFAULTS describe the same block');
    }

    #[Test]
    public function the_site_config_overrides_defaults_key_by_key(): void
    {
        $db = new FlexDb(['type' => 'mysql', 'mysql' => ['dbname' => 'site', 'host' => 'db.example']]);

        self::assertSame('mysql', $db->engine());
        self::assertSame('mysql://db.example:3306/site', $db->target());
        self::assertSame('flex_', $db->prefix());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validPrefixes(): iterable
    {
        yield 'default' => ['flex_'];
        yield 'short' => ['a_'];
        yield 'with digits' => ['site2_'];
        yield 'inner underscore' => ['my_site_'];
        yield 'longest' => ['abcdefghijklmnop_'];
    }

    #[Test]
    #[DataProvider('validPrefixes')]
    public function valid_prefixes_are_accepted(string $prefix): void
    {
        $db = new FlexDb(['prefix' => $prefix]);

        self::assertNull(FlexDb::validatePrefix($prefix));
        self::assertSame($prefix, $db->prefix());
        self::assertSame($prefix . 'objects', $db->table('objects'));
        self::assertSame($prefix . 'values', $db->table('values'));
        self::assertSame($prefix . 'migrations', $db->tables()->migrations);
        self::assertSame($prefix . 'locks', $db->tables()->locks);
        self::assertSame($prefix . 'kv', $db->tables()->kv);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'no trailing underscore' => ['flex'];
        yield 'only an underscore' => ['_'];
        yield 'starts with a digit' => ['1flex_'];
        yield 'starts with an underscore' => ['_flex_'];
        yield 'upper case' => ['Flex_'];
        yield 'dash' => ['my-flex_'];
        yield 'space' => ['my flex_'];
        yield 'quote' => ["flex'_"];
        yield 'semicolon' => ['flex;drop_'];
        yield 'dot' => ['db.flex_'];
        yield 'too long' => ['abcdefghijklmnopq_'];
        yield 'newline at the end' => ["flex_\n"];
        yield 'not text' => [['flex_']];
        yield 'null' => [null];
    }

    #[Test]
    #[DataProvider('invalidPrefixes')]
    public function invalid_prefixes_fail_with_a_message_and_never_reach_a_table_name(mixed $prefix): void
    {
        $db = new FlexDb(['prefix' => $prefix]);

        self::assertNotNull(FlexDb::validatePrefix($prefix));
        self::assertStringContainsString('database.prefix', (string)$db->configError());

        foreach ([fn () => $db->prefix(), fn () => $db->tables(), fn () => $db->table('objects'), fn () => $db->connection()] as $call) {
            try {
                $call();
                self::fail('An invalid prefix must stop every table name and the connection');
            } catch (FlexDbException $e) {
                self::assertStringContainsString('database.prefix', $e->getMessage());
            }
        }
    }

    #[Test]
    public function only_the_plugins_own_table_names_can_be_asked_for(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new FlexDb())->table('users; DROP TABLE x');
    }

    #[Test]
    public function an_unknown_engine_or_policy_is_a_config_error(): void
    {
        self::assertStringContainsString("'oracle'", (string)(new FlexDb(['type' => 'oracle']))->configError());
        self::assertStringContainsString("'sometimes'", (string)(new FlexDb(['auto_migrate' => 'sometimes']))->configError());

        $this->expectException(FlexDbException::class);
        (new FlexDb(['type' => 'oracle']))->connection();
    }

    #[Test]
    public function a_missing_pdo_driver_is_reported_before_anything_connects(): void
    {
        $db = new FlexDb(['sqlite' => ['path' => $this->dir . '/flex.sqlite']], null, ['mysql']);

        self::assertStringContainsString('pdo_sqlite is not installed', (string)$db->driverError());
        self::assertStringContainsString('sqlite', (string)$db->driverError());

        try {
            $db->connection();
            self::fail('A missing driver must stop the connection');
        } catch (FlexDbException $e) {
            self::assertStringContainsString('pdo_sqlite is not installed', $e->getMessage());
        }

        self::assertFalse($db->isConnected());
        self::assertDirectoryDoesNotExist($this->dir, 'No SQLite file or folder is created when the driver is missing');
    }

    #[Test]
    public function each_engine_names_its_own_driver(): void
    {
        self::assertStringContainsString('pdo_mysql', (string)(new FlexDb(['type' => 'mysql'], null, ['sqlite', 'pgsql']))->driverError());
        self::assertStringContainsString('pdo_pgsql', (string)(new FlexDb(['type' => 'pgsql'], null, ['sqlite', 'mysql']))->driverError());
        self::assertNull((new FlexDb(['type' => 'pgsql'], null, ['pgsql']))->driverError());
    }

    #[Test]
    public function building_the_service_and_reading_its_settings_never_opens_a_connection(): void
    {
        $db = new FlexDb(['sqlite' => ['path' => $this->dir . '/db/flex.sqlite']]);

        $db->config();
        $db->engine();
        $db->target();
        $db->prefix();
        $db->tables();
        $db->table('objects');
        $db->options();
        $db->configError();
        $db->driverError();

        self::assertFalse($db->isConnected());
        self::assertDirectoryDoesNotExist($this->dir, 'Nothing is written to disk before the first query');
    }

    #[Test]
    public function the_first_use_opens_the_connection_and_creates_the_sqlite_file(): void
    {
        $db = new FlexDb(['sqlite' => ['path' => $this->dir . '/db/flex.sqlite']]);

        $connection = $db->connection();

        self::assertTrue($db->isConnected());
        self::assertSame($connection, $db->connection(), 'One connection per service');
        self::assertSame('sqlite', $connection->dialect()->name());
        self::assertFileExists($this->dir . '/db/flex.sqlite');
        self::assertFileExists($this->dir . '/db/.htaccess', 'The kit keeps the file from being downloaded');
    }

    #[Test]
    public function the_printed_config_and_target_carry_no_credentials(): void
    {
        $db = new FlexDb(['type' => 'mysql', 'mysql' => ['host' => 'db', 'dbname' => 'site', 'username' => 'flexuser', 'password' => 'hunter2-secret']]);

        self::assertStringNotContainsString('hunter2-secret', json_encode($db->config(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('hunter2-secret', $db->target());
        self::assertStringNotContainsString('flexuser', $db->target());
        self::assertSame('mysql://db:3306/site', $db->target());
    }

    #[Test]
    public function a_failed_connection_names_the_target_and_hides_the_credentials(): void
    {
        $db = new FlexDb(
            ['type' => 'mysql', 'connection' => 'main', 'mysql' => ['username' => 'flexuser', 'password' => 'hunter2-secret']],
            null,
            ['mysql'],
            static fn (string $name, string $engine): \PDO => throw new \PDOException("Access denied for user 'flexuser' using password 'hunter2-secret'"),
        );

        try {
            $db->connection();
            self::fail('A failing connection must throw');
        } catch (FlexDbException $e) {
            self::assertStringContainsString("connection 'main' (mysql)", $e->getMessage());
            self::assertStringNotContainsString('hunter2-secret', $e->getMessage());
            self::assertStringNotContainsString('flexuser', $e->getMessage());
        }

        self::assertFalse($db->isConnected());
    }

    #[Test]
    public function a_named_connection_is_wrapped_with_the_configured_engine(): void
    {
        $given = [];
        $db = new FlexDb(
            ['type' => 'sqlite', 'connection' => 'shared'],
            null,
            ['sqlite'],
            static function (string $name, string $engine) use (&$given): \PDO {
                $given = [$name, $engine];

                return new \PDO('sqlite::memory:');
            },
        );

        self::assertSame('sqlite', $db->connection()->dialect()->name());
        self::assertSame(['shared', 'sqlite'], $given);
    }

    #[Test]
    public function the_kit_options_use_the_plugins_own_savepoint_and_persistent_names(): void
    {
        $options = (new FlexDb())->options();

        self::assertSame('flex_sp_', $options->savepointPrefix);
        self::assertSame('flex-objects', $options->persistentKey);
    }

    #[Test]
    public function tests_can_hand_in_a_connection(): void
    {
        $db = new FlexDb();
        $db->useConnection(ConnectionFactory::sqlite(':memory:'));

        self::assertTrue($db->isConnected());
    }
}
