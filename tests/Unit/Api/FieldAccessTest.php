<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\DirectoryFields;
use Grav\Plugin\FlexObjects\Api\FieldAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The two rules behind filters, `sort=`, `fields=`, list columns and export: only declared scalar leaves can be
 * filtered or sorted, and nothing that is or lies under a secret, hidden or forbidden path is ever used or returned.
 */
#[CoversClass(FieldAccess::class)]
class FieldAccessTest extends TestCase
{
    /**
     * The form of an initialised blueprint: `security@` took `internal`, `billing`, `connections.cost` and the
     * `restricted` section (with everything inside it) away from the caller.
     *
     * @var array<string, array<string, mixed>>
     */
    private const FORM = [
        'title' => ['type' => 'text'],
        'published' => ['type' => 'toggle'],
        'year' => ['type' => 'number'],
        'status' => ['type' => 'select', 'options' => ['open' => 'Open']],
        'photo' => ['type' => 'file'],
        'notes' => ['type' => 'textarea', 'filter' => false],
        'pin' => ['type' => 'password'],
        'otp' => ['type' => '2fa_secret'],
        'internal' => ['type' => 'text', 'validate' => ['ignore' => true]],
        'header.reset' => ['type' => 'text'],
        'header.title' => ['type' => 'text'],
        'connections' => ['type' => 'list', 'fields' => [
            '.name' => ['type' => 'text'],
            '.api_key' => ['type' => 'password'],
            '.cost' => ['type' => 'text', 'validate' => ['ignore' => true]],
            '.nested' => ['type' => 'list', 'fields' => ['.token' => ['type' => '2fa_secret'], '.x' => ['type' => 'text']]],
        ]],
        'billing' => ['type' => 'key-value', 'validate' => ['ignore' => true]],
        'restricted' => ['type' => 'section', 'validate' => ['ignore' => true], 'fields' => [
            'cost_center' => ['type' => 'text', 'validate' => ['ignore' => true]],
        ]],
        'meta' => ['type' => 'array'],
        'tabs' => ['type' => 'tabs', 'fields' => ['main' => ['type' => 'tab', 'fields' => ['region' => ['type' => 'text']]]]],
    ];

    /**
     * @param list<string> $listColumns
     * @param list<string> $relationKeys
     */
    private function access(array $listColumns = ['title', 'photo'], array $relationKeys = []): FieldAccess
    {
        $described = DirectoryFields::describe(
            DirectoryFields::flatten(self::FORM),
            static fn (string $name): ?array => null,
            array_fill_keys($listColumns, null),
            static fn (string $label): string => $label,
            static fn ($options): ?array => is_array($options) ? array_map('strval', $options) : null,
        );

        return FieldAccess::fromFields(self::FORM, $described, $listColumns, $relationKeys);
    }

