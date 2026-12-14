<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Data\Blueprint;
use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use Grav\Plugin\FlexObjects\Doctor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The plain-text labels of a collection with their derived keys, as the Translations section lists them, and the
 * doctor's label key checks.
 */
#[CoversClass(DirectoryLabels::class)]
class DirectoryLabelsTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        Grav::resetInstance();
    }

    #[Test]
    public function every_plain_label_gets_its_key(): void
    {
        $strings = DirectoryLabels::strings($this->directory('books', [
            'title' => 'Books',
            'description' => 'A small library',
            'form' => ['fields' => [
                'tabs' => ['type' => 'tabs', 'fields' => [
                    'main' => ['type' => 'tab', 'title' => 'Main', 'fields' => [
                        'title' => ['type' => 'text', 'label' => 'Title', 'help' => 'The full title', 'placeholder' => 'A title'],
                        'header.author_name' => ['type' => 'text'],
                        'status' => ['type' => 'select', 'label' => 'Status', 'options' => ['draft' => 'Draft', 'in-review' => 'In review', 'in review' => 'Reviewing', '-' => 'None']],
                        'published' => ['type' => 'toggle', 'label' => 'PLUGIN_ADMIN.PUBLISHED', 'options' => [1 => 'PLUGIN_ADMIN.YES', 0 => 'PLUGIN_ADMIN.NO']],
                        'secret' => ['type' => 'hidden', 'label' => 'Secret'],
                    ]],
                ]],
            ]],
        ], ['title' => ['field' => ['label' => 'Book title']], 'status' => null]));

        self::assertSame([
            'FLEX_BOOKS.TITLE' => 'Books',
            'FLEX_BOOKS.DESCRIPTION' => 'A small library',
            'FLEX_BOOKS.FIELDS.TITLE.LABEL' => 'Title',
            'FLEX_BOOKS.FIELDS.TITLE.HELP' => 'The full title',
            'FLEX_BOOKS.FIELDS.TITLE.PLACEHOLDER' => 'A title',
            // No label: the humanized name, which is what Admin2 shows.
            'FLEX_BOOKS.FIELDS.HEADER__AUTHOR_NAME.LABEL' => 'Author name',
            'FLEX_BOOKS.FIELDS.STATUS.LABEL' => 'Status',
            // `in-review` and `in review` collide and `-` has no key: those keep their plain labels.
            'FLEX_BOOKS.FIELDS.STATUS.OPTIONS.DRAFT' => 'Draft',
            // The tab's title.
            'FLEX_BOOKS.FIELDS.MAIN.TITLE' => 'Main',
            'FLEX_BOOKS.FIELDS.TITLE.COLUMN' => 'Book title',
        ], $strings, 'key labels (published) and hidden fields are left out');
    }

    #[Test]
    public function sections_tabs_and_fieldsets_get_keys_for_their_titles_and_labels(): void
    {
        $fields = [
            'tabs' => ['type' => 'tabs', 'fields' => [
                'content' => ['type' => 'tab', 'title' => 'Content', 'fields' => [
                    'details' => ['type' => 'section', 'title' => 'Details', 'fields' => [
                        'title' => ['type' => 'text', 'label' => 'Title'],
                    ]],
                    'address' => ['type' => 'fieldset', 'label' => 'Address', 'fields' => [
                        'address.street' => ['type' => 'text', 'label' => 'Street'],
                    ]],
                ]],
                'advanced' => ['type' => 'tab', 'title' => 'PLUGIN_ADMIN.ADVANCED', 'fields' => [
                    'columns' => ['type' => 'columns', 'fields' => [
                        'left' => ['type' => 'column', 'fields' => [
                            'more' => ['type' => 'section', 'title' => 'More', 'text' => 'Extra settings'],
                        ]],
                    ]],
                ]],
            ]],
        ];

        self::assertSame(['content', 'details', 'address', 'advanced', 'more'], array_keys(DirectoryLabels::containers($fields)), 'named as the API names them: layout containers add no prefix');

        $strings = DirectoryLabels::strings($this->directory('books', ['title' => 'Books', 'form' => ['fields' => $fields]]));
        self::assertSame('Content', $strings['FLEX_BOOKS.FIELDS.CONTENT.TITLE'] ?? null);
        self::assertSame('Details', $strings['FLEX_BOOKS.FIELDS.DETAILS.TITLE'] ?? null);
        self::assertSame('Address', $strings['FLEX_BOOKS.FIELDS.ADDRESS.LABEL'] ?? null, 'the key follows the property the blueprint uses');
        self::assertSame('More', $strings['FLEX_BOOKS.FIELDS.MORE.TITLE'] ?? null);
        self::assertArrayNotHasKey('FLEX_BOOKS.FIELDS.ADVANCED.TITLE', $strings, 'a title written as a key is left out');
        self::assertArrayNotHasKey('FLEX_BOOKS.FIELDS.TABS.TITLE', $strings);
        self::assertArrayNotHasKey('FLEX_BOOKS.FIELDS.COLUMNS.TITLE', $strings);
    }

    #[Test]
    public function each_collection_contributes_under_its_source_language(): void
    {
        $books = $this->directory('books', ['title' => 'Books', 'form' => ['fields' => []]]);
        $recipes = $this->directory('recettes', ['title' => 'Recettes', 'translate' => ['source' => 'fr'], 'form' => ['fields' => []]]);
        $notes = $this->directory('notes', ['title' => 'Notizen', 'form' => ['fields' => []]], [], ['source' => 'de', 'fields' => ['title']]);

        self::assertSame([
            'en' => ['FLEX_BOOKS.TITLE' => 'Books'],
            'fr' => ['FLEX_RECETTES.TITLE' => 'Recettes'],
            'de' => ['FLEX_NOTES.TITLE' => 'Notizen'],
        ], DirectoryLabels::stringsByLanguage([$books, $recipes, $notes], 'en'));
    }

    #[Test]
    public function the_fingerprint_changes_with_what_is_listed(): void
    {
        self::assertNotSame(sha1(implode('|', ['v1', 'en'])), DirectoryLabels::fingerprint([], 'en'), 'cached string lists made before container titles were listed are rebuilt');
    }

    #[Test]
    public function a_blueprint_without_a_title_contributes_the_type(): void
    {
        $strings = DirectoryLabels::strings($this->directory('notes', ['form' => ['fields' => []]]));

        self::assertSame(['FLEX_NOTES.TITLE' => 'Notes'], $strings);
    }

    #[Test]
    public function a_blueprint_with_key_labels_contributes_nothing(): void
    {
        $strings = DirectoryLabels::strings($this->directory('accounts', [
            'title' => 'PLUGIN_ADMIN.ACCOUNTS',
            'description' => 'PLUGIN_ADMIN.ACCOUNTS_DESCRIPTION',
            'form' => ['fields' => ['email' => ['type' => 'email', 'label' => 'PLUGIN_ADMIN.EMAIL', 'help' => 'PLUGIN_ADMIN.EMAIL_HELP']]],
        ]));

        self::assertSame([], $strings);
    }

    #[Test]
    public function the_demo_contacts_collection(): void
    {
        $file = dirname(__DIR__, 2) . '/blueprints/flex-objects/contacts.yaml';
        $blueprint = Yaml::parse((string) file_get_contents($file));
        $config = FlexDirectoryConfig::normalize('contacts', $blueprint, false);

        $strings = DirectoryLabels::strings($this->directory('contacts', $blueprint, $config['admin']['list']['fields']));

        self::assertSame([
            'FLEX_CONTACTS.TITLE' => 'Contacts',
            'FLEX_CONTACTS.DESCRIPTION' => 'Simple contact directory with tags.',
            'FLEX_CONTACTS.FIELDS.PUBLISHED.LABEL' => 'Published',
            'FLEX_CONTACTS.FIELDS.LAST_NAME.LABEL' => 'Last Name',
            'FLEX_CONTACTS.FIELDS.FIRST_NAME.LABEL' => 'First Name',
            'FLEX_CONTACTS.FIELDS.EMAIL.LABEL' => 'Email Address',
            'FLEX_CONTACTS.FIELDS.WEBSITE.LABEL' => 'Website URL',
            'FLEX_CONTACTS.FIELDS.TAGS.LABEL' => 'Tags',
            // `list: { label: Publ }`
            'FLEX_CONTACTS.FIELDS.PUBLISHED.COLUMN' => 'Publ',
        ], $strings);
    }

    #[Test]
    public function option_keys_leave_out_empty_and_colliding_values(): void
    {
        self::assertSame(
            [
                'draft' => 'FLEX_BOOKS.FIELDS.STATUS.OPTIONS.DRAFT',
                'in-review' => null,
                'in review' => null,
                '-' => null,
                '3' => 'FLEX_BOOKS.FIELDS.STATUS.OPTIONS.3',
            ],
            DirectoryLabels::optionKeys('books', 'status', ['draft', 'in-review', 'in review', '-', 3])
        );
    }

    #[Test]
    public function the_fingerprint_follows_the_blueprint_file(): void
    {
        $books = $this->directory('books', ['title' => 'Books']);
        $before = DirectoryLabels::fingerprint(['books' => $books], 'en');

        self::assertSame($before, DirectoryLabels::fingerprint(['books' => $books], 'en'));
        self::assertNotSame($before, DirectoryLabels::fingerprint(['books' => $books], 'fr'), 'the source language is part of it');

        touch($this->dir . '/books.yaml', time() + 10);
        clearstatcache();
        self::assertNotSame($before, DirectoryLabels::fingerprint(['books' => $books], 'en'));
    }

    #[Test]
    public function the_doctor_reports_label_keys_that_cannot_be_told_apart(): void
    {
        $doctor = new Doctor($this->createMock(Grav::class));
        $items = $doctor->checkLabels($this->directory('books', []), [
            'status' => ['type' => 'select', 'options' => ['draft' => 'Draft', 'in-review' => 'In review', 'in review' => 'Reviewing', '-' => 'None', '!' => 'Bang']],
            'genre' => ['type' => 'select', 'options' => ['fantasy' => 'Fantasy']],
        ]);

        self::assertCount(2, $items);
        self::assertSame(['info', 'info'], array_column($items, 'level'));
        self::assertStringContainsString('option `-`, `!` gives no label key', $items[0]['message']);
        self::assertStringContainsString('options `in-review`, `in review` give the same label key (`OPTIONS.IN_REVIEW`)', $items[1]['message']);
    }

    #[Test]
    public function the_doctor_reports_two_types_with_one_key(): void
    {
        $flex = $this->createMock(\Grav\Plugin\FlexObjects\Flex::class);
        $flex->method('getDirectories')->willReturn(['a-b' => $this->directory('a-b', []), 'a_b' => $this->directory('a_b', []), 'c' => $this->directory('c', [])]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => $key === 'flex_objects');
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'flex_objects' ? $flex : null);

        $items = (new Doctor($grav))->checkLabels($this->directory('a-b', []), []);

        self::assertCount(1, $items);
        self::assertStringContainsString('Directories `a-b` and `a_b` share the label keys `FLEX_A_B.*`', $items[0]['message']);
    }

    /**
     * @param array<string, mixed> $yaml The blueprint as written.
     * @param array<string, mixed> $columns `admin.list.fields`
     */
    private function directory(string $type, array $yaml, array $columns = [], ?array $translate = null): FlexDirectory
    {
        if ($this->dir === '') {
            $this->dir = sys_get_temp_dir() . '/flex-labels-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0775, true);
        }
        $file = $this->dir . "/{$type}.yaml";
        file_put_contents($file, Yaml::dump($yaml));

        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('get')->willReturnCallback(static fn (string $name, $default = null) => $yaml[$name] ?? $default);
        $blueprint->method('fields')->willReturn($yaml['form']['fields'] ?? []);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getBlueprintFile')->willReturn($file);
        $directory->method('getBlueprint')->willReturn($blueprint);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => match ($key) {
            'admin.list.fields' => $columns,
            'data.translate.source' => $translate['source'] ?? $default,
            default => $default,
        });

        return $directory;
    }
}
