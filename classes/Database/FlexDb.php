<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Database;

use Grav\Common\Grav;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\KitOptions;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\KitTables;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\KvSchemaState;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Migrator;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\SchemaGuard;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Support\KvStore;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * The one database connection of the site for database storage directories (`database:` in the plugin config).
 *
 * Nothing here touches the database until `connection()` is called, and that happens the first time a database directory is used in a request. A site without one never opens a connection and never loads a kit class beyond the autoloader.
 *
 * Table names are the validated prefix plus a fixed suffix, so no SQL identifier ever comes from a field name or from user input.
 */
final class FlexDb
{
    /** Table prefix: lower case letters, digits and underscores, ending in an underscore. The `D` modifier keeps `$` from accepting a trailing newline. */
    public const PREFIX_PATTERN = '/^[a-z][a-z0-9_]{0,15}_$/D';

    public const ENGINES = ['sqlite', 'mysql', 'pgsql'];

    public const POLICIES = [SchemaGuard::AUTO, SchemaGuard::SQLITE, SchemaGuard::MANUAL];

    public const SAVEPOINT_PREFIX = 'flex_sp_';
    public const PERSISTENT_KEY = 'flex-objects';

    /** Fixed table name suffixes owned by this plugin, next to the kit's `migrations`, `locks` and `kv`. */
    public const TABLE_SUFFIXES = ['objects', 'values'];

    public const DEFAULTS = [
        'type' => 'sqlite',
        'connection' => null,
        'persistent' => false,
        'prefix' => 'flex_',
        'auto_migrate' => 'sqlite',
        'sqlite' => ['path' => 'user-data://flex-objects/flex.sqlite'],
        'mysql' => ['host' => 'localhost', 'port' => 3306, 'dbname' => '', 'username' => '', 'password' => ''],
        'pgsql' => ['host' => 'localhost', 'port' => 5432, 'dbname' => '', 'username' => '', 'password' => '', 'sslmode' => 'prefer'],
    ];

    private const PDO_DRIVERS = ['sqlite' => 'sqlite', 'mysql' => 'mysql', 'pgsql' => 'pgsql'];

    /** The instance whose table names the migration files read while its migrator runs. */
    private static ?self $active = null;

    /** @var array<string, mixed> */
    private array $config;
    private string $migrationsPath;
    /** @var list<string>|null */
    private ?array $drivers;
    private ?\Closure $named;
    /** @var array<string, mixed> */
    private array $namedSettings;

    private ?Connection $connection = null;
    private ?KitOptions $options = null;
    private ?KitTables $tables = null;
    private ?Migrator $migrator = null;
    private ?KvStore $kv = null;
    /** @var array{policy: string, pending: int, applied: int}|null */
    private ?array $schema = null;

    /**
     * @param array<string, mixed> $config the `database` block; stream paths must already be resolved
     * @param list<string>|null $drivers PDO drivers installed, for tests; null asks PDO
     * @param (\Closure(string $name, string $engine): \PDO)|null $named opens a grav-plugin-database named connection, for tests; null asks that plugin
     * @param array<string, mixed> $namedSettings that named connection's settings, so its user name and password never reach an error message
     */
    public function __construct(array $config = [], ?string $migrationsPath = null, ?array $drivers = null, ?\Closure $named = null, array $namedSettings = [])
    {
        $this->namedSettings = $namedSettings;
        $this->config = self::merge(self::DEFAULTS, $config);
        $this->migrationsPath = rtrim($migrationsPath ?? \dirname(__DIR__, 2) . '/migrations', '/');
        $this->drivers = $drivers;
        $this->named = $named;
    }

    /**
     * Read the plugin config of this site and resolve the SQLite stream path.
     */
    public static function fromGrav(Grav $grav): self
    {
        $config = (array)$grav['config']->get('plugins.flex-objects.database', []);

        $path = (string)($config['sqlite']['path'] ?? self::DEFAULTS['sqlite']['path']);
        $config['sqlite']['path'] = self::resolvePath($path, $grav['locator'] ?? null);

        $name = $config['connection'] ?? null;
        $named = \is_string($name) && $name !== '' ? $grav['config']->get('plugins.database.connections.' . $name) : null;

        return new self($config, null, null, null, \is_array($named) ? $named : []);
    }

    /**
     * The instance migration files ask for their table names. Set whenever this instance's migrator runs.
     */
    public static function active(): self
    {
        return self::$active ?? throw new FlexDbException('Flex: no database is active; migrations run through FlexDb::migrator()');
    }

    // ---------------------------------------------------------------- config