    /**
     * Every path a caller can name: `allowed` can be filtered and sorted (with read), `blocked` is never used or
     * returned, `ignored` is not blocked but can't be filtered or sorted (not a declared scalar leaf).
     *
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        $table = [
            // Declared scalar leaves.
            'title' => 'allowed', 'year' => 'allowed', 'status' => 'allowed', 'header.title' => 'allowed', 'region' => 'allowed',
            // Secret and hidden fields, anything under them, and forbidden names in any case.
            'pin' => 'blocked', 'PIN' => 'blocked', 'pin.x' => 'blocked', 'otp' => 'blocked', 'internal' => 'blocked',
            'internal.sub' => 'blocked', 'header.reset' => 'blocked', 'Hashed_Password' => 'blocked', 'profile.twofa_secret' => 'blocked',
            'a.ACTIVATION_token.b' => 'blocked', 'meta.password' => 'blocked',
            // Inside a list: a concrete index, or none, still reaches the secret.
            'connections.0.api_key' => 'blocked', 'connections.api_key' => 'blocked', 'connections.7.cost' => 'blocked',
            'connections.cost' => 'blocked', 'connections.0.nested.3.token' => 'blocked', 'connections.nested.token' => 'blocked',
            'connections.0.api_key.x' => 'blocked',
            // A hidden container and what lies under it, a hidden section's fields.
            'billing' => 'blocked', 'billing.card_last4' => 'blocked', 'cost_center' => 'blocked',
            // Containers, list entries and their fields, undeclared paths, form-only fields and expressions.
            'connections' => 'ignored', 'connections.0' => 'ignored', 'connections.0.name' => 'ignored',
            'connections.name' => 'ignored', 'connections.0.nested' => 'ignored', 'meta' => 'ignored', 'meta.env' => 'ignored',
            'header' => 'ignored', 'photo' => 'ignored', 'notes' => 'ignored', 'bogus' => 'ignored', 'tabs' => 'ignored',
            'main' => 'ignored', 'restricted' => 'ignored', 'length(title)' => 'ignored', 'connections.*.name' => 'ignored',
            'title)' => 'ignored', '../title' => 'ignored', '' => 'ignored',
        ];

        $cases = [];
        foreach ($table as $path => $expected) {
            $cases[$path === '' ? '(empty)' : $path] = [(string) $path, $expected];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('paths')]
    public function every_path_follows_the_two_rules(string $path, string $expected): void
    {
        $access = $this->access(['title']);

        self::assertSame($expected === 'blocked', $access->isBlocked($path), "isBlocked({$path})");
        self::assertSame($expected === 'allowed', $access->canFilter($path, true), "canFilter({$path})");
        self::assertSame($expected === 'allowed', $access->canSort($path, true), "canSort({$path})");
        if ($expected === 'blocked') {
            self::assertFalse($access->canSelect($path, true), "canSelect({$path})");
            self::assertNull($access->columnValue($path, 'secret'), "columnValue({$path})");
        }
    }

    #[Test]
    #[DataProvider('paths')]
    public function a_list_column_opens_nothing_the_rules_close(string $path, string $expected): void
    {
        // Even when every path is configured as a list column.
        $access = $this->access(array_column(self::paths(), 0));

        if ($expected === 'blocked') {
            self::assertFalse($access->canFilter($path, false), $path);
            self::assertFalse($access->canSort($path, false), $path);
            self::assertFalse($access->canSelect($path, false), $path);
        } elseif (in_array($path, ['photo', 'notes'], true) || $expected === 'allowed') {
            // A declared leaf that is a list column: usable without `read`.
            self::assertTrue($access->canFilter($path, false), $path);
            self::assertTrue($access->canSort($path, false), $path);
        } else {
            // A list column that is a container, a list entry or undeclared can be shown, never filtered or sorted.
            self::assertFalse($access->canFilter($path, true), $path);
            self::assertFalse($access->canSort($path, true), $path);
        }
    }

    #[Test]
    public function the_key_and_the_storage_properties_are_always_usable(): void
    {
        $access = $this->access();

        self::assertTrue($access->canFilter('key', false));
        self::assertTrue($access->canFilter('id', false));
        foreach (FieldAccess::SORT_PROPERTIES as $name) {
            self::assertTrue($access->canSort($name, false), $name);
        }
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $access = $this->access(['title', 'photo']);

        self::assertTrue($access->canFilter('title', false));
        self::assertTrue($access->canSort('title', false));
        // A file column is a leaf: it can be filtered (its stored array never matches) as a list column.
        self::assertTrue($access->canFilter('photo', false));
        foreach (['published', 'year', 'status'] as $name) {
            self::assertFalse($access->canFilter($name, false), $name);
            self::assertFalse($access->canSort($name, false), $name);
            self::assertTrue($access->canFilter($name, true), $name);
        }
    }

    #[Test]
    public function columns_outside_the_list_columns_need_read_and_a_type_a_column_can_show(): void
    {
        $access = $this->access(['title', 'connections']);

        // A list column that holds other fields can be shown; its value is stripped.
        self::assertTrue($access->canSelect('connections', false));
        self::assertTrue($access->canSelect('title', false));
        self::assertFalse($access->canSelect('year', false));
        self::assertTrue($access->canSelect('year', true));
        // `filter: false` still makes a column, media and editors do not.
        self::assertTrue($access->canSelect('notes', true));
        self::assertFalse($access->canSelect('photo', true));
    }

    #[Test]
    public function the_metadata_offers_a_filter_and_a_sort_only_where_they_work(): void
    {
        $access = $this->access(['title']);
        $entry = static fn (string $name): array => ['name' => $name, 'filter' => 'text', 'sortable' => true];

        self::assertSame('text', $access->restrictEntry($entry('title'), false)['filter']);
        self::assertTrue($access->restrictEntry($entry('title'), false)['sortable']);
        self::assertNull($access->restrictEntry($entry('year'), false)['filter']);
        self::assertSame('text', $access->restrictEntry($entry('year'), true)['filter']);
        foreach (['pin', 'internal', 'header.reset', 'cost_center', 'meta', 'connections', 'notes'] as $name) {
            self::assertNull($access->restrictEntry($entry($name), true)['filter'], $name);
            self::assertFalse($access->restrictEntry($entry($name), true)['sortable'], $name);
        }
    }

    #[Test]
    public function returned_arrays_lose_every_blocked_path(): void
    {
        $access = $this->access(['title', 'connections', 'meta', 'header']);
        $row = [
            'title' => 'Hub',
            'pin' => '1234',
            'internal' => 'staff',
            'billing' => ['card_last4' => '4242'],
            'cost_center' => 'CC',
            'header' => ['reset' => 'token', 'title' => 'T'],
            'meta' => ['Password' => 'p', 'env' => 'prod', 'deep' => [['hashed_password' => 'h', 'ok' => 1]]],
            'connections' => [
                ['name' => 'a', 'api_key' => 'k1', 'cost' => 3, 'nested' => [['token' => 't', 'x' => 1], ['token' => 'u']]],
                ['name' => 'b', 'api_key' => 'k2'],
            ],
            'Twofa_Secret' => 'ABC',
        ];
        $connections = [['name' => 'a', 'nested' => [['x' => 1], []]], ['name' => 'b']];

        self::assertSame([
            'title' => 'Hub',
            'header' => ['title' => 'T'],
            'meta' => ['env' => 'prod', 'deep' => [['ok' => 1]]],
            'connections' => $connections,
        ], $access->stripRow($row));

        // A list column is stripped the same way, a blocked column is null and a plain value is left alone.
        self::assertSame($connections, $access->columnValue('connections', $row['connections']));
        self::assertSame(['env' => 'prod', 'deep' => [['ok' => 1]]], $access->columnValue('meta', $row['meta']));
        self::assertSame(['title' => 'T'], $access->columnValue('header', $row['header']));
        self::assertSame([], $access->columnValue('connections.0', ['api_key' => 'k1']));
        self::assertNull($access->columnValue('connections.0.api_key', 'k1'));
        self::assertNull($access->columnValue('billing', $row['billing']));
        self::assertSame('Hub', $access->columnValue('title', 'Hub'));
    }

    #[Test]
    public function a_detail_relation_key_is_matched_exactly_only_on_a_declared_scalar_leaf(): void
    {
        $access = $this->access(['title'], ['notes', 'photo', 'header.title', 'internal', 'pin', 'header', 'connections', 'meta', 'bogus', 'connections.0.api_key']);

        // `notes` has `filter: false`, `photo` is a file field: neither is filterable for a list-only caller.
        foreach (['notes', 'photo', 'header.title'] as $name) {
            self::assertTrue($access->canFilterExact($name), $name);
        }
        // Blocked, a container (whose value holds the secrets inside it), undeclared, or no relation names it.
        foreach (['internal', 'pin', 'header', 'connections', 'meta', 'bogus', 'connections.0.api_key', 'year', 'title'] as $name) {
            self::assertFalse($access->canFilterExact($name), $name);
        }
    }

    #[Test]
    public function account_directories_keep_the_blocked_rules_when_held_to_their_list_columns(): void
    {
        $form = [
            'username' => ['type' => 'text'],
            'email' => ['type' => 'email'],
            'pin' => ['type' => 'password'],
            'security' => ['type' => 'section', 'validate' => ['ignore' => true], 'fields' => [
                'groups' => ['type' => 'select', 'multiple' => true, 'validate' => ['ignore' => true]],
                'access' => ['type' => 'permissions', 'validate' => ['ignore' => true]],
            ]],
        ];
        $columns = ['username', 'email', 'groups', 'access', 'pin'];
        $described = DirectoryFields::describe(DirectoryFields::flatten($form), static fn (string $name): ?array => null, array_fill_keys($columns, null), static fn (string $l): string => $l, static fn ($o): ?array => null);
        $access = FieldAccess::fromFields($form, $described, $columns, ['email'])->onlyListColumns();

        self::assertTrue($access->canFilter('username', true));
        self::assertTrue($access->canSort('email', true));
        foreach (['groups', 'access', 'pin', 'twofa_secret', 'hashed_password'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
            self::assertFalse($access->canSelect($name, true), $name);
            self::assertTrue($access->isBlocked($name), $name);
        }
        // No relation reaches an account directory.
        self::assertFalse($access->canFilterExact('email'));
    }

    #[Test]
    public function without_an_initialised_blueprint_only_plain_list_columns_are_used_and_no_array_is_returned(): void
    {
        $access = FieldAccess::failed(['title', 'header.title', 'connections', 'length(x)', 'hashed_password']);

        self::assertTrue($access->hasFailed());
        foreach (['title', 'header.title', 'key'] as $name) {
            self::assertTrue($access->canFilter($name, true), $name);
        }
        self::assertTrue($access->canSort('title', false));
        foreach (['length(x)', 'hashed_password', 'year', 'pin'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
        }
        self::assertTrue($access->canSelect('title', true));
        self::assertFalse($access->canSelect('year', true));
        self::assertSame('Hub', $access->columnValue('title', 'Hub'));
        self::assertNull($access->columnValue('connections', [['name' => 'a', 'api_key' => 'k']]));
        self::assertNull($access->columnValue('hashed_password', '$2y$'));
    }

    #[Test]
    public function forbidden_names_match_any_part_of_a_dotted_name_in_any_case(): void
    {
        foreach (['password', 'profile.twofa_secret', 'a.reset.b', 'Password', 'HASHED_PASSWORD', 'profile.Reset'] as $name) {
            self::assertTrue(FieldAccess::isForbiddenName($name), $name);
        }
        self::assertFalse(FieldAccess::isForbiddenName('password_hint'));
        self::assertFalse(FieldAccess::isForbiddenName('title'));
        self::assertContains('hashed_password', FieldAccess::forbiddenNames());
    }
}
