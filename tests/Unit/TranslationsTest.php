<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Framework\Flex\Flex as CoreFlex;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\Console\TranslationsCommand;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Flex as PluginFlex;
use Grav\Plugin\FlexObjects\Migration\MigrationTargets;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjectsPlugin;
use Grav\Plugin\FlexObjects\TranslationOverlays;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RocketTheme\Toolbox\Event\Event;

require_once __DIR__ . '/../../cli/TranslationsCommand.php';

/**
 * Translated content on the plugin's side (Grav 2.2.46 `translate: true` fields): the doctor's rules, the status
 * counts and the orphaned overlay values `bin/plugin flex-objects translations` shows and prunes.
 *
 * Grav boots once over GRAV_ROOT with the cache off and the languages en, fr and de; every test gets a fresh `books`
 * directory on a JSON file under GRAV_ROOT/tmp.
 */
#[CoversClass(TranslationOverlays::class)]
#[CoversClass(TranslationsCommand::class)]
#[CoversClass(Doctor::class)]
class TranslationsTest extends TestCase
{
    private const FIELDS = <<<'YAML'
    title: { type: text, translate: true, list: true }
    summary: { type: textarea, translate: true }
    meta.subtitle: { type: text, translate: true }
    price: { type: number }
YAML;

    private static string|false $cwd = false;
    private static mixed $errorHandler = null;
    private static mixed $exceptionHandler = null;
    /** @var array{0: array, 1: mixed, 2: bool} */
    private static array $languageState = [[], false, true];

    private string $root = '';
    private string $relative = '';
    private FlexDirectory $books;

    public static function setUpBeforeClass(): void
    {
        self::$cwd = getcwd();
        chdir(GRAV_ROOT);
        self::$errorHandler = self::currentErrorHandler();
        self::$exceptionHandler = self::currentExceptionHandler();

        Grav::resetInstance();
        $grav = Grav::instance();
        $grav['config']->init();
        foreach (array_keys($grav['setup']->getStreams()) as $stream) {
            @stream_wrapper_unregister($stream);
        }
        $grav['streams'];
        $grav['config']->set('system.cache.enabled', false);
        $grav['config']->set('flex', []);

        /** @var Language $language */
        $language = $grav['language'];
        self::$languageState = [$language->getLanguages(), $language->getActive(), $language->enabled()];
        self::languages(['en', 'fr', 'de']);
    }

    public static function tearDownAfterClass(): void
    {
        Grav::resetInstance();
        if (self::$cwd !== false) {
            chdir(self::$cwd);
        }
        for ($i = 0; $i < 10 && self::currentErrorHandler() !== self::$errorHandler; $i++) {
            restore_error_handler();
        }
        for ($i = 0; $i < 10 && self::currentExceptionHandler() !== self::$exceptionHandler; $i++) {
            restore_exception_handler();
        }
    }

