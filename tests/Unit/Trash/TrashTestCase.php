<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Common\Grav;
use Grav\Framework\Flex\Flex as CoreFlex;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Trash\TrashStore;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\ConnectionFactory;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;

/**
 * A site of real Flex directories with trash, for the trash tests. Grav boots once per class over GRAV_ROOT with the
 * cache off; every test gets fresh folders under GRAV_ROOT/tmp, a fresh SQLite database in memory and a fresh trash.
 *
 * - `authors` (folder, trash);
 * - `genres` (simple JSON file, trash);
 * - `books` (folder, trash): `author` → authors (single, nullify), `genres` → genres (multiple, nullify), `secret` a
 *   password field and `internal` a `security@` field;
 * - `reviews` (database, trash): `book` → books (cascade);
 * - `notes` (folder, no trash): `book` → books (cascade).
 *
 * Core runs the deletes and their plans; the trash listens to core's events as the plugin wires it.
 */
abstract class TrashTestCase extends TestCase
{
    protected static string $root = '';
    protected static string $relative = '';
    private static string|false $cwd = false;
    private static mixed $errorHandler = null;
    private static mixed $exceptionHandler = null;
    private static ?TrashManager $current = null;

    /** @var array<string, FlexDirectory> */
    protected array $directories = [];
    protected TrashManager $trash;
    protected int $now = 1_800_000_000;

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
        // The host site's `user/config/flex/*.yaml` must not reach these directories.
        $grav['config']->set('flex', []);

