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

// The blueprint form the rule table uses.
require_once __DIR__ . '/FieldAccessTest.php';

/**
 * What the list endpoint lets a caller filter on, sort by and get back, and what an export leaves out, driven
 * through the endpoints themselves.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerFieldAccessTest extends TestCase
{
    private FlexApiController&MockObject $controller;
    private FlexDirectory&MockObject $directory;
    private string $type = 'books';
    private bool $initFails = false;
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    /** @var array<string, mixed> */
    private array $config = [];
    /** @var array<string, array<string, mixed>> The blueprint form as initialised for the caller. */
    private array $form = [];
    /** @var list<array<string, mixed>> */
    private array $sorted = [];
    /** @var array<string, FlexDirectory> */
    private array $others = [];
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
        $this->form = FieldAccessTest::FORM;

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('getState')->willReturnCallback(fn () => ['items' => $this->schemaItems($this->form)]);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);
        $blueprint->method('fields')->willReturnCallback(fn () => $this->form);
        $blueprint->method('init')->willReturnCallback(function () use ($blueprint) {
            if ($this->initFails) {
                throw new \RuntimeException('data-options@ callback failed');
            }

            return $blueprint;
        });

        $this->directory = $this->createMock(FlexDirectory::class);
        $this->directory->method('getFlexType')->willReturnCallback(fn () => $this->type);
        $this->directory->method('isEnabled')->willReturn(true);
        $this->directory->method('getBlueprint')->willReturnCallback(fn () => $this->blueprintFails ? throw new \RuntimeException('Blueprint file is missing') : $blueprint);
        $this->directory->method('getSearchProperties')->willReturnCallback(fn () => $this->config['data.search.fields'] ?? []);
        $this->directory->method('createObject')->willReturn($this->createMock(FlexObject::class));
        $this->directory->method('getConfig')->willReturnCallback(fn (?string $key = null, $default = null) => $this->config[$key] ?? $default);
        $this->directory->method('getCollection')->willReturnCallback(fn () => $this->collection($this->objects()));

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturn($this->directory);
        $flex->method('getDirectories')->willReturnCallback(fn () => ['books' => $this->directory] + $this->others);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturn(true);
        // Like the real one, no shortcut for a super admin: the account has to hold the permission.
        $this->controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->passes, true));
        $this->controller->method('translateLabel')->willReturnArgument(0);

        $this->rows = [
            ['key' => 'a1', 'title' => 'Alpha', 'published' => true, 'year' => 2001, 'pin' => '1111', 'cost_center' => 'CC-A',
                'connections' => [['name' => 'x', 'api_key' => 'KEY-A', 'cost' => 'COST-A']], 'billing' => ['card_last4' => '4242'],
                'meta' => ['password' => 'META-PW', 'env' => 'prod'], 'header' => ['title' => 'HA', 'reset' => 'TOKEN-A']],
            ['key' => 'b2', 'title' => 'Beta', 'published' => true, 'year' => 1999, 'pin' => '2222', 'cost_center' => 'CC-B',
                'connections' => [['name' => 'y', 'api_key' => 'KEY-B', 'cost' => 'COST-B']], 'billing' => ['card_last4' => '1111'],
                'meta' => 'plain', 'header' => ['title' => 'HB', 'reset' => 'TOKEN-B']],
        ];
    }

    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function a_filter_on_a_blocked_or_undeclared_path_is_ignored(): void
    {
        $filters = [
            ['connections.0.api_key' => 'KEY-A'], ['connections.api_key' => 'KEY-A'], ['connections.0.cost' => 'COST-A'],
            ['billing.card_last4' => '4242'], ['cost_center' => 'CC-A'], ['internal' => 'x'], ['pin' => '1111'],
            ['header.reset' => 'TOKEN-A'], ['meta.env' => 'prod'], ['connections.0.name' => 'x'], ['Twofa_Secret' => 'A'],
        ];
        foreach ($filters as $filter) {
            self::assertSame(['a1', 'b2'], $this->keys(['filters' => $filter]), json_encode($filter));
        }

        self::assertSame(['b2'], $this->keys(['filters' => ['title' => 'Beta']]));
        self::assertSame(['a1'], $this->keys(['filters' => ['header.title' => 'HA']]));
    }

    #[Test]
    public function a_stored_map_matches_on_its_readable_values_and_a_list_of_values_does_too(): void
    {
        // `meta` stores a map with a credential inside on a1: the credential never matches, its other values do.
        $this->form['meta'] = ['type' => 'text'];
        self::assertSame([], $this->keys(['filters' => ['meta' => 'META-PW']]));
        self::assertSame(['a1'], $this->keys(['filters' => ['meta' => 'prod']]));
        self::assertSame(['b2'], $this->keys(['filters' => ['meta' => 'plain']]));
        // A map that holds another array never matches.
        $this->rows[0]['meta'] = ['env' => 'prod', 'deep' => ['x' => 1]];
        self::assertSame([], $this->keys(['filters' => ['meta' => 'prod']]));

        $this->form['tags'] = ['type' => 'selectize'];
        $this->rows[0]['tags'] = ['red', 'blue'];
        $this->rows[1]['tags'] = ['green'];
        self::assertSame(['a1'], $this->keys(['filters' => ['tags' => 'blue']]));
        self::assertSame(['a1', 'b2'], $this->keys(['filters' => ['tags' => ['green', 'red']]]));
    }

    #[Test]
    public function a_sort_on_a_blocked_path_or_a_container_uses_the_default_order(): void
    {
        $this->config['admin.list.options'] = ['order' => ['by' => 'updated_timestamp', 'dir' => 'desc']];

        foreach (['connections.0.api_key', 'connections.api_key', 'billing.card_last4', 'cost_center', 'pin', 'connections', 'meta', 'header', 'length(hashed_password)', 'twofa_secret', 'bogus'] as $sort) {
            $this->sorted = [];
            $this->index(['sort' => $sort, 'order' => 'desc']);
            self::assertSame([['updated_timestamp' => 'desc']], $this->sorted, $sort);
        }

        // A field is sorted by its value; the collection sort is only for the storage properties and the default.
        self::assertSame(['a1', 'b2'], $this->keys(['sort' => 'title']));
        self::assertSame(['b2', 'a1'], $this->keys(['sort' => 'title', 'order' => 'desc']));
        self::assertSame(['b2', 'a1'], $this->keys(['sort' => 'year']));
    }

    #[Test]
    public function a_stored_array_sorts_as_empty(): void
    {
        $this->form['meta'] = ['type' => 'text'];

        // a1's `meta` is a map: it sorts before any value, whatever it holds.
        self::assertSame(['a1', 'b2'], $this->keys(['sort' => 'meta']));
        self::assertSame(['b2', 'a1'], $this->keys(['sort' => 'meta', 'order' => 'desc']));
    }

    #[Test]
    public function list_columns_never_return_a_blocked_path_or_what_lies_under_one(): void
    {
        $this->config['admin.list.fields'] = array_fill_keys(['title', 'connections', 'connections.0.api_key', 'billing.card_last4', 'cost_center', 'pin', 'meta', 'Twofa_Secret'], null);

        $row = $this->index([])[0];

        self::assertSame([
            'key' => 'a1',
            'title' => 'Alpha',
            'connections' => [['name' => 'x']],
            'connections.0.api_key' => null,
            'billing.card_last4' => null,
            'cost_center' => null,
            'pin' => null,
            'meta' => ['env' => 'prod'],
            'Twofa_Secret' => null,
        ], $row);
    }

    #[Test]
    public function the_export_and_a_list_without_columns_leave_out_every_blocked_path(): void
    {
        $body = (string) $this->controller->export($this->request([]))->getBody();
        foreach (['KEY-A', 'COST-A', '4242', 'CC-A', '1111', 'META-PW', 'TOKEN-A'] as $leak) {
            self::assertStringNotContainsString($leak, $body, "export leaks {$leak}");
        }
        self::assertStringContainsString('Alpha', $body);
        self::assertStringContainsString('prod', $body);

        $this->config['admin.list.fields'] = [];
        $row = $this->index([])[0];
        self::assertSame(['key' => 'a1', 'title' => 'Alpha', 'published' => true, 'year' => 2001, 'connections' => [['name' => 'x']], 'meta' => ['env' => 'prod'], 'header' => ['title' => 'HA']], $row);

        // A caller who may list but not read gets the keys alone.
        self::assertSame([['key' => 'a1'], ['key' => 'b2']], $this->index([], ['flex.books.list']));
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $scopes = ['flex.books.list'];

        self::assertSame(['a1', 'b2'], array_column($this->index(['filters' => ['year' => '1999']], $scopes), 'key'));
        self::assertSame(['b2'], array_column($this->index(['filters' => ['title' => 'Beta']], $scopes), 'key'));
        self::assertSame(['a1', 'b2'], array_column($this->index(['sort' => 'year'], $scopes), 'key'));
        self::assertSame(['b2', 'a1'], array_column($this->index(['sort' => 'title', 'order' => 'desc'], $scopes), 'key'));
    }

    #[Test]
    public function an_account_directory_keeps_the_blocked_rules_on_its_list_columns(): void
    {
        $this->type = 'user-accounts';
        $this->config['admin.list.fields'] = ['title' => null, 'pin' => null, 'cost_center' => null];

        foreach ([['pin' => '1111'], ['cost_center' => 'CC-A'], ['year' => '1999']] as $filter) {
            self::assertSame(['a1', 'b2'], $this->keys(['filters' => $filter]), json_encode($filter));
        }
        self::assertSame(['b2'], $this->keys(['filters' => ['title' => 'Beta']]));
    }

    #[Test]
    public function detail_rows_match_a_declared_foreign_key_exactly_from_listable_directories(): void
    {
        $this->others = [
            'people' => $this->relatedDirectory('people', 'year'),
            'audit' => $this->relatedDirectory('audit', 'header.title', ['admin.disabled' => true]),
            'cases' => $this->relatedDirectory('cases', 'header.title', ['admin.permissions' => ['flex.cases' => []]]),
            'vault' => $this->relatedDirectory('vault', 'pin'),
        ];
        $scopes = ['flex.books.list', 'flex.people.list', 'flex.audit.list', 'admin.flex-object.list'];

        // `year` is not a list column, so only the relation opens it, exactly.
        self::assertSame(['b2'], array_column($this->index(['filters' => ['year' => '1999']], $scopes), 'key'));
        // Not from a directory switched off in the admin, one the caller may not list, or onto a blocked field.
        self::assertSame(['a1', 'b2'], array_column($this->index(['filters' => ['header.title' => 'HA']], $scopes), 'key'));
        self::assertSame(['a1', 'b2'], array_column($this->index(['filters' => ['pin' => '1111']], $scopes), 'key'));
    }

    #[Test]
    public function a_blueprint_whose_fields_can_not_be_read_returns_the_key_alone(): void
    {
        $this->blueprintFails = true;
        $this->config['admin.list.fields'] = ['title' => null, 'connections' => null];

        self::assertSame([
            ['key' => 'a1', 'title' => null, 'connections' => null],
            ['key' => 'b2', 'title' => null, 'connections' => null],
        ], $this->index([]));
        self::assertSame(['a1', 'b2'], $this->keys(['filters' => ['title' => 'Beta']]));
        self::assertSame(['b2'], $this->keys(['filters' => ['key' => 'b2']]));

        $this->config['admin.list.fields'] = [];
        self::assertSame([['key' => 'a1'], ['key' => 'b2']], $this->index([]));

        try {
            $this->controller->export($this->request([]));
            self::fail('The export went ahead without the blueprint.');
        } catch (\Grav\Plugin\Api\Exceptions\ApiException $e) {
            self::assertSame(500, $e->getStatusCode());
        }
    }

    #[Test]
    public function a_failing_data_options_call_does_not_change_the_list(): void
    {
        // The list reads the fields as declared; nothing is initialised, so a broken callback can't get in the way.
        $this->initFails = true;

        self::assertSame(['b2'], $this->keys(['filters' => ['title' => 'Beta']]));
        self::assertSame(['a1', 'b2'], $this->keys(['filters' => ['pin' => '1111']]));
    }

    #[Test]
    public function search_reads_only_the_search_fields_the_caller_may_read(): void
    {
        $this->config['data.search.fields'] = ['title', 'pin', 'internal', 'cost_center', 'year', 'header.reset', 'key'];

        $this->searched = [];
        $this->index(['search' => 'CC-A']);
        self::assertSame([['CC-A', ['title', 'year', 'key']]], $this->searched);

        // A list-only caller searches the list columns (and the key) alone.
        $this->searched = [];
        $this->index(['search' => 'CC-A'], ['flex.books.list']);
        self::assertSame([['CC-A', ['title', 'key']]], $this->searched);

        // With no search field left there is no search at all, rather than one that matches nothing.
        $this->config['data.search.fields'] = ['pin', 'cost_center', 'year'];
        $this->searched = [];
        self::assertSame(['a1', 'b2'], array_column($this->index(['search' => 'CC-A'], ['flex.books.list']), 'key'));
        self::assertSame([], $this->searched);
    }

    #[Test]
    public function a_default_order_on_a_blocked_field_is_not_applied(): void
    {
        foreach (['pin', 'cost_center', 'connections.0.api_key', 'hashed_password'] as $field) {
            $this->config['admin.list.options'] = ['order' => ['by' => $field, 'dir' => 'asc']];
            $this->sorted = [];
            $this->index([]);
            $this->index(['order' => 'desc'], ['flex.books.list']);
            self::assertSame([], $this->sorted, $field);
        }

        // The directory's own order is the author's: a field that is not a list column still sorts a list-only caller.
        $this->config['admin.list.options'] = ['order' => ['by' => 'year', 'dir' => 'desc']];
        $this->sorted = [];
        $this->index([], ['flex.books.list']);
        self::assertSame([['year' => 'desc']], $this->sorted);
    }

    #[Test]
    public function a_value_sort_is_natural_and_total_so_pages_never_overlap(): void
    {
        $this->rows = [
            ['key' => 'a', 'title' => 'alpha'], ['key' => 'b', 'title' => 'Beta'],
            ['key' => 'c', 'title' => 'Item 2'], ['key' => 'd', 'title' => 'Item 10'],
        ];
        self::assertSame(['a', 'b', 'c', 'd'], $this->keys(['sort' => 'title']));
        self::assertSame(['d', 'c', 'b', 'a'], $this->keys(['sort' => 'title', 'order' => 'desc']));

        // Mixed values: nulls (arrays and objects that are not strings among them) first, numbers, then strings in
        // natural order; equal values by key. Descending is the exact reverse, keys still ascending among equals.
        $this->form['score'] = ['type' => 'text'];
        $this->rows = [
            ['key' => 'k1', 'score' => -5], ['key' => 'k2', 'score' => null], ['key' => 'k3', 'score' => 10],
            ['key' => 'k4', 'score' => '2a'], ['key' => 'k5', 'score' => '9'], ['key' => 'k6', 'score' => ['x' => 1]],
            ['key' => 'k7', 'score' => new \DateTimeImmutable('2026-01-01')], ['key' => 'k8', 'score' => 10],
            ['key' => 'k9', 'score' => true],
        ];
        self::assertSame(['k2', 'k6', 'k7', 'k1', 'k9', 'k3', 'k8', 'k4', 'k5'], $this->keys(['sort' => 'score']));
        self::assertSame(['k5', 'k4', 'k3', 'k8', 'k9', 'k1', 'k2', 'k6', 'k7'], $this->keys(['sort' => 'score', 'order' => 'desc']));
        // Pages of two cover every row once.
        $pages = [];
        foreach ([1, 2, 3, 4, 5] as $page) {
            $pages = array_merge($pages, array_column($this->index(['sort' => 'score', 'page' => $page, 'per_page' => 2]), 'key'));
        }
        self::assertSame(['k2', 'k6', 'k7', 'k1', 'k9', 'k3', 'k8', 'k4', 'k5'], $pages);

        // A filter on an object that is not a string just does not match.
        self::assertSame([], $this->keys(['filters' => ['score' => '2026-01-01']]));
    }

    #[Test]
    public function a_scoped_key_only_reads_a_guarded_field_when_its_scopes_carry_the_rule(): void
    {
        // The account behind the key passes `admin.secret`, which guards `cost_center`.
        $this->passes = ['admin.secret'];
        $this->config['admin.list.fields'] = ['title' => null, 'cost_center' => null];

        self::assertSame('CC-A', $this->index([])[0]['cost_center']);
        self::assertNull($this->index([], ['api.access', 'flex.books'])[0]['cost_center']);
        self::assertSame('CC-A', $this->index([], ['api.access', 'flex.books', 'admin.secret'])[0]['cost_center']);
        self::assertSame('CC-A', $this->index([], ['*'])[0]['cost_center']);

        // An account that fails the rule never reads it, whatever the key carries.
        $this->passes = [];
        self::assertNull($this->index([], ['*'])[0]['cost_center']);
    }

    #[Test]
    public function a_field_left_out_of_saving_is_still_read(): void
    {
        $this->config['admin.list.fields'] = ['title' => null, 'skipped' => null];
        $this->rows[0]['skipped'] = 'yes';
        $this->rows[1]['skipped'] = 'no';

        self::assertSame('yes', $this->index([])[0]['skipped']);
        self::assertSame(['b2'], $this->keys(['filters' => ['skipped' => 'no']]));
        self::assertSame(['b2', 'a1'], $this->keys(['sort' => 'skipped']));
    }

    #[Test]
    public function checkboxes_match_on_their_values_whatever_the_keys(): void
    {
        $this->form['features'] = ['type' => 'checkboxes'];
        $this->rows[0]['features'] = ['wifi' => 'wifi', 'pool' => 'pool'];
        $this->rows[1]['features'] = [1 => 'parking'];

        self::assertSame(['a1'], $this->keys(['filters' => ['features' => 'wifi']]));
        self::assertSame(['b2'], $this->keys(['filters' => ['features' => 'parking']]));
        self::assertSame([], $this->keys(['filters' => ['features' => 'pool-key']]));

        // A credential kept inside such an array is no way to match it.
        $this->form['meta'] = ['type' => 'text'];
        self::assertSame([], $this->keys(['filters' => ['meta' => 'META-PW']]));
        self::assertSame(['a1'], $this->keys(['filters' => ['meta' => 'prod']]));
    }

    #[Test]
    public function a_list_column_the_blueprint_does_not_declare_can_be_filtered_and_sorted(): void
    {
        $this->config['admin.list.fields'] = ['title' => null, 'legacy_code' => null];
        $this->rows[0]['legacy_code'] = 'Z';
        $this->rows[1]['legacy_code'] = 'A';

        self::assertSame(['b2'], array_column($this->index(['filters' => ['legacy_code' => 'A']], ['flex.books.list']), 'key'));
        self::assertSame(['b2', 'a1'], array_column($this->index(['sort' => 'legacy_code'], ['flex.books.list']), 'key'));
    }

    #[Test]
    public function the_generic_grant_in_a_key_scope_reaches_only_directories_without_their_own_permissions(): void
    {
        $allows = new ReflectionMethod($this->controller, 'flexScopeAllows');
        $request = $this->request([], ['api.access', 'admin.flex-object']);

        self::assertFalse($allows->invoke($this->controller, $request, $this->directory, 'read'));
        self::assertTrue($allows->invoke($this->controller, $this->request([], ['flex.books.read']), $this->directory, 'read'));

        $bare = $this->createMock(FlexDirectory::class);
        $bare->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $default);
        self::assertTrue($allows->invoke($this->controller, $request, $bare, 'read'));
    }

    #[Test]
    public function an_object_never_gives_up_a_credential_value(): void
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn('k');
        $object->method('getFormValue')->willReturn(null);
        $object->method('getNestedProperty')->willReturn('JBSWY3DPEHPK3PXP');
        $object->method('getProperty')->willReturn('JBSWY3DPEHPK3PXP');

        $value = new ReflectionMethod($this->controller, 'getObjectValue');
        foreach (['twofa_secret', 'hashed_password', 'password', 'reset', 'activation_token', 'profile.password'] as $name) {
            self::assertNull($value->invoke($this->controller, $object, $name), $name);
        }
        self::assertSame('k', $value->invoke($this->controller, $object, 'key'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function relatedDirectory(string $type, string $foreignKey, array $config = []): FlexDirectory
    {
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('isEnabled')->willReturn(true);
        $config['admin.list.detail'] = ['enabled' => true, 'relation' => ['type' => 'books', 'local_key' => 'username', 'foreign_key' => $foreignKey]];
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $config[$key] ?? $default);

        return $directory;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string>|null $scopes
     * @return list<array<string, mixed>>
     */
    private function index(array $query, ?array $scopes = null): array
    {
        $controller = clone $this->controller;
        $body = json_decode((string) $controller->index($this->request($query, $scopes))->getBody(), true);

        return $body['data'];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private function keys(array $query): array
    {
        return array_column($this->index($query), 'key');
    }

    /**
     * @return array<string, FlexObject&MockObject>
     */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->rows as $row) {
            $object = $this->createMock(FlexObject::class);
            $object->method('getKey')->willReturn($row['key']);
            $data = $row;
            unset($data['key']);
            $nested = static function (string $name) use ($data) {
                $value = $data;
                foreach (explode('.', $name) as $part) {
                    if (!is_array($value) || !array_key_exists($part, $value)) {
                        return null;
                    }
                    $value = $value[$part];
                }

                return $value;
            };
            $object->method('jsonSerialize')->willReturn($data);
            $object->method('getProperty')->willReturnCallback(static fn (string $name) => $data[$name] ?? null);
            $object->method('getNestedProperty')->willReturnCallback($nested);
            $object->method('getFormValue')->willReturnCallback($nested);
            $objects[$row['key']] = $object;
        }

        return $objects;
    }

    /**
     * @param array<string, FlexObject&MockObject> $objects
     */
    private function collection(array $objects): GenericCollection&MockObject
    {
        $collection = $this->createMock(GenericCollection::class);
        $collection->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator($objects));
        $collection->method('count')->willReturn(count($objects));
        $collection->method('slice')->willReturnCallback(static fn (int $offset, ?int $length = null) => array_slice($objects, $offset, $length, true));
        $collection->method('filter')->willReturnCallback(fn (callable $callback) => $this->collection(array_filter($objects, $callback)));
        $collection->method('select')->willReturnCallback(function (array $keys) use ($objects) {
            $selected = [];
            foreach ($keys as $key) {
                $selected[$key] = $objects[$key];
            }

            return $this->collection($selected);
        });
        $collection->method('sort')->willReturnCallback(function (array $order) use ($collection) {
            $this->sorted[] = $order;

            return $collection;
        });
        $collection->method('search')->willReturnCallback(function (string $search, $properties = null) use ($collection) {
            $this->searched[] = [$search, $properties];

            return $collection;
        });

        return $collection;
    }

    /**
     * The schema items the same form has (older code paths read them).
     *
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, array<string, mixed>>
     */
    private function schemaItems(array $fields, string $prefix = ''): array
    {
        $items = [];
        foreach ($fields as $name => $field) {
            $name = $prefix !== '' ? $prefix . '.' . ltrim((string) $name, '.') : ltrim((string) $name, '.');
            if (in_array($field['type'] ?? null, ['section', 'tabs', 'tab'], true)) {
                $items += $this->schemaItems($field['fields'] ?? [], $prefix);
                continue;
            }
            $items[$name] = $field;
            if (isset($field['fields'])) {
                $items += $this->schemaItems($field['fields'], $name);
            }
        }

        return $items;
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
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => $this->type],
            'api_user' => $user,
            'api_key_scopes' => $scopes ?? $default,
            default => $default,
        });

        return $request;
    }
}
