<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/TrashTestCase.php';

/**
 * Spec 5B: a translated object keeps its translations through delete and restore, on file and database storage. The trash captures the stored row, overlay included, and puts it back whole.
 */
#[CoversClass(TrashManager::class)]
class TrashTranslationTest extends TrashTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $languages = ['en', 'fr', 'de'];
        $grav = Grav::instance();
        $grav['config']->set('system.languages.supported', $languages);
        $grav['config']->set('system.languages.default_lang', 'en');
        $grav['config']->set('system.languages.translations_fallback', true);
        $language = $grav['language'];
        $language->setLanguages($languages);
        (new \ReflectionProperty(Language::class, 'active'))->setValue($language, false);
    }

    protected function buildSite(array $trash = ['authors' => true, 'genres' => true, 'books' => true, 'reviews' => true]): void
    {
        parent::buildSite($trash);

        $rel = self::$relative;
        $site = [
            'tfiles' => ['class' => FolderStorage::class, 'options' => ['folder' => "{$rel}/data/tfiles"]],
            'tdb' => ['class' => DatabaseStorage::class, 'options' => ['media_folder' => 'user-data://' . basename($rel) . '/media/tdb']],
        ];
        foreach ($site as $type => $storage) {
            $file = self::$root . "/blueprints/{$type}.yaml";
            file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\nform:\n  fields:\n    title:\n      type: text\n      translate: true\n      search: true\n    price:\n      type: number\n");
            $directory = new FlexDirectory($type, $file, ['enabled' => true, 'trash' => true, 'data' => ['storage' => $storage], 'admin' => ['permissions' => ["flex.{$type}" => ['type' => 'crudl']]]]);
            $this->directories[$type] = $directory;
            Grav::instance()['flex']->addDirectory($directory);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function storedOverlay(string $type): array
    {
        $row = $this->directories[$type]->getStorage()->readRows(['widget' => null])['widget'] ?? null;

        return is_array($row) && is_array($row[FlexTranslateConfig::KEY] ?? null) ? $row[FlexTranslateConfig::KEY] : [];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function types(): iterable
    {
        yield 'file storage' => ['tfiles'];
        yield 'database storage' => ['tdb'];
    }

    #[Test]
    #[DataProvider('types')]
    public function a_restored_object_has_its_translations_back(string $type): void
    {
        self::assertTrue($this->directories[$type]->isTranslatable());

        $this->put($type, 'widget', ['title' => 'Blue Widget', 'price' => 19]);
        $french = $this->get($type, 'widget')?->getTranslation('fr', true);
        self::assertNotNull($french);
        $french->setTranslatedValues(['title' => 'Widget bleu']);
        $french->save();
        $german = $this->get($type, 'widget')?->getTranslation('de', true);
        $german->setTranslatedValues(['title' => 'Blaues Widget']);
        $german->save();

        $overlay = ['fr' => ['title' => 'Widget bleu'], 'de' => ['title' => 'Blaues Widget']];
        self::assertSame($overlay, $this->storedOverlay($type));

        // The delete runs on the object this request loaded before the German save, as an API request deleting
        // right after a translation save would: the trash reads the stored row, so the overlay goes along anyway.
        $this->delete($type, 'widget');
        self::assertNull($this->get($type, 'widget'));
        $entry = $this->entryOf($type, 'widget');

        self::assertSame($overlay, $entry['row'][FlexTranslateConfig::KEY] ?? null, 'The trash entry holds the overlay');

        $this->trash->restore($type, $entry['id']);
        self::assertSame($overlay, $this->storedOverlay($type));

        // A new request reads the restored object.
        $this->directories[$type]->clearCache();
        $restored = $this->get($type, 'widget');
        self::assertNotNull($restored);
        self::assertSame($overlay, $restored->getTranslationOverlay());
        self::assertSame('Widget bleu', $restored->getTranslation('fr', false)?->getNestedProperty('title'));
        self::assertSame(['fr' => 'complete', 'de' => 'complete'], $restored->getTranslationStatus());

        if ($type === 'tdb') {
            // The database has the French values again for queries.
            $directory = $this->directories[$type];
            $index = $directory->withContentLanguage('fr', static fn (FlexDirectory $d) => $d->queryIndex(new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'eq', 'value' => 'Widget bleu']])));
            self::assertNotNull($index);
            self::assertSame(['widget'], array_map('strval', $index->getKeys()));
        }
    }

    #[Test]
    public function a_restore_relinks_the_base_object_when_its_directory_loads_another_language(): void
    {
        $file = self::$root . '/blueprints/tbooks.yaml';
        file_put_contents($file, "title: Tbooks\ntype: flex-objects\nform:\n  fields:\n    title:\n      type: text\n      translate: true\n    author:\n      type: relation\n      to: authors\n      on_delete: nullify\n");
        $books = new FlexDirectory('tbooks', $file, ['enabled' => true, 'data' => ['storage' => ['class' => FolderStorage::class, 'options' => ['folder' => self::$relative . '/data/tbooks']]], 'admin' => ['permissions' => ['flex.tbooks' => ['type' => 'crudl']]]]);
        $this->directories['tbooks'] = $books;
        Grav::instance()['flex']->addDirectory($books);

        $this->put('authors', 'tolkien', ['name' => 'J.R.R. Tolkien']);
        $this->put('tbooks', 'hobbit', ['title' => 'The Hobbit', 'author' => 'tolkien']);
        $french = $this->get('tbooks', 'hobbit')?->getTranslation('fr', true);
        $french->setTranslatedValues(['title' => 'Le Hobbit']);
        $french->save();

        $this->delete('authors', 'tolkien');
        self::assertNull($this->get('tbooks', 'hobbit')?->getNestedProperty('author'));

        // A frontend request in French loads translated books: the re-link still writes the shared relation.
        $books->setContentLanguage('fr');
        self::assertTrue($this->get('tbooks', 'hobbit')->isTranslation());
        $result = $this->trash->restore('authors', $this->entryOf('authors', 'tolkien')['id']);
        self::assertCount(1, $result['relinked']);

        $row = $books->getStorage()->readRows(['hobbit' => null])['hobbit'];
        self::assertSame('tolkien', $row['author'] ?? null);
        self::assertSame(['fr' => ['title' => 'Le Hobbit']], $row[FlexTranslateConfig::KEY]);
    }
}
