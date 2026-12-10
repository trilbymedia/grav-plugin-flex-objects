<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RelationFixture.php';

/**
 * What relations tell a caller and let it do, field by field: labels only from fields the caller may see, relation
 * writes that never reveal a stored value, delete side effects that respect accounts and hidden fields, batch delete
 * limits, and filters and sorting on relation fields that give the same answer from the index and from the objects.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerRelationAccessTest extends TestCase
{
    use RelationFixture;

    protected function setUp(): void
    {
        $this->buildSite();
        // Authors are labelled by a hidden field first, then a field outside the list columns, then their name.
        $this->site['authors']['fields']['email'] = ['type' => 'text', 'security@' => 'admin.secret'];
        $this->site['authors']['fields']['nickname'] = ['type' => 'text'];
        $this->site['authors']['label'] = ['email', 'nickname', 'name'];
        $this->site['authors']['rows']['tolkien'] += ['email' => 'jrr@example.com', 'nickname' => 'Tollers'];
        $this->boot();
    }

    /**
     * A caller that is not a super admin, on a fresh controller (one request each: the controller keeps what it
     * worked out about a directory for the caller it serves).
     */
    private function asCaller(string ...$permissions): void
    {
        $this->caller(...$permissions);
        $this->boot();
    }

    #[Test]
    public function a_label_uses_only_fields_the_caller_may_see(): void
    {
        // A super admin passes every rule: the first field of the label.
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('jrr@example.com', $body['data']['__related']['author']['label']);

        // `read` on authors, but not the `security@` rule: the next field.
        $this->asCaller('flex.books.list', 'flex.books.read', 'flex.authors.list', 'flex.authors.read');
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('Tollers', $body['data']['__related']['author']['label']);

        // Only `list` on authors: the list columns.
        $this->asCaller('flex.books.list', 'flex.books.read', 'flex.authors.list');
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('J.R.R. Tolkien', $body['data']['__related']['author']['label']);
        [, $list] = $this->call('index', ['type' => 'authors']);
        self::assertSame('J.R.R. Tolkien', array_column($list['data'], '__label', 'key')['tolkien']);
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'author']);
        self::assertSame('J.R.R. Tolkien', $body['data']['__related']['author']['object']['__label']);

        // Nothing visible left: the key.
        $this->site['authors']['label'] = ['email', 'nickname'];
        $this->boot();
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('tolkien', $body['data']['__related']['author']['label']);
    }

    #[Test]
    public function a_delete_answer_names_the_object_by_what_the_caller_may_see_or_by_its_key(): void
    {
        // Delete without list: the key, in the detail as in the items.
        $this->asCaller('flex.authors.delete');
        [$status, $body] = $this->call('delete', ['type' => 'authors', 'key' => 'tolkien']);
        self::assertSame(409, $status);
        self::assertSame("tolkien can't be deleted while other items point to it.", $body['detail']);
        self::assertSame([], $body['blockers'][0]['items']);

        // With list: the list columns.
        $this->asCaller('flex.authors.delete', 'flex.authors.list');
        [, $body] = $this->call('delete', ['type' => 'authors', 'key' => 'tolkien']);
        self::assertSame("J.R.R. Tolkien can't be deleted while other items point to it.", $body['detail']);

        // Items of a directory the caller lists but can't read are labelled by its list columns.
        $this->site['books']['label'] = ['notes', 'title'];
        $this->asCaller('flex.books.delete', 'flex.books.list', 'flex.reviews.delete', 'flex.reviews.list');
        $this->site['reviews']['label'] = ['secret_note', 'title'];
        $this->site['reviews']['fields']['secret_note'] = ['type' => 'text', 'security@' => 'admin.secret'];
        $this->site['reviews']['rows']['r1']['secret_note'] = 'hidden';
        [, $body] = $this->call('references', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame([['key' => 'r1', 'label' => 'Great']], $body['data']['relations'][0]['items']);
    }

    #[Test]
    public function a_relation_field_the_caller_cannot_read_counts_as_changed_whatever_is_sent(): void
    {
        // `editor` is not a list column, so a caller without read can't see it: sending the stored value is no
        // longer told apart from a wrong guess.
        $this->asCaller('flex.books.list', 'flex.books.update');
        foreach (['herbert', 'tolkien'] as $guess) {
            try {
                $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['editor' => $guess]);
                self::fail("A guess at editor ({$guess}) needs list on authors.");
            } catch (ForbiddenException $e) {
                self::assertStringContainsString("'editor'", $e->getMessage());
            }
        }
        [, $body] = $this->call('batch', ['type' => 'books'], [], ['action' => 'update', 'keys' => ['hobbit', 'dune'], 'data' => ['editor' => 'herbert']]);
        self::assertSame([false, false], array_column($body['data']['results'], 'ok'));

        // A field `security@` hides counts as unreadable too, even with read.
        $this->site['books']['fields']['author']['security@'] = 'admin.secret';
        $this->asCaller('flex.books.list', 'flex.books.read', 'flex.books.update');
        $this->expectException(ForbiddenException::class);
        $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['author' => 'tolkien']);
    }

    #[Test]
    public function references_follow_the_delete_rules_for_accounts_and_groups(): void
    {
        $this->site['user-groups'] = ['fields' => ['readableName' => ['type' => 'text']], 'rows' => ['editors' => ['readableName' => 'Editors']], 'config' => [], 'index' => []];
        $this->boot();
        $this->asCaller('flex.user-groups.delete', 'flex.user-groups.list');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('dedicated API endpoint');
        $this->call('references', ['type' => 'user-groups', 'key' => 'editors']);
    }

    #[Test]
    public function a_delete_that_changes_accounts_needs_a_super_admin(): void
    {
        $this->site['user-accounts'] = [
            'fields' => ['fullname' => ['type' => 'text'], 'genre' => ['type' => 'relation', 'to' => 'genres', 'on_delete' => 'nullify']],
            'rows' => ['admin' => ['fullname' => 'Admin', 'genre' => 'crime']],
            'config' => ['admin.list.fields' => ['fullname' => null]],
            'index' => ['genre'],
        ];
        $this->boot();

        $this->asCaller('flex.genres.delete', 'flex.user-accounts.update');
        [$status, $body] = $this->call('delete', ['type' => 'genres', 'key' => 'crime']);
        self::assertSame(403, $status);
        self::assertSame('flex_delete_forbidden', $body['code']);
        self::assertSame([['type' => 'user-accounts', 'action' => 'update', 'title' => 'User-accounts']], $body['directories']);
        self::assertSame([], $this->writes);

        // A super admin, but through a key scoped to something else: still not.
        $this->super = true;
        $this->granted = [];
        $this->scopes = ['flex'];
        $this->boot();
        [$status] = $this->call('delete', ['type' => 'genres', 'key' => 'crime']);
        self::assertSame(403, $status);

        $this->scopes = null;
        $this->boot();
        [$status] = $this->call('delete', ['type' => 'genres', 'key' => 'crime']);
        self::assertSame(204, $status);
    }

    #[Test]
    public function a_delete_never_clears_a_relation_field_the_caller_cannot_see(): void
    {
        $this->site['books']['fields']['genres']['security@'] = 'admin.secret';

        $this->asCaller('flex.genres.delete', 'flex.books.update');
        [$status, $body] = $this->call('delete', ['type' => 'genres', 'key' => 'fantasy']);
        self::assertSame(403, $status);
        self::assertSame([['type' => 'books', 'action' => 'update', 'title' => 'Books']], $body['directories']);
        self::assertSame([], $this->writes);

        $this->asCaller('flex.genres.delete', 'flex.books.update', 'admin.secret');
        [$status] = $this->call('delete', ['type' => 'genres', 'key' => 'fantasy']);
        self::assertSame(204, $status);
    }

    #[Test]
    public function a_batch_delete_plans_each_key_once_and_stops_at_its_write_limit(): void
    {
        $plans = [];
        $this->planFor = function ($object) use (&$plans): array {
            $plans[] = $object->getKey();

            return ['blocked' => false, 'too_large' => false, 'writes' => 200, 'blockers' => [], 'nullified' => [], 'cascaded' => []];
        };

        [, $body] = $this->call('batch', ['type' => 'books'], [], ['action' => 'delete', 'keys' => ['hobbit', 'dune', 'lotr', 'anon']]);
        $results = $body['data']['results'];

        self::assertSame([true, true, false, false], array_column($results, 'ok'));
        self::assertSame(['flex_delete_too_large', 'flex_delete_too_large'], [$results[2]['code'], $results[3]['code']]);
        self::assertSame(200, $results[2]['writes']);
        self::assertStringContainsString('at most 500 other items', $results[2]['error']);
        self::assertSame([['delete', 'books', 'hobbit'], ['delete', 'books', 'dune']], $this->writes);
        // Planned once each, and not at all past the limit.
        self::assertSame(['hobbit', 'dune', 'lotr'], $plans);
    }

    #[Test]
    public function a_batch_delete_loads_the_objects_blocked_keys_list_in_one_batch_per_directory(): void
    {
        $this->batches = [];
        [, $body] = $this->call('batch', ['type' => 'authors'], [], ['action' => 'delete', 'keys' => ['tolkien', 'herbert']]);

        self::assertSame([false, false], array_column($body['data']['results'], 'ok'));
        self::assertSame(['hobbit', 'lotr'], array_slice(array_column($body['data']['results'][0]['blockers'][0]['items'], 'key'), 0, 2));
        self::assertSame([['key' => 'dune', 'label' => 'Dune']], $body['data']['results'][1]['blockers'][0]['items']);
        self::assertSame(1, $this->batches['books'] ?? 0);
    }

    #[Test]
    public function filters_and_sorting_find_the_same_rows_from_the_index_and_from_the_objects(): void
    {
        // A keyed map (unindexed in core), a comma-separated multiple relation, and numeric relation keys.
        $this->site['authors']['rows']['2'] = ['name' => 'Two'];
        $this->site['authors']['rows']['10'] = ['name' => 'Ten'];
        $this->site['books']['fields']['tags'] = ['type' => 'checkboxes', 'options' => ['a' => 'Alpha', 'b' => 'Beta']];
        $this->site['books']['rows'] = [
            'one' => ['title' => 'One', 'author' => 10, 'genres' => 'fantasy, crime', 'tags' => ['a' => 'alpha'], 'year' => 1],
            'two' => ['title' => 'Two', 'author' => '2', 'genres' => ['scifi'], 'tags' => ['b'], 'year' => 2],
            'three' => ['title' => 'Three', 'author' => 'tolkien', 'genres' => 'crime', 'year' => 3],
        ];
        $queries = [
            ['filters' => ['tags' => 'alpha']],
            ['filters' => ['genres' => 'fantasy']],
            ['filters' => ['genres' => 'crime']],
            ['sort' => 'author', 'order' => 'asc'],
            ['sort' => 'author', 'order' => 'desc'],
        ];

        $answers = [];
        foreach ([['author', 'genres', 'tags', 'year'], []] as $index) {
            $this->site['books']['index'] = $index;
            $this->boot();
            foreach ($queries as $i => $query) {
                [, $body] = $this->call('index', ['type' => 'books'], $query);
                $answers[$i][] = array_column($body['data'], 'key');
            }
        }

        self::assertSame(['one'], $answers[0][0]);
        self::assertSame(['one'], $answers[1][0]);
        self::assertSame(['one', 'three'], $answers[2][0]);
        self::assertSame(['two', 'one', 'three'], $answers[3][0]);
        foreach ($answers as $i => [$fromIndex, $fromObjects]) {
            self::assertSame($fromIndex, $fromObjects, 'Query ' . json_encode($queries[$i]));
        }
    }
}
