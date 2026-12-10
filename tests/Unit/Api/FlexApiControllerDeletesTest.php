<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RelationFixture.php';

/**
 * Deletes check the relation plan first: blocked and too large deletes are 409s, deletes that write to directories
 * the caller may not change are 403s, and nothing is written. GET .../references says what a delete would change.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerDeletesTest extends TestCase
{
    use RelationFixture;

    protected function setUp(): void
    {
        $this->buildSite();
        for ($i = 1; $i <= 12; $i++) {
            $this->site['books']['rows'][sprintf('t%02d', $i)] = ['title' => "Tolkien {$i}", 'author' => 'tolkien', 'year' => 1900 + $i];
        }
        $this->site['books']['fields']['genres']['label'] = 'Genres';
        $this->boot();
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: \Psr\Http\Message\ResponseInterface}
     */
    private function delete(string $type, string $key): array
    {
        return $this->call('delete', ['type' => $type, 'key' => $key]);
    }

    #[Test]
    public function a_blocked_delete_is_a_409_naming_what_points_at_it_and_writes_nothing(): void
    {
        [$status, $body, $response] = $this->delete('authors', 'tolkien');

        self::assertSame(409, $status);
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('flex_restricted', $body['code']);
        self::assertSame('Conflict', $body['title']);
        self::assertSame("J.R.R. Tolkien can't be deleted while other items point to it.", $body['detail']);
        self::assertCount(1, $body['blockers']);
        $blocker = $body['blockers'][0];
        self::assertSame(['relation' => 'books', 'type' => 'books', 'field' => 'author', 'title' => 'Books', 'count' => 14], array_diff_key($blocker, ['items' => 1]));
        self::assertCount(10, $blocker['items']);
        self::assertSame(['key' => 'hobbit', 'label' => 'The Hobbit'], $blocker['items'][0]);
        self::assertSame([], $this->writes);
    }

    #[Test]
    public function blockers_list_objects_only_from_directories_the_caller_may_list_and_filter_by_the_field(): void
    {
        $this->caller('flex.authors.delete');
        [, $body] = $this->delete('authors', 'tolkien');
        self::assertSame(14, $body['blockers'][0]['count']);
        self::assertSame([], $body['blockers'][0]['items']);

        // Listed, but the field is neither a list column nor readable: its values can't be filtered, so no items.
        $this->site['books']['config']['admin.list.fields'] = ['title' => null];
        $this->boot();
        $this->caller('flex.authors.delete', 'flex.books.list');
        [, $body] = $this->delete('authors', 'tolkien');
        self::assertSame([], $body['blockers'][0]['items']);

        $this->caller('flex.authors.delete', 'flex.books.list', 'flex.books.read');
        [, $body] = $this->delete('authors', 'tolkien');
        self::assertCount(10, $body['blockers'][0]['items']);
        self::assertSame([], $this->writes);
    }

    #[Test]
    public function a_too_large_delete_is_a_409_with_the_write_count(): void
    {
        $this->planFor = fn ($object) => ['too_large' => true, 'writes' => 501] + $this->plan($object);

        [$status, $body] = $this->delete('books', 'hobbit');
        self::assertSame(409, $status);
        self::assertSame('flex_delete_too_large', $body['code']);
        self::assertSame(501, $body['writes']);
        self::assertSame("The Hobbit can't be deleted: it would change more than 500 other items.", $body['detail']);
        self::assertSame([], $this->writes);
    }

    #[Test]
    public function the_caller_needs_update_where_the_delete_clears_and_delete_where_it_cascades(): void
    {
        // Deleting a book also deletes its reviews.
        $this->caller('flex.books.delete');
        [$status, $body] = $this->delete('books', 'hobbit');
        self::assertSame(403, $status);
        self::assertSame('flex_delete_forbidden', $body['code']);
        self::assertSame('Forbidden', $body['title']);
        self::assertSame([['type' => 'reviews', 'action' => 'delete', 'title' => 'Reviews']], $body['directories']);

        // Update on reviews is not delete.
        $this->caller('flex.books.delete', 'flex.reviews.update');
        [$status] = $this->delete('books', 'hobbit');
        self::assertSame(403, $status);
        self::assertSame([], $this->writes);

        // Deleting a genre clears it from books.
        $this->caller('flex.genres.delete', 'flex.books.delete');
        [$status, $body] = $this->delete('genres', 'fantasy');
        self::assertSame(403, $status);
        self::assertSame([['type' => 'books', 'action' => 'update', 'title' => 'Books']], $body['directories']);
        self::assertSame([], $this->writes);

        $this->caller('flex.genres.delete', 'flex.books.update');
        [$status] = $this->delete('genres', 'fantasy');
        self::assertSame(204, $status);
        self::assertSame([['delete', 'genres', 'fantasy']], $this->writes);

        // Nothing points at it: delete alone is enough.
        $this->writes = [];
        $this->caller('flex.genres.delete');
        [$status] = $this->delete('genres', 'crime');
        self::assertSame(204, $status);
    }

    #[Test]
    public function core_refusing_the_delete_while_it_runs_is_the_same_409(): void
    {
        $relation = new FlexRelation('author', 'books', 'author', 'authors', false, 'restrict', 'books');
        $this->deleteError = new FlexRestrictException("Le Guin can't be deleted while other items point to it.", [['relation' => $relation, 'keys' => ['dune'], 'count' => 1]]);

        [$status, $body] = $this->delete('authors', 'le-guin');
        self::assertSame(409, $status);
        self::assertSame('flex_restricted', $body['code']);
        self::assertSame([['relation' => 'books', 'type' => 'books', 'field' => 'author', 'title' => 'Books', 'count' => 1, 'items' => [['key' => 'dune', 'label' => 'Dune']]]], $body['blockers']);

        $this->deleteError = new FlexRestrictException('Too many.', [], FlexRestrictException::TOO_LARGE, 600);
        [$status, $body] = $this->delete('authors', 'le-guin');
        self::assertSame(['flex_delete_too_large', 600], [$body['code'], $body['writes']]);
        self::assertSame(409, $status);
    }

    #[Test]
    public function references_say_what_a_delete_blocks_clears_and_also_deletes(): void
    {
        [$status, $body] = $this->call('references', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame(200, $status);
        self::assertSame(['blocked' => false, 'writes' => 1, 'relations' => [[
            'relation' => 'reviews', 'type' => 'reviews', 'field' => 'book', 'title' => 'Reviews', 'on_delete' => 'cascade',
            'count' => 1, 'items' => [['key' => 'r1', 'label' => 'Great']],
        ]]], $body['data']);

        [, $body] = $this->call('references', ['type' => 'genres', 'key' => 'fantasy']);
        self::assertSame(['relation' => 'books', 'type' => 'books', 'field' => 'genres', 'title' => 'Books', 'on_delete' => 'nullify', 'field_label' => 'Genres', 'count' => 2], array_diff_key($body['data']['relations'][0], ['items' => 1]));

        [, $body] = $this->call('references', ['type' => 'authors', 'key' => 'tolkien']);
        self::assertTrue($body['data']['blocked']);
        self::assertSame('restrict', $body['data']['relations'][0]['on_delete']);
        self::assertCount(10, $body['data']['relations'][0]['items']);

        [, $body] = $this->call('references', ['type' => 'authors', 'key' => 'le-guin']);
        self::assertSame(['blocked' => false, 'writes' => 0, 'relations' => []], $body['data']);
        self::assertSame([], $this->writes);
    }

    #[Test]
    public function references_need_delete_on_the_directory(): void
    {
        $this->caller('flex.authors.list', 'flex.authors.read', 'flex.books.list');
        try {
            $this->call('references', ['type' => 'authors', 'key' => 'tolkien']);
            self::fail('references needs delete.');
        } catch (ForbiddenException $e) {
            self::assertSame(403, $e->getStatusCode());
        }

        $this->caller('flex.authors.delete');
        $this->expectException(NotFoundException::class);
        $this->call('references', ['type' => 'authors', 'key' => 'nobody']);
    }

    #[Test]
    public function a_batch_delete_reports_each_refused_key_with_its_code_and_goes_on(): void
    {
        $this->site['authors']['rows']['nobody-wrote'] = ['name' => 'Nobody'];
        $this->boot();

        [$status, $body] = $this->call('batch', ['type' => 'authors'], [], ['action' => 'delete', 'keys' => ['tolkien', 'nobody-wrote', 'missing']]);
        self::assertSame(200, $status);
        [$tolkien, $nobody, $missing] = $body['data']['results'];
        self::assertSame(['key' => 'tolkien', 'ok' => false, 'error' => "J.R.R. Tolkien can't be deleted while other items point to it.", 'code' => 'flex_restricted'], array_diff_key($tolkien, ['blockers' => 1]));
        self::assertSame(14, $tolkien['blockers'][0]['count']);
        self::assertSame(['key' => 'nobody-wrote', 'ok' => true], $nobody);
        self::assertFalse($missing['ok']);
        self::assertSame([1, 2], [$body['data']['ok'], $body['data']['failed']]);
        self::assertSame([['delete', 'authors', 'nobody-wrote']], $this->writes);

        $this->caller('flex.books.delete');
        [, $body] = $this->call('batch', ['type' => 'books'], [], ['action' => 'delete', 'keys' => ['hobbit', 'dune']]);
        self::assertSame('flex_delete_forbidden', $body['data']['results'][0]['code']);
        self::assertSame([['type' => 'reviews', 'action' => 'delete', 'title' => 'Reviews']], $body['data']['results'][0]['directories']);
        self::assertTrue($body['data']['results'][1]['ok']);
    }
}
