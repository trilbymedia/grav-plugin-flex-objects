<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\DirectoryPermission;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The generic `admin.flex-object.<action>` grant and its API counterpart `api.flex-object.<action>`: both reach a
 * collection without permissions of its own or with a generated `flex.<type>` group, never one that declares its
 * own, and a collection's own explicit deny wins (flex-objects#249).
 */
final class DirectoryPermissionTest extends TestCase
{
    /** The resolver reads group settings from Grav's config; boot Grav (and its error handler) outside the tests. */
    public static function setUpBeforeClass(): void
    {
        Grav::instance();
    }

    /** A collection with a `flex.<type>` group generated from its short-form blueprint. */
    private function generated(): FlexDirectory
    {
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === 'admin.permissions' ? ['flex.books' => ['type' => 'crudpl']] : $default);
        $directory->method('getLegacyAuthorizeRule')->willReturnCallback(static fn (string $scope, string $action) => "{$scope}.flex-object.{$action}");

        return $directory;
    }

    /** A collection that declares its own permission group. */
    private function declared(): FlexDirectory
    {
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === 'admin.permissions' ? ['api.contacts' => ['type' => 'crudpl']] : $default);
        $directory->method('getLegacyAuthorizeRule')->willReturn(null);

        return $directory;
    }

    /** A collection with no permissions at all: core's own rule applies. */
    private function bare(): FlexDirectory
    {
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $_key = null, $default = null) => $default);
        $directory->method('getAuthorizeRule')->willReturnCallback(static fn (string $scope, string $action) => "{$scope}.flex-object.{$action}");

        return $directory;
    }

    private function user(array $access): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('get')->willReturnCallback(static fn ($key, $default = null) => $key === 'access' ? $access : $default);

        return $user;
    }

    private function allows(FlexDirectory $directory, string $action, array $access): bool
    {
        return DirectoryPermission::isAuthorized($directory, $action, $this->user($access), new PermissionResolver());
    }

    #[Test]
    public function the_api_generic_grant_opens_a_generated_group_like_the_admin_one(): void
    {
        foreach (['admin', 'api'] as $scope) {
            self::assertTrue($this->allows($this->generated(), 'read', [$scope => ['flex-object' => ['read' => true]]]), $scope);
            self::assertFalse($this->allows($this->generated(), 'delete', [$scope => ['flex-object' => ['read' => true]]]), $scope);
        }
    }

    #[Test]
    public function the_api_generic_grant_opens_a_collection_without_permissions(): void
    {
        self::assertTrue($this->allows($this->bare(), 'list', ['api' => ['flex-object' => ['list' => true]]]));
        self::assertFalse($this->allows($this->bare(), 'list', []));
    }

    #[Test]
    public function the_generic_grants_never_open_a_collection_with_its_own_group(): void
    {
        self::assertSame([], DirectoryPermission::genericRules($this->declared(), 'read'));
        self::assertFalse($this->allows($this->declared(), 'read', ['admin' => ['flex-object' => true], 'api' => ['flex-object' => true]]));
        self::assertTrue($this->allows($this->declared(), 'read', ['api' => ['contacts' => ['read' => true]]]));
    }

    #[Test]
    public function an_explicit_deny_on_the_collection_beats_the_api_generic_grant(): void
    {
        $access = ['flex' => ['books' => ['read' => false]], 'api' => ['flex-object' => ['read' => true]]];

        self::assertFalse($this->allows($this->generated(), 'read', $access));
    }

    #[Test]
    public function generic_rules_name_both_scopes(): void
    {
        self::assertSame(['admin.flex-object.update', 'api.flex-object.update'], DirectoryPermission::genericRules($this->generated(), 'update'));
        self::assertSame(['admin.flex-object.update', 'api.flex-object.update'], DirectoryPermission::genericRules($this->bare(), 'update'));
    }
}