        // The trash listens as the plugin wires it: the plan, then before and after each delete.
        $events = $grav['events'];
        $events->addListener('onFlexDeletePlan', static function (Event $e): void {
            self::$current?->onDeletePlan($e['plan'], $e['object']);
        });
        $events->addListener('onFlexObjectBeforeDelete', static function (Event $e): void {
            self::$current?->onBeforeDelete($e['object']);
        }, -1000);
        $events->addListener('onFlexObjectAfterDelete', static function (Event $e): void {
            self::$current?->onAfterDelete($e['object']);
        }, 1000);
    }

    public static function tearDownAfterClass(): void
    {
        self::$current = null;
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
        self::$relative = 'tmp/flex-trash-' . bin2hex(random_bytes(4));
        self::$root = GRAV_ROOT . '/' . self::$relative;
        mkdir(self::$root . '/blueprints', 0775, true);
        $this->now = 1_800_000_000;

        $grav = Grav::instance();
        $db = new FlexDb();
        $db->useConnection(ConnectionFactory::sqlite(':memory:', $db->options()));
        $db->migrate();
        unset($grav['flex_db']);
        $grav['flex_db'] = static fn () => $db;

        $this->buildSite();
    }

    protected function tearDown(): void
    {
        self::$current = null;
        if (self::$root !== '' && is_dir(self::$root)) {
            exec('chmod -R u+w ' . escapeshellarg(self::$root) . ' && rm -rf ' . escapeshellarg(self::$root));
        }
    }

    /**
     * @param array<string, mixed> $trash `trash` setting per type (absent: off)
     */
    protected function buildSite(array $trash = ['authors' => true, 'genres' => true, 'books' => true, 'reviews' => true]): void
    {
        $rel = self::$relative;
        $site = [
            'authors' => ["  name:\n    type: text\n", ['class' => FolderStorage::class, 'options' => ['folder' => "{$rel}/data/authors"]]],
            'genres' => ["  title:\n    type: text\n", ['class' => SimpleStorage::class, 'options' => ['folder' => "{$rel}/data/genres.json"]]],
            'books' => [
                "  title:\n    type: text\n  author:\n    type: relation\n    to: authors\n    on_delete: nullify\n"
                . "  genres:\n    type: relation\n    to: genres\n    multiple: true\n    on_delete: nullify\n"
                . "  secret:\n    type: password\n  internal:\n    type: text\n    security@: admin.super\n"
                . "  editor:\n    type: relation\n    to: authors\n    on_delete: nullify\n    security@: admin.super\n",
                ['class' => FolderStorage::class, 'options' => ['folder' => "{$rel}/data/books"]],
            ],
            'reviews' => [
                "  title:\n    type: text\n  book:\n    type: relation\n    to: books\n    on_delete: cascade\n",
                ['class' => DatabaseStorage::class, 'options' => ['media_folder' => 'user-data://' . basename(self::$relative) . '/media/reviews']],
            ],
            'notes' => [
                "  title:\n    type: text\n  book:\n    type: relation\n    to: books\n    on_delete: cascade\n",
                ['class' => FolderStorage::class, 'options' => ['folder' => "{$rel}/data/notes"]],
            ],
        ];

        // Database media folders are user-data:// paths: this test's own prefix leads to its folder.
        Grav::instance()['locator']->addPath('user-data', basename($rel), $rel);

        $this->directories = [];
        foreach ($site as $type => [$fields, $storage]) {
            $file = self::$root . "/blueprints/{$type}.yaml";
            file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nlabel: '{{ object.title }}{{ object.name }}'\nform:\n  fields:\n" . preg_replace('/^/m', '  ', $fields));
            $config = ['enabled' => true, 'data' => ['storage' => $storage], 'admin' => ['permissions' => ["flex.{$type}" => ['type' => 'crudl']]]];
            if (isset($trash[$type])) {
                $config['trash'] = $trash[$type];
            }
            $this->directories[$type] = new FlexDirectory($type, $file, $config);
        }

        $grav = Grav::instance();
        $flex = new CoreFlex([], []);
        foreach ($this->directories as $directory) {
            $flex->addDirectory($directory);
        }
        unset($grav['flex']);
        $grav['flex'] = static fn () => $flex;

        $this->trash = new TrashManager(
            new TrashStore(self::$root . '/trash'),
            fn (string $type): ?FlexDirectory => $this->directories[$type] ?? null,
            static fn (): string => 'tester',
            fn (): int => $this->now,
        );
        self::$current = $this->trash;
    }

    /**
     * The usual objects: two authors, three genres, three books, reviews and a note.
     */
    protected function seed(): void
    {
        $this->put('authors', 'tolkien', ['name' => 'J.R.R. Tolkien']);
        $this->put('authors', 'herbert', ['name' => 'Frank Herbert']);
        $this->put('genres', 'fantasy', ['title' => 'Fantasy']);
        $this->put('genres', 'children', ['title' => 'Children']);
        $this->put('genres', 'scifi', ['title' => 'Science Fiction']);
        $this->put('books', 'hobbit', ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'children'], 'secret' => 's3cret', 'internal' => 'hidden']);
        $this->put('books', 'lotr', ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'genres' => ['fantasy']]);
        $this->put('books', 'dune', ['title' => 'Dune', 'author' => 'herbert', 'genres' => ['scifi']]);
        $this->put('reviews', 'r1', ['title' => 'Great', 'book' => 'hobbit']);
        $this->put('reviews', 'r2', ['title' => 'Long', 'book' => 'hobbit']);
        $this->put('reviews', 'r3', ['title' => 'Epic', 'book' => 'lotr']);
        $this->put('notes', 'n1', ['title' => 'Note', 'book' => 'hobbit']);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function put(string $type, string $key, array $data): FlexObjectInterface
    {
        $directory = $this->directories[$type];
        $object = $directory->createObject($data, $key);
        $object->setStorageKey($key);
        $object->save();

        return $object;
    }

    protected function get(string $type, string $key): ?FlexObjectInterface
    {
        return $this->directories[$type]->getObject($key);
    }

    protected function delete(string $type, string $key): void
    {
        $object = $this->get($type, $key);
        self::assertNotNull($object, "{$type}/{$key} exists");
        $object->delete();
    }

    /**
     * @return list<string> `type/key` of every entry in the trash, sorted.
     */
    protected function trashed(): array
    {
        $list = array_map(static fn (array $e): string => $e['type'] . '/' . $e['key'], $this->trash->store()->entries());
        sort($list);

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    protected function entryOf(string $type, string $key): array
    {
        foreach ($this->trash->store()->entries($type) as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }
        self::fail("No trash entry for {$type}/{$key}");
    }

    protected function mediaFolder(string $type, string $key): string
    {
        $storage = $this->directories[$type]->getStorage();
        $path = (string)$storage->getMediaPath($key);

        return str_starts_with($path, '/') ? $path : GRAV_ROOT . '/' . $path;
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
