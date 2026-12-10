<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Common\Grav;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Testing\EngineProvider;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Builds SimpleStorage, FolderStorage and DatabaseStorage (SQLite in memory) side by side for the storage tests.
 *
 * The file storages resolve their folders against GRAV_ROOT and the working directory, as on a site, so the test works in a throwaway folder under GRAV_ROOT/tmp with the working directory set to GRAV_ROOT, and gives the Grav container a plain locator rooted there.
 */
abstract class StorageTestCase extends TestCase
{
    public const STORAGES = ['simple', 'folder', 'database'];

    protected string $relative;
    protected string $root;
    protected ?FlexDb $db = null;
    private string|false $cwd = false;
    private mixed $errorHandler = null;
    private mixed $exceptionHandler = null;

    protected function setUp(): void
    {
        $this->cwd = getcwd();
        chdir(GRAV_ROOT);

        $this->relative = 'tmp/flex-storage-test-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $this->relative;
        mkdir($this->root . '/data', 0775, true);

        $this->errorHandler = self::currentErrorHandler();
        $this->exceptionHandler = self::currentExceptionHandler();

        Grav::resetInstance();
        $grav = Grav::instance();
        $locator = new UniformResourceLocator(GRAV_ROOT);
        $locator->addPath('user-data', '', $this->relative . '/data');
        unset($grav['locator']);
        // The locator is invokable, so the container would take it for a factory.
        $grav['locator'] = static fn () => $locator;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        Grav::resetInstance();
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        $this->db = null;

        // Booting the Grav container installs its error handlers; put back the ones PHPUnit had.
        for ($i = 0; $i < 10 && self::currentErrorHandler() !== $this->errorHandler; $i++) {
            restore_error_handler();
        }
        for ($i = 0; $i < 10 && self::currentExceptionHandler() !== $this->exceptionHandler; $i++) {
            restore_exception_handler();
        }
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

    protected function flexDb(): FlexDb
    {
        if ($this->db === null) {
            // GRAVDBKIT_TEST_ENGINE=mysql|pgsql (with its DSN) runs these tests on that server, as the push-down tests do.
            $engines = new EngineProvider('GRAVDBKIT_TEST', ['flex_']);
            $server = getenv('GRAVDBKIT_TEST_ENGINE') ?: null;
            $this->db = new FlexDb($server !== null ? ['type' => $engines->engine()] : []);
            $this->db->useConnection($server !== null ? $engines->fresh() : ConnectionFactory::sqlite(':memory:', $this->db->options()));
            $this->db->migrate();
        }

        return $this->db;
    }

    /**
     * @param array<string, mixed> $options extra storage options (`key`, `index_fields`...)
     */
    protected function storage(string $kind, array $options = [], string $type = 'things'): FlexStorageInterface
    {
        return match ($kind) {
            'simple' => new SimpleStorage(['folder' => "{$this->relative}/simple/{$type}.json"] + $options),
            'folder' => new FolderStorage(['folder' => "{$this->relative}/folder/{$type}"] + $options),
            'database' => new DatabaseStorage(['type' => $type, 'db' => $this->flexDb(), 'media_folder' => "{$this->root}/media/{$type}"] + $options),
        };
    }

    /**
     * The storage as the next request sees it. SimpleStorage keeps a rename or copy in memory until its next save, so it is the same instance; FolderStorage caches what it found out about keys, so it is a new one, and so is DatabaseStorage.
     *
     * @param array<string, mixed> $options
     */
    protected function reopen(string $kind, FlexStorageInterface $storage, array $options = [], string $type = 'things'): FlexStorageInterface
    {
        return $kind === 'simple' ? $storage : $this->storage($kind, $options, $type);
    }

    /**
     * A row without its `__META`, keys sorted, as the storages are compared.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    protected static function plain(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        unset($row['__META']);
        ksort($row);

        return $row;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storages(): iterable
    {
        foreach (self::STORAGES as $kind) {
            yield $kind => [$kind];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mediaStorages(): iterable
    {
        yield 'folder' => ['folder'];
        yield 'database' => ['database'];
    }
}
