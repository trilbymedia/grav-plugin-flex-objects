<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\DirectoryFields;
use Grav\Plugin\FlexObjects\Api\FieldAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The allowlist behind filters, `sort=` and `fields=`: nothing a list-only caller may not read can be asked about.
 */
#[CoversClass(FieldAccess::class)]
class FieldAccessTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private const FIELDS = [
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
    ];

    private function access(array $listColumns = ['title', 'photo']): FieldAccess
    {
        $described = DirectoryFields::describe(
            self::FIELDS,
            static fn (string $name): ?array => null,
            array_fill_keys($listColumns, null),
            static fn (string $label): string => $label,
            static fn ($options): ?array => is_array($options) ? array_map('strval', $options) : null,
        );

        return FieldAccess::fromBlueprint(self::FIELDS, $described, static fn (string $name): ?array => null, $listColumns);
    }

    #[Test]
    public function filters_cover_filterable_data_fields_list_columns_and_the_key(): void
    {
        $access = $this->access();

        foreach (['title', 'published', 'year', 'status', 'key', 'id', 'photo'] as $name) {
            self::assertTrue($access->canFilter($name, true), $name);
        }
        // Not filterable (`filter: false`), secret, hidden by `security@`, or unknown.
        foreach (['notes', 'pin', 'otp', 'internal', 'header.reset', 'bogus', 'hashed_password', 'twofa_secret'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
        }
    }

    #[Test]
    public function a_secret_is_never_allowed_even_as_a_list_column(): void
    {
        $access = $this->access(['title', 'pin', 'otp', 'hashed_password', 'profile.twofa_secret', 'activation_token', 'reset']);

        foreach (['pin', 'otp', 'hashed_password', 'profile.twofa_secret', 'activation_token', 'reset'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
            self::assertFalse($access->canSelect($name, true), $name);
        }
        self::assertTrue($access->canFilter('title', true));
    }

    #[Test]
    public function sorting_takes_plain_field_names_and_storage_properties_only(): void
    {
        $access = $this->access();

        foreach (['title', 'year', 'key', 'storage_key', 'storage_timestamp', 'updated_timestamp', 'created_timestamp'] as $name) {
            self::assertTrue($access->canSort($name, true), $name);
        }
        foreach (['length(hashed_password)', 'lower(title)', 'title)', 'hashed_password', 'twofa_secret', 'reset', 'activation_token', 'bogus', '', 'a b', 'title;x', '../title'] as $name) {
            self::assertFalse($access->canSort($name, true), $name);
        }
    }

    #[Test]
    public function columns_outside_the_list_columns_need_read(): void
    {
        $access = $this->access(['title']);

        self::assertTrue($access->canSelect('title', false));
        self::assertFalse($access->canSelect('year', false));
        self::assertTrue($access->canSelect('year', true));
        // Read does not open fields the filter bar does not offer.
        self::assertFalse($access->canSelect('photo', true));
        self::assertFalse($access->canSelect('pin', true));
        self::assertFalse($access->canSelect('internal', true));
    }

    #[Test]
    public function account_directories_allow_their_list_columns_and_the_key_only(): void
    {
        $access = FieldAccess::listColumnsOnly(['username', 'email']);

        self::assertTrue($access->canFilter('username', true));
        self::assertTrue($access->canFilter('key', true));
        self::assertTrue($access->canSort('email', true));
        self::assertTrue($access->canSort('key', true));
        foreach (['twofa_secret', 'hashed_password', 'access', 'groups', 'reset'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canSort($name, true), $name);
            self::assertFalse($access->canSelect($name, true), $name);
        }
    }

    #[Test]
    public function the_metadata_lists_blocked_fields_without_a_filter(): void
    {
        $access = $this->access();
        $entries = [];
        foreach (self::FIELDS as $name => $field) {
            $entries[$name] = $access->restrictEntry(['name' => $name, 'type' => $field['type'], 'filter' => 'text', 'sortable' => true], true);
        }

        self::assertNull($entries['pin']['filter']);
        self::assertFalse($entries['otp']['sortable']);
        self::assertNull($entries['internal']['filter']);
        self::assertNull($entries['header.reset']['filter']);
        self::assertSame('text', $entries['title']['filter']);
    }

    #[Test]
    public function a_list_only_caller_filters_and_sorts_on_the_list_columns_alone(): void
    {
        $access = $this->access(['title', 'photo']);

        // The list columns, the key and the timestamps still work without `read`.
        self::assertTrue($access->canFilter('title', false));
        self::assertTrue($access->canFilter('key', false));
        self::assertTrue($access->canFilter('id', false));
        self::assertTrue($access->canSort('title', false));
        foreach (FieldAccess::SORT_PROPERTIES as $name) {
            self::assertTrue($access->canSort($name, false), $name);
        }
        // Other filterable fields take `read`, the rule `fields=` follows.
        foreach (['published', 'year', 'status'] as $name) {
            self::assertFalse($access->canFilter($name, false), $name);
            self::assertFalse($access->canSort($name, false), $name);
            self::assertTrue($access->canFilter($name, true), $name);
            self::assertTrue($access->canSort($name, true), $name);
        }
        // `read` never opens what the allowlist blocks.
        foreach (['pin', 'otp', 'internal', 'bogus'] as $name) {
            self::assertFalse($access->canFilter($name, true), $name);
            self::assertFalse($access->canFilter($name, false), $name);
        }
    }

    #[Test]
    public function the_metadata_offers_a_list_only_caller_a_filter_on_the_list_columns_alone(): void
    {
        $access = $this->access(['title']);
        $entry = static fn (string $name): array => ['name' => $name, 'filter' => 'text', 'sortable' => true];

        self::assertSame('text', $access->restrictEntry($entry('title'), false)['filter']);
        self::assertTrue($access->restrictEntry($entry('title'), false)['sortable']);
        self::assertNull($access->restrictEntry($entry('year'), false)['filter']);
        self::assertFalse($access->restrictEntry($entry('year'), false)['sortable']);
        self::assertSame('text', $access->restrictEntry($entry('year'), true)['filter']);
    }

    #[Test]
    public function exports_drop_secret_and_hidden_fields_at_any_depth(): void
    {
        $access = $this->access();

        $row = $access->stripRow([
            'title' => 'Dune',
            'pin' => '1234',
            'otp' => 'ABC',
            'internal' => 'staff only',
            'header' => ['reset' => 'token', 'keep' => 1],
            'profile' => ['password' => 'x', 'list' => [['hashed_password' => 'y', 'ok' => 2]]],
            'twofa_secret' => 'ABC',
        ]);

        self::assertSame(['title' => 'Dune', 'header' => ['keep' => 1], 'profile' => ['list' => [['ok' => 2]]]], $row);
        self::assertEqualsCanonicalizing(['pin', 'otp', 'internal', 'header.reset'], $access->excludedFromExport());
    }

    #[Test]
    public function forbidden_names_match_any_part_of_a_dotted_name(): void
    {
        self::assertTrue(FieldAccess::isForbiddenName('password'));
        self::assertTrue(FieldAccess::isForbiddenName('profile.twofa_secret'));
        self::assertTrue(FieldAccess::isForbiddenName('a.reset.b'));
        self::assertFalse(FieldAccess::isForbiddenName('password_hint'));
        self::assertFalse(FieldAccess::isForbiddenName('title'));
        self::assertContains('hashed_password', FieldAccess::forbiddenNames());
    }
}