    protected function setUp(): void
    {
        self::languages(['en', 'fr', 'de']);
        $this->relative = 'tmp/flex-translations-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $this->relative;
        mkdir($this->root . '/blueprints', 0775, true);
        $this->books = $this->directory(self::FIELDS);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    #[Test]
    public function status_counts_complete_partial_and_missing_per_language(): void
    {
        $this->put('dune', ['title' => 'Dune', 'summary' => 'Sand', 'price' => 10]);
        $this->put('emma', ['title' => 'Emma', 'summary' => 'Matches', 'price' => 12]);
        $this->put('ulysses', ['title' => 'Ulysses', 'price' => 30]);
        $this->translate('dune', 'fr', ['title' => 'Dune (fr)', 'summary' => 'Sable']);
        $this->translate('emma', 'fr', ['title' => 'Emma (fr)']);

        self::assertSame([
            'objects' => 3,
            'languages' => [
                'fr' => ['complete' => 1, 'partial' => 1, 'missing' => 1],
                'de' => ['complete' => 0, 'partial' => 0, 'missing' => 3],
            ],
        ], TranslationOverlays::statusCounts($this->books));
    }

    #[Test]
    public function orphaned_values_are_found_counted_and_pruned_through_a_save(): void
    {
        $this->put('dune', ['title' => 'Dune', 'summary' => 'Sand', 'price' => 10]);
        $this->writeOverlay('dune', [
            // `price` is shared, `old` is no field at all, `meta.subtitle` is translatable and `meta.other` isn't.
            'fr' => ['title' => 'Dune (fr)', 'price' => 9, 'old' => 'x', 'meta' => ['subtitle' => 'Sous-titre', 'other' => 'y']],
            // The source language never has an overlay, and `es` is not a site language.
            'en' => ['title' => 'Dune again'],
            'es' => ['title' => 'Duna', 'summary' => 'Arena'],
        ]);

        $config = $this->books->getTranslateConfig();
        $row = $this->row('dune');
        $orphans = TranslationOverlays::orphans($config, $row);
        self::assertSame([
            'fr' => ['price' => 'field', 'old' => 'field', 'meta.other' => 'field'],
            'en' => ['*' => 'source'],
            'es' => ['*' => 'language'],
        ], $orphans);
        self::assertSame(6, TranslationOverlays::count($row, $orphans));
        self::assertSame(['fr' => ['price' => 'field', 'old' => 'field', 'meta.other' => 'field']], TranslationOverlays::orphans($config, $row, 'fr'));

        // The doctor counts them (an info note with the prune hint) when it runs in full.
        $note = $this->doctorNote();
        self::assertNotNull($note);
        self::assertSame('info', $note['level']);
        self::assertStringStartsWith('6 translated values in 1 object is no longer read', $note['message']);
        self::assertStringContainsString('bin/plugin flex-objects translations prune books --dry-run', $note['hint']);
        self::assertNull($this->doctorNote(quick: true), 'a request never reads every object');

        // Pruning saves the base object with only the values something reads.
        $this->prune('dune', $orphans);
        self::assertSame(['fr' => ['title' => 'Dune (fr)', 'meta' => ['subtitle' => 'Sous-titre']]], $this->row('dune')[FlexTranslateConfig::KEY]);
        self::assertSame('Dune', $this->row('dune')['title'], 'the base data is untouched');
        self::assertSame([], TranslationOverlays::orphans($config, $this->row('dune')));
        self::assertNull($this->doctorNote());
    }

    #[Test]
    public function a_field_that_is_no_longer_translatable_leaves_orphans_until_pruned(): void
    {
        $this->put('dune', ['title' => 'Dune', 'summary' => 'Sand']);
        $this->translate('dune', 'fr', ['title' => 'Dune (fr)', 'summary' => 'Sable']);

        // `summary` loses its `translate: true`: its French value stays stored, and is ignored.
        $this->books = $this->directory(str_replace('summary: { type: textarea, translate: true }', 'summary: { type: textarea }', self::FIELDS));
        $row = $this->row('dune');
        $orphans = TranslationOverlays::orphans($this->books->getTranslateConfig(), $row);
        self::assertSame(['fr' => ['summary' => 'field']], $orphans);

        $this->prune('dune', $orphans);
        self::assertSame(['fr' => ['title' => 'Dune (fr)']], $this->row('dune')[FlexTranslateConfig::KEY]);

        // With no translatable field left, a whole overlay is orphaned, and pruning removes the key.
        $this->books = $this->directory("    title: { type: text }\n");
        $orphans = TranslationOverlays::orphans($this->books->getTranslateConfig(), $this->row('dune'));
        self::assertSame(['fr' => ['title' => 'field']], $orphans);
        $this->prune('dune', $orphans);
        self::assertArrayNotHasKey(FlexTranslateConfig::KEY, $this->row('dune'));
    }

    #[Test]
    public function languages_turned_off_keep_their_translations(): void
    {
        $this->put('dune', ['title' => 'Dune']);
        $this->writeOverlay('dune', ['fr' => ['title' => 'Dune (fr)']]);

        self::languages(['en']);
        $this->books = $this->directory(self::FIELDS);
        self::assertSame([], TranslationOverlays::orphans($this->books->getTranslateConfig(), $this->row('dune')));

        self::languages(['en', 'de']);
        $this->books = $this->directory(self::FIELDS);
        self::assertSame(['fr' => ['*' => 'language']], TranslationOverlays::orphans($this->books->getTranslateConfig(), $this->row('dune')));
    }

    #[Test]
    public function the_doctor_refuses_fields_that_cannot_hold_one_value_per_language(): void
    {
        $blueprint = [
            'title' => 'Books',
            'form' => ['fields' => [
                'title' => ['type' => 'text', 'translate' => true],
                'author' => ['type' => 'relation', 'to' => 'books', 'translate' => true],
                'isbn' => ['type' => 'text', 'index' => true, 'translate' => true],
                'cover' => ['type' => 'file', 'translate' => true],
                'password' => ['type' => 'text', 'translate' => true],
                '_translations' => ['type' => 'text'],
                'price' => ['type' => 'number'],
            ]],
        ];

        $items = $this->translateFindings($blueprint);
        self::assertSame([
            ['error', '_translations'],
            ['error', 'author'],
            ['error', 'isbn'],
            ['error', 'cover'],
            ['error', 'password'],
        ], array_map(static fn (array $i): array => [$i['level'], $i['field']], $items));
        self::assertStringContainsString('relation fields hold the same value in every language', $items[1]['message']);
        self::assertStringContainsString('translatable and indexed', $items[2]['message']);
        self::assertStringContainsString('never read or written through the API', $items[4]['message']);

        // The key field can't be translatable either.
        $keyed = ['title' => 'Books', 'config' => ['data' => ['storage' => ['class' => SimpleStorage::class, 'options' => ['folder' => $this->relative . '/k.json', 'key' => 'slug']]]], 'form' => ['fields' => ['slug' => ['type' => 'text', 'translate' => true], 'title' => ['type' => 'text', 'translate' => true]]]];
        $items = $this->translateFindings($keyed, []);
        self::assertSame(['slug'], array_column($items, 'field'));
        self::assertStringContainsString('it is the key of the objects', $items[0]['message']);
    }

    #[Test]
    public function the_doctor_notes_the_source_language_and_a_site_with_one_language(): void
    {
        $blueprint = ['title' => 'Books', 'translate' => ['source' => 'es'], 'form' => ['fields' => ['title' => ['type' => 'text', 'translate' => true]]]];
        $items = $this->doctorItems($blueprint);
        self::assertContains(['warning', 'The source language `es` is not one of the site\'s languages (en, fr, de).'], $items);

        self::assertSame([], array_filter($this->doctorItems(['title' => 'Books', 'translate' => ['source' => 'fr']] + $blueprint), static fn (array $i): bool => str_contains($i[1], 'source language')));

        self::languages(['en']);
        $items = $this->doctorItems(['title' => 'Books', 'form' => $blueprint['form']]);
        self::assertContains(['info', 'Fields marked `translate: true` have no effect yet: the site has one language.'], $items);

        // Nothing to say about a collection without translatable fields.
        self::languages(['en', 'fr', 'de']);
        self::assertSame([], array_filter($this->doctorItems(['title' => 'Books', 'form' => ['fields' => ['title' => ['type' => 'text']]]]), static fn (array $i): bool => str_contains($i[1], 'translat')));
    }

    #[Test]
    public function alternate_links_go_into_the_head_with_absolute_urls(): void
    {
        $flex = new PluginFlex(new CoreFlex([], []), []);
        $flex->addAlternateLink('en', 'https://example.test/books/id:dune');
        $flex->addAlternateLink('fr', 'https://example.test/fr/books/id:dune?a=1&b=2');
        $flex->addAlternateLink('x-default', 'https://example.test/books/id:dune');
        // Not a language code, and not an absolute URL: left out.
        $flex->addAlternateLink('fr"><script>', 'https://example.test/');
        $flex->addAlternateLink('de', '/de/books/id:dune');
        self::assertSame(['en', 'fr', 'x-default'], array_keys($flex->getAlternateLinks()));

        $grav = Grav::instance();
        unset($grav['flex_objects']);
        $grav['flex_objects'] = static fn () => $flex;
        $plugin = new FlexObjectsPlugin('flex-objects', $grav, new Config([]));
        $event = new Event(['output' => "<html><head><title>Dune</title></head><body></body></html>"]);
        $plugin->onOutputGenerated($event);

        self::assertSame(
            "<html><head><title>Dune</title>"
            . "<link rel=\"alternate\" hreflang=\"en\" href=\"https://example.test/books/id:dune\">\n"
            . "<link rel=\"alternate\" hreflang=\"fr\" href=\"https://example.test/fr/books/id:dune?a=1&amp;b=2\">\n"
            . "<link rel=\"alternate\" hreflang=\"x-default\" href=\"https://example.test/books/id:dune\">\n"
            . "</head><body></body></html>",
            $event['output']
        );

        // Nothing collected, or no head: the output is left as it is.
        $event = new Event(['output' => 'plain text']);
        $plugin->onOutputGenerated($event);
        self::assertSame('plain text', $event['output']);
        unset($grav['flex_objects']);
    }

    #[Test]
    public function a_database_migration_target_translates_as_its_directory_without_the_flex_service(): void
    {
        FlexDirectoryConfig::registerStorageType('database', DatabaseStorage::class);
        // A directory Grav's `flex` service doesn't hold (a migration run outside a booted site).
        $grav = Grav::instance();
        unset($grav['flex']);
        $grav['flex'] = static fn () => new CoreFlex([], []);

        $target = MigrationTargets::resolve($this->books, 'database')['target'];
        self::assertInstanceOf(DatabaseStorage::class, $target);
        self::assertTrue($target->getTranslateConfig()->isEnabled());
        self::assertSame(['title', 'summary', 'meta.subtitle'], $target->getTranslateConfig()->getFields());
    }

    #[Test]
    public function an_alternate_link_uses_the_page_route_its_language_shows(): void
    {
        // The page has an English file (/books) and a French one with a slug of its own (/livres), and no German one:
        // in German Grav shows the page from its fallback language's file, so the German link uses /books, also when
        // the page is rendered in French.
        $page = new class {
            /** @return array<string, string> */
            public function translatedLanguages(): array
            {
                return ['en' => '/books', 'fr' => '/livres'];
            }

            public function route(): string
            {
                return '/livres';
            }
        };
        $object = new class {
            /** @return array<string, string> */
            public function getTranslationStatus(): array
            {
                return ['fr' => 'complete', 'de' => 'complete'];
            }
        };
        $config = FlexTranslateConfig::create(['title'], 'en', ['en', 'fr', 'de']);
        $directory = new class ($config) {
            public function __construct(private FlexTranslateConfig $config)
            {
            }

            public function isTranslatable(): bool
            {
                return true;
            }

            public function getTranslateConfig(): FlexTranslateConfig
            {
                return $this->config;
            }
        };
        $pages = new class {
            public function baseUrl(string $lang, bool $absolute): string
            {
                return 'https://example.test' . ($lang === 'en' ? '' : '/' . $lang);
            }
        };
        $flex = new PluginFlex(new CoreFlex([], []), []);

        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 2) . '/templates'));
        $twig->render('flex-objects/views/alternate-links.html.twig', [
            'flex' => $flex,
            'directory' => $directory,
            'object' => $object,
            'id' => 'hobbit',
            'page' => $page,
            'grav' => ['pages' => $pages, 'language' => Grav::instance()['language']],
            'config' => ['system' => ['param_sep' => ':']],
        ]);

        self::assertSame([
            'en' => 'https://example.test/books/id:hobbit',
            'fr' => 'https://example.test/fr/livres/id:hobbit',
            'de' => 'https://example.test/de/books/id:hobbit',
            'x-default' => 'https://example.test/books/id:hobbit',
        ], $flex->getAlternateLinks());
    }

    /**
     * @param array<string, mixed> $blueprint
     * @param array<string, mixed>|null $site
     * @return list<array<string, mixed>>
     */
    private function translateFindings(array $blueprint, ?array $site = null): array
    {
        $site ??= ['data' => ['storage' => $this->relative . '/candidate.json']];
        $items = (new Doctor(Grav::instance()))->checkBlueprintArray('books', $blueprint, $this->root . '/blueprints/candidate.yaml', $site);

        return array_values(array_filter($items, static fn (array $i): bool => ($i['code'] ?? null) === 'translate'));
    }

    /**
     * @param array<string, mixed> $blueprint
     * @return list<array{0: string, 1: string}>
     */
    private function doctorItems(array $blueprint): array
    {
        $items = (new Doctor(Grav::instance()))->checkBlueprintArray('books', $blueprint, $this->root . '/blueprints/candidate.yaml', ['data' => ['storage' => $this->relative . '/candidate.json']]);

        return array_map(static fn (array $i): array => [$i['level'], $i['message']], $items);
    }

    /**
     * @return array<string, mixed>|null The doctor's orphaned-translations note on `books`.
     */
    private function doctorNote(bool $quick = false): ?array
    {
        foreach ((new Doctor(Grav::instance(), $quick))->checkDirectory($this->books) as $item) {
            if (str_contains($item['message'], 'no longer read')) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, string>> $orphans
     */
    private function prune(string $key, array $orphans): void
    {
        (new ReflectionMethod(TranslationsCommand::class, 'write'))->invoke(new TranslationsCommand(), $this->books, $key, $orphans);
        $this->books->clearCache();
    }

    private function directory(string $fields): FlexDirectory
    {
        $file = $this->root . '/blueprints/books.yaml';
        file_put_contents($file, "title: Books\ntype: flex-objects\nform:\n  fields:\n" . $fields);
        $directory = new FlexDirectory('books', $file, [
            'enabled' => true,
            'data' => ['storage' => ['class' => SimpleStorage::class, 'options' => ['folder' => $this->relative . '/data/books.json']]],
        ]);

        $flex = new CoreFlex([], []);
        $flex->addDirectory($directory);
        $grav = Grav::instance();
        unset($grav['flex']);
        $grav['flex'] = static fn () => $flex;

        return $directory;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function put(string $key, array $data): void
    {
        $object = $this->books->createObject($data, $key);
        $object->setStorageKey($key);
        $object->save();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function translate(string $key, string $lang, array $values): void
    {
        $object = $this->books->getObject($key);
        self::assertInstanceOf(FlexObject::class, $object);
        $translation = $object->getTranslation($lang, true);
        $translation->setTranslatedValues($values);
        $translation->save();
        $this->books->clearCache();
    }

    /**
     * Store an overlay as it is, past the translation rules: what an older blueprint or another tool left behind.
     *
     * @param array<string, mixed> $overlay
     */
    private function writeOverlay(string $key, array $overlay): void
    {
        $storage = $this->books->getStorage();
        $row = $storage->readRows([$key => null])[$key];
        $row[FlexTranslateConfig::KEY] = $overlay;
        $storage->updateRows([$key => $row]);
        $this->books->clearCache();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $key): array
    {
        $row = $this->books->getStorage()->readRows([$key => null])[$key];
        unset($row['__META']);

        return $row;
    }

    /**
     * @param list<string> $languages
     */
    private static function languages(array $languages): void
    {
        $config = Grav::instance()['config'];
        $config->set('system.languages.supported', $languages);
        $config->set('system.languages.default_lang', $languages[0] ?? null);
        $config->set('system.languages.translations_fallback', true);

        /** @var Language $language */
        $language = Grav::instance()['language'];
        $language->setLanguages($languages);
        (new ReflectionProperty(Language::class, 'enabled'))->setValue($language, $languages !== []);
        (new ReflectionProperty(Language::class, 'active'))->setValue($language, false);
        $language->resetFallbackPageExtensions();
    }

    private static function currentErrorHandler(): mixed
    {
        $handler = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $handler;
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(static fn () => null);
        restore_exception_handler();

        return $handler;
    }
}
