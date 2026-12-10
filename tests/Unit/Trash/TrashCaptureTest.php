<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Trash\TrashStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/TrashTestCase.php';

/**
 * What a delete leaves in the trash: single deletes, cascades as one batch with their depths, the references a delete
 * clears recorded on the batch root, cascades into a directory without trash as `lost`, `permanent`, and a delete
 * that can't write its trash copy not happening at all.
 */
#[CoversClass(TrashManager::class)]
#[CoversClass(TrashStore::class)]
class TrashCaptureTest extends TrashTestCase
{
    #[Test]
    public function a_single_delete_leaves_one_entry_with_the_stored_row(): void
    {
        $this->seed();
        $this->delete('genres', 'scifi');

        self::assertNull($this->get('genres', 'scifi'));
        self::assertSame(['genres/scifi'], $this->trashed());
        $entry = $this->entryOf('genres', 'scifi');
        self::assertTrue(TrashStore::isId($entry['id']));
        self::assertTrue(TrashStore::isId($entry['batch']));
        self::assertTrue($entry['root']);
        self::assertSame(0, $entry['depth']);
        self::assertSame(1, $entry['batch_size']);
        self::assertSame('Science Fiction', $entry['label']);
        self::assertSame('tester', $entry['deleted_by']);
        self::assertSame($this->now, $entry['deleted_at']);
        self::assertSame(['title' => 'Science Fiction'], $entry['row']);
        self::assertSame(['type' => 'genres', 'key' => 'scifi', 'label' => 'Science Fiction'], $entry['batch_root']);
        self::assertFalse($entry['media']);
        // The nullified book (dune) is recorded on the root.
        self::assertSame([['type' => 'books', 'key' => 'dune', 'relation' => 'genres', 'removed' => ['scifi']]], $entry['nullified']);
        self::assertSame($entry['id'], $this->trash->entryFor('genres', 'scifi'));
    }

