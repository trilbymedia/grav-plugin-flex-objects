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
 * Labels and related stubs on list rows and objects, `include=`, the ETag that ignores them, the metadata
 * `relations` block and the write rule for relation fields. A relation never shows a label, object or key the
 * caller could not already read.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerRelationsTest extends TestCase
{
    use RelationFixture;

    protected function setUp(): void
    {
        $this->buildSite();
        $this->boot();
    }

    #[Test]
    public function list_rows_get_a_label_and_a_stub_per_relation_column_with_each_target_loaded_once(): void
    {
        [$status, $body] = $this->call('index', ['type' => 'books']);

        self::assertSame(200, $status);
        $rows = array_column($body['data'], null, 'key');
        self::assertSame('The Hobbit', $rows['hobbit']['__label']);
        self::assertSame(['key' => 'tolkien', 'label' => 'J.R.R. Tolkien'], $rows['hobbit']['__related']['author']);
        self::assertSame([['key' => 'fantasy', 'label' => 'Fantasy'], ['key' => 'gone', 'missing' => true]], $rows['hobbit']['__related']['genres']);
        // `editor` is not a column of the list, so it gets no stub.
        self::assertArrayNotHasKey('editor', $rows['hobbit']['__related']);
        // No value: null for a single relation, an empty list for a multiple one.
        self::assertSame(['author' => null, 'genres' => []], $rows['anon']['__related']);
        // Four rows, one batch per target directory.
        self::assertSame(1, $this->batches['authors']);
        self::assertSame(1, $this->batches['genres']);
    }

    #[Test]
    public function an_object_gets_every_relation_field_and_two_fields_on_one_target_share_a_batch(): void
    {
        [$status, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);

        self::assertSame(200, $status);
        self::assertSame('The Hobbit', $body['data']['__label']);
        self::assertSame(['key' => 'herbert', 'label' => 'Frank Herbert'], $body['data']['__related']['editor']);
        self::assertSame(['key' => 'tolkien', 'label' => 'J.R.R. Tolkien'], $body['data']['__related']['author']);
        self::assertSame(1, $this->batches['authors']);
        self::assertSame(2, $this->loads['authors']);
    }

    #[Test]
    public function without_list_on_the_target_a_stub_is_only_its_key(): void
    {
        $this->caller('flex.books.list', 'flex.books.read', 'flex.genres.list');

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);

        self::assertSame(['key' => 'tolkien'], $body['data']['__related']['author']);
        self::assertSame([['key' => 'fantasy', 'label' => 'Fantasy'], ['key' => 'gone', 'missing' => true]], $body['data']['__related']['genres']);
        self::assertArrayNotHasKey('authors', $this->loads, 'No author is loaded for a caller who may not list authors.');
    }

    #[Test]
    public function a_relation_field_the_caller_may_not_see_gets_no_stub(): void
    {
        $this->site['books']['fields']['author']['security@'] = 'admin.books.authors';
        $this->caller('flex.books.list', 'flex.books.read', 'flex.authors.list', 'flex.genres.list');

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertArrayNotHasKey('author', $body['data']['__related']);

        [, $list] = $this->call('index', ['type' => 'books']);
        $rows = array_column($list['data'], null, 'key');
        self::assertNull($rows['hobbit']['author']);
        self::assertArrayNotHasKey('author', $rows['hobbit']['__related']);

        // The metadata does not offer it as a forward relation either.
        $meta = $this->invoke('relationsMetadata', $this->directories['books'], $this->request());
        self::assertSame(['genres', 'editor'], array_column($meta['forward'], 'name'));
    }

    #[Test]
    public function only_the_first_hundred_keys_of_a_field_get_labels(): void
    {
        $keys = [];
        for ($i = 0; $i < 105; $i++) {
            $this->site['genres']['rows']["g{$i}"] = ['title' => "Genre {$i}"];
            $keys[] = "g{$i}";
        }
        $this->site['books']['rows']['hobbit']['genres'] = $keys;

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $genres = $body['data']['__related']['genres'];

        self::assertCount(105, $genres);
        self::assertSame(['key' => 'g99', 'label' => 'Genre 99'], $genres[99]);
        self::assertSame(['key' => 'g100'], $genres[100]);
        self::assertSame(100, $this->loads['genres']);
    }

    #[Test]
    public function include_adds_each_target_as_the_caller_may_see_it(): void
    {
        // Read on genres, only list on authors, nothing on books' editor target beyond that.
        $this->caller('flex.books.list', 'flex.books.read', 'flex.authors.list', 'flex.genres.list', 'flex.genres.read');

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'author,genres,title,bogus']);
        $related = $body['data']['__related'];

        // List but not read: the target's list row, and nothing else of it.
        self::assertSame(['key' => 'tolkien', 'name' => 'J.R.R. Tolkien', '__label' => 'J.R.R. Tolkien'], $related['author']['object']);
        // Read: as show serializes it; a missing key has no object.
        self::assertSame('Fantasy', $related['genres'][0]['object']['title']);
        self::assertSame('Fantasy', $related['genres'][0]['object']['__label']);
        self::assertArrayNotHasKey('object', $related['genres'][1]);
        // Not named: no object.
        self::assertArrayNotHasKey('object', $related['editor']);

        // Read on authors: the object without its password field.
        $this->caller('flex.books.list', 'flex.books.read', 'flex.authors.list', 'flex.authors.read');
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'author']);
        self::assertSame('J.R.R. Tolkien', $body['data']['__related']['author']['object']['name']);
        self::assertArrayNotHasKey('secret', $body['data']['__related']['author']['object']);

        // Neither list nor read on the target: a key alone.
        $this->caller('flex.books.list', 'flex.books.read');
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'author']);
        self::assertSame(['key' => 'tolkien'], $body['data']['__related']['author']);
    }

    #[Test]
    public function included_objects_carry_stubs_but_never_includes_of_their_own(): void
    {
        [, $body] = $this->call('show', ['type' => 'reviews', 'key' => 'r1'], ['include' => 'book']);
        $book = $body['data']['__related']['book']['object'];

        self::assertSame('The Hobbit', $book['__label']);
        self::assertSame(['key' => 'tolkien', 'label' => 'J.R.R. Tolkien'], $book['__related']['author']);
    }

    #[Test]
    public function include_takes_ten_names_and_twenty_five_objects_per_field(): void
    {
        $keys = [];
        for ($i = 0; $i < 30; $i++) {
            $this->site['genres']['rows']["g{$i}"] = ['title' => "Genre {$i}"];
            $keys[] = "g{$i}";
        }
        $this->site['books']['rows']['hobbit']['genres'] = $keys;

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'genres']);
        $genres = $body['data']['__related']['genres'];
        self::assertArrayHasKey('object', $genres[24]);
        self::assertArrayNotHasKey('object', $genres[25]);
        self::assertSame('Genre 25', $genres[25]['label']);

        // The eleventh name is past the limit.
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit'], ['include' => 'a,b,c,d,e,f,g,h,i,j,author']);
        self::assertArrayNotHasKey('object', $body['data']['__related']['author']);
    }

    #[Test]
    public function include_works_on_the_list_and_only_for_returned_relation_columns(): void
    {
        [, $body] = $this->call('index', ['type' => 'books'], ['include' => 'author,editor']);
        $rows = array_column($body['data'], null, 'key');

        self::assertSame('J.R.R. Tolkien', $rows['hobbit']['__related']['author']['object']['name']);
        self::assertArrayNotHasKey('editor', $rows['hobbit']['__related']);
    }

    #[Test]
    public function the_etag_leaves_out_labels_so_a_label_changed_elsewhere_is_no_conflict(): void
    {
        [, $before, $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $etag = trim($response->getHeaderLine('ETag'), '"');

        // The ETag is the object's own data as the caller may read it, as before relations existed.
        $object = $this->directories['books']->getObject('hobbit');
        self::assertSame(md5(json_encode($this->invoke('readableObjectData', $this->directories['books'], $object, $this->request()))), $etag);

        $this->site['authors']['rows']['tolkien']['name'] = 'John Ronald Reuel Tolkien';
        [, $after, $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('John Ronald Reuel Tolkien', $after['data']['__related']['author']['label']);
        self::assertNotSame($before['data']['__related'], $after['data']['__related']);
        self::assertSame($etag, trim($response->getHeaderLine('ETag'), '"'));

        // A save with that ETag goes through.
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['title' => 'The Hobbit'], ['If-Match' => '"' . $etag . '"']);
        self::assertSame(200, $status);
    }

    #[Test]
    public function changing_a_relation_needs_list_on_the_target_and_an_unchanged_value_always_passes(): void
    {
        $this->caller('flex.books.list', 'flex.books.read', 'flex.books.update', 'flex.books.create');

        try {
            $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['author' => 'herbert']);
            self::fail('A changed author needs list on authors.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString("'author'", $e->getMessage());
            self::assertStringContainsString("'authors'", $e->getMessage());
        }
        self::assertSame([], $this->writes, 'Nothing is written before the check.');

        try {
            $this->call('create', ['type' => 'books'], [], ['title' => 'New', 'genres' => ['fantasy']]);
            self::fail('A new object with genres needs list on genres.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString("'genres'", $e->getMessage());
        }

        // Unchanged values, a comma string for the same list included, and fields that are not relations pass.
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['author' => 'tolkien', 'genres' => 'fantasy,gone', 'title' => 'X']);
        self::assertSame(200, $status);

        // With list on the target the change goes through.
        $this->granted[] = 'flex.authors.list';
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], [], ['author' => 'herbert']);
        self::assertSame(200, $status);
    }

    #[Test]
    public function a_batch_update_reports_a_relation_change_the_caller_may_not_make_per_key(): void
    {
        $this->caller('flex.books.update');

        [, $body] = $this->call('batch', ['type' => 'books'], [], ['action' => 'update', 'keys' => ['hobbit', 'dune'], 'data' => ['author' => 'tolkien']]);

        $results = array_column($body['data']['results'], null, 'key');
        // hobbit already has tolkien, dune would change.
        self::assertTrue($results['hobbit']['ok']);
        self::assertFalse($results['dune']['ok']);
        self::assertStringContainsString('list', $results['dune']['error']);
    }

    #[Test]
    public function the_metadata_lists_forward_and_inverse_relations_with_what_the_caller_may_do(): void
    {
        $meta = $this->invoke('relationsMetadata', $this->directories['books'], $this->request());

        self::assertSame([
            'name' => 'author', 'to' => 'authors', 'to_title' => 'Authors', 'multiple' => false,
            'on_delete' => 'restrict', 'inverse' => 'books', 'can' => ['list' => true, 'read' => true, 'create' => true],
        ], $meta['forward'][0]);
        self::assertNull($meta['forward'][2]['inverse']);
        self::assertCount(1, $meta['inverse']);
        $reviews = $meta['inverse'][0];
        self::assertSame(['reviews', 'reviews', 'Reviews', 'book', false, 'cascade'], [$reviews['name'], $reviews['from'], $reviews['from_title'], $reviews['field'], $reviews['multiple'], $reviews['on_delete']]);
        self::assertSame(['list' => true, 'create' => true], $reviews['can']);
        self::assertSame(['type' => 'reviews', 'local_key' => 'key', 'foreign_key' => 'book'], array_intersect_key($reviews['panel']['relation'], array_flip(['type', 'local_key', 'foreign_key'])));
        self::assertSame(['title', 'book'], array_keys($reviews['panel']['fields']));

        // The hidden editor relation is no inverse of authors.
        $authors = $this->invoke('relationsMetadata', $this->directories['authors'], $this->request());
        self::assertSame(['books'], array_column($authors['inverse'], 'name'));
        self::assertSame('author', $authors['inverse'][0]['field']);
    }

    #[Test]
    public function an_inverse_relation_needs_list_on_the_source_and_a_field_the_caller_may_filter(): void
    {
        $this->caller('flex.books.list', 'flex.books.read');
        self::assertSame([], $this->invoke('relationsMetadata', $this->directories['books'], $this->request())['inverse']);

        // List on reviews and `book` is one of its list columns: the panel is there, without create.
        $this->caller('flex.books.list', 'flex.reviews.list');
        $this->boot();
        $inverse = $this->invoke('relationsMetadata', $this->directories['books'], $this->request())['inverse'];
        self::assertSame(['reviews'], array_column($inverse, 'name'));
        self::assertSame(['list' => true, 'create' => false], $inverse[0]['can']);
        self::assertFalse($inverse[0]['panel']['can_delete']);

        // Not a list column, and no read: the caller can't filter reviews by book, so no panel.
        $this->site['reviews']['config']['admin.list.fields'] = ['title' => null];
        $this->boot();
        self::assertSame([], $this->invoke('relationsMetadata', $this->directories['books'], $this->request())['inverse']);
    }

    #[Test]
    public function a_group_offers_its_members_to_a_super_admin_although_accounts_keep_to_their_columns(): void
    {
        $this->site['user-groups'] = ['fields' => ['readableName' => ['type' => 'text']], 'rows' => ['editors' => ['readableName' => 'Editors']], 'config' => ['admin.list.fields' => ['readableName' => null]], 'index' => []];
        $this->site['user-accounts'] = [
            'fields' => [
                'email' => ['type' => 'email'],
                'groups' => ['type' => 'relation', 'to' => 'user-groups', 'multiple' => true, 'on_delete' => 'nullify', 'inverse' => 'members', 'security@' => 'admin.super'],
            ],
            'rows' => ['ann' => ['email' => 'ann@example.test', 'groups' => ['editors']], 'bob' => ['email' => 'bob@example.test']],
            'config' => ['admin.list.fields' => ['email' => null]],
            'index' => ['groups'],
        ];
        $this->boot();

        // An `api.super` account passes the field's `security@: admin.super`, as the users and groups endpoints let it.
        $inverse = $this->invoke('relationsMetadata', $this->directories['user-groups'], $this->request())['inverse'];
        self::assertSame(['members'], array_column($inverse, 'name'));
        self::assertFalse($inverse[0]['panel']['actions']);
        self::assertFalse($inverse[0]['can']['create']);
        [, $body] = $this->call('index', ['type' => 'user-accounts'], ['filters' => ['groups' => 'editors']]);
        self::assertSame(['ann'], array_column($body['data'], 'key'));

        // Anyone else who may list accounts fails the rule: no members, and the filter is ignored.
        $this->caller('flex.user-accounts.list', 'flex.user-groups.list');
        self::assertSame([], $this->invoke('relationsMetadata', $this->directories['user-groups'], $this->request())['inverse']);
        [, $body] = $this->call('index', ['type' => 'user-accounts'], ['filters' => ['groups' => 'editors']]);
        self::assertSame(['ann', 'bob'], array_column($body['data'], 'key'));
    }

    #[Test]
    public function the_field_metadata_names_relation_targets_and_index_fields(): void
    {
        $fields = array_column($this->invoke('describeFields', $this->directories['books'], $this->request()), null, 'name');

        self::assertSame(['to' => 'authors', 'multiple' => false], $fields['author']['relation']);
        self::assertSame('relation', $fields['author']['filter']);
        self::assertTrue($fields['author']['sortable']);
        self::assertTrue($fields['author']['index']);
        self::assertSame(['to' => 'genres', 'multiple' => true], $fields['genres']['relation']);
        self::assertFalse($fields['genres']['sortable']);
        self::assertTrue($fields['year']['index']);
        self::assertArrayNotHasKey('index', $fields['notes']);
        self::assertArrayNotHasKey('relation', $fields['title']);
    }
}
