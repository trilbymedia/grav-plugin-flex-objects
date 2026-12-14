<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexStorageResult;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Testing\EngineProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * Database storage that can be told not to answer queries, so the same directory can be listed through the storage and through the in-memory path, and that logs every query it is asked.
 */
class SwitchableDatabaseStorage extends DatabaseStorage
{
    public static bool $answer = true;
    /** @var list<FlexStorageQuery> */
    public static array $asked = [];
    public static int $existingKeys = 0;

    public function query(FlexStorageQuery $query): ?FlexStorageResult
    {
        self::$asked[] = $query;

        return self::$answer ? parent::query($query) : null;
    }

    public function getExistingKeys(): array
    {
        self::$existingKeys++;

        return parent::getExistingKeys();
    }
}

/**
 * A site with real Flex directories for the push-down tests: the same blueprint and the same objects in a folder directory and in a database directory, listed through the real {@see FlexApiController}.
 *
 * The database is the one `GRAVDBKIT_TEST_ENGINE` names (SQLite by default; `mysql` and `pgsql` with the kit's `GRAVDBKIT_TEST_*_DSN/_USER/_PASS`), with fresh `flex_` tables. Grav boots once per test class over GRAV_ROOT with the cache off; the folders live in a throwaway folder under GRAV_ROOT/tmp.
 */
abstract class PushDownTestCase extends TestCase
{
    protected static string $root = '';
    protected static string $relative = '';
    protected static ?FlexDb $db = null;
    /** @var array<string, FlexDirectory> */
    protected static array $directories = [];
    protected static ?EngineProvider $engines = null;
    private static string|false $cwd = false;
    private static mixed $errorHandler = null;
    private static mixed $exceptionHandler = null;

    protected bool $super = true;
    /** @var list<string> */
    protected array $granted = [];
    /** @var list<string>|null */
    protected ?array $scopes = null;
    protected ?FlexApiController $controller = null;

    /**
     * Boot Grav and open a fresh database. Subclasses then add their directories with {@see addPair()}.
     */
    protected static function bootSite(): void
    {
        self::$cwd = getcwd();
        chdir(GRAV_ROOT);
        self::$errorHandler = self::currentErrorHandler();
        self::$exceptionHandler = self::currentExceptionHandler();

        self::$relative = 'tmp/flex-pushdown-' . bin2hex(random_bytes(4));
        self::$root = GRAV_ROOT . '/' . self::$relative;
        mkdir(self::$root . '/blueprints', 0775, true);

        Grav::resetInstance();
        $grav = Grav::instance();
        $grav['config']->init();
        foreach (array_keys($grav['setup']->getStreams()) as $stream) {
            @stream_wrapper_unregister($stream);
        }
        $grav['streams'];
        $grav['config']->set('system.cache.enabled', false);

        self::$engines = new EngineProvider('GRAVDBKIT_TEST', ['flex_']);
        $engine = self::$engines->engine();
        $db = new FlexDb(['type' => $engine, 'auto_migrate' => 'auto']);
        $db->useConnection(self::$engines->fresh());
        $db->migrate();
        self::$db = $db;
        unset($grav['flex_db']);
        $grav['flex_db'] = static fn () => $db;

        self::$directories = [];
    }

    /**
     * Give the site these languages (the first is the default), with fallback, as `system.languages` would. Call before adding directories: a directory reads the languages once.
     *
     * @param list<string> $languages
     */
    protected static function useLanguages(array $languages): void
    {
        $grav = Grav::instance();
        $config = $grav['config'];
        $config->set('system.languages.supported', $languages);
        $config->set('system.languages.default_lang', $languages[0] ?? null);
        $config->set('system.languages.translations_fallback', true);

        $language = $grav['language'];
        $language->setLanguages($languages);
        (new \ReflectionProperty(Language::class, 'active'))->setValue($language, false);
        $language->resetFallbackPageExtensions();
    }

