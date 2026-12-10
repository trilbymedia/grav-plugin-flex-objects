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
}
