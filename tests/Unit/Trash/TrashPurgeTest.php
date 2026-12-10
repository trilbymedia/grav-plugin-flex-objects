<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Common\Grav;
use Grav\Plugin\FlexObjects\Trash\TrashException;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/TrashTestCase.php';

/**
 * Purging a batch, emptying a type, the retention sweep (batches never split, at most once an hour, days 0 keeps
 * entries) and the daily scheduler job, and pending copies of deletes that never finished.
 */
#[CoversClass(TrashManager::class)]
class TrashPurgeTest extends TrashTestCase
{
    #[Test]
    public function purging_an_entry_purges_its_whole_batch(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->delete('genres', 'scifi');

        $purged = $this->trash->purge('reviews', $this->entryOf('reviews', 'r1')['id']);
        self::assertCount(3, $purged);
        self::assertSame(['genres/scifi'], $this->trashed());
    }

    #[Test]
    public function purging_needs_delete_on_every_type_of_the_batch(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');

        try {
            $this->trash->purge('books', $this->entryOf('books', 'hobbit')['id'], static fn (string $action, string $type): bool => $type !== 'reviews');
            self::fail('Purged without delete on reviews');
        } catch (TrashException $e) {
            self::assertSame(403, $e->getStatus());
            self::assertSame(['reviews'], $e->getDetails()['types']);
        }
        self::assertCount(3, $this->trashed());
    }

    #[Test]
    public function emptying_a_type_keeps_the_other_types_of_its_batches(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->delete('books', 'dune');

        self::assertSame(2, $this->trash->emptyType('books'));
        self::assertSame(['reviews/r1', 'reviews/r2'], $this->trashed());
        // The batch's record of lost objects moved to an entry that is left.
        $lost = array_merge(...array_map(static fn (array $e): array => $e['lost'], $this->trash->store()->entries('reviews')));
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $lost);
    }

    #[Test]
    public function retention_purges_batches_once_their_newest_entry_expires(): void
    {
        $this->buildSite(['authors' => true, 'genres' => ['days' => 10], 'books' => true, 'reviews' => true]);
        $this->seed();
        $this->delete('genres', 'scifi');
        $this->delete('books', 'hobbit');

        // 11 days on: the genre (10 days) is past its time, the book batch (30 days) is not.
        $this->now += 11 * 86400;
        self::assertSame(1, $this->trash->sweep('genres', true));
        self::assertSame(0, $this->trash->sweep('books', true));
        self::assertSame(['books/hobbit', 'reviews/r1', 'reviews/r2'], $this->trashed());

        // A batch never splits: with reviews kept for 30 days, the books entry waits for them.
        $this->buildSite(['authors' => true, 'genres' => true, 'books' => ['days' => 10], 'reviews' => true]);
        self::assertSame(0, $this->trash->sweep('books', true));
        $this->now += 20 * 86400;
        self::assertSame(3, $this->trash->sweep('books', true));
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function the_sweep_runs_at_most_once_an_hour_on_list_and_on_trash_writes(): void
    {
        $this->buildSite(['authors' => true, 'genres' => ['days' => 1], 'books' => true, 'reviews' => true]);
        $this->seed();
        $this->delete('genres', 'scifi');
        $this->now += 2 * 86400;

        // A list runs the sweep: scifi is past its day.
        self::assertSame([], $this->trash->entries('genres'));

        $this->delete('genres', 'children');
        $this->now += 2 * 86400;
        // Swept a minute ago: nothing runs, although children has expired.
        $this->trash->store()->markSwept('genres', $this->now - 60);
        self::assertSame(0, $this->trash->sweep('genres'));
        self::assertSame(['genres/children'], $this->trashed());

        // An hour later a trash write runs it.
        $this->now += 3600;
        $this->delete('genres', 'fantasy');
        self::assertSame(['genres/fantasy'], $this->trashed());
    }

    #[Test]
    public function days_zero_keeps_entries_until_they_are_purged(): void
    {
        $this->buildSite(['authors' => true, 'genres' => ['days' => 0], 'books' => true, 'reviews' => true]);
        $this->seed();
        $this->delete('genres', 'scifi');
        $this->now += 3650 * 86400;

        self::assertSame(0, $this->trash->sweepAll());
        self::assertSame(['genres/scifi'], $this->trashed());
    }

    #[Test]
    public function the_scheduler_job_sweeps_every_type(): void
    {
        $this->seed();
        $this->delete('genres', 'scifi');
        $this->delete('books', 'hobbit');
        $this->now += 31 * 86400;

        $grav = Grav::instance();
        unset($grav['flex_trash']);
        $trash = $this->trash;
        $grav['flex_trash'] = static fn () => $trash;

        self::assertSame(4, TrashManager::scheduledSweep());
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function a_pending_copy_left_by_a_failed_delete_is_dropped_when_the_object_is_still_there(): void
    {
        $this->seed();
        $genre = $this->get('genres', 'scifi');
        // The copy is written, then the delete fails before the object goes.
        $this->trash->onBeforeDelete($genre);
        self::assertCount(1, $this->trash->store()->pending('genres'));
        self::assertSame([], $this->trashed());

        $this->now += 2 * 3600;
        foreach (array_keys($this->trash->store()->pending('genres')) as $id) {
            touch(self::$root . "/trash/genres/.pending-{$id}", $this->now - 2 * 3600);
        }
        $this->trash->sweep('genres', true);
        self::assertSame([], $this->trash->store()->pending('genres'));
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function a_pending_copy_of_an_object_that_is_gone_becomes_an_entry(): void
    {
        $this->seed();
        $genre = $this->get('genres', 'scifi');
        $this->trash->onBeforeDelete($genre);
        // The object went, but the request died before its after-delete event.
        $this->trash->withoutTrash(static fn () => $genre->delete());

        $this->now += 2 * 3600;
        foreach (array_keys($this->trash->store()->pending('genres')) as $id) {
            touch(self::$root . "/trash/genres/.pending-{$id}", $this->now - 2 * 3600);
        }
        $this->trash->sweep('genres', true);
        self::assertSame(['genres/scifi'], $this->trashed());
    }
}
