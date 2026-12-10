<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\DirectoryFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The `fields` list of the metadata endpoint: every data field with its filter control.
 */
#[CoversClass(DirectoryFields::class)]
class DirectoryFieldsTest extends TestCase
{
    #[Test]
    public function fields_nested_in_tabs_and_sections_are_flattened_in_form_order(): void
    {
        $fields = DirectoryFields::flatten([
            'tabs' => ['type' => 'tabs', 'fields' => [
                'main' => ['type' => 'tab', 'fields' => [
                    'title' => ['type' => 'text'],
                    'header.author' => ['type' => 'text'],
                ]],
                'extra' => ['type' => 'tab', 'fields' => [
                    'meta' => ['type' => 'section', 'fields' => [
                        'year' => ['type' => 'number'],
                        'spacer' => ['type' => 'spacer'],
                    ]],
                ]],
            ]],
            '_private' => ['type' => 'text'],
        ]);

        self::assertSame(['title', 'header.author', 'year'], array_keys($fields));
    }

    #[Test]
    public function each_field_gets_its_filter_control(): void
    {
        $described = DirectoryFields::describe(
            [
                'published' => ['type' => 'toggle', 'label' => 'Published'],
                'genre' => ['type' => 'select', 'options' => ['a' => 'A']],
                'released' => ['type' => 'date'],
                'year' => ['type' => 'number'],
                'author_name' => ['type' => 'text'],
                'notes' => ['type' => 'textarea', 'filter' => false],
                'photo' => ['type' => 'file'],
                'shown' => ['type' => 'value', 'filter' => 'date'],
                'tags' => ['type' => 'selectize', 'multiple' => true],
            ],
            static fn (string $name): ?array => $name === 'genre' ? ['options' => ['a' => 'A', 'b' => 'B']] : null,
            ['published' => null, 'year' => ['width' => 10]],
            static fn (string $label): string => $label,
            static fn ($options): ?array => is_array($options) ? array_map('strval', $options) : null,
        );

        $byName = array_column($described, null, 'name');

        self::assertSame(
            ['published' => 'boolean', 'genre' => 'select', 'released' => 'date', 'year' => 'number', 'author_name' => 'text', 'notes' => null, 'photo' => null, 'shown' => null, 'tags' => 'text'],
            array_column($described, 'filter', 'name'),
        );
        // Resolved options win over the raw ones.
        self::assertSame(['a' => 'A', 'b' => 'B'], $byName['genre']['options']);
        self::assertSame('Author name', $byName['author_name']['label']);
        self::assertTrue($byName['published']['list']);
        self::assertTrue($byName['year']['list']);
        self::assertFalse($byName['genre']['list']);
        self::assertTrue($byName['year']['sortable']);
        self::assertFalse($byName['tags']['sortable']);
    }

    #[Test]
    public function a_select_without_options_falls_back_to_no_filter(): void
    {
        self::assertNull(DirectoryFields::filterKind('select', [], false));
        self::assertSame('select', DirectoryFields::filterKind('radio', [], true));
        self::assertSame('text', DirectoryFields::filterKind('email', ['filter' => 'raw'], false));
    }
}
