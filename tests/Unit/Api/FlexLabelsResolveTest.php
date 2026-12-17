<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Api\DirectoryFields;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Api\FlexBlueprintController;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Plain-text collection labels are looked up under their derived keys (`FLEX_<TYPE>.…`) in the admin language chain,
 * so a French translation saved in the Translations section reaches Admin2. Key labels behave as before.
 */
#[CoversClass(FlexApiController::class)]
#[CoversClass(FlexBlueprintController::class)]
class FlexLabelsResolveTest extends TestCase
{
    use RestoresErrorHandlers;

    /** @var array<string, array<string, string>> lang => key => text, what the site has translated. */
    private array $strings = [
        'fr' => [
            'FLEX_BOOKS.TITLE' => 'Livres',
            'FLEX_BOOKS.FIELDS.TITLE.LABEL' => 'Titre',
            'FLEX_BOOKS.FIELDS.TITLE.HELP' => 'Le titre complet',
            'FLEX_BOOKS.FIELDS.HEADER__AUTHOR_NAME.LABEL' => "Nom de l'auteur",
            'FLEX_BOOKS.FIELDS.GENRE.OPTIONS.SCIFI' => 'Science-fiction',
            'FLEX_BOOKS.FIELDS.YEAR.COLUMN' => 'Année',
            'FLEX_AUTHORS.FIELDS.NAME.COLUMN' => 'Nom',
            'FLEX_BOOKS.FIELDS.MAIN.TITLE' => 'Principal',
            'FLEX_BOOKS.FIELDS.ADDRESS.LABEL' => 'Adresse',
            'FLEX_BOOKS.FIELDS.EXTRA.TITLE' => 'NOT USED',
            'ICU.PLUGIN_ADMIN.PUBLISHED' => 'Publié',
            // A derived key for a label written as a key is never used.
            'FLEX_BOOKS.FIELDS.PUBLISHED.LABEL' => 'NOT USED',
        ],
        'en' => [
            'ICU.PLUGIN_ADMIN.PUBLISHED' => 'Published',
        ],
    ];

    private Grav $grav;

