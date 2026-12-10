<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Database;

use Grav\Common\Config\Config;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A site without a database directory never opens a connection: the plugin only registers a lazy service, and even that service, once built, touches nothing until the first query.
 */
class NoDatabaseDirectoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-nodb-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $property = new ReflectionProperty(Grav::class, 'instance');
        $property->setValue(null, null);
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    #[Test]
    public function the_plugin_registers_a_lazy_service_and_builds_nothing(): void
    {
        $registered = [];
        $config = new Config(['plugins' => ['flex-objects' => ['directories' => [], 'database' => ['sqlite' => ['path' => $this->dir . '/flex.sqlite']]]]]);

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturn(false);
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $id === 'debugger' ? null : null);
        $grav->method('offsetSet')->willReturnCallback(static function ($id, $value) use (&$registered): void {
            $registered[$id] = $value;
        });
        $property = new ReflectionProperty(Grav::class, 'instance');
        $property->setValue(null, $grav);

        $plugin = new FlexObjectsPlugin('flex-objects', $grav, $config);
        $plugin->initializeFlex();

        self::assertArrayHasKey('flex_db', $registered, 'The service is registered');
        self::assertInstanceOf(\Closure::class, $registered['flex_db'], 'as a factory that has not run');
        self::assertDirectoryDoesNotExist($this->dir, 'Registering it touches no file');
    }

    #[Test]
    public function the_built_service_opens_nothing_until_a_query_needs_it(): void
    {
        $config = new Config(['plugins' => ['flex-objects' => ['database' => ['sqlite' => ['path' => $this->dir . '/flex.sqlite']]]]]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $id === 'config' ? $config : null);

        $db = FlexDb::fromGrav($grav);

        self::assertFalse($db->isConnected());
        self::assertSame($this->dir . '/flex.sqlite', $db->target());
        self::assertDirectoryDoesNotExist($this->dir);
    }

    #[Test]
    public function the_settings_of_a_named_connection_come_along_to_keep_its_credentials_out_of_errors(): void
    {
        $config = new Config(['plugins' => [
            'flex-objects' => ['database' => ['type' => 'mysql', 'connection' => 'shop']],
            'database' => ['connections' => ['shop' => ['username' => 'shopkeeper', 'password' => 'Tr0ub4dor'], 'other' => ['password' => 'x']]],
        ]]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $id === 'config' ? $config : null);

        $db = FlexDb::fromGrav($grav);

        self::assertSame(['username' => 'shopkeeper', 'password' => 'Tr0ub4dor'], (new \ReflectionProperty($db, 'namedSettings'))->getValue($db));
    }

    #[Test]
    public function the_sqlite_stream_path_resolves_against_user_data(): void
    {
        $config = new Config(['plugins' => ['flex-objects' => ['database' => ['sqlite' => ['path' => 'user-data://flex-objects/flex.sqlite']]]]]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $id === 'config' ? $config : null);

        $db = FlexDb::fromGrav($grav);

        self::assertSame(GRAV_ROOT . '/user/data/flex-objects/flex.sqlite', $db->target());
        self::assertFalse($db->isConnected());
    }
}
