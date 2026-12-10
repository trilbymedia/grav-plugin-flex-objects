<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RelationFixture.php';

/**
 * Filters and sorting on index fields read the index, not the objects, and give the rows the scan gives.
 * GET /flex-objects/{type}/{key}/related/{name} lists either direction of a relation as the related directory's list.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerRelatedListTest extends TestCase
{
    use RelationFixture;

    protected function setUp(): void
    {
        $this->buildSite();
        for ($i = 1; $i <= 40; $i++) {
            $this->site['books']['rows'][sprintf('b%02d', $i)] = [
                'title' => "Book {$i}",
                'author' => ['tolkien', 'herbert', 'le-guin', 'gone'][$i % 4],
                'genres' => $i % 3 === 0 ? ['fantasy', 'crime'] : ($i % 3 === 1 ? ['scifi'] : []),
                'year' => 1900 + ($i * 7) % 50,
                'notes' => $i % 5 === 0 ? 'x' : 'y',
            ];
        }
        $this->boot();
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private function keys(array $query): array
    {
        [, $body] = $this->call('index', ['type' => 'books'], $query + ['per_page' => 100]);

        return array_column($body['data'], 'key');
    }

    #[Test]
    public function index_filters_and_sort_give_the_rows_of_the_scan_and_load_only_the_page(): void
    {
        $queries = [
            ['filters' => ['author' => 'tolkien']],
            ['filters' => ['author' => ['in' => 'herbert,le-guin']], 'sort' => 'year', 'order' => 'desc'],
            ['filters' => ['genres' => 'fantasy'], 'sort' => 'year'],
            ['filters' => ['genres' => ['in' => 'crime,scifi'], 'year' => ['from' => '1920', 'to' => '1940']]],
            ['filters' => ['author' => 'tolkien', 'notes' => 'x'], 'sort' => 'author'],
            ['sort' => 'year', 'order' => 'desc'],
        ];

        $indexed = [];
        foreach ($queries as $i => $query) {
            $indexed[$i] = $this->keys($query);
        }

        // The same directory without index fields: every filter and sort reads the objects.
        $this->site['books']['index'] = [];
        $this->boot();
        foreach ($queries as $i => $query) {
            self::assertSame($this->keys($query), $indexed[$i], json_encode($query));
            self::assertNotSame([], $indexed[$i], json_encode($query));
        }

        // With index-backed filters and sort, only the page is loaded.
        $this->site['books']['index'] = ['author', 'genres', 'editor', 'year'];
        $this->boot();
        $this->loads = [];
        [, $body] = $this->call('index', ['type' => 'books'], ['filters' => ['author' => ['in' => 'herbert,tolkien']], 'sort' => 'year', 'per_page' => 3, 'page' => 2]);
        self::assertSame(23, $body['meta']['pagination']['total']);
        self::assertCount(3, $body['data']);
        self::assertSame(3, $this->loads['books']);
    }

    #[Test]
    public function a_multiple_relation_does_not_sort_and_a_single_one_sorts_by_key(): void
    {
        // Refused: the rows come in the directory's own order.
        self::assertSame($this->keys([]), $this->keys(['sort' => 'genres', 'order' => 'desc']));

        [, $body] = $this->call('index', ['type' => 'books'], ['sort' => 'author', 'per_page' => 100]);
        $authors = array_map(static fn (array $row) => (string) ($row['author'] ?? ''), $body['data']);
        self::assertSame('anon', $body['data'][0]['key'], 'No author first.');
        $sorted = $authors;
        sort($sorted);
        self::assertSame($sorted, $authors);
        self::assertSame('tolkien', end($authors));
    }

    #[Test]
    public function the_forward_list_keeps_the_stored_order_and_skips_missing_keys(): void
    {
        $this->site['books']['rows']['hobbit']['genres'] = ['scifi', 'gone', 'fantasy', 'crime'];

        [$status, $body] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'genres']);
        self::assertSame(200, $status);
        self::assertSame(['scifi', 'fantasy', 'crime'], array_column($body['data'], 'key'));
        self::assertSame('Science Fiction', $body['data'][0]['__label']);
        self::assertSame(['name' => 'genres', 'direction' => 'forward', 'type' => 'genres', 'field' => 'genres', 'multiple' => true], $body['meta']['related']);
        self::assertSame(3, $body['meta']['pagination']['total']);

        // Sorting, filters and pages work as on the genres list.
        [, $body] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'genres'], ['sort' => 'title', 'per_page' => 2, 'page' => 2]);
        self::assertSame(['scifi'], array_column($body['data'], 'key'));
        [, $body] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'genres'], ['filters' => ['title' => ['contains' => 'i']]]);
        self::assertSame(['scifi', 'crime'], array_column($body['data'], 'key'));

        // A single relation, and one without a value: never the whole target list.
        [, $body] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'author']);
        self::assertSame(['tolkien'], array_column($body['data'], 'key'));
        [, $body] = $this->call('related', ['type' => 'books', 'key' => 'anon', 'name' => 'author'], ['keys' => 'tolkien,herbert']);
        self::assertSame([], $body['data']);
    }

    #[Test]
    public function the_inverse_list_is_the_source_list_filtered_by_the_key(): void
    {
        [, $body] = $this->call('related', ['type' => 'authors', 'key' => 'tolkien', 'name' => 'books'], ['sort' => 'year', 'per_page' => 100]);
        $keys = array_column($body['data'], 'key');
        self::assertSame(['name' => 'books', 'direction' => 'inverse', 'type' => 'books', 'field' => 'author', 'multiple' => false], $body['meta']['related']);
        self::assertContains('hobbit', $keys);
        self::assertContains('lotr', $keys);
        self::assertSame(12, count($keys));
        self::assertSame(['key' => 'tolkien', 'label' => 'J.R.R. Tolkien'], $body['data'][0]['__related']['author']);

        // The request's own filter on that field can not widen it.
        [, $body] = $this->call('related', ['type' => 'authors', 'key' => 'tolkien', 'name' => 'books'], ['filters' => ['author' => 'herbert'], 'per_page' => 100]);
        self::assertSame(12, count($body['data']));

        // A multiple relation matches on any of its keys.
        [, $body] = $this->call('related', ['type' => 'genres', 'key' => 'crime', 'name' => 'books'], ['per_page' => 100]);
        self::assertSame(13, $body['meta']['pagination']['total']);
    }

    #[Test]
    public function unknown_keys_names_and_hidden_relations_are_404s_naming_the_relations(): void
    {
        foreach ([['authors', 'nobody', 'books'], ['authors', 'tolkien', 'editors'], ['authors', 'tolkien', 'books.editor'], ['books', 'hobbit', 'reviewz']] as [$type, $key, $name]) {
            try {
                $this->call('related', ['type' => $type, 'key' => $key, 'name' => $name]);
                self::fail("{$type}/{$key}/related/{$name} is no relation.");
            } catch (NotFoundException $e) {
                if ($key !== 'nobody') {
                    self::assertStringContainsString('Relations: ', $e->getMessage());
                }
            }
        }

        try {
            $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'bogus']);
        } catch (NotFoundException $e) {
            self::assertStringContainsString('Relations: author, genres, editor, reviews.', $e->getMessage());
        }
    }

    #[Test]
    public function the_related_list_needs_the_same_permissions_as_the_lists_it_reads(): void
    {
        // Without list on the object's own directory, even an existing key is a 404.
        $this->caller('flex.authors.list', 'flex.authors.read');
        try {
            $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'author']);
            self::fail('No list on books.');
        } catch (NotFoundException $e) {
            self::assertStringContainsString("'hobbit' not found", $e->getMessage());
        }

        // Forward: list on the target. Without it the name is unknown, never a 403 naming the target's permission,
        // and the 404 lists only the relations the caller may follow (none here: reviews needs list on reviews).
        $this->caller('flex.books.list', 'flex.books.read');
        $message = $this->expectNotFound(fn () => $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'author']));
        self::assertStringEndsWith('Relations: none.', $message);
        self::assertStringNotContainsString('flex.authors', $message);

        // Forward: a field outside the list columns needs read on the object's directory.
        $this->caller('flex.books.list', 'flex.authors.list');
        [$status] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'author']);
        self::assertSame(200, $status);
        $this->expectNotFound(fn () => $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'editor']));

        // Inverse: list on the source. A hidden inverse is neither answered nor named.
        $this->caller('flex.books.list', 'flex.books.read', 'flex.authors.list');
        $message = $this->expectNotFound(fn () => $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'reviews']));
        self::assertStringEndsWith('Relations: author, editor.', $message);
        $message = $this->expectNotFound(fn () => $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'bogus']));
        self::assertStringNotContainsString('reviews', $message);

        // Inverse: and a field the caller may filter the source by.
        $this->site['reviews']['config']['admin.list.fields'] = ['title' => null];
        $this->caller('flex.books.list', 'flex.reviews.list');
        $this->boot();
        $this->expectNotFound(fn () => $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'reviews']));
        $this->caller('flex.books.list', 'flex.reviews.list', 'flex.reviews.read');
        [, $body] = $this->call('related', ['type' => 'books', 'key' => 'hobbit', 'name' => 'reviews']);
        self::assertSame(['r1'], array_column($body['data'], 'key'));
    }

    private function expectNotFound(callable $call): string
    {
        try {
            $call();
            self::fail('Expected a 404.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->getStatusCode());

            return $e->getMessage();
        }
    }
}
