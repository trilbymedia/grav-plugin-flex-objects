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
    public function the_relinks_of_a_directory_are_saved_together_and_each_object_fires_its_save_events(): void
    {
        $this->seed();
        $this->delete('genres', 'fantasy');
        $entry = $this->entryOf('genres', 'fantasy');

        $events = \Grav\Common\Grav::instance()['events'];
        $seen = [];
        $listener = static function (\RocketTheme\Toolbox\Event\Event $e, string $name) use (&$seen): void {
            $seen[] = $name . ' ' . $e['object']->getFlexType() . '/' . $e['object']->getKey();
        };
        $events->addListener('onFlexObjectBeforeSave', $listener);
        $events->addListener('onFlexObjectAfterSave', $listener);
        try {
            $result = $this->trash->restore('genres', $entry['id']);
        } finally {
            $events->removeListener('onFlexObjectBeforeSave', $listener);
            $events->removeListener('onFlexObjectAfterSave', $listener);
        }

        self::assertCount(2, $result['relinked']);
        // The genre comes back with its own save; both books get their events around one write.
        $books = array_values(array_filter($seen, static fn (string $s): bool => str_contains($s, ' books/')));
        self::assertSame(['onFlexObjectBeforeSave', 'onFlexObjectBeforeSave', 'onFlexObjectAfterSave', 'onFlexObjectAfterSave'], array_map(static fn (string $s): string => explode(' ', $s)[0], $books));
        self::assertEqualsCanonicalizing(['books/hobbit', 'books/lotr'], array_map(static fn (string $s): string => explode(' ', $s)[1], array_slice($books, 0, 2)));
        self::assertSame(['children', 'fantasy'], $this->get('books', 'hobbit')?->getNestedProperty('genres'));
        self::assertSame(['fantasy'], $this->get('books', 'lotr')?->getNestedProperty('genres'));
    }

    #[Test]
    public function a_restored_object_gets_back_the_bytes_its_file_had(): void
    {
        $this->seed();
        // Pretty-printed JSON in its own key order, as another tool or a person wrote it.
        $file = self::$root . '/data/books/hobbit/item.json';
        $json = "{\n    \"title\":   \"The Hobbit\",\n    \"genres\": [\"fantasy\", \"children\"],\n    \"author\": \"tolkien\"\n}\n";
        file_put_contents($file, $json);
        $this->directories['books']->clearCache();

        // YAML with quoting, a comment and a key order the formatter would not write.
        $blueprint = self::$root . '/blueprints/poems.yaml';
        file_put_contents($blueprint, "title: Poems\ntype: flex-objects\nform:\n  fields:\n    title:\n      type: text\n    lines:\n      type: text\n");
        $this->directories['poems'] = new \Grav\Framework\Flex\FlexDirectory('poems', $blueprint, ['enabled' => true, 'trash' => true, 'data' => ['storage' => [
            'class' => \Grav\Framework\Flex\Storage\FolderStorage::class,
            'options' => ['folder' => self::$relative . '/data/poems', 'formatter' => ['class' => \Grav\Framework\File\Formatter\YamlFormatter::class]],
        ]]]);
        \Grav\Common\Grav::instance()['flex']->addDirectory($this->directories['poems']);
        $yamlFile = self::$root . '/data/poems/ode/item.yaml';
        mkdir(dirname($yamlFile), 0775, true);
        $yaml = "# kept by hand\nlines: '3'\ntitle: \"Ode\"\n";
        file_put_contents($yamlFile, $yaml);
        self::assertSame('Ode', $this->get('poems', 'ode')?->getProperty('title'));

        $this->delete('books', 'hobbit');
        $this->delete('poems', 'ode');
        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist($yamlFile);

        $this->trash->restore('books', $this->entryOf('books', 'hobbit')['id']);
        $this->trash->restore('poems', $this->entryOf('poems', 'ode')['id']);

        self::assertSame($json, file_get_contents($file));
        self::assertSame($yaml, file_get_contents($yamlFile));
        // The index and the objects read the same data.
        $this->directories['books']->clearCache();
        self::assertSame(['fantasy', 'children'], $this->get('books', 'hobbit')?->getNestedProperty('genres'));
        self::assertSame('3', $this->get('poems', 'ode')?->getProperty('lines'));
        self::assertSame(['hobbit'], $this->directories['books']->getIndex()->filterBy(['author' => 'tolkien', 'genres' => 'children'])->getKeys());
    }

    #[Test]
    public function a_restore_keeps_what_a_save_listener_wrote_instead_of_the_old_bytes(): void
    {
        $this->seed();
        $file = self::$root . '/data/books/hobbit/item.json';
        file_put_contents($file, "{\n    \"title\":   \"The Hobbit\",\n    \"author\": \"tolkien\"\n}\n");
        $this->directories['books']->clearCache();
        $this->delete('books', 'hobbit');

        $events = \Grav\Common\Grav::instance()['events'];
        $stamp = static function (\RocketTheme\Toolbox\Event\Event $e): void {
            if ($e['object']->getFlexType() === 'books') {
                $e['object']->setNestedProperty('restored_by', 'listener');
            }
        };
        $events->addListener('onFlexObjectBeforeSave', $stamp);
        try {
            $this->trash->restore('books', $this->entryOf('books', 'hobbit')['id']);
        } finally {
            $events->removeListener('onFlexObjectBeforeSave', $stamp);
        }

        $stored = json_decode((string) file_get_contents($file), true);
        self::assertSame('listener', $stored['restored_by']);
        self::assertSame('The Hobbit', $stored['title']);
        $this->directories['books']->clearCache();
        self::assertSame('listener', $this->get('books', 'hobbit')?->getNestedProperty('restored_by'));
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
    public function media_that_cant_be_copied_back_keeps_the_entry_until_a_second_restore_finishes(): void
    {
        $this->seed();
        file_put_contents($this->mediaFolder('books', 'hobbit') . '/cover.png', 'png-bytes');
        $this->delete('books', 'hobbit');
        $entry = $this->entryOf('books', 'hobbit');
        $copy = (string) $this->trash->store()->mediaPath('books', $entry['id']) . '/cover.png';
        chmod($copy, 0);

        try {
            $result = $this->trash->restore('books', $entry['id']);
        } finally {
            chmod($copy, 0644);
        }

        // Everything is back but the book's media, whose copy stays in the trash with its entry.
        self::assertSame(3, count($result['restored']));
        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'part' => 'media']], array_map(static fn (array $f): array => array_intersect_key($f, ['type' => 1, 'key' => 1, 'part' => 1]), $result['failed']));
        self::assertNotNull($this->get('books', 'hobbit'));
        self::assertSame(['books/hobbit'], $this->trashed());
        self::assertFileExists($copy);
        self::assertFileDoesNotExist($this->mediaFolder('books', 'hobbit') . '/cover.png');

        // Again: the book is its own, not a conflict, and only the media is copied.
        $again = $this->trash->restore('books', $entry['id']);
        self::assertSame([], $again['failed']);
        self::assertSame([], $this->trashed());
        self::assertSame('png-bytes', file_get_contents($this->mediaFolder('books', 'hobbit') . '/cover.png'));
    }

    #[Test]
    public function a_relink_that_cant_be_saved_stays_in_the_trash_until_a_second_restore_finishes(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $entry = $this->entryOf('authors', 'tolkien');
        // The order the batch saves them in: the refused lotr first, so hobbit is one the batch never reached.
        self::assertSame(['hobbit', 'lotr'], array_column($entry['nullified'], 'key'));
        $entry['nullified'] = array_reverse($entry['nullified']);
        $this->trash->store()->update($entry);

        $stop = static function (\RocketTheme\Toolbox\Event\Event $e): void {
            if ($e['object']->getFlexType() === 'books' && $e['object']->getKey() === 'lotr') {
                throw new \RuntimeException('locked');
            }
        };
        [$result, $seen] = $this->restoreWatching('authors', $entry['id'], ['onFlexObjectBeforeSave' => $stop]);

        self::assertSame([['type' => 'authors', 'key' => 'tolkien']], $result['restored']);
        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'relation' => 'author']], $result['relinked']);
        self::assertSame(['books', 'lotr', 'relink', 'author'], [$result['failed'][0]['type'], $result['failed'][0]['key'], $result['failed'][0]['part'], $result['failed'][0]['relation']]);
        self::assertSame(['onFlexObjectBeforeSave books/lotr', 'onFlexObjectBeforeSave books/hobbit', 'onFlexObjectAfterSave books/hobbit'], $this->bookEvents($seen), 'No save runs twice');
        self::assertSame(['authors/tolkien'], $this->trashed(), 'The entry stays with the re-link it still owes');
        self::assertSame(['lotr'], array_column($this->entryOf('authors', 'tolkien')['nullified'], 'key'));

        $again = $this->trash->restore('authors', $entry['id']);
        self::assertSame([], $again['failed']);
        self::assertSame([['type' => 'books', 'key' => 'lotr', 'relation' => 'author']], $again['relinked']);
        self::assertSame('tolkien', $this->get('books', 'lotr')?->getNestedProperty('author'));
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function an_object_whose_save_already_ran_in_a_failed_batch_is_not_saved_again(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $entry = $this->entryOf('authors', 'tolkien');

        // lotr is refused after hobbit's save events ran: hobbit is not stored, and not saved a second time either.
        $stop = static function (\RocketTheme\Toolbox\Event\Event $e): void {
            if ($e['object']->getFlexType() === 'books' && $e['object']->getKey() === 'lotr') {
                throw new \RuntimeException('locked');
            }
        };
        [$result, $seen] = $this->restoreWatching('authors', $entry['id'], ['onFlexObjectBeforeSave' => $stop]);

        self::assertSame([], $result['relinked']);
        self::assertEqualsCanonicalizing(['hobbit', 'lotr'], array_column($result['failed'], 'key'));
        self::assertSame(['onFlexObjectBeforeSave books/hobbit', 'onFlexObjectBeforeSave books/lotr'], $this->bookEvents($seen));
        self::assertNull($this->get('books', 'hobbit')?->getNestedProperty('author'));

        $again = $this->trash->restore('authors', $entry['id']);
        self::assertSame([], $again['failed']);
        self::assertCount(2, $again['relinked']);
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function objects_stored_before_a_batch_failed_are_not_written_again(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $entry = $this->entryOf('authors', 'tolkien');

        // Every object is stored, then an after-save listener fails on hobbit: nothing is saved a second time.
        $fail = static function (\RocketTheme\Toolbox\Event\Event $e): void {
            if ($e['object']->getFlexType() === 'books' && $e['object']->getKey() === 'hobbit') {
                throw new \RuntimeException('mail server down');
            }
        };
        [$result, $seen] = $this->restoreWatching('authors', $entry['id'], ['onFlexObjectAfterSave' => $fail]);

        self::assertSame([], $result['failed']);
        self::assertEqualsCanonicalizing(['hobbit', 'lotr'], array_column($result['relinked'], 'key'));
        $events = $this->bookEvents($seen);
        self::assertSame(1, count(array_keys($events, 'onFlexObjectBeforeSave books/hobbit', true)));
        self::assertSame(1, count(array_keys($events, 'onFlexObjectBeforeSave books/lotr', true)));
        self::assertSame('tolkien', $this->get('books', 'hobbit')?->getNestedProperty('author'));
        self::assertSame('tolkien', $this->get('books', 'lotr')?->getNestedProperty('author'));
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function a_write_that_fails_part_way_keeps_the_relinks_already_stored(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $entry = $this->entryOf('authors', 'tolkien');
        $folder = self::$root . '/data/books/lotr';
        chmod($folder, 0555);
        try {
            [$result, $seen] = $this->restoreWatching('authors', $entry['id'], []);
        } finally {
            chmod($folder, 0775);
        }

        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'relation' => 'author']], $result['relinked']);
        self::assertSame(['lotr'], array_column($result['failed'], 'key'));
        self::assertSame(['onFlexObjectBeforeSave books/hobbit', 'onFlexObjectBeforeSave books/lotr'], $this->bookEvents($seen));
        $this->directories['books']->clearCache();
        self::assertSame('tolkien', $this->get('books', 'hobbit')?->getNestedProperty('author'));
        self::assertSame(['hobbit'], $this->directories['books']->getIndex()->filterBy(['author' => 'tolkien'])->getKeys());

        $again = $this->trash->restore('authors', $entry['id']);
        self::assertSame([['type' => 'books', 'key' => 'lotr', 'relation' => 'author']], $again['relinked']);
        self::assertSame([], $this->trashed());
    }

    /**
     * Restore with extra save listeners, and every save event of the restore.
     *
     * @param array<string, callable> $listeners
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function restoreWatching(string $type, string $id, array $listeners): array
    {
        $events = \Grav\Common\Grav::instance()['events'];
        $seen = [];
        $watch = static function (\RocketTheme\Toolbox\Event\Event $e, string $name) use (&$seen): void {
            $seen[] = $name . ' ' . $e['object']->getFlexType() . '/' . $e['object']->getKey();
        };
        $all = ['onFlexObjectBeforeSave' => [$watch], 'onFlexObjectAfterSave' => [$watch]];
        foreach ($listeners as $name => $listener) {
            $all[$name][] = $listener;
        }
        foreach ($all as $name => $list) {
            foreach ($list as $listener) {
                $events->addListener($name, $listener, $listener === $watch ? 1000 : 100);
            }
        }
        try {
            $result = $this->trash->restore($type, $id);
        } finally {
            foreach ($all as $name => $list) {
                foreach ($list as $listener) {
                    $events->removeListener($name, $listener);
                }
            }
        }

        return [$result, $seen];
    }

    /**
     * @param list<string> $seen
     * @return list<string>
     */
    private function bookEvents(array $seen): array
    {
        return array_values(array_filter($seen, static fn (string $s): bool => str_contains($s, ' books/')));
    }

    #[Test]
    public function a_conflict_names_the_object_with_the_label_the_caller_passes(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $entry = $this->entryOf('authors', 'tolkien');
        $this->put('authors', 'tolkien', ['name' => 'Someone else']);

        try {
            $this->trash->restore('authors', $entry['id'], 'batch', null, static fn (array $item): string => 'seen:' . $item['key']);
            self::fail('Restored over a live object');
        } catch (TrashException $e) {
            self::assertSame('seen:tolkien', $e->getDetails()['conflicts'][0]['label']);
            self::assertStringContainsString('seen:tolkien', $e->getMessage());
        }
    }

    #[Test]
    public function a_relink_names_the_field_it_writes_for_the_permission_check(): void
    {
        $this->seed();
        $this->delete('authors', 'herbert');
        $seen = [];
        $may = static function (string $action, string $type, ?string $field = null) use (&$seen): bool {
            $seen[] = [$action, $type, $field];

            return $field !== 'author';
        };

        $result = $this->trash->restore('authors', $this->entryOf('authors', 'herbert')['id'], 'batch', $may);

        self::assertContains(['update', 'books', 'author'], $seen);
        self::assertSame([['type' => 'books', 'key' => 'dune', 'relation' => 'author', 'reason' => 'forbidden']], $result['skipped']);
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
