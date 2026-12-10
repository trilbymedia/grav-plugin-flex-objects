<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Plugin\FlexObjects\Trash\TrashException;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/TrashTestCase.php';

/**
 * Restoring: a whole batch parents first, one entry, the dangling refusal, conflicts, re-links (single, multiple,
 * changed, missing), permissions per type, and media back in place on folder and database storage.
 */
#[CoversClass(TrashManager::class)]
class TrashRestoreTest extends TrashTestCase
{
    #[Test]
    public function a_batch_comes_back_whole_with_its_media_and_leaves_the_trash(): void
    {
        $this->seed();
        file_put_contents($this->mediaFolder('books', 'hobbit') . '/cover.png', 'png-bytes');
        @mkdir($this->mediaFolder('reviews', 'r1'), 0775, true);
        file_put_contents($this->mediaFolder('reviews', 'r1') . '/photo.jpg', 'jpg-bytes');
        $before = $this->get('books', 'hobbit')?->jsonSerialize();
        $this->delete('books', 'hobbit');

        // Restoring from any entry of the batch restores the batch.
        $review = $this->entryOf('reviews', 'r2');
        $result = $this->trash->restore('reviews', $review['id']);

        self::assertSame([['type' => 'books', 'key' => 'hobbit'], ['type' => 'reviews', 'key' => 'r1'], ['type' => 'reviews', 'key' => 'r2']], $this->sorted($result['restored']));
        self::assertSame(['type' => 'books', 'key' => 'hobbit'], $result['restored'][0], 'The root comes back first');
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $result['lost']);
        self::assertSame([], $result['dangling']);
        self::assertSame([], $this->trashed());