    /**
     * The config without credentials, safe to print.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        $config = $this->config;
        unset($config['mysql']['password'], $config['pgsql']['password']);

        return $config;
    }

    public function engine(): string
    {
        return (string)$this->config['type'];
    }

    /** Name of a grav-plugin-database connection, or null when the plugin opens its own. */
    public function namedConnection(): ?string
    {
        $name = $this->config['connection'];

        return \is_string($name) && $name !== '' ? $name : null;
    }

    public function policy(): string
    {
        return (string)$this->config['auto_migrate'];
    }

    /**
     * Why the config can't be used, or null when it can. Never reads the database and never includes credentials.
     */
    public function configError(): ?string
    {
        return $this->engineError() ?? $this->prefixError() ?? $this->policyError();
    }

    public function engineError(): ?string
    {
        $engine = $this->engine();

        return \in_array($engine, self::ENGINES, true)
            ? null
            : "Flex: database.type must be one of sqlite, mysql or pgsql, not '{$engine}'";
    }

    public function prefixError(): ?string
    {
        return self::validatePrefix($this->config['prefix']);
    }

    public function policyError(): ?string
    {
        $policy = $this->policy();

        return \in_array($policy, self::POLICIES, true)
            ? null
            : "Flex: database.auto_migrate must be one of auto, sqlite or manual, not '{$policy}'";
    }

    /**
     * The message for an invalid table prefix, or null for a valid one.
     */
    public static function validatePrefix(mixed $prefix): ?string
    {
        if (!\is_string($prefix) || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            $shown = \is_string($prefix) ? "'{$prefix}'" : 'a non-text value';

            return "Flex: database.prefix {$shown} is not valid; use lower case letters, digits and underscores, start with a letter, end with an underscore and stay within 17 characters (for example flex_)";
        }

        return null;
    }

    /**
     * The PDO driver the configured engine needs, or a message when it isn't installed.
     */
    public function driverError(): ?string
    {
        $engine = $this->engine();
        if (!isset(self::PDO_DRIVERS[$engine])) {
            return $this->engineError();
        }

        $driver = self::PDO_DRIVERS[$engine];
        $installed = $this->drivers ?? (class_exists(\PDO::class) ? \PDO::getAvailableDrivers() : []);

        return \in_array($driver, $installed, true)
            ? null
            : "Flex: the PHP PDO driver pdo_{$driver} is not installed, which database storage on {$engine} needs";
    }

    /** Where the connection goes, without credentials: a file path, `host:port/dbname`, or a named connection. */
    public function target(): string
    {
        if (($name = $this->namedConnection()) !== null) {
            return "connection '{$name}' ({$this->engine()})";
        }

        return match ($this->engine()) {
            'sqlite' => (string)$this->config['sqlite']['path'],
            'mysql', 'pgsql' => sprintf(
                '%s://%s:%d/%s',
                $this->engine(),
                $this->config[$this->engine()]['host'] ?? 'localhost',
                (int)($this->config[$this->engine()]['port'] ?? 0),
                $this->config[$this->engine()]['dbname'] ?? ''
            ),
            default => '',
        };
    }

    // ---------------------------------------------------------------- tables

    /** The validated table prefix, such as `flex_`. */
    public function prefix(): string
    {
        $error = $this->prefixError();
        if ($error !== null) {
            throw new FlexDbException($error);
        }

        return (string)$this->config['prefix'];
    }

    /** The kit's own tables (`flex_migrations`, `flex_locks`, `flex_kv`) under this prefix. */
    public function tables(): KitTables
    {
        if ($this->tables === null) {
            $p = $this->prefix();
            $this->tables = new KitTables(
                migrations: $p . 'migrations',
                locks: $p . 'locks',
                kv: $p . 'kv',
                jobs: $p . 'jobs',
                rateLimits: $p . 'rate_limits',
            );
        }

        return $this->tables;
    }

    /**
     * A table of this plugin: the prefix plus one of TABLE_SUFFIXES.
     */
    public function table(string $suffix): string
    {
        if (!\in_array($suffix, self::TABLE_SUFFIXES, true)) {
            throw new \InvalidArgumentException("Unknown Flex table: {$suffix}");
        }

        return $this->prefix() . $suffix;
    }

    public function options(): KitOptions
    {
        return $this->options ??= new KitOptions(savepointPrefix: self::SAVEPOINT_PREFIX, persistentKey: self::PERSISTENT_KEY);
    }

    // ------------------------------------------------------------ connection

    public function isConnected(): bool
    {
        return $this->connection !== null;
    }

