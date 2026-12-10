<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\FieldAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The names and field types list filters, sorting and export keep away from.
 */
#[CoversClass(FieldAccess::class)]
class FieldAccessTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function plainNames(): array
    {
        return [
            'simple' => ['title', true],
            'dotted' => ['header.title', true],
            'dashes and digits' => ['field-2_a', true],
            'function call' => ['length(hashed_password)', false],
            'space' => ['title desc', false],
            'empty part' => ['a..b', false],
            'leading dot' => ['.title', false],
            'wildcard' => ['list.*.name', false],
            'empty' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('plainNames')]
    public function only_plain_dotted_names_are_plain(string $name, bool $plain): void
    {
        self::assertSame($plain, FieldAccess::isPlainName($name));
    }

    #[Test]
    public function credentials_are_forbidden_at_any_depth(): void
    {
        foreach (['password', 'hashed_password', 'twofa_secret', 'reset', 'activation_token', 'profile.reset', 'a.password.b'] as $name) {
            self::assertTrue(FieldAccess::isForbiddenName($name), $name);
        }
        foreach (['title', 'header.title', 'resets', 'passwords'] as $name) {
            self::assertFalse(FieldAccess::isForbiddenName($name), $name);
        }
    }

    #[Test]
    public function secret_fields_come_from_the_field_types(): void
    {
        $items = [
            '' => ['type' => '_root'],
            'title' => ['type' => 'text'],
            'pin' => ['type' => 'password'],
            'header.token' => ['type' => '2fa_secret'],
            'list.*.key' => ['type' => 'password'],
        ];

        self::assertSame(['pin', 'header.token', 'list.*.key'], FieldAccess::secretFields($items));
        self::assertTrue(FieldAccess::isSecretField('pin', ['pin']));
        self::assertTrue(FieldAccess::isSecretField('pin.part', ['pin']));
        self::assertFalse(FieldAccess::isSecretField('pins', ['pin']));
    }

    #[Test]
    public function an_exported_row_loses_secret_fields_and_credential_names(): void
    {
        $row = [
            'title' => 'Dune',
            'pin' => '1234',
            'header' => ['token' => 'T', 'reset' => 'r', 'ok' => 'yes'],
            'list' => [['key' => 'k1', 'label' => 'a'], ['key' => 'k2', 'label' => 'b']],
            'twofa_secret' => 'JBSWY3DPEHPK3PXP',
            'profile' => ['hashed_password' => '$2y$x', 'name' => 'n'],
        ];

        $clean = FieldAccess::stripRow($row, ['pin', 'header.token', 'list.*.key']);

        self::assertSame([
            'title' => 'Dune',
            'header' => ['ok' => 'yes'],
            'list' => [['label' => 'a'], ['label' => 'b']],
            'profile' => ['name' => 'n'],
        ], $clean);
    }

    #[Test]
    public function forbidden_names_do_not_depend_on_case(): void
    {
        foreach (['Password', 'HASHED_PASSWORD', 'Twofa_Secret', 'profile.Reset', 'a.ACTIVATION_token.b'] as $name) {
            self::assertTrue(FieldAccess::isForbiddenName($name), $name);
        }

        $row = FieldAccess::stripRow(['Title' => 'x', 'Twofa_Secret' => 'A', 'profile' => ['Password' => 'p', 'RESET' => 'r', 'ok' => 1]], []);
        self::assertSame(['Title' => 'x', 'profile' => ['ok' => 1]], $row);
    }

    #[Test]
    public function a_name_that_holds_a_secret_field_counts_as_secret(): void
    {
        self::assertTrue(FieldAccess::isSecretField('header', ['header.pin']));
        self::assertTrue(FieldAccess::isSecretField('connections', ['connections.api_key']));
        self::assertFalse(FieldAccess::isSecretField('head', ['header.pin']));
        self::assertFalse(FieldAccess::isSecretField('header.author', ['header.pin']));
    }

    #[Test]
    public function secret_fields_inside_a_list_field_are_stripped_from_stored_rows(): void
    {
        $items = [
            'connections' => ['type' => 'list'],
            'connections.label' => ['type' => 'text'],
            'connections.api_key' => ['type' => 'password'],
            'connections.pin' => ['type' => '2fa_secret'],
            'outer' => ['type' => 'list'],
            'outer.inner' => ['type' => 'list'],
            'outer.inner.token' => ['type' => 'password'],
        ];

        $secret = FieldAccess::secretFields($items);
        self::assertSame(['connections.*.api_key', 'connections.*.pin', 'outer.*.inner.*.token'], $secret);

        $row = [
            'title' => 'x',
            'connections' => [
                ['label' => 'a', 'api_key' => 'K1', 'pin' => 'P1', 'password' => 'pw'],
                ['label' => 'b', 'api_key' => 'K2', 'pin' => 'P2'],
            ],
            'outer' => [['inner' => [['token' => 'T', 'name' => 'n']]]],
        ];

        self::assertSame([
            'title' => 'x',
            'connections' => [['label' => 'a'], ['label' => 'b']],
            'outer' => [['inner' => [['name' => 'n']]]],
        ], FieldAccess::stripRow($row, $secret));

        self::assertTrue(FieldAccess::isSecretField('connections', $secret));
        self::assertFalse(FieldAccess::isSecretField('connections.label', $secret));
    }
}
