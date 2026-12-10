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
use Grav\Framework\Flex\FlexIndex;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;
use Symfony\Component\Yaml\Yaml;

/**
 * What the list endpoints let a caller filter on, sort by and export, and the initialised blueprint they read.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerFieldAccessTest extends TestCase
{
    private FlexApiController&MockObject $controller;
    private FlexDirectory&MockObject $directory;
    private Blueprint&MockObject $blueprint;
    private bool $initialised = false;
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    /** @var array<string, mixed> */
    private array $config = [];
    /** @var list<array<string, mixed>> */
    private array $sorted = [];

    protected function setUp(): void
    {
        $this->config = [
            'admin.permissions' => ['flex.books' => ['type' => 'crudpl']],
            'admin.list.fields' => ['title' => ['link' => 'edit'], 'published' => null],
            'admin.export' => ['enabled' => true],
        ];

        $schema = $this->createMock(BlueprintSchema::class);
        // The options of a `data-options@` select only exist once the blueprint is initialised.
        $schema->method('get')->willReturnCallback(fn (string $name) => $name === 'status' && $this->initialised
            ? ['type' => 'select', 'options' => ['open' => 'Open', 'closed' => 'Closed']]
            : null);
        $this->blueprint = $this->createMock(Blueprint::class);
        $this->blueprint->method('schema')->willReturn($schema);
        $this->blueprint->method('init')->willReturnCallback(function () {
            $this->initialised = true;

            return $this->blueprint;
        });
        $this->blueprint->method('fields')->willReturnCallback(fn () => [
            'title' => ['type' => 'text'],
            'published' => ['type' => 'toggle'],
            'status' => ['type' => 'select', 'data-options@' => '\Foo::options'],
            'tax_id' => ['type' => 'text', 'validate' => $this->initialised ? ['ignore' => true] : []],
            'pin' => ['type' => 'password'],
        ]);

        $this->directory = $this->createMock(FlexDirectory::class);
        $this->directory->method('getFlexType')->willReturn('books');
        $this->directory->method('isEnabled')->willReturn(true);
        $this->directory->method('getBlueprint')->willReturn($this->blueprint);
        $this->directory->method('createObject')->willReturn($this->createMock(FlexObject::class));
        $this->directory->method('getConfig')->willReturnCallback(fn (?string $key = null, $default = null) => $this->config[$key] ?? $default);
        $this->directory->method('getCollection')->willReturnCallback(fn () => $this->collection());

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturn($this->directory);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturn(true);
        $this->controller->method('translateLabel')->willReturnArgument(0);
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function the_metadata_reads_an_initialised_blueprint(): void
    {
        $fields = $this->invoke('describeFields', true);
        $byName = array_column($fields, null, 'name');

        self::assertTrue($this->initialised, 'The blueprint was never initialised.');
        // data-options@ resolved: the select has its options and a filter kind.
        self::assertSame('select', $byName['status']['filter']);
        self::assertSame(['open' => 'Open', 'closed' => 'Closed'], $byName['status']['options']);
        // A secret field and one `security@` took away are listed without a filter.
        self::assertNull($byName['pin']['filter']);
        self::assertNull($byName['tax_id']['filter']);
        self::assertFalse($byName['tax_id']['sortable']);
        self::assertSame('boolean', $byName['published']['filter']);
    }

    #[Test]
    public function filters_on_fields_the_caller_may_not_use_are_dropped(): void
    {
        $filters = $this->invoke('knownFilters', [
            'title' => ['contains' => 'a'],
            'status' => ['eq' => 'open'],
            'key' => ['eq' => 'x'],
            'pin' => ['contains' => 'a'],
            'tax_id' => ['contains' => '9'],
            'twofa_secret' => ['contains' => 'A'],
            'hashed_password' => ['contains' => '$'],
            'bogus' => ['eq' => '1'],
        ], true);

        self::assertSame(['title', 'status', 'key'], array_keys($filters));
    }

    #[Test]
    public function sort_values_that_are_not_allowed_fall_back_to_the_default_order(): void
    {
        $this->config['admin.list.options'] = ['order' => ['by' => 'updated_timestamp', 'dir' => 'desc']];

        foreach (['length(hashed_password)', 'twofa_secret', 'reset', 'lower(title)', 'pin', 'tax_id', 'bogus', '..'] as $sort) {
            $this->sorted = [];
            $this->invoke('viewCollection', ['sort' => $sort], true);
            self::assertSame([['updated_timestamp' => 'desc']], $this->sorted, $sort);
        }

        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'title', 'order' => 'DESC'], true);
        self::assertSame([['title' => 'desc']], $this->sorted);

        // Without a default order an unusable sort just leaves the collection as it is.
        $this->config['admin.list.options'] = [];
        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'length(hashed_password)'], true);
        self::assertSame([], $this->sorted);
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
    public function boolean_filters_follow_the_field_kind(): void
    {
        $this->rows = [
            ['key' => 'on', 'published' => true, 'country' => 'se'],
            ['key' => 'off', 'published' => null, 'country' => null],
        ];
        $filters = ['published' => ['eq' => 'no']];

        $result = $this->applyToRows($filters);

        // The toggle that was never set counts as off.
        self::assertSame(['off'], $result);
    }

    #[Test]
    public function every_export_format_leaves_out_secret_and_hidden_fields(): void
    {
        $this->rows = [[
            'key' => 'k1',
            'title' => 'Dune',
            'published' => true,
            'pin' => '1234',
            'tax_id' => 'SE-99',
            'twofa_secret' => 'JBSWY3DPEHPK3PXP',
            'header' => ['reset' => 'token', 'ok' => 'yes'],
        ]];

        foreach (['json', 'yaml', 'csv'] as $format) {
            $response = $this->controller->export($this->request(['format' => $format]));
            $body = (string) $response->getBody();

            foreach (['1234', 'SE-99', 'JBSWY3DPEHPK3PXP', 'token', 'pin', 'tax_id', 'twofa_secret'] as $leak) {
                self::assertStringNotContainsString($leak, $body, "{$format} leaks {$leak}");
            }
            self::assertStringContainsString('Dune', $body, $format);
        }

        // The rows that are left keep their other values.
        $json = json_decode((string) $this->controller->export($this->request(['format' => 'json']))->getBody(), true);
        self::assertSame(['title' => 'Dune', 'published' => true, 'header' => ['ok' => 'yes']], $json['k1']);

        $csv = (string) $this->controller->export($this->request(['format' => 'csv']))->getBody();
        self::assertSame('key,title,published,status', trim(explode("\n", substr($csv, 3))[0]));
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $filters = $this->invoke('knownFilters', [
            'title' => ['contains' => 'a'],
            'published' => ['eq' => '1'],
            'status' => ['eq' => 'open'],
            'key' => ['eq' => 'x'],
            'tax_id' => ['contains' => '9'],
        ], false);
        // `title` and `published` are list columns, `status` is not.
        self::assertSame(['title', 'published', 'key'], array_keys($filters));

        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'status'], false);
        self::assertSame([], $this->sorted);
        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'title'], false);
        self::assertSame([['title' => 'asc']], $this->sorted);
        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'updated_timestamp', 'order' => 'desc'], false);
        self::assertSame([['updated_timestamp' => 'desc']], $this->sorted);

        // With `read` the same sort applies.
        $this->sorted = [];
        $this->invoke('viewCollection', ['sort' => 'status'], true);
        self::assertSame([['status' => 'asc']], $this->sorted);
    }

    #[Test]
    public function the_metadata_filter_is_null_for_fields_a_list_only_caller_cannot_filter_on(): void
    {
        $byName = array_column($this->invoke('describeFields', false), null, 'name');

        // The list columns keep their filter, every other field loses it, secret ones included.
        self::assertSame('text', $byName['title']['filter']);
        self::assertSame('boolean', $byName['published']['filter']);
        self::assertNull($byName['status']['filter']);
        self::assertFalse($byName['status']['sortable']);
        self::assertNull($byName['pin']['filter']);
    }

    #[Test]
    public function a_list_without_columns_leaves_out_secret_and_hidden_fields(): void
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $object->method('jsonSerialize')->willReturn([
            'title' => 'Dune',
            'pin' => '1234',
            'tax_id' => 'SE-99',
            'twofa_secret' => 'JBSWY3DPEHPK3PXP',
            'header' => ['reset' => 'token', 'ok' => 'yes'],
        ]);
        $access = (new ReflectionMethod($this->controller, 'fieldInfo'))->invoke($this->controller, $this->directory)['full'];

        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        $row = $serialize->invoke($this->controller, $object, [], null, [], $access, true);

        self::assertSame(['key' => 'k1', 'title' => 'Dune', 'header' => ['ok' => 'yes']], $row);

        // A caller with list but not read gets the keys alone.
        self::assertSame(['key' => 'k1'], $serialize->invoke($this->controller, $object, [], null, [], $access, false));
    }

    #[Test]
    public function the_overview_reads_count_and_update_time_from_the_index(): void
    {
        $index = $this->createMock(FlexIndex::class);
        $index->method('count')->willReturn(10);
        $index->method('getTimestamps')->willReturn(['a' => 100, 'b' => 250, 'c' => 'bad']);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getIndex')->willReturn($index);
        // A site filter would hide unpublished objects from the collection; the overview must not ask for it.
        $directory->expects($this->never())->method('getCollection');

        $overview = new ReflectionMethod($this->controller, 'directoryOverview');

        self::assertSame(['count' => 10, 'updated' => 250], $overview->invoke($this->controller, $directory));
    }

    /**
     * Call a private controller method that takes the directory first.
     *
     * @param mixed ...$args
     * @return mixed
     */
    private function invoke(string $method, ...$args)
    {
        return (new ReflectionMethod($this->controller, $method))->invoke($this->controller, $this->directory, ...$args);
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     * @return list<string> Keys of the rows that pass.
     */
    private function applyToRows(array $filters): array
    {
        $objects = [];
        foreach ($this->rows as $row) {
            $object = $this->createMock(FlexObject::class);
            $object->method('getKey')->willReturn($row['key']);
            $object->method('getFormValue')->willReturnCallback(static fn (string $name) => $row[$name] ?? null);
            $object->method('getNestedProperty')->willReturn(null);
            $object->method('getProperty')->willReturnCallback(static fn (string $name) => $row[$name] ?? null);
            $objects[] = $object;
        }

        $passed = [];
        // Run the callback the controller builds against each object.
        $apply = new ReflectionMethod($this->controller, 'applyFilters');
        $collection = $this->createMock(GenericCollection::class);
        $collection->method('filter')->willReturnCallback(function (callable $callback) use ($objects, &$passed) {
            $passed = array_values(array_filter($objects, $callback));

            return $this->createMock(GenericCollection::class);
        });
        $apply->invoke($this->controller, $collection, $filters, $this->directory);

        return array_map(static fn ($object) => $object->getKey(), $passed);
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
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => 'books'],
            'api_user' => $user,
            default => $default,
        });

        return $request;
    }
}