    /**
     * Open the connection on first use.
     */
    public function connection(): Connection
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $error = $this->configError() ?? $this->driverError();
        if ($error !== null) {
            throw new FlexDbException($error);
        }

        try {
            if (($name = $this->namedConnection()) !== null) {
                $pdo = $this->named !== null ? ($this->named)($name, $this->engine()) : self::openNamed($name, $this->engine());

                return $this->connection = ConnectionFactory::fromPdo($pdo, $this->engine(), $this->options());
            }

            return $this->connection = ConnectionFactory::create($this->config, $this->options());
        } catch (FlexDbException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // PDO puts the DSN, and with it sometimes the user name, into its messages; print only what we know is safe.
            // The original exception is not attached: whatever walks the chain would print its message as it is.
            throw new FlexDbException(
                sprintf('Flex: could not connect to the %s database at %s: %s', $this->engine(), $this->target(), self::scrub($e->getMessage(), $this->secrets()))
            );
        }
    }

    /** Tests hand in an in-memory database here. */
    public function useConnection(Connection $connection): void
    {
        $this->connection = $connection;
        $this->migrator = null;
        $this->kv = null;
        $this->schema = null;
    }

    // ---------------------------------------------------------------- schema

    public function migrationsPath(): string
    {
        return $this->migrationsPath;
    }

    public function migrator(): Migrator
    {
        self::$active = $this;

        return $this->migrator ??= new Migrator($this->connection(), [$this->migrationsPath], $this->tables(), $this->options());
    }

    public function kv(): KvStore
    {
        return $this->kv ??= new KvStore($this->connection(), $this->tables());
    }

    /**
     * Apply the `auto_migrate` policy once per request: SQLite migrates itself under the default `sqlite` policy, server databases wait for `bin/plugin flex-objects db migrate`.
     *
     * @return array{policy: string, pending: int, applied: int}
     */
    public function ensureSchema(): array
    {
        if ($this->schema !== null) {
            return $this->schema;
        }

        $error = $this->policyError();
        if ($error !== null) {
            throw new FlexDbException($error);
        }

        $migrator = $this->migrator();

        return $this->schema = SchemaGuard::ensure($migrator, new KvSchemaState($this->kv()), $this->policy());
    }

    /**
     * Make sure database storage can be queried: run the schema check, and refuse with a message that says what to do when the tables aren't there.
     */
    public function assertReady(): void
    {
        $status = $this->ensureSchema();
        if ($status['pending'] === 0) {
            return;
        }

        $pdo = $this->connection()->pdo();
        $dialect = $this->connection()->dialect();
        foreach (self::TABLE_SUFFIXES as $suffix) {
            if (!$dialect->tableExists($pdo, $this->table($suffix))) {
                throw new FlexDbException('Flex: the flex-objects database tables are not installed; run bin/plugin flex-objects db migrate');
            }
        }
    }

    /**
     * Apply every pending migration step whatever the policy, as the CLI does.
     *
     * @param (callable(string $migration, string $step): void)|null $progress
     */
    public function migrate(?callable $progress = null): int
    {
        $migrator = $this->migrator();
        $applied = $migrator->migrate($progress);

        // Remember the fingerprint so the next request skips the full check.
        $this->schema = null;
        $this->ensureSchema();

        return $applied;
    }

    /**
     * The state of the database as a run would find it, read without writing anything: no SQLite file or folder is
     * created, no tracking table, no schema step and no state row. `exists`: the SQLite file is there (always true for
     * a server database). `pending`: schema steps not applied yet, or null when all of them are (a database that does
     * not exist yet, or has no tracking table). `ready`: the plugin's tables are there with nothing pending.
     * `would_apply`: whether the `auto_migrate` policy lets a run apply the pending steps itself.
     *
     * @return array{exists: bool, pending: ?int, ready: bool, would_apply: bool}
     */
    public function inspect(): array
    {
        $wouldApply = SchemaGuard::allows($this->policy(), $this->engine());
        if (!$this->sqliteFileExists()) {
            return ['exists' => false, 'pending' => null, 'ready' => false, 'would_apply' => $wouldApply];
        }

        $migrator = $this->migrator();
        $pdo = $this->connection()->pdo();
        $dialect = $this->connection()->dialect();
        if (!$dialect->tableExists($pdo, $this->tables()->migrations)) {
            return ['exists' => true, 'pending' => null, 'ready' => false, 'would_apply' => $wouldApply];
        }

        $applied = $migrator->appliedSteps();
        $pending = 0;
        foreach ($migrator->migrations() as $name => $migration) {
            foreach (array_keys($migration->steps($dialect)) as $step) {
                $pending += isset($applied[$name . ':' . $step]) ? 0 : 1;
            }
        }

        return ['exists' => true, 'pending' => $pending, 'ready' => $pending === 0 && $this->tablesExist(), 'would_apply' => $wouldApply];
    }

    /**
     * Whether the plugin's own tables are all there, read without writing. False, without connecting, for a SQLite
     * file that does not exist.
     */
    public function tablesExist(): bool
    {
        if (!$this->sqliteFileExists()) {
            return false;
        }
        $pdo = $this->connection()->pdo();
        $dialect = $this->connection()->dialect();
        foreach (self::TABLE_SUFFIXES as $suffix) {
            if (!$dialect->tableExists($pdo, $this->table($suffix))) {
                return false;
            }
        }

        return true;
    }

    /**
     * False only for a SQLite database whose file is not there yet: opening it would create it.
     */
    private function sqliteFileExists(): bool
    {
        if ($this->connection !== null || $this->engine() !== 'sqlite' || $this->namedConnection() !== null) {
            return true;
        }
        $path = (string)$this->config['sqlite']['path'];

        return $path === ':memory:' || is_file($path);
    }

    /**
     * The state of the database for `db status`.
     *
     * @return array{engine: string, target: string, prefix: string, policy: string, applied_steps: int, pending: array<string, list<string>>, tables: array<string, bool>}
     */
    public function status(): array
    {
        $migrator = $this->migrator();
        $pending = $migrator->pending();
        $pdo = $this->connection()->pdo();
        $dialect = $this->connection()->dialect();

        $tables = [];
        foreach (self::TABLE_SUFFIXES as $suffix) {
            $tables[$this->table($suffix)] = $dialect->tableExists($pdo, $this->table($suffix));
        }

        return [
            'engine' => $this->engine(),
            'target' => $this->target(),
            'prefix' => $this->prefix(),
            'policy' => $this->policy(),
            'applied_steps' => \count($migrator->appliedSteps()),
            'pending' => $pending,
            'tables' => $tables,
        ];
    }

    // --------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            $base[$key] = \is_array($value) && isset($base[$key]) && \is_array($base[$key])
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    private static function resolvePath(string $path, mixed $locator): string
    {
        if (!str_contains($path, '://')) {
            return $path;
        }

        [$scheme] = explode('://', $path, 2);
        $base = $locator instanceof UniformResourceLocator ? $locator->findResource($scheme . '://', true, true) : null;
        if (!\is_string($base) || $base === '') {
            $base = (defined('USER_DIR') ? rtrim(USER_DIR, '/') : rtrim(GRAV_WEBROOT, '/') . '/user') . '/data';
        }

        return rtrim($base, '/') . '/' . ltrim(substr($path, \strlen($scheme . '://')), '/');
    }

    /**
     * Resolve a grav-plugin-database named connection without a hard dependency on that plugin.
     */
    private static function openNamed(string $name, string $engine): \PDO
    {
        if (!class_exists(\Grav\Plugin\Database\Database::class)) {
            throw new FlexDbException("Flex: database.connection is set to '{$name}' but the Database plugin is not installed");
        }

        $database = new \Grav\Plugin\Database\Database();

        return $database->{$engine}($name);
    }

    /**
     * Every configured password and user name, of this plugin's settings and of the named connection when one is
     * used: a YAML number counts too.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        $sets = [$this->config['mysql'] ?? null, $this->config['pgsql'] ?? null];
        if ($this->namedConnection() !== null) {
            $sets[] = $this->namedSettings;
        }

        $secrets = [];
        foreach ($sets as $set) {
            foreach (\is_array($set) ? ['password', 'username', 'user'] : [] as $key) {
                $secret = $set[$key] ?? null;
                if (\is_scalar($secret) && !\is_bool($secret) && (string)$secret !== '') {
                    $secrets[] = (string)$secret;
                }
            }
        }
        // The longest first, so a user name inside a password leaves nothing of it behind.
        usort($secrets, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return array_values(array_unique($secrets));
    }

    /**
     * Remove the given secrets from an error message, and the user names and passwords drivers write into theirs
     * (`user 'x'@'host'`, `user "x"`, `password=x` and `user=x` of a DSN).
     *
     * @param list<string> $secrets
     */
    private static function scrub(string $message, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $message = str_replace($secret, '***', $message);
        }

        return (string)preg_replace(
            ["/(user\\s+)'[^']*'@/i", '/(user\\s+)"[^"]*"/i', '/\\b((?:password|pwd|user|username)\\s*=\\s*)[^;\\s]+/i'],
            ["\$1'***'@", '$1"***"', '$1***'],
            $message
        );
    }
}
