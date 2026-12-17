<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\Flex as CoreFlex;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Translated content through the real {@see FlexApiController} (Phase 5B): `?lang=` on show, update, list, export and
 * batch, the translations route, ETags per language, `ignored`, `untranslated=` and FieldAccess under the overlay.
 *
 * A site with en, fr and de (fallback on). `books` (folder storage) translates `title`, `summary` and `internal`
 * (`security@: admin.super`); `price` is shared. `plain` has no translatable field. `items` is `books` again in
 * database storage (SQLite in memory), where lists run as SQL.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerContentLanguageTest extends TestCase
{
    private static string $root = '';
    private static string $relative = '';
    private static string|false $cwd = false;
    private static mixed $errorHandler = null;
    private static mixed $exceptionHandler = null;

    /** @var array<string, FlexDirectory> */
    private array $directories = [];
    private bool $super = true;
    /** @var list<string> */
    private array $granted = [];
    private ?FlexApiController $controller = null;
    /** @var list<string> The admin events the controller fired. */
    private array $events = [];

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
        $grav['config']->set('system.languages.supported', ['en', 'fr', 'de']);
        $grav['config']->set('system.languages.default_lang', 'en');
        $grav['config']->set('system.languages.translations_fallback', true);
        unset($grav['language']);
        $grav['language'] = static fn ($c) => new Language($c);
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
        self::$relative = 'tmp/flex-lang-' . bin2hex(random_bytes(4));
        self::$root = GRAV_ROOT . '/' . self::$relative;
        mkdir(self::$root . '/blueprints', 0775, true);
        $this->super = true;
        $this->granted = [];
        $this->controller = null;
        $this->events = [];

        $grav = Grav::instance();
        $db = new FlexDb();
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        $db->migrate();
        unset($grav['flex_db']);
        $grav['flex_db'] = static fn () => $db;
        $grav['locator']->addPath('user-data', basename(self::$relative), self::$relative);

        $rel = self::$relative;
        $books = "  title:\n    type: text\n    translate: true\n    list: true\n    search: true\n    validate:\n      required: true\n"
            . "  summary:\n    type: textarea\n    translate: true\n"
            . "  internal:\n    type: text\n    translate: true\n    security@: admin.super\n"
            . "  price:\n    type: number\n    list: true\n";
        $site = [
            'books' => $books,
            'plain' => "  title:\n    type: text\n    list: true\n",
            'items' => $books,
            'notes' => "  title:\n    type: text\n    translate: true\n"
                . "  header.subtitle:\n    type: text\n    translate: true\n    security@: admin.super\n"
                . "  header.label:\n    type: text\n",
            'memos' => "  title:\n    type: text\n    list: true\n"
                . "  remark:\n    type: text\n    translate: true\n    security@: admin.super\n",
            // `tagline` and `motto` are translatable fields the blueprint's filter drops from every write; `reset` is
            // a name the API never shows (a credential name), so nobody may read it.
            'cards' => "  title:\n    type: text\n    translate: true\n"
                . "  tagline:\n    type: text\n    translate: true\n    disabled: true\n"
                . "  motto:\n    type: text\n    translate: true\n    validate:\n      ignore: true\n"
                . "  reset:\n    type: text\n    translate: true\n",
        ];
        $this->directories = [];
        foreach ($site as $type => $fields) {
            $file = self::$root . "/blueprints/{$type}.yaml";
            file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nexport: true\nform:\n  fields:\n" . preg_replace('/^/m', '  ', $fields));
            $config = [
                'enabled' => true,
                'data' => ['storage' => $type === 'items'
                    ? ['class' => DatabaseStorage::class, 'options' => ['media_folder' => 'user-data://' . basename($rel) . '/media/items']]
                    : ['class' => FolderStorage::class, 'options' => ['folder' => "{$rel}/data/{$type}"]]],
                'admin' => ['permissions' => ["flex.{$type}" => ['type' => 'crudl']]],
            ];
            $this->directories[$type] = new FlexDirectory($type, $file, $config);
        }

        $flex = new CoreFlex([], []);
        foreach ($this->directories as $directory) {
            $flex->addDirectory($directory);
        }
        unset($grav['flex']);
        $grav['flex'] = static fn () => $flex;

        $this->put('books', 'hobbit', ['title' => 'The Hobbit', 'summary' => 'A hobbit goes there and back again.', 'internal' => 'shelf 9', 'price' => 10]);
        $this->put('books', 'dune', ['title' => 'Dune', 'summary' => 'Spice.', 'price' => 12]);
        $this->put('books', 'emma', ['title' => 'Emma', 'price' => 8]);
        $this->put('plain', 'one', ['title' => 'One']);
        $this->put('items', 'hobbit', ['title' => 'The Hobbit', 'summary' => 'A hobbit goes there and back again.', 'internal' => 'shelf 9', 'price' => 10]);
        $this->put('items', 'dune', ['title' => 'Dune', 'summary' => 'Spice.', 'price' => 12]);
        $this->put('items', 'emma', ['title' => 'Emma', 'price' => 8]);
    }

    protected function tearDown(): void
    {
        if (self::$root !== '' && is_dir(self::$root)) {
            exec('chmod -R u+w ' . escapeshellarg(self::$root) . ' && rm -rf ' . escapeshellarg(self::$root));
        }
    }

    #[Test]
    public function the_directory_is_translatable_with_its_fields(): void
    {
        $config = $this->directories['books']->getTranslateConfig();
        self::assertTrue($config->isEnabled());
        self::assertSame('en', $config->getSource());
        self::assertSame(['title', 'summary', 'internal'], $config->getFields());
        self::assertFalse($this->directories['plain']->isTranslatable());
    }

    #[Test]
    public function show_in_a_language_resolves_values_and_reports_the_status(): void
    {
        $response = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr']);
        $data = $this->json($response)['data'];

        self::assertSame('fr', $response->getHeaderLine('Content-Language'));
        self::assertSame('The Hobbit', $data['title']);
        self::assertSame(10, $data['price']);
        self::assertArrayNotHasKey('_translations', $data);
        self::assertSame('fr', $data['__meta']['language']);
        self::assertSame('en', $data['__meta']['source_language']);
        self::assertSame(['title', 'summary', 'internal'], $data['__meta']['translatable']);
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $data['__meta']['translations']);

        $source = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('en', $source->getHeaderLine('Content-Language'));
        self::assertSame('en', $this->json($source)['data']['__meta']['language']);
    }

    #[Test]
    public function a_bad_language_answers_422_and_a_plain_directory_ignores_lang(): void
    {
        self::assertSame(422, $this->statusOf('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'it']));
        self::assertSame(422, $this->statusOf('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => '../x']));
        self::assertSame(422, $this->statusOf('index', ['type' => 'books'], ['lang' => 'it']));

        $response = $this->call('show', ['type' => 'plain', 'key' => 'one'], ['lang' => 'it']);
        $data = $this->json($response)['data'];
        self::assertSame('One', $data['title']);
        self::assertSame([], $data['__meta']['translatable']);
        self::assertSame('', $response->getHeaderLine('Content-Language'));
    }

    #[Test]
    public function patch_in_a_language_writes_only_translatable_fields_and_reports_the_rest(): void
    {
        $response = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'price' => 99, 'bogus' => 'x']);
        $body = $this->json($response);

        self::assertSame(['price', 'bogus'], $body['meta']['ignored']);
        self::assertSame(['price', 'bogus'], $body['data']['__meta']['ignored']);
        self::assertSame('Le Hobbit', $body['data']['title']);
        self::assertSame(10, $body['data']['price']);
        self::assertSame('partial', $body['data']['__meta']['translations']['fr']);
        self::assertSame('fr', $response->getHeaderLine('Content-Language'));

        $stored = $this->stored('books', 'hobbit');
        self::assertSame(['fr' => ['title' => 'Le Hobbit']], $stored['_translations']);
        self::assertSame('The Hobbit', $stored['title']);
        self::assertSame(10, $stored['price']);
        self::assertArrayNotHasKey('bogus', $stored);

        // German falls back to English, the source view is untouched.
        self::assertSame('The Hobbit', $this->json($this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'de']))['data']['title']);
        self::assertSame('The Hobbit', $this->json($this->call('show', ['type' => 'books', 'key' => 'hobbit']))['data']['title']);
    }

    #[Test]
    public function a_value_equal_to_the_fallback_is_stored_and_an_empty_one_removes_it(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'The Hobbit']);
        self::assertSame(['fr' => ['title' => 'The Hobbit']], $this->stored('books', 'hobbit')['_translations']);

        // Fields missing from the body keep their translation.
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['summary' => 'Un hobbit.']);
        self::assertSame(['fr' => ['title' => 'The Hobbit', 'summary' => 'Un hobbit.']], $this->stored('books', 'hobbit')['_translations']);

        // `title` is required: clearing it in French removes the French value, and the answer shows the fallback.
        $response = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => '', 'summary' => '']);
        self::assertArrayNotHasKey('_translations', $this->stored('books', 'hobbit'));
        $data = $this->json($response)['data'];
        self::assertSame('The Hobbit', $data['title']);
        self::assertSame('A hobbit goes there and back again.', $data['summary']);
        self::assertSame('missing', $data['__meta']['translations']['fr']);

        // A required field the translation doesn't write (empty since before it was required) doesn't block it.
        $this->put('books', 'blank', ['price' => 3]);
        self::assertSame(200, $this->statusOf('update', ['type' => 'books', 'key' => 'blank'], ['lang' => 'fr'], ['summary' => 'Vide']));
        self::assertSame(['fr' => ['summary' => 'Vide']], $this->stored('books', 'blank')['_translations']);
    }

    #[Test]
    public function patch_without_lang_behaves_as_before_and_never_takes_the_overlay(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit']);
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['price' => 11, '_translations' => ['fr' => ['title' => 'Hacked'], 'de' => ['title' => 'X']]]);

        $stored = $this->stored('books', 'hobbit');
        self::assertSame(11, $stored['price']);
        self::assertSame(['fr' => ['title' => 'Le Hobbit']], $stored['_translations']);

        // Nor does a create.
        $response = $this->call('create', ['type' => 'books'], [], ['title' => 'New', '_translations' => ['fr' => ['title' => 'Nouveau']]]);
        $key = (string) $this->json($response)['data']['key'];
        self::assertArrayNotHasKey('_translations', $this->stored('books', $key));
        self::assertSame(422, $this->statusOf('create', ['type' => 'books'], ['lang' => 'fr'], ['title' => 'Nouveau']));
        self::assertSame(201, $this->statusOf('create', ['type' => 'books'], ['lang' => 'en'], ['title' => 'Newer']));
    }

    #[Test]
    public function a_dotted_path_into_the_overlay_or_the_storage_fields_is_never_taken(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'internal' => 'rayon 9']);

        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['price' => 11, '_translations.fr' => null, '_translations.de.title' => 'X']);
        $stored = $this->stored('books', 'hobbit');
        self::assertSame(11, $stored['price']);
        self::assertSame(['fr' => ['title' => 'Le Hobbit', 'internal' => 'rayon 9']], $stored['_translations']);

        // A directory that isn't translatable never gets an overlay from a request either.
        $this->call('update', ['type' => 'plain', 'key' => 'one'], [], ['title' => 'Uno', '_translations.fr.title' => 'Un', 'storage_key.x' => 'y', '__meta.x' => 'y']);
        $stored = $this->stored('plain', 'one');
        self::assertSame('Uno', $stored['title']);
        self::assertArrayNotHasKey('_translations', $stored);
        self::assertArrayNotHasKey('storage_key', $stored);
        self::assertArrayNotHasKey('__meta', $stored);
    }

    #[Test]
    public function etags_of_different_languages_never_conflict(): void
    {
        $fr = $this->etag($this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr']));
        $de = $this->etag($this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'de']));
        $en = $this->etag($this->call('show', ['type' => 'books', 'key' => 'hobbit']));
        self::assertNotSame($fr, $en);

        // A price change in English, then the French and German translators save with the ETags they loaded.
        $en2 = $this->etag($this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['price' => 15], $en));
        $fr2 = $this->etag($this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit'], $fr));
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'de'], ['title' => 'Der Hobbit'], $de);
        // The English editor's ETag survived both translations.
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['price' => 16], $en2);

        // A stale ETag of the same language still conflicts.
        self::assertSame(409, $this->statusOf('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit 2'], $fr));
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit 2'], $fr2);

        $stored = $this->stored('books', 'hobbit');
        self::assertSame(16, $stored['price']);
        self::assertSame(['fr' => ['title' => 'Le Hobbit 2'], 'de' => ['title' => 'Der Hobbit']], $stored['_translations']);
    }

    #[Test]
    public function the_translations_route_removes_one_language(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit']);
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'de'], ['title' => 'Der Hobbit']);

        $data = $this->json($this->call('deleteTranslation', ['type' => 'books', 'key' => 'hobbit', 'lang' => 'fr']))['data'];
        self::assertSame(['fr' => 'missing', 'de' => 'partial'], $data['translations']);
        self::assertSame(['de' => ['title' => 'Der Hobbit']], $this->stored('books', 'hobbit')['_translations']);

        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'books', 'key' => 'hobbit', 'lang' => 'en']));
        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'plain', 'key' => 'one', 'lang' => 'fr']));
        self::assertSame(404, $this->statusOf('deleteTranslation', ['type' => 'books', 'key' => 'nope', 'lang' => 'fr']));
        self::assertNotNull($this->directories['books']->getObject('hobbit'));
    }

    #[Test]
    public function the_list_searches_values_in_its_language_and_filters_untranslated(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'summary' => 'Un hobbit.', 'internal' => 'rayon 9']);
        $this->call('update', ['type' => 'books', 'key' => 'dune'], ['lang' => 'fr'], ['title' => 'Dune (fr)']);

        $rows = $this->json($this->call('index', ['type' => 'books'], ['lang' => 'fr', 'search' => 'Le Hobbit']))['data'];
        self::assertSame(['hobbit'], array_column($rows, 'key'));
        self::assertSame('Le Hobbit', $rows[0]['title']);
        self::assertSame(['fr' => 'complete', 'de' => 'missing'], $rows[0]['__meta']['translations']);
        self::assertSame('en', $rows[0]['__meta']['source_language']);
        self::assertArrayNotHasKey('_translations', $rows[0]);

        // The same search in English finds nothing.
        self::assertSame([], $this->json($this->call('index', ['type' => 'books'], ['search' => 'Le Hobbit']))['data']);

        $keys = array_column($this->json($this->call('index', ['type' => 'books'], ['lang' => 'fr', 'untranslated' => 'fr']))['data'], 'key');
        sort($keys);
        self::assertSame(['dune', 'emma'], $keys);
        $keys = array_column($this->json($this->call('index', ['type' => 'books'], ['untranslated' => 'de']))['data'], 'key');
        sort($keys);
        self::assertSame(['dune', 'emma', 'hobbit'], $keys);
        self::assertSame([], $this->json($this->call('index', ['type' => 'books'], ['untranslated' => 'en']))['data']);
        self::assertSame(422, $this->statusOf('index', ['type' => 'books'], ['untranslated' => 'it']));

        // A directory that isn't translatable: rows as before, no `__meta`.
        $rows = $this->json($this->call('index', ['type' => 'plain'], ['lang' => 'fr']))['data'];
        self::assertArrayNotHasKey('__meta', $rows[0]);
    }

    #[Test]
    public function a_database_directory_answers_the_same_lists_in_sql(): void
    {
        foreach (['books', 'items'] as $type) {
            $this->call('update', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'summary' => 'Un hobbit.', 'internal' => 'rayon 9']);
            $this->call('update', ['type' => $type, 'key' => 'dune'], ['lang' => 'fr'], ['title' => 'Dune (fr)']);
        }
        $storage = $this->directories['items']->getStorage();
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        $queries = [
            ['lang' => 'fr', 'search' => 'Le Hobbit'],
            ['lang' => 'fr', 'search' => 'Hobbit'],
            ['search' => 'Le Hobbit'],
            ['lang' => 'fr', 'untranslated' => 'fr'],
            ['untranslated' => 'de'],
            ['lang' => 'fr', 'sort' => 'title', 'order' => 'desc'],
            ['lang' => 'de', 'sort' => 'title'],
            ['lang' => 'fr', 'untranslated' => 'fr', 'sort' => 'title', 'per_page' => 1],
        ];
        foreach ($queries as $query) {
            $files = $this->json($this->call('index', ['type' => 'books'], $query));
            $before = $storage->getCallCounts()['query'];
            $sql = $this->json($this->call('index', ['type' => 'items'], $query));
            $label = (string) json_encode($query);
            // One query answered the whole list (a refused one is followed by probes per condition).
            self::assertSame($before + 1, $storage->getCallCounts()['query'], $label . ': ' . $storage->getQueryRefusal());
            self::assertNull($storage->getQueryRefusal(), $label . ': ' . $storage->getQueryRefusal());
            $strip = static fn (array $rows): array => array_map(static fn (array $row): array => [$row['key'], $row['title'], $row['__meta']['translations']], $rows);
            self::assertSame($strip($files['data']), $strip($sql['data']), $label);
            self::assertSame($files['meta']['pagination']['total'] ?? null, $sql['meta']['pagination']['total'] ?? null, $label);
        }
    }

    #[Test]
    public function without_site_fallback_both_storages_resolve_the_same_values(): void
    {
        // fr would fall back to de, but the site doesn't fall back: an untranslated field shows the source value.
        $config = Grav::instance()['config'];
        $config->set('system.languages.translations_fallback', false);
        $config->set('system.languages.content_fallback', ['fr' => ['de']]);
        Grav::instance()['language']->resetFallbackPageExtensions();
        try {
            $this->tearDown();
            $this->setUp();
            foreach (['books', 'items'] as $type) {
                self::assertSame(['fr', 'en'], $this->directories[$type]->getTranslateConfig()->getChain('fr'));
                $this->call('update', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'de'], ['title' => 'Der Hobbit']);
                self::assertSame('The Hobbit', $this->json($this->call('show', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'fr']))['data']['title']);
            }
            foreach (['The Hobbit', 'Der Hobbit'] as $title) {
                $query = ['lang' => 'fr', 'search' => $title];
                $files = array_column($this->json($this->call('index', ['type' => 'books'], $query))['data'], 'title');
                $sql = array_column($this->json($this->call('index', ['type' => 'items'], $query))['data'], 'title');
                self::assertSame($files, $sql, $title);
                self::assertSame($title === 'The Hobbit' ? ['The Hobbit'] : [], $sql, $title);
            }
        } finally {
            $config->set('system.languages.translations_fallback', true);
            $config->set('system.languages.content_fallback', []);
            Grav::instance()['language']->resetFallbackPageExtensions();
        }
    }

    #[Test]
    public function export_writes_values_in_its_language_without_the_overlay(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit']);

        $json = (string) $this->call('export', ['type' => 'books'], ['lang' => 'fr', 'format' => 'json'])->getBody();
        self::assertStringContainsString('Le Hobbit', $json);
        self::assertStringNotContainsString('_translations', $json);

        $source = (string) $this->call('export', ['type' => 'books'], ['format' => 'json'])->getBody();
        self::assertStringNotContainsString('Le Hobbit', $source);
        self::assertStringNotContainsString('_translations', $source);
    }

    #[Test]
    public function batch_in_a_language_updates_translations_only(): void
    {
        $data = $this->json($this->call('batch', ['type' => 'books'], ['lang' => 'fr'], ['action' => 'update', 'keys' => ['hobbit', 'dune'], 'data' => ['summary' => 'Résumé', 'price' => 1]]))['data'];
        self::assertSame(2, $data['ok']);
        self::assertSame(['price'], $data['ignored']);

        self::assertSame(['fr' => ['summary' => 'Résumé']], $this->stored('books', 'hobbit')['_translations']);
        self::assertSame(10, $this->stored('books', 'hobbit')['price']);
        self::assertSame(12, $this->stored('books', 'dune')['price']);

        self::assertSame(400, $this->statusOf('batch', ['type' => 'books'], ['lang' => 'fr'], ['action' => 'update', 'keys' => ['hobbit'], 'data' => ['price' => 1]]));

        // A batch delete with `lang` still deletes the item (in every language).
        $data = $this->json($this->call('batch', ['type' => 'books'], ['lang' => 'fr'], ['action' => 'delete', 'keys' => ['emma']]))['data'];
        self::assertSame(1, $data['ok']);
        self::assertNull($this->directories['books']->getObject('emma'));
    }

    #[Test]
    public function a_security_field_is_closed_under_the_overlay_too(): void
    {
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'internal' => 'rayon 9']);
        self::assertSame(['fr' => ['title' => 'Le Hobbit', 'internal' => 'rayon 9']], $this->stored('books', 'hobbit')['_translations']);

        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.update', 'flex.books.create'];
        $this->controller = null;

        // Read: single (both views), list and export.
        $fr = $this->json($this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr']))['data'];
        self::assertArrayNotHasKey('internal', $fr);
        self::assertSame(['title', 'summary'], $fr['__meta']['translatable']);
        $en = $this->json($this->call('show', ['type' => 'books', 'key' => 'hobbit']))['data'];
        self::assertArrayNotHasKey('internal', $en);
        self::assertArrayNotHasKey('_translations', $en);
        foreach ($this->json($this->call('index', ['type' => 'books'], ['lang' => 'fr']))['data'] as $row) {
            self::assertArrayNotHasKey('internal', $row);
            self::assertStringNotContainsString('rayon', (string) json_encode($row));
        }
        $export = (string) $this->call('export', ['type' => 'books'], ['lang' => 'fr', 'format' => 'json'])->getBody();
        self::assertStringNotContainsString('rayon', $export);
        self::assertStringNotContainsString('shelf', $export);

        // Write: single and batch leave it alone, and removing the translation keeps it.
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['lang' => 'fr'], ['internal' => 'changed', 'title' => 'Le Hobbit !']);
        $this->call('batch', ['type' => 'books'], ['lang' => 'fr'], ['action' => 'update', 'keys' => ['hobbit'], 'data' => ['internal' => 'batch', 'summary' => 'S']]);
        self::assertSame(['fr' => ['title' => 'Le Hobbit !', 'internal' => 'rayon 9', 'summary' => 'S']], $this->stored('books', 'hobbit')['_translations']);

        $this->call('deleteTranslation', ['type' => 'books', 'key' => 'hobbit', 'lang' => 'fr']);
        self::assertSame(['fr' => ['internal' => 'rayon 9']], $this->stored('books', 'hobbit')['_translations']);
    }

    #[Test]
    public function a_nested_security_field_is_never_written_into_a_translation_from_its_fallback(): void
    {
        $this->put('notes', 'one', ['title' => 'One', 'header' => ['subtitle' => 'Internal v1', 'label' => 'L']]);

        $this->super = false;
        $this->granted = ['api.access', 'flex.notes.list', 'flex.notes.read', 'flex.notes.update'];
        $this->controller = null;

        // The caller may not write header.subtitle: the stored value the write keeps for it is the English fallback,
        // which must not become a French value of its own.
        $response = $this->call('update', ['type' => 'notes', 'key' => 'one'], ['lang' => 'fr'], ['title' => 'Un', 'header' => ['subtitle' => 'x']]);
        self::assertSame(200, $response->getStatusCode());
        $row = $this->stored('notes', 'one');
        self::assertSame(['fr' => ['title' => 'Un']], $row['_translations']);
        self::assertSame('Internal v1', $row['header']['subtitle']);

        // The same through a batch.
        $this->call('batch', ['type' => 'notes'], ['lang' => 'fr'], ['action' => 'update', 'keys' => ['one'], 'data' => ['header' => ['subtitle' => 'y']]]);
        self::assertSame(['fr' => ['title' => 'Un']], $this->stored('notes', 'one')['_translations']);
    }

    #[Test]
    public function the_status_counts_the_fields_the_caller_may_read(): void
    {
        foreach (['books', 'items'] as $type) {
            $this->call('update', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'summary' => 'Un hobbit.']);
            self::assertSame('partial', $this->json($this->call('show', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'fr']))['data']['__meta']['translations']['fr'], 'internal is not translated');
        }

        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.update', 'flex.items.list', 'flex.items.read', 'flex.items.update'];
        $this->controller = null;
        foreach (['books', 'items'] as $type) {
            // Everything this caller can see is translated: complete for them, and not in their untranslated list.
            self::assertSame('complete', $this->json($this->call('show', ['type' => $type, 'key' => 'hobbit'], ['lang' => 'fr']))['data']['__meta']['translations']['fr'], $type);
            $rows = $this->json($this->call('index', ['type' => $type], ['lang' => 'fr', 'untranslated' => 'fr']))['data'];
            $keys = array_column($rows, 'key');
            sort($keys);
            self::assertSame(['dune', 'emma'], $keys, $type);
            $rows = $this->json($this->call('index', ['type' => $type], ['lang' => 'fr', 'search' => 'Le Hobbit']))['data'];
            self::assertSame('complete', $rows[0]['__meta']['translations']['fr'], $type);
        }
    }

    #[Test]
    public function removing_a_language_the_site_no_longer_has_keeps_the_values_the_caller_may_not_write(): void
    {
        $this->put('books', 'silmarillion', ['title' => 'The Silmarillion', 'internal' => 'shelf 9', 'price' => 10, '_translations' => ['es' => ['title' => 'El Silmarillion', 'internal' => 'estante 9']]]);

        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.update'];
        $this->controller = null;
        $response = $this->call('deleteTranslation', ['type' => 'books', 'key' => 'silmarillion', 'lang' => 'es']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['es' => ['internal' => 'estante 9']], $this->stored('books', 'silmarillion')['_translations']);
    }

    #[Test]
    public function the_metadata_names_the_source_and_the_translatable_fields(): void
    {
        $data = $this->json($this->call('metadata', ['type' => 'books']))['data'];
        self::assertSame(['source' => 'en', 'fields' => ['title', 'summary', 'internal']], $data['translate']);

        $data = $this->json($this->call('metadata', ['type' => 'plain']))['data'];
        self::assertArrayNotHasKey('translate', $data);

        // A caller who may read only some translatable fields gets those.
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.memos.list', 'flex.memos.read'];
        $this->controller = null;
        $data = $this->json($this->call('metadata', ['type' => 'books']))['data'];
        self::assertSame(['source' => 'en', 'fields' => ['title', 'summary']], $data['translate']);
    }

    #[Test]
    public function a_caller_who_may_read_no_translatable_field_sees_a_directory_without_translations(): void
    {
        $this->put('memos', 'one', ['title' => 'One', 'remark' => 'R', '_translations' => ['fr' => ['remark' => 'R fr']]]);
        self::assertSame(['source' => 'en', 'fields' => ['remark']], $this->json($this->call('metadata', ['type' => 'memos']))['data']['translate']);

        $this->super = false;
        $this->granted = ['api.access', 'flex.memos.list', 'flex.memos.read'];
        $this->controller = null;

        // The metadata keeps its block with no fields, so a client never falls back to the blueprint's hints.
        self::assertSame(['source' => 'en', 'fields' => []], $this->json($this->call('metadata', ['type' => 'memos']))['data']['translate']);

        // `lang` and `untranslated` are ignored, as in a directory that isn't translatable: the source view, its
        // ETag, `translatable: []` and no status.
        $source = $this->call('show', ['type' => 'memos', 'key' => 'one']);
        foreach ([[], ['lang' => 'fr'], ['lang' => 'fr', 'untranslated' => 'fr']] as $query) {
            $response = $this->call('show', ['type' => 'memos', 'key' => 'one'], $query);
            self::assertSame($this->etag($source), $this->etag($response));
            self::assertSame(['translatable' => []], array_intersect_key($this->json($response)['data']['__meta'], array_flip(['translatable', 'translations', 'language'])));
            $rows = $this->json($this->call('index', ['type' => 'memos'], $query))['data'];
            self::assertCount(1, $rows);
            self::assertSame([], $rows[0]['__meta']['translatable']);
            self::assertArrayNotHasKey('translations', $rows[0]['__meta']);
        }

        // A save with the ETag it was given, as the client sends it (without `lang`), goes through.
        $this->granted[] = 'flex.memos.update';
        $etag = $this->etag($this->call('show', ['type' => 'memos', 'key' => 'one'], ['lang' => 'fr']));
        self::assertSame(200, $this->statusOf('update', ['type' => 'memos', 'key' => 'one'], [], ['title' => 'One!'], $etag));
        self::assertSame(['fr' => ['remark' => 'R fr']], $this->stored('memos', 'one')['_translations']);
    }

    #[Test]
    public function removing_a_translation_for_a_caller_who_may_read_no_translatable_field_answers_as_a_plain_directory(): void
    {
        $this->put('memos', 'one', ['title' => 'One', 'remark' => 'R', '_translations' => ['fr' => ['remark' => 'R fr'], 'de' => ['old' => 'Alt']]]);
        $this->put('memos', 'two', ['title' => 'Two', '_translations' => ['fr' => ['old' => 'Ancien']]]);

        $this->super = false;
        $this->granted = ['api.access', 'flex.memos.list', 'flex.memos.read', 'flex.memos.update'];
        $this->controller = null;

        // 422 as in a directory that isn't translatable, with the ETag a `?lang=fr` read gave them or without one,
        // and nothing is touched: not the value they may not read, not an orphaned value they can't see either.
        $etag = $this->etag($this->call('show', ['type' => 'memos', 'key' => 'one'], ['lang' => 'fr']));
        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'memos', 'key' => 'one', 'lang' => 'fr'], [], null, $etag));
        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'memos', 'key' => 'one', 'lang' => 'fr']));
        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'memos', 'key' => 'one', 'lang' => 'de']));
        self::assertSame(422, $this->statusOf('deleteTranslation', ['type' => 'memos', 'key' => 'two', 'lang' => 'fr']));
        self::assertSame(['fr' => ['remark' => 'R fr'], 'de' => ['old' => 'Alt']], $this->stored('memos', 'one')['_translations']);
        self::assertSame(['fr' => ['old' => 'Ancien']], $this->stored('memos', 'two')['_translations']);
        self::assertSame([], $this->events);
    }

    #[Test]
    public function removing_a_translation_keeps_values_the_caller_may_not_read_and_saves_nothing_when_nothing_goes(): void
    {
        // `reset` is never shown to anyone, so even a super admin's removal keeps it.
        $this->put('cards', 'one', ['title' => 'One', '_translations' => ['fr' => ['title' => 'Un', 'reset' => 'r fr']]]);
        $data = $this->json($this->call('deleteTranslation', ['type' => 'cards', 'key' => 'one', 'lang' => 'fr']))['data'];
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $data['translations']);
        self::assertSame(['fr' => ['reset' => 'r fr']], $this->stored('cards', 'one')['_translations']);
        self::assertSame(['onAdminAfterSave'], $this->events);

        // Asked again, nothing in French is the caller's to remove: the object isn't saved (its folder is read-only
        // here, so a save would fail) and no save event fires.
        $this->events = [];
        $folder = self::$root . '/data/cards/one';
        chmod($folder, 0555);
        try {
            $response = $this->call('deleteTranslation', ['type' => 'cards', 'key' => 'one', 'lang' => 'fr']);
        } finally {
            chmod($folder, 0775);
        }
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $this->json($response)['data']['translations']);
        self::assertSame(['fr' => ['reset' => 'r fr']], $this->stored('cards', 'one')['_translations']);
        self::assertSame([], $this->events);

        // The same for a field the caller may read but not write.
        $this->put('books', 'silmarillion', ['title' => 'The Silmarillion', 'internal' => 'shelf 9', '_translations' => ['fr' => ['internal' => 'rayon 9']]]);
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.update'];
        $folder = self::$root . '/data/books/silmarillion';
        chmod($folder, 0555);
        try {
            $response = $this->call('deleteTranslation', ['type' => 'books', 'key' => 'silmarillion', 'lang' => 'fr']);
        } finally {
            chmod($folder, 0775);
        }
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['fr' => ['internal' => 'rayon 9']], $this->stored('books', 'silmarillion')['_translations']);
        self::assertSame([], $this->events);
    }

    #[Test]
    public function a_translatable_field_the_blueprint_filter_drops_is_never_stored_as_its_fallback(): void
    {
        $this->put('cards', 'hobbit', ['title' => 'The Hobbit', 'tagline' => 'Classic v1', 'motto' => 'There and back']);

        $response = $this->call('update', ['type' => 'cards', 'key' => 'hobbit'], ['lang' => 'fr'], ['title' => 'Le Hobbit', 'tagline' => 'Attempted', 'motto' => 'Tried']);
        self::assertSame(200, $response->getStatusCode());
        $row = $this->stored('cards', 'hobbit');
        self::assertSame(['fr' => ['title' => 'Le Hobbit']], $row['_translations']);
        self::assertSame('Classic v1', $row['tagline']);
        self::assertSame('There and back', $row['motto']);

        // The same through a batch.
        $this->call('batch', ['type' => 'cards'], ['lang' => 'de'], ['action' => 'update', 'keys' => ['hobbit'], 'data' => ['title' => 'Der Hobbit', 'tagline' => 'Versucht']]);
        self::assertSame(['fr' => ['title' => 'Le Hobbit'], 'de' => ['title' => 'Der Hobbit']], $this->stored('cards', 'hobbit')['_translations']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, mixed> $data
     */
    private function put(string $type, string $key, array $data): void
    {
        $object = $this->directories[$type]->createObject($data, $key);
        $object->setStorageKey($key);
        $object->save();
    }

    /**
     * The row as the storage holds it.
     *
     * @return array<string, mixed>
     */
    private function stored(string $type, string $key): array
    {
        $row = $this->directories[$type]->getStorage()->readRows([$key => null])[$key] ?? null;
        self::assertIsArray($row, "{$type}/{$key} is stored");
        unset($row['__META']);

        return $row;
    }

    private function controller(): FlexApiController
    {
        if ($this->controller !== null) {
            return $this->controller;
        }

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(fn (string $type) => $this->directories[$type] ?? null);
        $flex->method('getDirectories')->willReturnCallback(fn () => $this->directories);
        $flex->method('getRelationsTo')->willReturn([]);
        $flex->method('getInverseRelations')->willReturn([]);

        $grav = Grav::instance();
        unset($grav['flex_objects']);
        $grav['flex_objects'] = static fn () => $flex;

        /** @var FlexApiController&MockObject $controller */
        $controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission', 'resolvePermission', 'getPermissionResolver', 'fireAdminEvent'])
            ->getMock();
        $controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true)
            || ($this->super && !in_array($permission, ['admin.super', 'api.super'], true)));
        $controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('translateLabel')->willReturnArgument(0);
        $controller->method('fireAdminEvent')->willReturnCallback(function (string $name, array $data = []): \RocketTheme\Toolbox\Event\Event {
            $this->events[] = $name;

            return new \RocketTheme\Toolbox\Event\Event($data);
        });
        $resolver = $this->createMock(PermissionResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $resolver->method('resolveExact')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('getPermissionResolver')->willReturn($resolver);

        return $this->controller = $controller;
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function request(array $route = [], array $query = [], ?array $body = null, string $ifMatch = ''): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        // `security@: admin.super` on the internal field: only a super admin passes it.
        $user->method('authorize')->willReturnCallback(fn (string $action) => $this->super);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getHeaderLine')->willReturnCallback(static fn (string $name) => strtolower($name) === 'if-match' ? $ifMatch : '');
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => $route,
            'api_user' => $user,
            'json_body' => $body,
            default => $default,
        });

        return $request;
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function call(string $method, array $route, array $query = [], ?array $body = null, string $ifMatch = ''): ResponseInterface
    {
        // Each call is a request of its own: nothing loaded by an earlier one is reused. (Folder storage tells a
        // cached object from a changed file by its modification time, which saves within one second share.)
        foreach ($this->directories as $directory) {
            $directory->clearCache();
        }
        $this->controller = null;

        return $this->controller()->{$method}($this->request($route, $query, $body, $ifMatch));
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function statusOf(string $method, array $route, array $query = [], ?array $body = null, string $ifMatch = ''): int
    {
        try {
            return $this->call($method, $route, $query, $body, $ifMatch)->getStatusCode();
        } catch (ApiException $e) {
            return $e->getStatusCode();
        }
    }

    private function etag(ResponseInterface $response): string
    {
        return trim($response->getHeaderLine('ETag'), '"');
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    private static function currentErrorHandler(): mixed
    {
        $handler = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $handler;
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(static function (): void {
        });
        restore_exception_handler();

        return $handler;
    }
}
