<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\FlexObject;
use Grav\Common\Flex\Types\Generic\GenericCollection;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * What the list endpoint lets a caller filter on and sort by, and what an export leaves out.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerFieldAccessTest extends TestCase
{
    private FlexApiController&MockObject $controller;
    private FlexDirectory&MockObject $directory;
    private string $type = 'books';
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    /** @var array<string, mixed> */
    private array $config = [];
    /** @var array<string, array<string, mixed>> */
    private array $items = [];
    /** @var list<array<string, mixed>> */
    private array $sorted = [];
    private int $filterCalls = 0;

    protected function setUp(): void
    {
        $this->config = [
            'admin.permissions' => ['flex.books' => ['type' => 'crudpl']],
            'admin.list.fields' => ['title' => ['link' => 'edit'], 'published' => null],
            'admin.export' => ['enabled' => true],
        ];
        $this->items = [
            '' => ['type' => '_root'],
            'title' => ['type' => 'text'],
            'published' => ['type' => 'toggle'],
            'status' => ['type' => 'select'],
            'header.author' => ['type' => 'text'],
            'pin' => ['type' => 'password'],
            'header.pin' => ['type' => 'password'],
            'otp' => ['type' => '2fa_secret'],
        ];

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('getState')->willReturnCallback(fn () => ['items' => $this->items]);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);

        $this->directory = $this->createMock(FlexDirectory::class);
        $this->directory->method('getFlexType')->willReturnCallback(fn () => $this->type);
        $this->directory->method('isEnabled')->willReturn(true);
        $this->directory->method('getBlueprint')->willReturn($blueprint);
        $this->directory->method('getConfig')->willReturnCallback(fn (?string $key = null, $default = null) => $this->config[$key] ?? $default);
        $this->directory->method('getCollection')->willReturnCallback(fn () => $this->collection());

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturn($this->directory);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturn(true);
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function filters_and_sort_take_the_directory_fields_but_not_secret_ones(): void
    {
        foreach (['title', 'published', 'status', 'header.author', 'key'] as $name) {
            self::assertTrue($this->canUse($name, false), "filter {$name}");
            self::assertTrue($this->canUse($name, true), "sort {$name}");
        }

        foreach (['pin', 'header.pin', 'otp', 'twofa_secret', 'hashed_password', 'password', 'reset', 'activation_token', 'a.reset',
            'length(hashed_password)', 'lower(title)', 'bogus', 'header', '..', ''] as $name) {
            self::assertFalse($this->canUse($name, false), "filter {$name}");
            self::assertFalse($this->canUse($name, true), "sort {$name}");
        }

        // Only a sort can use the storage and timestamp properties.
        self::assertTrue($this->canUse('updated_timestamp', true));
        self::assertTrue($this->canUse('storage_key', true));
        self::assertFalse($this->canUse('updated_timestamp', false));
    }

    #[Test]
    public function accounts_and_groups_only_take_their_list_columns_and_the_key(): void
    {
        $this->type = 'user-accounts';
        $this->config['admin.list.fields'] = ['username' => null, 'email' => null];
        $this->items += ['username' => ['type' => 'text'], 'email' => ['type' => 'email'], 'twofa_secret' => ['type' => '2fa_secret'], 'state' => ['type' => 'select']];

        foreach (['username', 'email', 'key'] as $name) {
            self::assertTrue($this->canUse($name, false), "filter {$name}");
            self::assertTrue($this->canUse($name, true), "sort {$name}");
        }
        foreach (['state', 'title', 'twofa_secret', 'reset', 'updated_timestamp', 'length(hashed_password)'] as $name) {
            self::assertFalse($this->canUse($name, false), "filter {$name}");
            self::assertFalse($this->canUse($name, true), "sort {$name}");
        }
    }

    #[Test]
    public function a_sort_that_is_not_allowed_falls_back_to_the_default_order(): void
    {
        $this->config['admin.list.options'] = ['order' => ['by' => 'updated_timestamp', 'dir' => 'desc']];

        foreach (['length(hashed_password)', 'twofa_secret', 'reset', 'lower(title)', 'pin', 'bogus', '..'] as $sort) {
            $this->sorted = [];
            $this->controller->index($this->request(['sort' => $sort]));
            self::assertSame([['updated_timestamp' => 'desc']], $this->sorted, $sort);
        }

        $this->sorted = [];
        $this->controller->index($this->request(['sort' => 'title', 'order' => 'DESC']));
        self::assertSame([['title' => 'desc']], $this->sorted);

        // Without a default order an unusable sort leaves the collection as it is.
        $this->config['admin.list.options'] = [];
        $this->sorted = [];
        $this->controller->index($this->request(['sort' => 'length(hashed_password)']));
        self::assertSame([], $this->sorted);
    }

    #[Test]
    public function filters_on_fields_that_are_not_allowed_are_ignored(): void
    {
        $this->controller->index($this->request(['filters' => ['twofa_secret' => 'JBSWY3DPEHPK3PXP', 'length(hashed_password)' => '60']]));
        self::assertSame(0, $this->filterCalls, 'filters that are not allowed are dropped');

        $this->controller->index($this->request(['filters' => ['twofa_secret' => 'X', 'title' => 'Dune']]));
        self::assertSame(1, $this->filterCalls, 'an allowed filter is kept');
    }

    #[Test]
    public function an_object_never_gives_up_a_credential_value(): void
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k');
        // The account class hides secrets from form values, the plain property read does not.
        $object->method('getFormValue')->willReturn(null);
        $object->method('getNestedProperty')->willReturn('JBSWY3DPEHPK3PXP');
        $object->method('getProperty')->willReturn('JBSWY3DPEHPK3PXP');

        $value = new ReflectionMethod($this->controller, 'getObjectValue');
        foreach (['twofa_secret', 'hashed_password', 'password', 'reset', 'activation_token', 'profile.password'] as $name) {
            self::assertNull($value->invoke($this->controller, $object, $name), $name);
        }
        self::assertSame('JBSWY3DPEHPK3PXP', $value->invoke($this->controller, $object, 'title'));
        self::assertSame('k', $value->invoke($this->controller, $object, 'key'));
    }

    #[Test]
    public function an_export_leaves_out_password_fields_and_credential_names(): void
    {
        $this->rows = [[
            'key' => 'k1',
            'title' => 'Dune',
            'pin' => '1234',
            'otp' => 'JBSWY3DPEHPK3PXP',
            'twofa_secret' => 'JBSWY3DPEHPK3PXP',
            'header' => ['pin' => '5678', 'reset' => 'token', 'author' => 'Herbert'],
        ]];

        $body = (string) $this->controller->export($this->request([]))->getBody();

        foreach (['1234', '5678', 'JBSWY3DPEHPK3PXP', 'token', 'pin', 'otp', 'twofa_secret'] as $leak) {
            self::assertStringNotContainsString($leak, $body, "export leaks {$leak}");
        }
        self::assertStringContainsString('Dune', $body);
        self::assertStringContainsString('Herbert', $body);
    }

    #[Test]
    public function fields_that_hold_other_fields_can_be_neither_filtered_nor_sorted(): void
    {
        $this->items += [
            'header' => ['type' => '_parent'],
            'connections' => ['type' => 'list'],
            'connections.name' => ['type' => 'text'],
            'connections.api_key' => ['type' => 'password'],
            'tags' => ['type' => 'array'],
            'secrets' => ['type' => '_parent'],
            'secrets.token' => ['type' => 'text'],
        ];
        // Even as list columns.
        $this->config['admin.list.fields'] += ['header' => null, 'connections' => null, 'tags' => null];

        foreach (['header', 'connections', 'tags', 'secrets'] as $name) {
            self::assertFalse($this->canUse($name, false), "filter {$name}");
            self::assertFalse($this->canUse($name, true), "sort {$name}");
        }
        // The fields inside stay as they were: the plain one works, the password one does not.
        self::assertTrue($this->canUse('header.author', true));
        self::assertTrue($this->canUse('secrets.token', true));
        self::assertFalse($this->canUse('connections.api_key', true));
        // A container with no known secret inside is rejected too, whichever name it has.
        self::assertFalse($this->canUse('secrets', true));
    }

    #[Test]
    public function an_array_value_never_raises_a_warning_in_a_filter(): void
    {
        $objects = [];
        foreach ([['k1', ['red', 'blue']], ['k2', ['green']], ['k3', ['a' => ['nested']]], ['k4', null], ['k5', 'red']] as [$key, $value]) {
            $object = $this->createMock(FlexObject::class);
            $object->method('getKey')->willReturn($key);
            $object->method('getFormValue')->willReturn($value);
            $object->method('getNestedProperty')->willReturn(null);
            $object->method('getProperty')->willReturn($value);
            $objects[] = $object;
        }
        $collection = $this->createMock(GenericCollection::class);
        $passed = [];
        $collection->method('filter')->willReturnCallback(function (callable $callback) use ($objects, &$passed, $collection) {
            $passed = array_map(static fn ($o) => $o->getKey(), array_values(array_filter($objects, $callback)));

            return $collection;
        });

        $apply = new ReflectionMethod($this->controller, 'applyFilters');
        // PHPUnit fails the test on the "Array to string conversion" warning the old comparison raised.
        $apply->invoke($this->controller, $collection, ['tags' => 'red']);
        self::assertSame(['k1', 'k5'], $passed);
        $apply->invoke($this->controller, $collection, ['tags' => ['green', 'blue']]);
        self::assertSame(['k1', 'k2'], $passed);
    }

    #[Test]
    public function a_list_without_columns_leaves_out_secret_fields_and_gives_a_list_only_caller_the_keys(): void
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $object->method('jsonSerialize')->willReturn([
            'title' => 'Dune',
            'pin' => '1234',
            'Twofa_Secret' => 'JBSW',
            'header' => ['pin' => '5678', 'author' => 'Herbert'],
        ]);
        $secret = \Grav\Plugin\FlexObjects\Api\FieldAccess::secretFields($this->items);

        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        self::assertSame(
            ['key' => 'k1', 'title' => 'Dune', 'header' => ['author' => 'Herbert']],
            $serialize->invoke($this->controller, $object, [], null, [], $secret, true),
        );
        self::assertSame(['key' => 'k1'], $serialize->invoke($this->controller, $object, [], null, [], $secret, false));
    }

    #[Test]
    public function the_list_endpoint_runs_the_column_less_path_for_a_caller_who_may_read(): void
    {
        $this->config['admin.list.fields'] = [];
        $this->rows = [['key' => 'k1', 'title' => 'Dune', 'pin' => '1234']];

        // The mocked collection hands out no page; what matters is that the read check and the secret lookup run.
        $response = $this->controller->index($this->request([]));

        self::assertSame(200, $response->getStatusCode());
    }

    private function canUse(string $name, bool $sorting): bool
    {
        return (new ReflectionMethod($this->controller, 'canUseListField'))->invoke($this->controller, $this->directory, $name, $sorting);
    }

    private function collection(): GenericCollection&MockObject
    {
        $objects = [];
        foreach ($this->rows as $row) {
            $object = $this->createMock(FlexObject::class);
            $object->method('getKey')->willReturn($row['key']);
            $data = $row;
            unset($data['key']);
            $object->method('jsonSerialize')->willReturn($data);
            $objects[] = $object;
        }

        $collection = $this->createMock(GenericCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($objects));
        $collection->method('count')->willReturn(0);
        $collection->method('slice')->willReturn([]);
        $collection->method('filter')->willReturnCallback(function () use ($collection) {
            $this->filterCalls++;

            return $collection;
        });
        $collection->method('sort')->willReturnCallback(function (array $order) use ($collection) {
            $this->sorted[] = $order;

            return $collection;
        });

        return $collection;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(array $query): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => 'books'],
            'api_user' => $user,
            default => $default,
        });

        return $request;
    }
}
