<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexIndex;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RocketTheme\Toolbox\Event\Event;

/**
 * The sidebar items of the plugin. The badge of a directory counts from the index, like the overview and the `/count` endpoint it refreshes
 * through: no object is loaded and the site's publish filter does not hide unpublished ones.
 */
class SidebarBadgeTest extends TestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, null);
    }

    #[Test]
    public function the_badge_is_the_index_count_and_no_collection_is_loaded(): void
    {
        $index = $this->createMock(FlexIndex::class);
        $index->method('count')->willReturn(7);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn('books');
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getTitle')->willReturn('Books');
        $directory->method('getAuthorizeRule')->willReturn('admin.flex-object.list');
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === 'admin.permissions' ? ['flex.books' => []] : $default);
        $directory->method('getIndex')->willReturn($index);
        $directory->expects($this->never())->method('getCollection');

        $flex = $this->createMock(Flex::class);
        $flex->method('getAdminMenuItems')->willReturn([]);
        $flex->method('getDirectories')->willReturn(['books' => $directory]);

        $services = ['flex_objects' => $flex, 'debugger' => $this->createMock(Debugger::class)];
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($id) => isset($services[$id]));
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $services[$id] ?? null);
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);

        $user = $this->createMock(UserInterface::class);
        $user->method('get')->willReturnCallback(static fn (string $name, $default = null) => $name === 'access' ? ['api' => ['super' => true]] : $default);

        $plugin = new FlexObjectsPlugin('flex-objects', $grav, new Config(['plugins' => ['flex-objects' => ['enabled' => true]]]));
        $event = new Event(['user' => $user, 'items' => []]);
        $plugin->onApiSidebarItems($event);

        $byId = array_column($event['items'], null, 'id');
        self::assertSame(7, $byId['flex-objects-books']['badge']);
        self::assertSame('/flex-objects/books/count', $byId['flex-objects-books']['badgeEndpoint']);
    }

    #[Test]
    public function the_collections_item_is_only_active_on_its_own_route(): void
    {
        $flex = $this->createMock(Flex::class);
        $flex->method('getAdminMenuItems')->willReturn([]);
        $flex->method('getDirectories')->willReturn([]);

        $services = ['flex_objects' => $flex, 'debugger' => $this->createMock(Debugger::class)];
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($id) => isset($services[$id]));
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $services[$id] ?? null);
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);

        $plugin = new FlexObjectsPlugin('flex-objects', $grav, new Config(['plugins' => ['flex-objects' => ['enabled' => true]]]));
        $event = new Event(['user' => null, 'items' => []]);
        $plugin->onApiSidebarItems($event);

        $byId = array_column($event['items'], null, 'id');
        self::assertSame('/flex-objects', $byId['flex-objects']['route']);
        self::assertTrue($byId['flex-objects']['exact']);
    }

    #[Test]
    public function the_old_admin_super_does_not_show_a_directory_that_is_denied_to_the_account(): void
    {
        $denied = $this->sidebarFor(['admin' => ['super' => true, 'flex-object' => ['list' => true]], 'flex' => ['books' => ['list' => false]]]);
        // Not an `api.super`, so the explicit `flex.books.list: false` stands.
        self::assertArrayNotHasKey('flex-objects-books', $denied);

        // The legacy grant alone still opens the directory, and `api.super` sees it whatever else is spelled out.
        self::assertArrayHasKey('flex-objects-books', $this->sidebarFor(['admin' => ['flex-object' => ['list' => true]]]));
        self::assertArrayHasKey('flex-objects-books', $this->sidebarFor(['api' => ['super' => true], 'flex' => ['books' => ['list' => false]]]));
    }

    /**
     * The sidebar items one account gets for a directory with a generated `flex.books` group.
     *
     * @param array<string, mixed> $access
     * @return array<string, array<string, mixed>>
     */
    private function sidebarFor(array $access): array
    {
        $index = $this->createMock(FlexIndex::class);
        $index->method('count')->willReturn(1);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn('books');
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getTitle')->willReturn('Books');
        $directory->method('getAuthorizeRule')->willReturn('flex.books.list');
        $directory->method('getLegacyAuthorizeRule')->willReturn('admin.flex-object.list');
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === 'admin.permissions' ? ['flex.books' => []] : $default);
        $directory->method('getIndex')->willReturn($index);

        $flex = $this->createMock(Flex::class);
        $flex->method('getAdminMenuItems')->willReturn([]);
        $flex->method('getDirectories')->willReturn(['books' => $directory]);

        $services = ['flex_objects' => $flex, 'debugger' => $this->createMock(Debugger::class)];
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($id) => isset($services[$id]));
        $grav->method('offsetGet')->willReturnCallback(static fn ($id) => $services[$id] ?? null);
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);

        $user = $this->createMock(UserInterface::class);
        $user->method('get')->willReturnCallback(static fn (string $name, $default = null) => $name === 'access' ? $access : $default);

        $plugin = new FlexObjectsPlugin('flex-objects', $grav, new Config(['plugins' => ['flex-objects' => ['enabled' => true]]]));
        $event = new Event(['user' => $user, 'items' => []]);
        $plugin->onApiSidebarItems($event);

        return array_column($event['items'], null, 'id');
    }
}