    protected function setUp(): void
    {
        $strings = $this->strings;
        $language = $this->createMock(Language::class);
        $language->method('translate')->willReturnCallback(static function ($args, $languages = null, $array = false) use ($strings) {
            $key = is_array($args) ? $args[0] : $args;
            foreach ($languages ?: ['en'] as $lang) {
                if (isset($strings[$lang][$key])) {
                    return $strings[$lang][$key];
                }
            }

            return $key;
        });
        $language->method('getLanguage')->willReturn('en');

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => $key === 'language');
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'language' ? $language : null);
        $this->grav = $grav;
    }

    #[Test]
    public function field_labels_resolve_in_the_admin_language(): void
    {
        $controller = $this->controller(['fr', 'en']);

        self::assertSame('Titre', $this->call($controller, 'flexFieldLabel', 'books', 'title', 'LABEL', 'Title'));
        self::assertSame('Le titre complet', $this->call($controller, 'flexFieldLabel', 'books', 'title', 'HELP', 'The full title'));
        // Nothing translated: the blueprint text.
        self::assertSame('Year', $this->call($controller, 'flexFieldLabel', 'books', 'year', 'LABEL', 'Year'));
        // A key label goes through translateLabel() as before, never through its derived key.
        self::assertSame('Publié', $this->call($controller, 'flexFieldLabel', 'books', 'published', 'LABEL', 'PLUGIN_ADMIN.PUBLISHED'));
    }

    #[Test]
    public function the_admin_language_decides_not_the_site_language(): void
    {
        self::assertSame('Title', $this->call($this->controller(['en']), 'flexFieldLabel', 'books', 'title', 'LABEL', 'Title'));
        self::assertSame('Published', $this->call($this->controller(['en']), 'flexFieldLabel', 'books', 'published', 'LABEL', 'PLUGIN_ADMIN.PUBLISHED'));
    }

    #[Test]
    public function the_metadata_fields_resolve_labels_including_the_humanized_ones(): void
    {
        $controller = $this->controller(['fr', 'en']);
        $described = DirectoryFields::describe(
            [
                'title' => ['type' => 'text', 'label' => 'Title'],
                'header.author_name' => ['type' => 'text'],
                'genre' => ['type' => 'select', 'label' => 'Genre', 'options' => ['fantasy' => 'Fantasy', 'scifi' => 'Science Fiction']],
                'published' => ['type' => 'toggle', 'label' => 'PLUGIN_ADMIN.PUBLISHED'],
            ],
            static fn (string $name): ?array => null,
            [],
            fn (string $label, string $name = ''): string => $this->call($controller, 'flexFieldLabel', 'books', $name, 'LABEL', $label),
            fn ($options, string $name = ''): ?array => $this->call($controller, 'normalizeOptionLabels', $options, true, 'books', $name),
        );
        $byName = array_column($described, null, 'name');

        self::assertSame('Titre', $byName['title']['label']);
        self::assertSame("Nom de l'auteur", $byName['header.author_name']['label']);
        self::assertSame('Genre', $byName['genre']['label']);
        self::assertSame(['fantasy' => 'Fantasy', 'scifi' => 'Science-fiction'], $byName['genre']['options']);
        self::assertSame('Publié', $byName['published']['label']);
    }

    #[Test]
    public function list_columns_resolve_their_column_keys_including_the_related_list(): void
    {
        $list = [
            'fields' => [
                'title' => ['link' => 'edit'],
                'year' => ['field' => ['type' => 'number', 'label' => 'Year']],
                'published' => ['field' => ['label' => 'PLUGIN_ADMIN.PUBLISHED']],
            ],
            'detail' => [
                'relation' => ['type' => 'authors'],
                'fields' => ['name' => ['field' => ['label' => 'Name']]],
            ],
        ];

        $result = $this->call($this->controller(['fr', 'en']), 'flexListColumnLabels', 'books', $list);

        self::assertSame('Année', $result['fields']['year']['field']['label']);
        self::assertSame('Publié', $result['fields']['published']['field']['label']);
        self::assertSame(['link' => 'edit'], $result['fields']['title']);
        self::assertSame('Nom', $result['detail']['fields']['name']['field']['label']);
    }

    #[Test]
    public function directory_titles_resolve_through_the_title_key(): void
    {
        $controller = $this->controller(['fr', 'en']);
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn('books');
        $directory->method('getTranslatedTitle')->willReturnCallback(static fn (?array $languages = null) => in_array('fr', $languages ?? [], true) ? 'Livres' : 'Books');

        // A menu title (the normaliser copies the blueprint title there).
        self::assertSame('Livres', $this->call($controller, 'flexDirectoryTitle', $directory, 'Books'));
        // No menu title: the directory's own, in the admin language chain.
        self::assertSame('Livres', $this->call($controller, 'flexDirectoryTitle', $directory));
        self::assertSame('Books', $this->call($this->controller(['en']), 'flexDirectoryTitle', $directory));
    }

    #[Test]
    public function the_editor_blueprint_resolves_plain_labels_only(): void
    {
        $controller = new FlexBlueprintController($this->grav, new Config([]));
        (new ReflectionProperty($controller, 'flexLanguages'))->setValue($controller, ['fr', 'en']);

        // As the serializer leaves them: key labels already translated, options as {value, label}.
        $serialized = [
            ['name' => 'tabs', 'type' => 'tabs', 'fields' => [
                ['name' => 'main', 'type' => 'tab', 'title' => 'Main', 'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => 'The full title'],
                    ['name' => 'header.author_name', 'type' => 'text'],
                    ['name' => 'genre', 'type' => 'select', 'label' => 'Genre', 'options' => [['value' => 'fantasy', 'label' => 'Fantasy'], ['value' => 'scifi', 'label' => 'Science Fiction']]],
                    ['name' => 'published', 'type' => 'toggle', 'label' => 'Publié'],
                ]],
            ]],
        ];
        $declared = [
            'title' => ['type' => 'text', 'label' => 'Title', 'help' => 'The full title'],
            'header.author_name' => ['type' => 'text'],
            'genre' => ['type' => 'select', 'label' => 'Genre', 'options' => ['fantasy' => 'Fantasy', 'scifi' => 'Science Fiction']],
            'published' => ['type' => 'toggle', 'label' => 'PLUGIN_ADMIN.PUBLISHED'],
        ];

        $fields = $this->call($controller, 'localizeFields', 'books', $serialized, $declared)[0]['fields'][0]['fields'];

        self::assertSame('Titre', $fields[0]['label']);
        self::assertSame('Le titre complet', $fields[0]['help']);
        self::assertSame("Nom de l'auteur", $fields[1]['label']);
        self::assertSame('Science-fiction', $fields[2]['options'][1]['label']);
        self::assertSame('Fantasy', $fields[2]['options'][0]['label']);
        self::assertSame('Publié', $fields[3]['label'], 'a key label keeps its own translation');
    }

    #[Test]
    public function the_editor_blueprint_resolves_section_tab_and_fieldset_titles(): void
    {
        $controller = new FlexBlueprintController($this->grav, new Config([]));
        (new ReflectionProperty($controller, 'flexLanguages'))->setValue($controller, ['fr', 'en']);

        $serialized = [
            ['name' => 'tabs', 'type' => 'tabs', 'fields' => [
                ['name' => 'main', 'type' => 'tab', 'title' => 'Main', 'fields' => [
                    ['name' => 'address', 'type' => 'fieldset', 'label' => 'Address', 'fields' => [
                        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
                    ]],
                    ['name' => 'details', 'type' => 'section', 'title' => 'Details'],
                ]],
                ['name' => 'extra', 'type' => 'tab', 'title' => 'Avancé'],
            ]],
        ];
        $raw = [
            'tabs' => ['type' => 'tabs', 'fields' => [
                'main' => ['type' => 'tab', 'title' => 'Main', 'fields' => [
                    'address' => ['type' => 'fieldset', 'label' => 'Address', 'fields' => ['title' => ['type' => 'text', 'label' => 'Title']]],
                    'details' => ['type' => 'section', 'title' => 'Details'],
                ]],
                'extra' => ['type' => 'tab', 'title' => 'PLUGIN_ADMIN.ADVANCED'],
            ]],
        ];

        $tabs = $this->call($controller, 'localizeFields', 'books', $serialized, ['title' => ['type' => 'text', 'label' => 'Title']], DirectoryLabels::containers($raw))[0]['fields'];

        self::assertSame('Principal', $tabs[0]['title']);
        self::assertSame('Adresse', $tabs[0]['fields'][0]['label'], 'a fieldset label gets the LABEL key');
        self::assertSame('Titre', $tabs[0]['fields'][0]['fields'][0]['label']);
        self::assertSame('Details', $tabs[0]['fields'][1]['title'], 'nothing translated: the blueprint text');
        self::assertSame('Avancé', $tabs[1]['title'], 'a title written as a key keeps its own translation');
    }

    #[Test]
    public function the_editor_blueprint_title_is_the_directory_title(): void
    {
        $controller = new FlexBlueprintController($this->grav, new Config([]));
        (new ReflectionProperty($controller, 'flexLanguages'))->setValue($controller, ['fr', 'en']);
        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn('books');
        $directory->method('getTitle')->willReturn('Books');
        $directory->method('getTranslatedTitle')->willReturnCallback(static fn (?array $languages = null) => in_array('fr', $languages ?? [], true) ? 'Livres' : 'Books');
        (new ReflectionProperty(\Grav\Plugin\Api\Controllers\BlueprintController::class, 'adminLabelLanguages'))->setValue($controller, ['fr', 'en']);

        self::assertSame('Livres', $this->call($controller, 'editorTitle', $directory, []));
        self::assertSame('Livres', $this->call($controller, 'editorTitle', $directory, ['title' => 'Books']), 'a form title is looked up under the title key too');
        self::assertSame('Publié', $this->call($controller, 'editorTitle', $directory, ['title' => 'PLUGIN_ADMIN.PUBLISHED']));
    }

    /**
     * @param list<string> $languages The primed admin language chain.
     */
    private function controller(array $languages): FlexApiController
    {
        $controller = new FlexApiController($this->grav, new Config([]));
        (new ReflectionProperty($controller, 'adminLabelLanguages'))->setValue($controller, $languages);

        return $controller;
    }

    private function call(object $controller, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($controller, $method))->invoke($controller, ...$args);
    }
}
