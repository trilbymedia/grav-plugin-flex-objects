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
    /** @var array<string, array<string, mixed>> Fields added to the blueprint by one test. */
    private array $extraFields = [];
    /** @var array<string, array<string, mixed>> Schema items added by one test. */
    private array $schemaItems = [];
    /** @var array<string, FlexDirectory> The other directories of the site. */
    private array $others = [];
    private string $type = 'books';
    private bool $initFails = false;
    private bool $super = true;
    /** @var list<string> Permissions of a caller that is not a super admin. */
    private array $granted = [];
    /** @var list<string>|null Keys of the last value sort, in order. */
    private ?array $selected = null;
    /** @var list<string> Actions the caller's account passes (`security@`). */
    private array $passes = [];
    /** @var list<array{0: string, 1: mixed}> Search calls: the text and the properties. */
    private array $searched = [];
    private bool $blueprintFails = false;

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
        $schema->method('getState')->willReturnCallback(fn () => ['items' => $this->schemaItems]);
        $this->blueprint->method('schema')->willReturn($schema);
        $this->blueprint->method('init')->willReturnCallback(function () {
            if ($this->initFails) {
                throw new \RuntimeException('data-options@ callback failed');
            }
            $this->initialised = true;

            return $this->blueprint;
        });
        $this->blueprint->method('fields')->willReturnCallback(fn () => [
            'title' => ['type' => 'text'],
            'published' => ['type' => 'toggle'],
            'status' => ['type' => 'select', 'data-options@' => '\Foo::options'],
            'tax_id' => ['type' => 'text', 'security@' => 'admin.tax'],
            'pin' => ['type' => 'password'],
            // `flex-ignore@: '!exists'` against the blank object the blueprint is initialised with.
            'flagged' => ['type' => 'text', 'validate' => $this->initialised ? ['ignore' => true] : []],
        ] + $this->extraFields);

        $this->directory = $this->createMock(FlexDirectory::class);
        $this->directory->method('getFlexType')->willReturnCallback(fn () => $this->type);
        $this->directory->method('isEnabled')->willReturn(true);
        $this->directory->method('getBlueprint')->willReturnCallback(fn () => $this->blueprintFails ? throw new \RuntimeException('Blueprint file is missing') : $this->blueprint);
        $this->directory->method('getSearchProperties')->willReturnCallback(fn () => $this->config['data.search.fields'] ?? []);
        $this->directory->method('createObject')->willReturn($this->createMock(FlexObject::class));
        $this->directory->method('getConfig')->willReturnCallback(fn (?string $key = null, $default = null) => $this->config[$key] ?? $default);
        $this->directory->method('getCollection')->willReturnCallback(fn () => $this->collection());

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturn($this->directory);
        $flex->method('getDirectories')->willReturnCallback(fn () => ['books' => $this->directory] + $this->others);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission', 'resolvePermission'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        // Like the real one, no shortcut for a super admin: the account has to hold the permission.
        $this->controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, [...$this->granted, ...$this->passes], true));
        $this->controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $this->controller->method('translateLabel')->willReturnArgument(0);
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function the_metadata_reads_an_initialised_blueprint(): void
    {
        $fields = $this->invoke('describeFields', $this->request([]));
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
    public function the_metadata_gives_no_options_or_relation_of_a_field_the_caller_may_not_read(): void
    {
        $this->extraFields = [
            'region' => ['type' => 'select', 'security@' => 'admin.tax', 'options' => ['eu' => 'EU', 'us' => 'US']],
            'owner' => ['type' => 'relation', 'to' => 'accounts', '@security' => ['admin.tax']],
            'shelf' => ['type' => 'select', 'options' => ['a' => 'A']],
        ];
        $this->config['admin.list.fields'] += ['region' => null, 'shelf' => null];

        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');
        self::assertArrayNotHasKey('options', $byName['region']);
        self::assertArrayNotHasKey('relation', $byName['owner']);
        self::assertSame(['a' => 'A'], $byName['shelf']['options']);

        [$types, $options] = $this->invoke('describeListFields', $this->config['admin.list.fields'], $this->request([]));
        self::assertSame('select', $types['region']);
        self::assertArrayNotHasKey('region', $options);
        self::assertSame(['a' => 'A'], $options['shelf']);

        // A caller who passes the rule gets them.
        $this->passes = ['admin.tax'];
        (new \ReflectionProperty(FlexApiController::class, 'fieldInfo'))->setValue($this->controller, []);
        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');
        self::assertSame(['eu' => 'EU', 'us' => 'US'], $byName['region']['options']);
        self::assertSame('accounts', $byName['owner']['relation']['to']);
        [, $options] = $this->invoke('describeListFields', $this->config['admin.list.fields'], $this->request([]));
        self::assertSame(['eu' => 'EU', 'us' => 'US'], $options['region']);
    }

    #[Test]
    public function filters_on_fields_the_caller_may_not_use_are_dropped(): void
    {
        $filters = $this->knownFilters([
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
            $this->view(['sort' => $sort], true);
            self::assertSame([['updated_timestamp' => 'desc']], $this->sorted, $sort);
            self::assertNull($this->selected, $sort);
        }

        $this->rows = [['key' => 'a', 'title' => 'Alpha'], ['key' => 'b', 'title' => 'Beta']];
        $this->sorted = [];
        $this->view(['sort' => 'title', 'order' => 'DESC'], true);
        self::assertSame([], $this->sorted);
        self::assertSame(['b', 'a'], $this->selected);

        // Without a default order an unusable sort just leaves the collection as it is.
        $this->config['admin.list.options'] = [];
        $this->sorted = [];
        $this->selected = null;
        $this->view(['sort' => 'length(hashed_password)'], true);
        self::assertSame([], $this->sorted);
        self::assertNull($this->selected);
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
        self::assertSame('key,title,published,status,flagged', trim(explode("\n", substr($csv, 3))[0]));
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $filters = $this->knownFilters([
            'title' => ['contains' => 'a'],
            'published' => ['eq' => '1'],
            'status' => ['eq' => 'open'],
            'key' => ['eq' => 'x'],
            'tax_id' => ['contains' => '9'],
        ], false);
        // `title` and `published` are list columns, `status` is not.
        self::assertSame(['title', 'published', 'key'], array_keys($filters));

        $this->rows = [['key' => 'a', 'title' => 'B', 'status' => 'open'], ['key' => 'b', 'title' => 'A', 'status' => 'closed']];
        $this->view(['sort' => 'status'], false);
        self::assertNull($this->selected);
        $this->view(['sort' => 'title'], false);
        self::assertSame(['b', 'a'], $this->selected);
        $this->sorted = [];
        $this->selected = null;
        $this->view(['sort' => 'updated_timestamp', 'order' => 'desc'], false);
        self::assertSame([['updated_timestamp' => 'desc']], $this->sorted);
        self::assertNull($this->selected);

        // With `read` the same sort applies.
        $this->view(['sort' => 'status'], true);
        self::assertSame(['b', 'a'], $this->selected);
    }

    #[Test]
    public function the_metadata_filter_is_null_for_fields_a_list_only_caller_cannot_filter_on(): void
    {
        $this->listOnly();
        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');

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
        $access = $this->access();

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

    #[Test]
    public function an_order_that_is_not_a_string_is_ignored_without_a_warning(): void
    {
        $this->rows = [['key' => 'a', 'title' => 'B'], ['key' => 'b', 'title' => 'A']];
        $this->view(['sort' => 'title', 'order' => ['desc']], true);

        // PHPUnit fails the test on the "Array to string conversion" warning the old cast raised.
        self::assertSame(['b', 'a'], $this->selected);
    }

    #[Test]
    public function the_column_chooser_is_told_which_fields_can_be_columns(): void
    {
        $this->extraFields = ['code' => ['type' => 'text', 'filter' => false], 'body' => ['type' => 'markdown'], 'owner' => ['type' => 'user']];

        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');
        // `filter: false` and a type without a filter still make a column.
        self::assertTrue($byName['code']['selectable']);
        self::assertNull($byName['code']['filter']);
        self::assertTrue($byName['owner']['selectable']);
        self::assertTrue($byName['status']['selectable']);
        // Editors, secrets and what `security@` took away do not.
        foreach (['body', 'pin', 'tax_id'] as $name) {
            self::assertFalse($byName[$name]['selectable'], $name);
        }

        // A list-only caller can only pick the list columns.
        $this->listOnly();
        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');
        self::assertTrue($byName['title']['selectable']);
        self::assertFalse($byName['code']['selectable']);
        self::assertFalse($byName['status']['selectable']);

        // And `fields=` agrees with the metadata.
        $access = $this->access();
        self::assertTrue($access->canSelect('code', true));
        self::assertFalse($access->canSelect('code', false));
    }

    #[Test]
    public function detail_rows_can_be_matched_exactly_by_the_foreign_key_of_a_relation(): void
    {
        // `owner` is a user field (no filter) and `code` has `filter: false`; the account directory lists orders
        // under a user, and `tax_id` is hidden from this caller.
        $this->extraFields = ['owner' => ['type' => 'user'], 'code' => ['type' => 'text', 'filter' => false]];
        $this->others = [
            'people' => $this->relatedDirectory('people', 'books', 'owner'),
            'cases' => $this->relatedDirectory('cases', 'books', 'tax_id'),
            'off' => $this->relatedDirectory('off', 'books', 'code', enabled: false),
            'elsewhere' => $this->relatedDirectory('elsewhere', 'authors', 'code'),
        ];

        $filters = $this->knownFilters([
            'owner' => ['eq' => 'alice', 'contains' => 'al'],
            'code' => ['eq' => 'x'],
            'tax_id' => ['eq' => '9'],
            'status' => ['eq' => 'open'],
        ], false);

        // The relation key takes an exact match only; the other fields stay out of reach of a list-only caller.
        self::assertSame(['owner' => ['eq' => 'alice']], $filters);

        // Contains and ranges on it are dropped altogether.
        self::assertSame([], $this->knownFilters(['owner' => ['contains' => 'al', 'from' => '1']], false));
        // With `read` the usual rules apply as well.
        self::assertSame(['owner' => ['eq' => 'alice'], 'status' => ['eq' => 'open']], $this->knownFilters(['owner' => ['eq' => 'alice'], 'status' => ['eq' => 'open'], 'code' => ['eq' => 'x']], true));
    }

    #[Test]
    public function list_columns_never_return_blocked_fields_or_the_secrets_inside_a_list(): void
    {
        $this->extraFields = ['connections' => ['type' => 'list', 'fields' => [
            '.name' => ['type' => 'text'],
            '.api_key' => ['type' => 'password'],
            '.cost' => ['type' => 'text', 'security@' => 'admin.tax'],
        ]]];
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $values = [
            'title' => 'Dune', 'tax_id' => 'SE-99', 'pin' => '1234', 'Twofa_Secret' => 'JBSW',
            'connections' => [['name' => 'a', 'api_key' => 'K1', 'cost' => 5], ['name' => 'b', 'api_key' => 'K2']],
        ];
        $object->method('getProperty')->willReturnCallback(static fn (string $name) => $values[$name] ?? null);
        $object->method('getNestedProperty')->willReturn(null);
        $access = $this->access();

        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        $row = $serialize->invoke($this->controller, $object, ['title', 'tax_id', 'pin', 'Twofa_Secret', 'connections'], null, [], $access, false);

        self::assertSame([
            'key' => 'k1',
            'title' => 'Dune',
            'tax_id' => null,
            'pin' => null,
            'Twofa_Secret' => null,
            'connections' => [['name' => 'a'], ['name' => 'b']],
        ], $row);

        // The same goes for a list without columns and for the export.
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $object->method('jsonSerialize')->willReturn($values);
        $row = $serialize->invoke($this->controller, $object, [], null, [], $access, true);
        self::assertSame(['key' => 'k1', 'title' => 'Dune', 'connections' => [['name' => 'a'], ['name' => 'b']]], $row);

        $this->rows = [['key' => 'k1'] + $values];
        $body = (string) $this->controller->export($this->request(['format' => 'json']))->getBody();
        foreach (['K1', 'K2', 'SE-99', '1234', 'JBSW'] as $leak) {
            self::assertStringNotContainsString($leak, $body, $leak);
        }
    }

    #[Test]
    public function an_account_directory_held_to_its_list_columns_still_blocks_secret_and_hidden_ones(): void
    {
        // A site lists `tax_id` (security@ took it away) and the password `pin` as account columns.
        $this->type = 'user-accounts';
        $this->config['admin.list.fields'] = ['title' => null, 'tax_id' => null, 'pin' => null];

        self::assertSame(['title'], array_keys($this->knownFilters(['title' => ['eq' => 'a'], 'tax_id' => ['contains' => '9'], 'pin' => ['contains' => '1'], 'status' => ['eq' => 'open']], true)));
        $access = $this->access();
        self::assertFalse($access->canSort('tax_id', true));
        self::assertFalse($access->canSort('pin', true));
        $byName = array_column($this->invoke('describeFields', $this->request([])), null, 'name');
        foreach (['tax_id', 'pin'] as $name) {
            self::assertFalse($byName[$name]['selectable'], $name);
            self::assertNull($byName[$name]['filter'], $name);
        }
        // Fields that are not list columns are not offered either.
        self::assertNull($byName['status']['filter']);
    }

    #[Test]
    public function a_blueprint_that_can_not_be_initialised_fails_closed(): void
    {
        $this->initFails = true;
        $this->config['admin.list.fields'] = ['title' => null, 'connections' => null, 'length(pin)' => null];

        // Filters and sort: the plain list columns.
        self::assertSame(['title', 'key'], array_keys($this->knownFilters(['title' => ['eq' => 'a'], 'pin' => ['eq' => '1'], 'tax_id' => ['eq' => '9'], 'length(pin)' => ['eq' => '4'], 'key' => ['eq' => 'k']], true)));
        $this->rows = [['key' => 'a', 'title' => 'B', 'pin' => '1'], ['key' => 'b', 'title' => 'A', 'pin' => '2']];
        $this->view(['sort' => 'pin'], true);
        self::assertNull($this->selected);
        self::assertFalse($this->access()->canSelect('tax_id', true));

        // List columns serialize, but no array comes back, and a list without columns gives the keys alone.
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $values = ['title' => 'Dune', 'connections' => [['name' => 'a', 'api_key' => 'K1']], 'tax_id' => 'SE-99', 'pin' => '1234'];
        $object->method('getProperty')->willReturnCallback(static fn (string $name) => $values[$name] ?? null);
        $object->method('jsonSerialize')->willReturn($values);
        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        self::assertSame(['key' => 'k1', 'title' => 'Dune', 'connections' => null], $serialize->invoke($this->controller, $object, ['title', 'connections'], null, [], $this->access(), true));
        self::assertSame(['key' => 'k1'], $serialize->invoke($this->controller, $object, [], null, [], $this->access(), true));

        // The export is refused with a pointer to the doctor.
        $this->rows = [['key' => 'k1'] + $values];
        try {
            $this->controller->export($this->request(['format' => 'json']));
            self::fail('The export went ahead without an initialised blueprint.');
        } catch (\Grav\Plugin\Api\Exceptions\ApiException $e) {
            self::assertSame(500, $e->getStatusCode());
            self::assertStringContainsString('flex-objects doctor books', $e->getMessage());
        }
    }

    #[Test]
    public function detail_relations_count_only_from_directories_the_caller_may_list_and_the_admin_shows(): void
    {
        $this->extraFields = ['owner' => ['type' => 'user'], 'code' => ['type' => 'text', 'filter' => false], 'ref' => ['type' => 'text', 'filter' => false]];
        $this->others = [
            // Switched off in the admin.
            'audit' => $this->relatedDirectory('audit', 'books', 'code', config: ['admin.disabled' => true]),
            // Declares its own permissions, which the caller's key does not cover.
            'cases' => $this->relatedDirectory('cases', 'books', 'ref', config: ['admin.permissions' => ['flex.cases' => []]]),
            'people' => $this->relatedDirectory('people', 'books', 'owner', config: ['admin.permissions' => ['flex.people' => []]]),
        ];

        $access = $this->access(['flex.books', 'flex.people.list']);
        self::assertTrue($access->canFilterExact('owner'));
        self::assertFalse($access->canFilterExact('code'));
        self::assertFalse($access->canFilterExact('ref'));
    }

    #[Test]
    public function the_generic_grant_in_a_key_scope_reaches_only_directories_without_their_own_permissions(): void
    {
        $allows = new ReflectionMethod($this->controller, 'flexScopeAllows');
        $request = $this->request([], ['api.access', 'admin.flex-object']);

        // `books` declares `flex.books`.
        self::assertFalse($allows->invoke($this->controller, $request, $this->directory, 'read'));
        self::assertFalse($allows->invoke($this->controller, $request, $this->directory, 'delete'));
        self::assertTrue($allows->invoke($this->controller, $this->request([], ['flex.books.read']), $this->directory, 'read'));

        // A directory with a generated group, and one with no permissions at all, still take it.
        $derived = $this->createMock(FlexDirectory::class);
        $derived->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === 'admin.permissions' ? ['flex.derived' => []] : $default);
        $derived->method('getLegacyAuthorizeRule')->willReturnCallback(static fn (string $scope, string $action) => "{$scope}.flex-object.{$action}");
        self::assertTrue($allows->invoke($this->controller, $request, $derived, 'read'));
        $bare = $this->createMock(FlexDirectory::class);
        $bare->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $default);
        $bare->method('getAuthorizeRule')->willReturnCallback(static fn (string $scope, string $action) => "{$scope}.flex-object.{$action}");
        self::assertTrue($allows->invoke($this->controller, $request, $bare, 'read'));

        // The API counterpart, `api.flex-object`, reaches the same directories and no others.
        $api = $this->request([], ['api.access', 'api.flex-object']);
        self::assertFalse($allows->invoke($this->controller, $api, $this->directory, 'read'));
        self::assertTrue($allows->invoke($this->controller, $api, $derived, 'read'));
        self::assertTrue($allows->invoke($this->controller, $api, $bare, 'read'));
    }

    #[Test]
    public function a_stored_array_never_matches_a_filter_and_sorts_as_empty(): void
    {
        $this->extraFields = ['meta' => ['type' => 'text'], 'tags' => ['type' => 'selectize']];
        $this->rows = [
            ['key' => 'map', 'meta' => ['password' => 'secret', 'env' => 'prod'], 'tags' => ['red', 'blue']],
            ['key' => 'plain', 'meta' => 'sec-plain', 'tags' => ['green']],
        ];

        // The map holds a value the caller may never read: filtering on its container is no way to it. Its other
        // plain values match like any multi-value field's.
        self::assertSame(['plain'], $this->applyToRows(['meta' => ['contains' => 'sec']]));
        self::assertSame(['map'], $this->applyToRows(['meta' => ['eq' => 'prod']]));
        // A list of plain values (tags) matches when one of them does.
        self::assertSame(['map'], $this->applyToRows(['tags' => ['eq' => 'blue']]));

        // Sorting compares the map as an empty value, whatever it holds.
        $this->view(['sort' => 'meta', 'order' => 'asc'], true);
        self::assertSame(['map', 'plain'], $this->selected);
        $this->view(['sort' => 'meta', 'order' => 'desc'], true);
        self::assertSame(['plain', 'map'], $this->selected);
    }

    #[Test]
    public function search_reads_only_the_search_fields_the_caller_may_read(): void
    {
        $this->config['data.search.fields'] = ['title', 'tax_id', 'pin', 'status', 'header.reset', 'key'];

        $this->searched = [];
        $this->view(['search' => 'SE-99'], true);
        self::assertSame([['SE-99', ['title', 'status', 'key']]], $this->searched);

        // A list-only caller searches the list columns (and the key) alone.
        $this->searched = [];
        $this->view(['search' => 'SE-99'], false);
        self::assertSame([['SE-99', ['title', 'key']]], $this->searched);

        // With no search field left there is no search at all, rather than one that matches nothing.
        $this->config['data.search.fields'] = ['tax_id', 'pin', 'status'];
        $this->searched = [];
        $this->view(['search' => 'SE-99'], false);
        self::assertSame([], $this->searched);
    }

    #[Test]
    public function a_default_order_on_a_blocked_field_is_not_applied(): void
    {
        foreach (['tax_id', 'pin', 'hashed_password', 'header.reset'] as $field) {
            $this->config['admin.list.options'] = ['order' => ['by' => $field, 'dir' => 'asc']];
            $this->sorted = [];
            $this->view([], true);
            $this->view(['order' => 'desc'], false);
            self::assertSame([], $this->sorted, $field);
        }

        // The directory's own order is the author's: a field that is not a list column still sorts a list-only caller,
        // by value, as a sort the request names would.
        $this->config['admin.list.options'] = ['order' => ['by' => 'status', 'dir' => 'desc']];
        $this->rows = [['key' => 'a', 'status' => 'open'], ['key' => 'b', 'status' => 'closed'], ['key' => 'c', 'status' => 'open']];
        $this->sorted = [];
        $this->selected = null;
        $this->view([], false);
        self::assertSame([], $this->sorted);
        self::assertSame(['a', 'c', 'b'], $this->selected);
    }

    #[Test]
    public function a_value_sort_is_natural_and_total_so_pages_never_overlap(): void
    {
        $this->extraFields = ['score' => ['type' => 'text']];
        $this->config['admin.list.fields']['score'] = null;
        $this->rows = [
            ['key' => 'a', 'title' => 'alpha'], ['key' => 'b', 'title' => 'Beta'],
            ['key' => 'c', 'title' => 'Item 2'], ['key' => 'd', 'title' => 'Item 10'],
        ];
        $this->view(['sort' => 'title'], true);
        self::assertSame(['a', 'b', 'c', 'd'], $this->selected);
        $this->view(['sort' => 'title', 'order' => 'desc'], true);
        self::assertSame(['d', 'c', 'b', 'a'], $this->selected);

        // Mixed values: nulls (arrays and objects that are not strings among them) first, numbers, then strings in
        // natural order; equal values by key. Descending is the exact reverse, keys still ascending among equals.
        $this->rows = [
            ['key' => 'k1', 'score' => -5], ['key' => 'k2', 'score' => null], ['key' => 'k3', 'score' => 10],
            ['key' => 'k4', 'score' => '2a'], ['key' => 'k5', 'score' => '9'], ['key' => 'k6', 'score' => ['x' => 1]],
            ['key' => 'k7', 'score' => new \DateTimeImmutable('2026-01-01')], ['key' => 'k8', 'score' => 10],
            ['key' => 'k9', 'score' => true],
        ];
        $this->view(['sort' => 'score'], true);
        self::assertSame(['k2', 'k6', 'k7', 'k1', 'k9', 'k3', 'k8', 'k4', 'k5'], $this->selected);
        $this->view(['sort' => 'score', 'order' => 'desc'], true);
        self::assertSame(['k5', 'k4', 'k3', 'k8', 'k9', 'k1', 'k2', 'k6', 'k7'], $this->selected);

        // A filter on such an object just does not match.
        self::assertSame([], $this->applyToRows(['score' => ['eq' => '2026-01-01']]));
    }

    #[Test]
    public function a_scoped_key_only_reads_a_guarded_field_when_its_scopes_carry_the_rule(): void
    {
        // The account behind the key passes `admin.tax`.
        $this->passes = ['admin.tax'];

        self::assertFalse($this->access()->isBlocked('tax_id'));
        self::assertTrue($this->access(['api.access', 'flex.books.read'])->isBlocked('tax_id'));
        self::assertFalse($this->access(['api.access', 'flex.books.read', 'admin.tax'])->isBlocked('tax_id'));
        self::assertFalse($this->access(['admin'])->isBlocked('tax_id'));
        self::assertFalse($this->access(['*'])->isBlocked('tax_id'));

        // An account that fails the rule never reads it, whatever the key carries.
        $this->passes = [];
        self::assertTrue($this->access(['*'])->isBlocked('tax_id'));
    }

    #[Test]
    public function a_field_left_out_of_saving_is_still_read(): void
    {
        $this->config['admin.list.fields']['flagged'] = null;
        $access = $this->access();

        self::assertFalse($access->isBlocked('flagged'));
        self::assertTrue($access->canFilter('flagged', false));
        self::assertTrue($access->canSort('flagged', false));
        self::assertSame('x', $access->columnValue('flagged', 'x'));
    }

    #[Test]
    public function a_blueprint_that_can_not_be_initialised_still_blocks_secret_and_guarded_columns(): void
    {
        $this->initFails = true;
        // `pin` and `tax_id` are columns here; tax_id's rule can't be checked, so it counts as failed.
        $this->passes = ['admin.tax'];
        $this->config['admin.list.fields'] = ['title' => null, 'pin' => null, 'tax_id' => null];
        $this->others = ['people' => $this->relatedDirectory('people', 'books', 'tax_id')];
        $this->config['admin.list.detail'] = ['enabled' => true, 'title' => 'T', 'label' => 'L', 'relation' => ['type' => 'people', 'local_key' => 'tax_id', 'foreign_key' => 'owner']];

        self::assertSame(['title'], array_keys($this->knownFilters(['title' => ['eq' => 'a'], 'pin' => ['eq' => '1'], 'tax_id' => ['eq' => '9']], true)));
        $this->rows = [['key' => 'a', 'title' => 'B', 'tax_id' => '2'], ['key' => 'b', 'title' => 'A', 'tax_id' => '1']];
        $this->view(['sort' => 'tax_id'], true);
        self::assertNull($this->selected);

        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $values = ['title' => 'Dune', 'tax_id' => 'SE-99', 'pin' => '1234'];
        $object->method('getProperty')->willReturnCallback(static fn (string $name) => $values[$name] ?? null);
        $object->method('getFormValue')->willReturnCallback(static fn (string $name) => $values[$name] ?? null);
        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        $detail = ['title' => 'T', 'label' => 'L', 'limit' => 5, 'actions' => [], 'can_edit' => true, 'can_delete' => true, 'relation' => ['type' => 'people', 'local_key' => 'tax_id', 'foreign_key' => 'owner', 'sort' => []]];
        self::assertSame(['key' => 'k1', 'title' => 'Dune', 'pin' => null, 'tax_id' => null], $serialize->invoke($this->controller, $object, ['title', 'pin', 'tax_id'], $detail, [], $this->access(), true));
    }

    #[Test]
    public function a_blueprint_whose_fields_can_not_be_read_returns_the_key_alone(): void
    {
        $this->blueprintFails = true;
        $this->config['admin.list.fields'] = ['title' => null, 'key' => null, 'tax_id' => null];

        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k1');
        $values = ['title' => 'Dune', 'key' => 'k1', 'tax_id' => 'SE-99'];
        $object->method('getProperty')->willReturnCallback(static fn (string $name) => $values[$name] ?? null);
        $serialize = new ReflectionMethod($this->controller, 'serializeForList');
        self::assertSame(['key' => 'k1', 'title' => null, 'tax_id' => null], $serialize->invoke($this->controller, $object, ['title', 'key', 'tax_id'], null, [], $this->access(), true));
        self::assertSame(['key'], array_keys($this->knownFilters(['title' => ['eq' => 'a'], 'key' => ['eq' => 'k1']], true)));
    }

    #[Test]
    public function a_list_column_the_blueprint_does_not_declare_can_be_filtered_and_sorted(): void
    {
        $this->config['admin.list.fields'] = ['title' => null, 'legacy_code' => null];

        self::assertSame(['legacy_code'], array_keys($this->knownFilters(['legacy_code' => ['eq' => 'x']], false)));
        $this->rows = [['key' => 'a', 'legacy_code' => 'Z'], ['key' => 'b', 'legacy_code' => 'A']];
        $this->view(['sort' => 'legacy_code'], false);
        self::assertSame(['b', 'a'], $this->selected);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function relatedDirectory(string $type, string $relatedType, string $foreignKey, bool $enabled = true, array $config = []): FlexDirectory
    {
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('isEnabled')->willReturn($enabled);
        $config['admin.list.detail'] = ['enabled' => true, 'relation' => ['type' => $relatedType, 'local_key' => 'username', 'foreign_key' => $foreignKey]];
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $config[$key] ?? $default);

        return $directory;
    }

    /**
     * A caller that may list books but not read them.
     */
    private function listOnly(): void
    {
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list'];
    }

    /**
     * @param list<string>|null $scopes
     */
    private function access(?array $scopes = null): \Grav\Plugin\FlexObjects\Api\FieldAccess
    {
        // One controller serves one request: forget what the last call worked out.
        (new \ReflectionProperty(FlexApiController::class, 'fieldInfo'))->setValue($this->controller, []);

        return $this->invoke('fieldInfo', $this->request([], $scopes))['access'];
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     * @return array<string, array<string, mixed>>
     */
    private function knownFilters(array $filters, bool $mayRead): array
    {
        return (new ReflectionMethod($this->controller, 'knownFilters'))->invoke($this->controller, $this->access(), $filters, $mayRead);
    }

    /**
     * Run the list view over the rows; the order of a value sort ends up in $selected, a collection sort in $sorted.
     *
     * @param array<string, mixed> $query
     */
    private function view(array $query, bool $mayRead): void
    {
        $this->selected = null;
        $this->invoke('viewCollection', $query, $this->access(), $mayRead);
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
        $apply->invoke($this->controller, $collection, $filters, $this->access());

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
            $object->method('getFormValue')->willReturnCallback(static fn (string $name) => $data[$name] ?? null);
            $objects[$row['key']] = $object;
        }

        $collection = $this->createMock(GenericCollection::class);
        $collection->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator($objects));
        $collection->method('sort')->willReturnCallback(function (array $order) use ($collection) {
            $this->sorted[] = $order;

            return $collection;
        });
        $collection->method('select')->willReturnCallback(function (array $keys) use ($collection) {
            $this->selected = $keys;

            return $collection;
        });
        $collection->method('search')->willReturnCallback(function (string $search, $properties = null) use ($collection) {
            $this->searched[] = [$search, $properties];

            return $collection;
        });

        return $collection;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string>|null $scopes The API key's scopes.
     */
    private function request(array $query, ?array $scopes = null): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $type = $this->type;
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => $type],
            'api_user' => $user,
            'api_key_scopes' => $scopes ?? $default,
            default => $default,
        });

        return $request;
    }
}
