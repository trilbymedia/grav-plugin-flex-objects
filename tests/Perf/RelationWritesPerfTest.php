<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Perf;

use Grav\Plugin\FlexObjects\Tests\Unit\Trash\TrashTestCase;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../Unit/Trash/TrashTestCase.php';

/**
 * Timing probe, run by hand: deleting a genre 391 of 2,000 books point at (nullify), then restoring it from the trash.
 * `FLEX_PERF=1 GRAV_ROOT=... phpunit tests/Perf/RelationWritesPerfTest.php`
 */
class RelationWritesPerfTest extends TrashTestCase
{
    #[Test]
    public function delete_and_restore_a_genre_with_391_books(): void
    {
        if (!getenv('FLEX_PERF')) {
            self::markTestSkipped('Set FLEX_PERF=1 to run the timing probe.');
        }

        $root = self::$root . '/data';
        mkdir($root . '/books', 0775, true);
        $genres = ['fantasy' => ['title' => 'Fantasy'], 'scifi' => ['title' => 'Science Fiction'], 'crime' => ['title' => 'Crime']];
        file_put_contents($root . '/genres.json', json_encode($genres, JSON_PRETTY_PRINT));
        for ($i = 1; $i <= 2000; $i++) {
            $key = sprintf('book-%04d', $i);
            $list = $i <= 391 ? ['fantasy', 'scifi'] : ['crime'];
            mkdir("{$root}/books/{$key}");
            file_put_contents("{$root}/books/{$key}/item.json", json_encode(['title' => "Book {$i}", 'genres' => $list], JSON_PRETTY_PRINT));
        }
        $this->buildSite();

        $books = $this->directories['books'];
        self::assertCount(391, $books->getIndex()->filterBy(['genres' => 'fantasy']));

        $t = microtime(true);
        $this->delete('genres', 'fantasy');
        $delete = microtime(true) - $t;
        $this->buildSite();
        self::assertCount(0, $this->directories['books']->getIndex()->filterBy(['genres' => 'fantasy']));

        $id = $this->entryOf('genres', 'fantasy')['id'];
        $t = microtime(true);
        $result = $this->trash->restore('genres', $id);
        $restore = microtime(true) - $t;
        $this->buildSite();

        self::assertCount(391, $result['relinked']);
        self::assertCount(391, $this->directories['books']->getIndex()->filterBy(['genres' => 'fantasy']));
        // A multiple relation gets the key it lost appended.
        self::assertSame(['scifi', 'fantasy'], $this->directories['books']->getObject('book-0001')->getProperty('genres'));

        fwrite(STDERR, sprintf("\ndelete: %.2f s, restore: %.2f s\n", $delete, $restore));
    }

    #[Test]
    public function delete_and_restore_a_genre_with_391_rows_of_a_single_file_directory(): void
    {
        if (!getenv('FLEX_PERF')) {
            self::markTestSkipped('Set FLEX_PERF=1 to run the timing probe.');
        }

        $root = self::$root . '/data';
        mkdir($root, 0775, true);
        file_put_contents($root . '/genres.json', json_encode(['fantasy' => ['title' => 'Fantasy'], 'crime' => ['title' => 'Crime']]));
        $rows = [];
        for ($i = 1; $i <= 2000; $i++) {
            $rows[sprintf('shelf-%04d', $i)] = ['title' => "Shelf {$i}", 'genres' => $i <= 391 ? ['fantasy', 'crime'] : ['crime']];
        }
        file_put_contents($root . '/shelves.json', json_encode($rows, JSON_PRETTY_PRINT));

        $boot = function (): void {
            $this->buildSite();
            $file = self::$root . '/blueprints/shelves.yaml';
            file_put_contents($file, "title: Shelves\ntype: flex-objects\nform:\n  fields:\n    title:\n      type: text\n    genres:\n      type: relation\n      to: genres\n      multiple: true\n      on_delete: nullify\n");
            $shelves = new \Grav\Framework\Flex\FlexDirectory('shelves', $file, ['enabled' => true, 'data' => ['storage' => ['class' => \Grav\Framework\Flex\Storage\SimpleStorage::class, 'options' => ['folder' => self::$relative . '/data/shelves.json']]]]);
            $this->directories['shelves'] = $shelves;
            \Grav\Common\Grav::instance()['flex']->addDirectory($shelves);
        };
        $boot();

        $t = microtime(true);
        $this->delete('genres', 'fantasy');
        $delete = microtime(true) - $t;
        $boot();
        self::assertCount(0, $this->directories['shelves']->getIndex()->filterBy(['genres' => 'fantasy']));

        $t = microtime(true);
        $result = $this->trash->restore('genres', $this->entryOf('genres', 'fantasy')['id']);
        $restore = microtime(true) - $t;
        $boot();
        self::assertCount(391, $result['relinked']);
        self::assertCount(391, $this->directories['shelves']->getIndex()->filterBy(['genres' => 'fantasy']));

        fwrite(STDERR, sprintf("\nsingle file: delete: %.2f s, restore: %.2f s\n", $delete, $restore));
    }
}