        self::assertSame($before, $this->get('books', 'hobbit')?->jsonSerialize());
        self::assertSame('hobbit', $this->get('reviews', 'r1')?->getNestedProperty('book'));
        self::assertSame('png-bytes', file_get_contents($this->mediaFolder('books', 'hobbit') . '/cover.png'));
        self::assertSame('jpg-bytes', file_get_contents($this->mediaFolder('reviews', 'r1') . '/photo.jpg'));
        // The note had no trash.
        self::assertNull($this->get('notes', 'n1'));
    }

    #[Test]
    public function an_entry_alone_is_refused_while_the_object_it_cascades_from_is_gone(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $review = $this->entryOf('reviews', 'r1');

        try {
            $this->trash->restore('reviews', $review['id'], 'entry');
            self::fail('A review came back without its book');
        } catch (TrashException $e) {
            self::assertSame(409, $e->getStatus());
            self::assertSame('flex_trash_dangling', $e->getErrorCode());
            self::assertSame([['type' => 'books', 'key' => 'hobbit', 'relation' => 'book']], $e->getDetails()['missing']);
        }
        self::assertNull($this->get('reviews', 'r1'));

        // The book on its own is fine, and then so is the review; the other review stays in the trash.
        $result = $this->trash->restore('books', $this->entryOf('books', 'hobbit')['id'], 'entry');
        self::assertSame([['type' => 'books', 'key' => 'hobbit']], $result['restored']);
        $result = $this->trash->restore('reviews', $review['id'], 'entry');
        self::assertSame([['type' => 'reviews', 'key' => 'r1']], $result['restored']);
        self::assertSame(['reviews/r2'], $this->trashed());
        // What the batch recorded moves to the entry that is left.
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $this->entryOf('reviews', 'r2')['lost']);
    }

    #[Test]
    public function nothing_is_restored_over_a_live_object(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->put('reviews', 'r2', ['title' => 'Someone else', 'book' => 'dune']);

        try {
            $this->trash->restore('books', $this->entryOf('books', 'hobbit')['id']);
            self::fail('Restored over a live object');
        } catch (TrashException $e) {
            self::assertSame(409, $e->getStatus());
            self::assertSame('flex_trash_conflict', $e->getErrorCode());
            self::assertSame([['type' => 'reviews', 'key' => 'r2', 'label' => 'Long']], $e->getDetails()['conflicts']);
        }
        self::assertNull($this->get('books', 'hobbit'));
        self::assertNull($this->get('reviews', 'r1'));
        self::assertSame(['books/hobbit', 'reviews/r1', 'reviews/r2'], $this->trashed());
    }

    #[Test]
    public function cleared_references_are_relinked_single_and_multiple(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $this->delete('genres', 'fantasy');
        self::assertNull($this->get('books', 'hobbit')?->getNestedProperty('author'));
        self::assertSame(['children'], $this->get('books', 'hobbit')?->getNestedProperty('genres'));

        $result = $this->trash->restore('authors', $this->entryOf('authors', 'tolkien')['id']);
        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'relation' => 'author'], ['type' => 'books', 'key' => 'lotr', 'relation' => 'author']], $this->sorted($result['relinked']));
        self::assertSame('tolkien', $this->get('books', 'hobbit')?->getNestedProperty('author'));
        self::assertSame('tolkien', $this->get('books', 'lotr')?->getNestedProperty('author'));

        $result = $this->trash->restore('genres', $this->entryOf('genres', 'fantasy')['id']);
        self::assertCount(2, $result['relinked']);
        self::assertSame(['children', 'fantasy'], $this->get('books', 'hobbit')?->getNestedProperty('genres'));
        self::assertSame(['fantasy'], $this->get('books', 'lotr')?->getNestedProperty('genres'));
    }

    #[Test]
    public function a_changed_single_relation_and_a_missing_referrer_are_skipped(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        // hobbit gets another author meanwhile; lotr is deleted for good.
        $hobbit = $this->get('books', 'hobbit');
        $hobbit->setNestedProperty('author', 'herbert');
        $hobbit->save();
        $this->trash->withoutTrash(fn () => $this->delete('books', 'lotr'));

        $result = $this->trash->restore('authors', $this->entryOf('authors', 'tolkien')['id']);
        self::assertSame([], $result['relinked']);
        self::assertSame([
            ['type' => 'books', 'key' => 'hobbit', 'relation' => 'author', 'reason' => 'changed'],
            ['type' => 'books', 'key' => 'lotr', 'relation' => 'author', 'reason' => 'missing'],
        ], $this->sorted($result['skipped']));
        self::assertSame('herbert', $this->get('books', 'hobbit')?->getNestedProperty('author'));
        self::assertNotNull($this->get('authors', 'tolkien'));
    }

    #[Test]
    public function restoring_needs_create_on_every_type_and_relinks_need_update(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $entry = $this->entryOf('books', 'hobbit');

        $noReviews = static fn (string $action, string $type): bool => !($action === 'create' && $type === 'reviews');
        try {
            $this->trash->restore('books', $entry['id'], 'batch', $noReviews);
            self::fail('Restored without create on reviews');
        } catch (TrashException $e) {
            self::assertSame(403, $e->getStatus());
            self::assertSame('flex_trash_forbidden', $e->getErrorCode());
            self::assertSame(['reviews'], $e->getDetails()['types']);
        }
        self::assertNull($this->get('books', 'hobbit'));
        // On its own the book needs create on books only.
        $result = $this->trash->restore('books', $entry['id'], 'entry', $noReviews);
        self::assertSame([['type' => 'books', 'key' => 'hobbit']], $result['restored']);

        // A re-link the caller may not write is skipped, not an error.
        $this->delete('authors', 'herbert');
        $noBookUpdates = static fn (string $action, string $type): bool => !($action === 'update' && $type === 'books');
        $result = $this->trash->restore('authors', $this->entryOf('authors', 'herbert')['id'], 'batch', $noBookUpdates);
        self::assertSame([['type' => 'authors', 'key' => 'herbert']], $result['restored']);
        self::assertSame([['type' => 'books', 'key' => 'dune', 'relation' => 'author', 'reason' => 'forbidden']], $result['skipped']);
        self::assertNull($this->get('books', 'dune')?->getNestedProperty('author'));
    }

    #[Test]
    public function restored_relations_to_objects_that_are_gone_are_reported_as_dangling(): void
    {
        $this->seed();
        $this->delete('books', 'dune');
        $this->trash->withoutTrash(fn () => $this->delete('authors', 'herbert'));

        $result = $this->trash->restore('books', $this->entryOf('books', 'dune')['id']);
        self::assertSame([['type' => 'books', 'key' => 'dune']], $result['restored']);
        self::assertSame([['type' => 'books', 'key' => 'dune', 'relation' => 'author', 'keys' => ['herbert']]], $result['dangling']);
        self::assertSame('herbert', $this->get('books', 'dune')?->getNestedProperty('author'));
    }

    #[Test]
    public function an_unknown_entry_is_not_found(): void
    {
        try {
            $this->trash->restore('books', '6fe29a92-4805-4dd0-86a7-30892b88874a');
            self::fail('Restored nothing');
        } catch (TrashException $e) {
            self::assertSame(404, $e->getStatus());
        }
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     */
    private function sorted(array $list): array
    {
        usort($list, static fn (array $a, array $b): int => [$a['type'], $a['key']] <=> [$b['type'], $b['key']]);

        return $list;
    }
}