    protected static function shutdownSite(): void
    {
        if (self::$db !== null && self::$engines !== null && self::$engines->engine() !== 'sqlite') {
            self::$engines->dropTables(self::$db->connection());
        }
        self::$db = null;
        self::$directories = [];
        if (self::$root !== '' && is_dir(self::$root)) {
            exec('rm -rf ' . escapeshellarg(self::$root));
        }
        Grav::resetInstance();
        if (self::$cwd !== false) {
            chdir(self::$cwd);
        }
        for ($i = 0; $i < 10 && self::currentErrorHandler() !== self::$errorHandler; $i++) {
            restore_error_handler();
        }
        for ($i = 0; $i < 10 && self::currentExceptionHandler() !== self::$exceptionHandler; $i++) {
            restore_exception_handler();
        }
        SwitchableDatabaseStorage::$answer = true;
        SwitchableDatabaseStorage::$asked = [];
        SwitchableDatabaseStorage::$existingKeys = 0;
    }

    /**
     * A blueprint written for one type. `{type}` in the fields stands for the type itself (relations to the same directory).
     */
    protected static function blueprint(string $type, string $fields): string
    {
        $file = self::$root . "/blueprints/{$type}.yaml";
        file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nform:\n  fields:\n" . str_replace('{type}', $type, $fields));

        return $file;
    }

    /**
     * A directory on folder storage (`{name}_f`) and one on database storage (`{name}_d`) with the same blueprint and config.
     *
     * @param array<string, mixed> $config directory config (`admin.list...`, `data.search...`)
     * @return array{0: FlexDirectory, 1: FlexDirectory}
     */
    protected static function addPair(string $name, string $fields, array $config = [], ?string $folderOf = null): array
    {
        $files = "{$name}_f";
        $database = "{$name}_d";
        $folder = $folderOf ?? $files;

        self::$directories[$files] = new FlexDirectory($files, self::blueprint($files, $fields), array_replace_recursive($config, [
            'enabled' => true,
            'data' => ['storage' => ['class' => FolderStorage::class, 'options' => ['folder' => self::$relative . "/folders/{$folder}"]]],
        ]));
        self::$directories[$database] = new FlexDirectory($database, self::blueprint($database, $fields), array_replace_recursive($config, [
            'enabled' => true,
            'data' => ['storage' => ['class' => SwitchableDatabaseStorage::class, 'options' => ['reindex_seconds' => 0]]],
        ]));

        $flex = Grav::instance()['flex'];
        $flex->addDirectory(self::$directories[$files]);
        $flex->addDirectory(self::$directories[$database]);

        return [self::$directories[$files], self::$directories[$database]];
    }

    /**
     * A second view of a database directory's rows with another config: same storage type name, another directory.
     *
     * @param array<string, mixed> $config
     */
    protected static function addView(string $name, string $of, string $fields, array $config): void
    {
        self::$directories["{$name}_f"] = new FlexDirectory($of . '_f', self::blueprint("{$name}_f", str_replace('{type}', $of . '_f', $fields)), array_replace_recursive($config, [
            'enabled' => true,
            'data' => ['storage' => ['class' => FolderStorage::class, 'options' => ['folder' => self::$relative . "/folders/{$of}_f"]]],
        ]));
        self::$directories["{$name}_d"] = new FlexDirectory($of . '_d', self::blueprint("{$name}_d", str_replace('{type}', $of . '_d', $fields)), array_replace_recursive($config, [
            'enabled' => true,
            'data' => ['storage' => ['class' => SwitchableDatabaseStorage::class, 'options' => ['reindex_seconds' => 0]]],
        ]));
    }

    /**
     * Write the same rows to both directories of a pair, under the given keys.
     *
     * @param array<string, array<string, mixed>> $rows
     */
    protected static function seed(string $name, array $rows): void
    {
        foreach (["{$name}_f", "{$name}_d"] as $type) {
            $directory = self::$directories[$type];
            $storage = $directory->getStorage();
            foreach (array_chunk($rows, 100, true) as $chunk) {
                $storage->replaceRows($chunk);
            }
            if ($storage instanceof DatabaseStorage) {
                $storage->reindex();
            }
            $directory->reloadIndex();
        }
    }

