<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\FieldAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The two rules behind list filters, sorting, list columns and export: only declared scalar leaves can be filtered
 * or sorted, and nothing that is or lies under a secret, hidden or forbidden path is ever used or returned.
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
    public const FORM = [
        'title' => ['type' => 'text'],
        'published' => ['type' => 'toggle'],
        'year' => ['type' => 'number'],
        'photo' => ['type' => 'file'],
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
     * Every path a caller can name: `allowed` can be filtered and sorted (with read), `blocked` is never used or
     * returned, `ignored` is not blocked but can't be filtered or sorted (not a declared scalar leaf).
     *
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        $table = [
            'title' => 'allowed', 'year' => 'allowed', 'photo' => 'allowed', 'header.title' => 'allowed', 'region' => 'allowed',
            'pin' => 'blocked', 'PIN' => 'blocked', 'pin.x' => 'blocked', 'otp' => 'blocked', 'internal' => 'blocked',
            'internal.sub' => 'blocked', 'header.reset' => 'blocked', 'Hashed_Password' => 'blocked', 'profile.twofa_secret' => 'blocked',
            'meta.password' => 'blocked',
            'connections.0.api_key' => 'blocked', 'connections.api_key' => 'blocked', 'connections.7.cost' => 'blocked',
            'connections.cost' => 'blocked', 'connections.0.nested.3.token' => 'blocked', 'connections.nested.token' => 'blocked',
            'billing' => 'blocked', 'billing.card_last4' => 'blocked', 'cost_center' => 'blocked',
            'connections' => 'ignored', 'connections.0' => 'ignored', 'connections.0.name' => 'ignored',
            'connections.name' => 'ignored', 'meta' => 'ignored', 'meta.env' => 'ignored', 'header' => 'ignored',
            'bogus' => 'ignored', 'tabs' => 'ignored', 'restricted' => 'ignored', 'length(title)' => 'ignored',
            'connections.*.name' => 'ignored', '' => 'ignored',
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
        $access = FieldAccess::fromFields(self::FORM, ['title']);

        self::assertSame($expected === 'blocked', $access->isBlocked($path), "isBlocked({$path})");
        self::assertSame($expected === 'allowed', $access->canFilter($path, true), "canFilter({$path})");
        self::assertSame($expected === 'allowed', $access->canSort($path, true), "canSort({$path})");
        if ($expected === 'blocked') {
            self::assertNull($access->columnValue($path, 'secret'), "columnValue({$path})");
        }

        // A list column opens nothing the rules close.
        $listed = FieldAccess::fromFields(self::FORM, array_column(self::paths(), 0));
        self::assertSame($expected === 'allowed', $listed->canFilter($path, false), "listed canFilter({$path})");
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $access = FieldAccess::fromFields(self::FORM, ['title']);

        self::assertTrue($access->canFilter('title', false));
        self::assertTrue($access->canFilter('key', false));
        self::assertFalse($access->canFilter('year', false));
        self::assertFalse($access->canSort('year', false));
        self::assertTrue($access->canSort('year', true));
        foreach (FieldAccess::SORT_PROPERTIES as $name) {
            self::assertTrue($access->canSort($name, false), $name);
        }
    }

    #[Test]
    public function returned_arrays_lose_every_blocked_path(): void
    {
        $access = FieldAccess::fromFields(self::FORM, ['title']);
        $connections = [['name' => 'a', 'api_key' => 'k1', 'cost' => 3, 'nested' => [['token' => 't', 'x' => 1]]], ['name' => 'b', 'api_key' => 'k2']];

        self::assertSame([
            'title' => 'Hub',
            'header' => ['title' => 'T'],
            'meta' => ['env' => 'prod'],
            'connections' => [['name' => 'a', 'nested' => [['x' => 1]]], ['name' => 'b']],
        ], $access->stripRow([
            'title' => 'Hub', 'pin' => '1', 'internal' => 's', 'billing' => ['card_last4' => '4242'], 'cost_center' => 'CC',
            'header' => ['reset' => 'r', 'title' => 'T'], 'meta' => ['Password' => 'p', 'env' => 'prod'],
            'connections' => $connections, 'Twofa_Secret' => 'A',
        ]));
        self::assertSame([['name' => 'a', 'nested' => [['x' => 1]]], ['name' => 'b']], $access->columnValue('connections', $connections));
        self::assertNull($access->columnValue('connections.0.api_key', 'k1'));
        self::assertSame([], $access->columnValue('connections.0', ['api_key' => 'k1']));
    }

    #[Test]
    public function a_detail_relation_key_is_matched_exactly_only_on_a_declared_scalar_leaf(): void
    {
        $access = FieldAccess::fromFields(self::FORM, ['title'], ['year', 'header.title', 'pin', 'connections', 'meta', 'bogus', 'internal']);

        self::assertTrue($access->canFilterExact('year'));
        self::assertTrue($access->canFilterExact('header.title'));
        foreach (['pin', 'connections', 'meta', 'bogus', 'internal', 'title'] as $name) {
            self::assertFalse($access->canFilterExact($name), $name);
        }
    }

    #[Test]
    public function account_directories_keep_the_blocked_rules_on_their_list_columns(): void
    {
        $access = FieldAccess::fromFields(self::FORM, ['title', 'pin', 'internal', 'year'], ['year'])->onlyListColumns();

        self::assertTrue($access->canFilter('title', true));
        self::assertTrue($access->canFilter('year', true));
        self::assertFalse($access->canFilter('header.title', true));
        self::assertFalse($access->canFilterExact('year'));
        foreach (['pin', 'internal'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
        }
    }

    #[Test]
    public function without_an_initialised_blueprint_only_plain_list_columns_are_used_and_no_array_is_returned(): void
    {
        $access = FieldAccess::failed(['title', 'connections', 'length(x)', 'hashed_password']);

        self::assertTrue($access->hasFailed());
        self::assertTrue($access->canFilter('title', false));
        self::assertTrue($access->canSort('title', false));
        foreach (['length(x)', 'hashed_password', 'year'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
        }
        self::assertSame('Hub', $access->columnValue('title', 'Hub'));
        self::assertNull($access->columnValue('connections', [['api_key' => 'k']]));
    }

    #[Test]
    public function forbidden_names_match_any_part_of_a_dotted_name_in_any_case(): void
    {
        foreach (['password', 'profile.twofa_secret', 'a.reset.b', 'Password', 'HASHED_PASSWORD', 'profile.Reset'] as $name) {
            self::assertTrue(FieldAccess::isForbiddenName($name), $name);
        }
        foreach (['title', 'resets', 'passwords'] as $name) {
            self::assertFalse(FieldAccess::isForbiddenName($name), $name);
        }
        self::assertFalse(FieldAccess::isPlainName('length(hashed_password)'));
        self::assertTrue(FieldAccess::isPlainName('header.title'));
    }
}
