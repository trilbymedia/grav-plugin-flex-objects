<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\FlexObject;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * POST /flex-objects/{type}/batch, the `flex.<type>` permissions with their legacy fallback, the column choice of
 * the list endpoint and the per-directory capabilities of the overview.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerBatchTest extends TestCase
{
    /** @var list<string> Permissions the test user holds. */
    private array $granted = [];
    /** @var list<string> Permissions the test user is explicitly denied. */
    private array $denied = [];
    private bool $super = false;
    /** @var array<string, FlexObject&MockObject> */
    private array $objects = [];
    private FlexDirectory&MockObject $directory;
    private FlexApiController&MockObject $controller;

    protected function setUp(): void
    {
        $this->directory = $this->directory('books', ['flex.books' => ['type' => 'crudpl']]);

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(fn (string $type) => $type === 'books' ? $this->directory : null);

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'hasPermission', 'resolvePermission', 'fireAdminEvent'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $this->controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true));
        $this->controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->denied, true)
            ? false
            : (in_array($permission, $this->granted, true) ? true : null));
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function an_unknown_action_is_refused_before_anything_else(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage("Batch action must be 'delete' or 'update'.");
        $this->batch(['action' => 'publish', 'keys' => ['a']]);
    }

    #[Test]
    public function the_action_permission_is_required(): void
    {
        $this->granted = ['api.access', 'flex.books.update'];

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Missing required permission: flex.books.delete');
        $this->batch(['action' => 'delete', 'keys' => ['a']]);
    }

    #[Test]
    public function the_legacy_generic_grant_still_works_for_generated_permissions(): void
    {
        $this->granted = ['api.access', 'admin.flex-object.delete'];
        $this->object('a');

        $result = $this->batch(['action' => 'delete', 'keys' => ['a']]);

        self::assertSame(1, $result['ok']);
    }

    #[Test]
    public function an_explicit_deny_beats_the_legacy_generic_grant(): void
    {
        $this->granted = ['api.access', 'admin.flex-object.delete'];
        $this->denied = ['flex.books.delete'];
        $this->object('a')->expects($this->never())->method('delete');

        try {
            $this->batch(['action' => 'delete', 'keys' => ['a']]);
            self::fail('The explicit deny was overridden by the legacy grant.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('flex.books.delete', $e->getMessage());
        }

        // The same directory with the rule unset still honours the legacy grant.
        $this->denied = [];
        $this->object('b');
        self::assertSame(1, $this->batch(['action' => 'delete', 'keys' => ['b']])['ok']);
    }

    #[Test]
    public function account_directories_are_refused(): void
    {
        $this->super = true;
        $this->directory = $this->directory('books', [], 'user-accounts');

        $this->expectException(ForbiddenException::class);
        $this->batch(['action' => 'delete', 'keys' => ['a']]);
    }

    #[Test]
    public function keys_are_required_and_capped(): void
    {
        $this->super = true;

        foreach ([['action' => 'delete'], ['action' => 'delete', 'keys' => []], ['action' => 'delete', 'keys' => array_map('strval', range(1, 501))]] as $body) {
            try {
                $this->batch($body);
                self::fail('Expected a 400 for ' . json_encode(array_map(static fn ($v) => is_array($v) ? count($v) : $v, $body)));
            } catch (ApiException $e) {
                self::assertSame(400, $e->getStatusCode());
            }
        }
    }

    #[Test]
    public function an_update_only_sets_blueprint_fields(): void
    {
        $this->super = true;
        $object = $this->object('a');
        $object->expects($this->once())->method('update')->with(['published' => false], []);
        $object->expects($this->once())->method('save');

        $result = $this->batch(['action' => 'update', 'keys' => ['a'], 'data' => ['published' => false, 'bogus' => 1, 'storage_key' => 'x', '_secret' => 1]]);

        self::assertSame(['results' => [['key' => 'a', 'ok' => true]], 'ok' => 1, 'failed' => 0], $result);
    }

    #[Test]
    public function a_container_field_cannot_be_overwritten_with_a_scalar(): void
    {
        $this->super = true;
        $object = $this->object('a');
        $object->expects($this->once())->method('update')->with(['header' => ['author' => 'Le Guin']], []);

        $result = $this->batch(['action' => 'update', 'keys' => ['a'], 'data' => ['header' => ['author' => 'Le Guin']]]);
        self::assertSame(1, $result['ok']);

        foreach (['corrupted', 7, null, true] as $scalar) {
            try {
                $this->batch(['action' => 'update', 'keys' => ['a'], 'data' => ['header' => $scalar]]);
                self::fail('A scalar replaced the container.');
            } catch (ApiException $e) {
                self::assertSame(400, $e->getStatusCode());
            }
        }

        // The scalar is dropped, the other fields of the request still apply.
        $second = $this->object('b');
        $second->expects($this->once())->method('update')->with(['title' => 'X'], []);
        $this->batch(['action' => 'update', 'keys' => ['b'], 'data' => ['header' => 'corrupted', 'title' => 'X']]);
    }

    #[Test]
    public function a_large_batch_names_only_the_list_and_the_action_for_invalidation(): void
    {
        $this->super = true;
        $keys = [];
        foreach (range(1, 40) as $i) {
            $keys[] = 'k' . $i;
            $this->object('k' . $i);
        }

        $response = $this->batchResponse(['action' => 'delete', 'keys' => $keys]);
        self::assertSame('flex-objects:books:list, flex-objects:books:delete', $response->getHeaderLine('X-Invalidates'));
        self::assertSame(40, json_decode((string) $response->getBody(), true)['data']['ok']);

        // At the limit every key still gets its own tag.
        $small = $this->batchResponse(['action' => 'delete', 'keys' => array_slice($keys, 0, 20)]);
        self::assertCount(21, explode(', ', $small->getHeaderLine('X-Invalidates')));
    }

    #[Test]
    public function the_key_cap_is_checked_before_the_list_is_mapped(): void
    {
        $this->super = true;

        // Not even scalars: a list over the cap is refused as it is.
        try {
            $this->batch(['action' => 'delete', 'keys' => array_fill(0, 501, ['not' => 'scalar'])]);
            self::fail('Expected a 400.');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertStringContainsString('at most 500', $e->getMessage());
        }

        // 600 copies of one key are over the cap too, although they de-duplicate to a single key.
        $this->expectException(ApiException::class);
        $this->batch(['action' => 'delete', 'keys' => array_fill(0, 600, 'a')]);
    }

    #[Test]
    public function an_update_with_no_blueprint_field_is_refused(): void
    {
        $this->super = true;

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('A batch update may only set fields of the blueprint.');
        $this->batch(['action' => 'update', 'keys' => ['a'], 'data' => ['bogus' => 1]]);
    }

    #[Test]
    public function each_key_is_reported_on_its_own(): void
    {
        $this->super = true;
        $this->object('a');
        $failing = $this->object('b');
        $failing->method('delete')->willThrowException(new \RuntimeException('<b>Locked</b> &amp; busy'));

        $response = $this->batchResponse(['action' => 'delete', 'keys' => ['a', 'b', 'missing', 'a']]);
        $result = json_decode((string) $response->getBody(), true)['data'];

        self::assertSame([
            ['key' => 'a', 'ok' => true],
            ['key' => 'b', 'ok' => false, 'error' => 'Locked & busy'],
            ['key' => 'missing', 'ok' => false, 'error' => "Object 'missing' not found in 'books'."],
        ], $result['results']);
        self::assertSame(1, $result['ok']);
        self::assertSame(2, $result['failed']);
        self::assertSame('flex-objects:books:list, flex-objects:books:delete:a', $response->getHeaderLine('X-Invalidates'));
    }

    #[Test]
    public function the_list_columns_can_be_chosen_from_blueprint_fields_only(): void
    {
        $columns = new ReflectionMethod($this->controller, 'requestedListColumns');
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read'];
        $request = $this->request([]);

        self::assertNull($columns->invoke($this->controller, $this->directory, [], $request));
        self::assertSame(
            ['year' => null, 'title' => ['link' => 'edit'], 'header.author' => null],
            $columns->invoke($this->controller, $this->directory, ['fields' => 'year, title,bogus,storage_key,secret,header.author,year'], $request),
        );
        // Nothing usable: the configured columns.
        self::assertNull($columns->invoke($this->controller, $this->directory, ['fields' => 'bogus,secret'], $request));

        $accounts = $this->directory('user-accounts', []);
        self::assertNull($columns->invoke($this->controller, $accounts, ['fields' => 'title'], $request));
    }

    #[Test]
    public function columns_outside_the_list_columns_need_read(): void
    {
        $columns = new ReflectionMethod($this->controller, 'requestedListColumns');
        $request = $this->request([]);

        // `list` alone: only the configured columns, the rest is dropped without an error.
        $this->granted = ['api.access', 'flex.books.list'];
        self::assertSame(
            ['title' => ['link' => 'edit']],
            $columns->invoke($this->controller, $this->directory, ['fields' => 'year,title,header.author'], $request),
        );
        self::assertNull($columns->invoke($this->controller, $this->directory, ['fields' => 'year,header.author'], $request));

        // With `read` the other data fields come too.
        $this->granted[] = 'flex.books.read';
        self::assertSame(
            ['year' => null, 'title' => ['link' => 'edit']],
            $columns->invoke($this->controller, $this->directory, ['fields' => 'year,title'], $request),
        );
    }

    #[Test]
    public function capabilities_follow_permissions_routes_and_export(): void
    {
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read'];
        $request = $this->request([]);
        $can = new ReflectionMethod($this->controller, 'directoryCapabilities');
        $user = $this->createMock(UserInterface::class);

        self::assertSame(
            ['list' => true, 'read' => true, 'create' => false, 'update' => false, 'delete' => false, 'export' => true],
            $can->invoke($this->controller, $this->directory, $user, $request),
        );

        $this->super = true;
        $accounts = $this->directory('user-accounts', [], 'user-accounts', false);
        self::assertSame(
            ['list' => true, 'read' => true, 'create' => false, 'update' => false, 'delete' => false, 'export' => false],
            $can->invoke($this->controller, $accounts, $user, $request),
        );

        $pages = $this->directory('pages', [], 'pages');
        self::assertSame(array_fill_keys(['list', 'read', 'create', 'update', 'delete', 'export'], false), $can->invoke($this->controller, $pages, $user, $request));
    }

    #[Test]
    public function the_api_key_scope_cap_applies_before_the_super_admin_bypass(): void
    {
        $this->super = true;
        $can = new ReflectionMethod($this->controller, 'directoryCapabilities');

        $capped = $can->invoke($this->controller, $this->directory, $this->createMock(UserInterface::class), $this->request([], ['flex.books.list']));

        self::assertTrue($capped['list']);
        self::assertFalse($capped['read']);
        self::assertFalse($capped['delete']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function batch(array $body): array
    {
        return json_decode((string) $this->batchResponse($body)->getBody(), true)['data'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function batchResponse(array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->controller->batch($this->request($body));
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>|null $scopes
     */
    private function request(array $body, ?array $scopes = null): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => 'books'],
            'json_body' => $body,
            'api_user' => $user,
            'api_key_scopes' => $scopes,
            default => $default,
        });

        return $request;
    }

    /**
     * @param array<string, mixed> $permissions
     */
    private function directory(string $name, array $permissions, ?string $type = null, bool $export = true): FlexDirectory&MockObject
    {
        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('get')->willReturnCallback(static fn (string $field) => in_array($field, ['published', 'title', 'year', 'header', 'header.author', 'secret'], true)
            ? ['type' => match ($field) {
                'header' => '_parent',
                'secret' => 'password',
                'published' => 'toggle',
                default => 'text',
            }]
            : null);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);
        $blueprint->method('fields')->willReturn([
            'published' => ['type' => 'toggle'],
            'title' => ['type' => 'text'],
            'year' => ['type' => 'number'],
            'header.author' => ['type' => 'text'],
            'secret' => ['type' => 'password'],
        ]);

        $config = [
            'admin.permissions' => $permissions,
            'admin.list.fields' => ['published' => null, 'title' => ['link' => 'edit']],
            'admin.export' => ['enabled' => $export],
        ];

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type ?? $name);
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getBlueprint')->willReturn($blueprint);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $config[$key] ?? $default);
        $directory->method('getLegacyAuthorizeRule')->willReturnCallback(static fn (string $scope, string $action) => $permissions !== [] ? "admin.flex-object.{$action}" : null);
        $directory->method('getObject')->willReturnCallback(fn (string $key) => $this->objects[$key] ?? null);
        $directory->method('createObject')->willReturn($this->createMock(FlexObject::class));

        return $directory;
    }

    private function object(string $key): FlexObject&MockObject
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn($key);

        return $this->objects[$key] = $object;
    }
}