    protected function setUp(): void
    {
        SwitchableDatabaseStorage::$answer = true;
        SwitchableDatabaseStorage::$asked = [];
        SwitchableDatabaseStorage::$existingKeys = 0;
        $this->super = true;
        $this->granted = [];
        $this->scopes = null;
        $this->controller = null;
    }

    protected function controller(): FlexApiController
    {
        if ($this->controller !== null) {
            return $this->controller;
        }

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(static fn (string $type) => self::$directories[$type] ?? null);
        $flex->method('getDirectories')->willReturnCallback(static fn () => self::$directories);

        $grav = Grav::instance();
        unset($grav['flex_objects']);
        $grav['flex_objects'] = static fn () => $flex;

        /** @var FlexApiController&MockObject $controller */
        $controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission', 'resolvePermission', 'getPermissionResolver'])
            ->getMock();
        $controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true)
            || ($this->super && !in_array($permission, ['admin.super', 'api.super'], true)));
        $controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('translateLabel')->willReturnArgument(0);
        $resolver = $this->createMock(PermissionResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $resolver->method('resolveExact')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('getPermissionResolver')->willReturn($resolver);

        return $this->controller = $controller;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $route
     */
    protected function request(array $query = [], array $route = []): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn(null);
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => $route,
            'api_user' => $user,
            'api_key_scopes' => $this->scopes ?? $default,
            default => $default,
        });

        return $request;
    }

    /**
     * GET /flex-objects/{type} as the caller: status, row keys and the total, or the error.
     *
     * @param array<string, mixed> $query
     * @return array{status: int, keys: list<string>, total: int|null, error: string|null}
     */
    protected function list(string $type, array $query): array
    {
        try {
            $response = $this->controller()->index($this->request($query, ['type' => $type]));
        } catch (\Grav\Plugin\Api\Exceptions\ApiException $e) {
            return ['status' => $e->getStatusCode(), 'keys' => [], 'total' => null, 'error' => $e->getMessage()];
        }
        $body = json_decode((string)$response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'keys' => array_map(static fn (array $row): string => (string)$row['key'], $body['data'] ?? []),
            'total' => $body['meta']['pagination']['total'] ?? null,
            'error' => null,
        ];
    }

    /**
     * The whole view, as the export reads it (no page).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $scope
     * @return list<string>
     */
    protected function view(string $type, array $query, array $scope = []): array
    {
        $controller = $this->controller();
        $directory = self::$directories[$type];
        $request = $this->request($query, ['type' => $type]);
        $info = (new ReflectionMethod($controller, 'fieldInfo'))->invoke($controller, $directory, $request);
        $view = new ReflectionMethod($controller, 'viewCollection');
        $collection = $view->invoke($controller, $directory, $query, $info['access'], true, $scope);

        return array_map('strval', $collection->getKeys());
    }

    /**
     * Rows of a page with a server scope (`keys` + `keep_order`, or `filter`), as /related lists them.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $scope
     * @return array{keys: list<string>, total: int|null}
     */
    protected function scoped(string $type, array $query, array $scope): array
    {
        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'listResponse');
        $response = $method->invoke($controller, self::$directories[$type], $this->request($query, ['type' => $type]), $scope);
        $body = json_decode((string)$response->getBody(), true);

        return [
            'keys' => array_map(static fn (array $row): string => (string)$row['key'], $body['data'] ?? []),
            'total' => $body['meta']['pagination']['total'] ?? null,
        ];
    }

    private static function currentErrorHandler(): mixed
    {
        $handler = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $handler;
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(static function (): void {
        });
        restore_exception_handler();

        return $handler;
    }
}
