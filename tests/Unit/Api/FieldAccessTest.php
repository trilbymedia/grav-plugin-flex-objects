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
     * The form of a blueprint as declared: the caller fails the `admin.secret` rule on `internal`, `billing`,
     * `connections.cost` and the `restricted` section (and so on everything inside it). `skipped` is one that
     * `flex-ignore@` leaves out of saving, which has nothing to do with reading it.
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
        'internal' => ['type' => 'text', 'security@' => 'admin.secret'],
        'skipped' => ['type' => 'text', 'validate' => ['ignore' => true]],
        'header.reset' => ['type' => 'text'],
        'header.title' => ['type' => 'text'],
        'connections' => ['type' => 'list', 'fields' => [
            '.name' => ['type' => 'text'],
            '.api_key' => ['type' => 'password'],
            '.cost' => ['type' => 'text', '@security' => ['admin.secret']],
            '.nested' => ['type' => 'list', 'fields' => ['.token' => ['type' => '2fa_secret'], '.x' => ['type' => 'text']]],
        ]],
        'billing' => ['type' => 'key-value', 'security@' => 'admin.secret'],
        'restricted' => ['type' => 'section', 'security@' => ['or' => ['admin.secret', 'admin.vault']], 'fields' => [
            'cost_center' => ['type' => 'text'],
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

        return FieldAccess::fromFields(self::FORM, $described, $listColumns, $relationKeys, self::caller());
    }

    /**
     * A caller who passes every rule but `admin.secret` and `admin.vault`.
     *
     * @return callable(mixed): bool
     */
    private static function caller(): callable
    {
        $passes = static function (array $actions, string $op = 'and') use (&$passes): bool {
            $results = [];
            foreach ($actions as $key => $action) {
                $results[] = is_int($key) ? !in_array($action, ['admin.secret', 'admin.vault'], true) : $passes((array) $action, $key);
            }

            return $op === 'or' ? in_array(true, $results, true) : !in_array(false, $results, true);
        };

        return static fn ($rule): bool => $passes((array) $rule);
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
            // `flex-ignore@` / `validate.ignore` is about saving: the field is read like any other.
            'skipped' => 'allowed',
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
        } elseif (in_array($path, ['photo', 'notes', 'bogus', 'tabs', 'main', 'restricted'], true) || $expected === 'allowed') {
            // A declared leaf that is a list column, or a list column the blueprint does not declare at all (read from
            // the stored data, where an array never matches or sorts): usable without `read`.
            self::assertTrue($access->canFilter($path, false), $path);
            self::assertTrue($access->canSort($path, false), $path);
        } else {
            // A list column that is a container, a list entry or lies under a declared field can be shown, never
            // filtered or sorted.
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

        // `notes` has `filter: false`, `photo` is a file field: neither is filterable for a list-only caller. `bogus`
        // is not declared at all, so it is matched against the stored value as it is.
        foreach (['notes', 'photo', 'header.title', 'bogus'] as $name) {
            self::assertTrue($access->canFilterExact($name), $name);
        }
        // Blocked, a container (whose value holds the secrets inside it), or no relation names it.
        foreach (['internal', 'pin', 'header', 'connections', 'meta', 'connections.0.api_key', 'year', 'title'] as $name) {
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
            'security' => ['type' => 'section', 'security@' => 'admin.secret', 'fields' => [
                'groups' => ['type' => 'select', 'multiple' => true],
                'access' => ['type' => 'permissions'],
            ]],
        ];
        $columns = ['username', 'email', 'groups', 'access', 'pin'];
        $described = DirectoryFields::describe(DirectoryFields::flatten($form), static fn (string $name): ?array => null, array_fill_keys($columns, null), static fn (string $l): string => $l, static fn ($o): ?array => null);
        $access = FieldAccess::fromFields($form, $described, $columns, ['email'], self::caller())->onlyListColumns();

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
    public function a_boolean_list_column_stays_boolean_when_held_to_the_list_columns(): void
    {
        $form = ['username' => ['type' => 'text'], 'enabled' => ['type' => 'toggle'], 'year' => ['type' => 'toggle']];
        $columns = ['username', 'enabled'];
        $described = DirectoryFields::describe(DirectoryFields::flatten($form), static fn (string $name): ?array => null, array_fill_keys($columns, null), static fn (string $l): string => $l, static fn ($o): ?array => null);
        $access = FieldAccess::fromFields($form, $described, $columns, [], self::caller());
        self::assertTrue($access->isBoolean('enabled'));

        $held = $access->onlyListColumns();
        self::assertTrue($held->isBoolean('enabled'));
        self::assertFalse($held->isBoolean('year'));
        self::assertFalse($held->isBoolean('username'));
    }

    #[Test]
    public function without_an_initialised_blueprint_only_plain_list_columns_are_used_and_no_array_is_returned(): void
    {
        $access = FieldAccess::failed(['title', 'header.title', 'connections', 'length(x)', 'hashed_password'], self::FORM);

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
    public function without_an_initialised_blueprint_secret_and_guarded_fields_stay_blocked(): void
    {
        // The declared fields still say which ones hold secrets, and a `security@` rule can not be checked, so it
        // counts as failed for everybody. `skipped` (validate.ignore only) is not hidden.
        $columns = ['title', 'pin', 'internal', 'cost_center', 'billing', 'skipped', 'otp'];
        $access = FieldAccess::failed($columns, self::FORM);

        foreach (['pin', 'internal', 'cost_center', 'billing', 'billing.card', 'otp', 'connections.0.cost', 'connections.0.api_key'] as $name) {
            self::assertTrue($access->isBlocked($name), $name);
            self::assertNull($access->columnValue($name, 'secret'), $name);
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
            self::assertFalse($access->canSelect($name, true), $name);
        }
        self::assertSame('Hub', $access->columnValue('title', 'Hub'));
        self::assertSame('x', $access->columnValue('skipped', 'x'));
        self::assertTrue($access->canSort('skipped', false));
    }

    #[Test]
    public function without_any_readable_field_only_the_key_is_returned(): void
    {
        $access = FieldAccess::failed(['title', 'key', 'pin']);

        self::assertTrue($access->hasFailed());
        foreach (['title', 'pin', 'year'] as $name) {
            self::assertTrue($access->isBlocked($name), $name);
            self::assertNull($access->columnValue($name, 'value'), $name);
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
        }
        self::assertFalse($access->isBlocked('key'));
        self::assertSame('k1', $access->columnValue('key', 'k1'));
        self::assertTrue($access->canFilter('key', false));
        self::assertTrue($access->canSort('updated_timestamp', false));
    }

    #[Test]
    public function a_stored_key_that_holds_a_dot_is_one_part_of_the_path(): void
    {
        $form = ['connections' => ['type' => 'list', 'use_keys' => true, 'fields' => [
            '.name' => ['type' => 'text'],
            '.api_key' => ['type' => 'password'],
        ]]];
        $access = FieldAccess::fromFields($form, [], ['connections'], [], self::caller());
        $value = [
            'api.example.com' => ['name' => 'API', 'api_key' => 'K1'],
            'admin@example.com' => ['name' => 'Mail', 'api_key' => 'K2'],
            'v1.2.3' => ['api_key' => 'K3'],
        ];
        $expected = ['api.example.com' => ['name' => 'API'], 'admin@example.com' => ['name' => 'Mail'], 'v1.2.3' => []];

        self::assertSame(['connections' => $expected], $access->stripRow(['connections' => $value]));
        self::assertSame($expected, $access->columnValue('connections', $value));
    }

    #[Test]
    public function a_security_rule_on_a_field_reaches_everything_inside_it(): void
    {
        $form = [
            'tabs' => ['type' => 'tabs', 'security@' => 'admin.secret', 'fields' => [
                'billing' => ['type' => 'tab', 'fields' => ['iban' => ['type' => 'text'], 'header.vat' => ['type' => 'text']]],
            ]],
            'connections' => ['type' => 'list', 'fields' => [
                '.auth' => ['type' => 'section', 'security@' => 'admin.secret', 'fields' => ['.user' => ['type' => 'text']]],
                '.name' => ['type' => 'text'],
            ]],
            'title' => ['type' => 'text'],
        ];
        $access = FieldAccess::fromFields($form, [], ['title'], [], self::caller());

        foreach (['iban', 'header.vat', 'connections.0.auth', 'connections.0.auth.user', 'connections.0.auth.undeclared'] as $name) {
            self::assertTrue($access->isBlocked($name), $name);
        }
        self::assertFalse($access->isBlocked('connections.0.name'));
        self::assertFalse($access->isBlocked('title'));
        self::assertSame(['connections' => [['name' => 'a']]], $access->stripRow(['iban' => 'SE12', 'connections' => [['name' => 'a', 'auth' => ['user' => 'u', 'pass' => 'p']]]]));

        // A caller who passes the rule reads it all.
        $open = FieldAccess::fromFields($form, [], ['title'], [], static fn ($rule): bool => true);
        self::assertFalse($open->isBlocked('connections.0.auth.user'));
        self::assertFalse($open->isBlocked('iban'));
        // Without a way to check the rule, nobody passes it.
        self::assertTrue(FieldAccess::fromFields($form, [], ['title'])->isBlocked('iban'));
    }

    /**
     * Blueprints whose secret sits in a container inside a list, in an element of a list, or in an `array: true`
     * field. `core` is the name core's BlueprintSchema gives the secret (checked against it in the test), `stored`
     * the data paths it is saved at, `admin2` the one Admin2 saves where that differs from core.
     *
     * @return array<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function nestedSecrets(): array
    {
        return [
            'dotted section in a list' => [
                ['connections' => ['type' => 'list', 'fields' => ['.auth' => ['type' => 'section', 'fields' => ['.api_key' => ['type' => 'password']]]]]],
                'connections.*.auth.api_key',
                ['connections.0.auth.api_key', 'connections.3.auth.api_key'],
            ],
            'dotted fieldset in a list' => [
                ['connections' => ['type' => 'list', 'fields' => ['.auth' => ['type' => 'fieldset', 'fields' => ['.api_key' => ['type' => 'password']]]]]],
                'connections.*.auth.api_key',
                ['connections.0.auth.api_key'],
            ],
            'element of an elements field in a list' => [
                ['sections' => ['type' => 'list', 'fields' => ['.type' => ['type' => 'elements', 'fields' => [
                    'webhook' => ['type' => 'element', 'fields' => ['.api_key' => ['type' => 'password']]],
                ]]]]],
                'sections.*.webhook.api_key',
                ['sections.0.webhook.api_key'],
            ],
            'element of a top level elements field' => [
                ['kind' => ['type' => 'elements', 'fields' => ['webhook' => ['type' => 'element', 'fields' => ['.api_key' => ['type' => 'password']]]]]],
                'webhook.api_key',
                ['webhook.api_key'],
            ],
            'array: true with fields' => [
                ['creds' => ['type' => 'text', 'array' => true, 'fields' => ['.api_key' => ['type' => 'password']]]],
                'creds.*.api_key',
                ['creds.prod.api_key', 'creds.0.api_key'],
            ],
            'list in a list' => [
                ['outer' => ['type' => 'list', 'fields' => ['.inner' => ['type' => 'list', 'fields' => ['.api_key' => ['type' => 'password']]]]]],
                'outer.*.inner.*.api_key',
                ['outer.0.inner.1.api_key'],
            ],
            'dotted child of a top level section' => [
                ['sec' => ['type' => 'section', 'fields' => ['.api_key' => ['type' => 'password']]]],
                'sec.api_key',
                ['sec.api_key'],
            ],
            // Core names an undotted child of a list on its own; Admin2 saves it inside the entry.
            'undotted child of a list' => [
                ['connections' => ['type' => 'list', 'fields' => ['.host' => ['type' => 'text'], 'api_key' => ['type' => 'password']]]],
                'api_key',
                ['api_key', 'connections.0.api_key'],
            ],
            'undotted section in a list' => [
                ['connections' => ['type' => 'list', 'fields' => ['grp' => ['type' => 'section', 'fields' => ['.api_key' => ['type' => 'password'], 'tok' => ['type' => 'password']]]]]],
                'grp.api_key',
                ['grp.api_key', 'tok', 'connections.0.grp.api_key', 'connections.0.tok'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @param list<string> $stored
     */
    #[Test]
    #[DataProvider('nestedSecrets')]
    public function a_secret_is_blocked_where_core_and_admin2_store_it(array $form, string $core, array $stored): void
    {
        // The name core's own schema gives the field, with the field types Flex and the form plugin register.
        $schema = new \Grav\Common\Data\BlueprintSchema();
        $schema->setTypes([
            'list' => ['array' => true], 'section' => ['input@' => false], 'fieldset' => ['input@' => false],
            'element' => ['input@' => false], 'elements' => ['input@' => true],
        ]);
        $schema->embed('', ['form' => ['fields' => $form]]);
        $schema->init();
        $secrets = array_keys(array_filter($schema->getState()['items'], static fn (array $item): bool => ($item['type'] ?? null) === 'password'));
        self::assertContains($core, $secrets);

        $access = FieldAccess::fromFields($form, [], [], [], self::caller());
        foreach ($stored as $path) {
            self::assertTrue($access->isBlocked($path), $path);
            self::assertTrue($access->isBlocked($path . '.x'), $path . '.x');
        }

        // The stored data loses it at every one of those paths.
        $row = [];
        foreach ($stored as $path) {
            $ref = &$row;
            foreach (explode('.', $path) as $part) {
                $ref = &$ref[$part];
            }
            $ref = 'SECRET';
            unset($ref);
        }
        self::assertStringNotContainsString('SECRET', (string) json_encode($access->stripRow($row)));
    }

    #[Test]
    public function a_list_column_or_relation_key_the_blueprint_does_not_declare_can_be_filtered_and_sorted(): void
    {
        $access = $this->access(['title', 'legacy_code', 'meta.env', 'header'], ['owner_id']);

        // Not declared at all: read from the stored data like 1.4.22 did.
        self::assertTrue($access->canFilter('legacy_code', false));
        self::assertTrue($access->canSort('legacy_code', false));
        self::assertTrue($access->canFilterExact('owner_id'));
        self::assertFalse($access->canFilter('owner_id', false));
        // Under or above a declared field it stays out of reach, and a blocked name never becomes one.
        self::assertFalse($access->canFilter('meta.env', true));
        self::assertFalse($access->canSort('header', true));
        $blocked = $this->access(['twofa_secret', 'billing.card'], ['reset']);
        self::assertFalse($blocked->canFilter('twofa_secret', true));
        self::assertFalse($blocked->canSort('billing.card', true));
        self::assertFalse($blocked->canFilterExact('reset'));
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

    #[Test]
    public function the_translation_overlay_is_never_returned_and_its_paths_follow_their_field(): void
    {
        $access = $this->access();

        self::assertTrue($access->isBlocked('_translations'));
        self::assertTrue($access->isBlocked('_translations.fr.internal'));
        self::assertTrue($access->isBlocked('_translations.fr.pin'));
        self::assertTrue($access->isBlocked('_translations.de.cost_center'));
        self::assertTrue($access->isBlocked('_translations.fr.connections.0.api_key'));
        self::assertFalse($access->isBlocked('_translations.fr.title'));
        self::assertFalse($access->isBlocked('_translations.fr'));

        self::assertTrue($access->isWriteBlocked('_translations.fr.internal'));
        self::assertTrue($access->isWriteBlocked('_translations.fr.billing.card'));
        self::assertFalse($access->isWriteBlocked('_translations.fr.title'));
        self::assertTrue($access->isWriteBlocked('_translations.fr'), 'a language is never written as a whole');
        self::assertTrue($access->isWriteBlocked('_translations'));
        self::assertSame(['title' => 'x'], $access->writable(['title' => 'x', '_translations.fr' => null, '_translations' => ['fr' => []]]));

        $row = $access->stripRow(['title' => 'Hello', '_translations' => ['fr' => ['title' => 'Bonjour', 'internal' => 'x']]]);
        self::assertSame(['title' => 'Hello'], $row);

        // A field that happens to be called like a part of the overlay is not mistaken for it.
        self::assertFalse($access->isBlocked('title'));
    }
}