    #[Test]
    public function a_cascade_is_one_batch_with_depths_and_lost_objects_of_directories_without_trash(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');

        self::assertNull($this->get('books', 'hobbit'));
        self::assertNull($this->get('reviews', 'r1'));
        self::assertNull($this->get('notes', 'n1'));
        self::assertSame(['books/hobbit', 'reviews/r1', 'reviews/r2'], $this->trashed());

        $root = $this->entryOf('books', 'hobbit');
        $r1 = $this->entryOf('reviews', 'r1');
        $r2 = $this->entryOf('reviews', 'r2');
        self::assertSame($root['batch'], $r1['batch']);
        self::assertSame($root['batch'], $r2['batch']);
        self::assertTrue($root['root']);
        self::assertFalse($r1['root']);
        self::assertSame([0, 1, 1], [$root['depth'], $r1['depth'], $r2['depth']]);
        self::assertSame([3, 3, 3], [$root['batch_size'], $r1['batch_size'], $r2['batch_size']]);
        self::assertSame(['type' => 'books', 'key' => 'hobbit', 'label' => 'The Hobbit'], $r1['batch_root']);
        // A note has no trash: it is gone for good, and the first entry written says so (core deletes the cascaded
        // objects before the root).
        $holders = array_values(array_filter([$root, $r1, $r2], static fn (array $e): bool => $e['lost'] !== []));
        self::assertCount(1, $holders);
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $holders[0]['lost']);
        self::assertFalse($holders[0]['root']);
        // The database row, whole.
        self::assertSame(['title' => 'Great', 'book' => 'hobbit'], $r1['row']);
        self::assertSame($root['id'], $this->trash->entryFor('books', 'hobbit'));
        self::assertSame(['books' => 1, 'reviews' => 2], [
            'books' => $this->trash->count('books'),
            'reviews' => $this->trash->count('reviews'),
        ]);
    }

    #[Test]
    public function nullified_references_are_recorded_on_the_root_entry(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');

        self::assertSame('', (string)($this->get('books', 'hobbit')?->getNestedProperty('author') ?? ''));
        $entry = $this->entryOf('authors', 'tolkien');
        $nullified = $entry['nullified'];
        usort($nullified, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        self::assertSame([
            ['type' => 'books', 'key' => 'hobbit', 'relation' => 'author', 'removed' => ['tolkien']],
            ['type' => 'books', 'key' => 'lotr', 'relation' => 'author', 'removed' => ['tolkien']],
        ], $nullified);
    }

    #[Test]
    public function the_head_is_the_first_entry_written_when_the_root_has_no_trash(): void
    {
        $this->buildSite(['reviews' => true]);
        $this->seed();
        $this->delete('books', 'hobbit');

        self::assertSame(['reviews/r1', 'reviews/r2'], $this->trashed());
        $heads = array_values(array_filter($this->trash->store()->entries('reviews'), static fn (array $e): bool => $e['lost'] !== []));
        self::assertCount(1, $heads);
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $heads[0]['lost']);
        self::assertFalse($heads[0]['root']);
        // The entry belongs to reviews: the delete of the book has nothing to restore with.
        self::assertNull($this->trash->entryFor('books', 'hobbit'));
    }

    #[Test]
    public function a_cascade_that_stops_half_way_keeps_what_it_recorded(): void
    {
        $this->seed();
        $events = \Grav\Common\Grav::instance()['events'];
        $stop = static function (\RocketTheme\Toolbox\Event\Event $e): void {
            if ($e['object']->getFlexType() === 'reviews' && $e['object']->getKey() === 'r2') {
                throw new \RuntimeException('storage error');
            }
        };
        $events->addListener('onFlexObjectBeforeDelete', $stop, 100);
        try {
            $this->delete('books', 'hobbit');
            self::fail('The delete should have stopped');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('storage error', $e->getMessage());
        } finally {
            $events->removeListener('onFlexObjectBeforeDelete', $stop);
        }

        // The book is still there; the review deleted before the stop is in the trash and carries the batch's record.
        self::assertNotNull($this->get('books', 'hobbit'));
        self::assertSame(['reviews/r1'], $this->trashed());
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $this->entryOf('reviews', 'r1')['lost']);
    }

    #[Test]
    public function permanent_deletes_skip_the_trash(): void
    {
        $this->seed();
        $this->trash->withoutTrash(fn () => $this->delete('books', 'hobbit'));

        self::assertNull($this->get('books', 'hobbit'));
        self::assertNull($this->get('reviews', 'r1'));
        self::assertSame([], $this->trashed());
        self::assertNull($this->trash->entryFor('books', 'hobbit'));

        // And the next delete goes to the trash again.
        $this->delete('genres', 'scifi');
        self::assertSame(['genres/scifi'], $this->trashed());
    }

    #[Test]
    public function directories_without_trash_and_the_built_in_ones_delete_for_good(): void
    {
        $this->seed();
        $this->delete('notes', 'n1');
        self::assertSame([], $this->trashed());

        self::assertSame(['enabled' => false, 'days' => 30], $this->trash->settings($this->directories['notes']));
        foreach (TrashManager::REFUSED_TYPES as $type) {
            $directory = $this->createMock(\Grav\Framework\Flex\FlexDirectory::class);
            $directory->method('getFlexType')->willReturn($type);
            $directory->method('getConfig')->willReturn(true);
            self::assertFalse($this->trash->settings($directory)['enabled'], $type);
        }
    }

    #[Test]
    public function the_settings_take_true_days_and_off(): void
    {
        self::assertSame(['enabled' => true, 'days' => 30], TrashManager::parseSettings(true));
        self::assertSame(['enabled' => true, 'days' => 90], TrashManager::parseSettings(['days' => 90]));
        self::assertSame(['enabled' => true, 'days' => 0], TrashManager::parseSettings(['days' => 0]));
        self::assertNull(TrashManager::parseSettings(false));
        self::assertNull(TrashManager::parseSettings(null));
        self::assertNull(TrashManager::parseSettings(['enabled' => false, 'days' => 5]));
    }

    #[Test]
    public function the_top_level_blueprint_key_turns_trash_on(): void
    {
        $file = self::$root . '/blueprints/memos.yaml';
        file_put_contents($file, "title: Memos\ntype: flex-objects\ntrash: { days: 7 }\nform:\n  fields:\n    title:\n      type: text\n");
        $directory = new \Grav\Framework\Flex\FlexDirectory('memos', $file, ['enabled' => true, 'data' => ['storage' => ['class' => \Grav\Framework\Flex\Storage\FolderStorage::class, 'options' => ['folder' => self::$relative . '/data/memos']]]]);

        self::assertSame(['enabled' => true, 'days' => 7], $this->trash->settings($directory));
    }

    #[Test]
    public function a_delete_whose_trash_copy_cannot_be_written_does_not_happen(): void
    {
        $this->seed();
        mkdir(self::$root . '/trash', 0775, true);
        chmod(self::$root . '/trash', 0555);

        try {
            $this->delete('genres', 'scifi');
            self::fail('The delete went ahead without its trash copy');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not write the trash copy of genres/scifi', $e->getMessage());
        } finally {
            chmod(self::$root . '/trash', 0775);
        }

        self::assertNotNull($this->get('genres', 'scifi'));
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function media_is_copied_to_the_trash_for_folder_and_database_storage(): void
    {
        $this->seed();
        file_put_contents($this->mediaFolder('books', 'hobbit') . '/cover.png', 'png-bytes');
        @mkdir($this->mediaFolder('reviews', 'r1'), 0775, true);
        file_put_contents($this->mediaFolder('reviews', 'r1') . '/photo.jpg', 'jpg-bytes');

        $this->delete('books', 'hobbit');

        $book = $this->entryOf('books', 'hobbit');
        $review = $this->entryOf('reviews', 'r1');
        self::assertTrue($book['media']);
        self::assertTrue($review['media']);
        $store = $this->trash->store();
        // The data file of a folder object is not media.
        self::assertSame(['cover.png'], array_values(array_diff(scandir((string)$store->mediaPath('books', $book['id'])), ['.', '..'])));
        self::assertSame('jpg-bytes', file_get_contents($store->mediaPath('reviews', $review['id']) . '/photo.jpg'));
        self::assertDirectoryDoesNotExist($this->mediaFolder('books', 'hobbit'));
    }

    #[Test]
    public function paths_are_built_only_from_valid_types_and_generated_ids(): void
    {
        $store = $this->trash->store();
        self::assertNull($store->read('books', '../../etc'));
        self::assertNull($store->read('../books', TrashStore::newId()));
        self::assertFalse(TrashStore::isId('6FE29A92-4805-4DD0-86A7-30892B88874A'));
        self::assertFalse(TrashStore::isType('a/b'));
        self::assertFalse(TrashStore::isType('.trash'));
        self::assertSame(0, $store->count('..'));
        self::assertMatchesRegularExpression(TrashStore::ID_PATTERN, TrashStore::newId());
    }
}
