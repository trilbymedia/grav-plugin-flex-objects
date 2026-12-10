<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Trash;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

require_once __DIR__ . '/TrashTestCase.php';

/**
 * The trash endpoints through the real {@see FlexApiController}: who may list, read, restore and purge, FieldAccess on
 * the entry data, labels and batches as the caller may see them, the 404s, and deletes answering with the entry that
 * restores them (or skipping the trash with `permanent`).
 */
#[CoversClass(FlexApiController::class)]
class TrashApiTest extends TrashTestCase
{
    private bool $super = true;
    /** @var list<string> */
    private array $granted = [];
    private ?FlexApiController $controller = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = true;
        $this->granted = [];
        $this->controller = null;

        $grav = Grav::instance();
        unset($grav['flex_trash']);
        $trash = $this->trash;
        $grav['flex_trash'] = static fn () => $trash;
    }

    #[Test]
    public function the_list_gives_entries_newest_first_with_their_batch(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->now += 60;
        $this->delete('genres', 'scifi');
        $this->now += 60;
        $this->delete('books', 'dune');

        $body = $this->json($this->call('trashList', ['type' => 'books']));
        self::assertSame(['dune', 'hobbit'], array_column($body['data'], 'key'));
        $hobbit = $body['data'][1];
        self::assertSame('The Hobbit', $hobbit['label']);
        self::assertTrue($hobbit['root']);
        self::assertSame(3, $hobbit['batch_size']);
        self::assertTrue($hobbit['media'] === false);
        self::assertSame('tester', $hobbit['deleted_by']);
        self::assertSame(['type' => 'books', 'key' => 'hobbit', 'label' => 'The Hobbit'], $hobbit['batch_root']);
        self::assertSame(2, $body['meta']['pagination']['total']);
        self::assertSame(['enabled' => true, 'days' => 30, 'count' => 2], $body['meta']['trash']);

        $reviews = $this->json($this->call('trashList', ['type' => 'reviews'], ['search' => 'long']));
        self::assertSame(['r2'], array_column($reviews['data'], 'key'));
        self::assertSame(['type' => 'books', 'key' => 'hobbit', 'label' => 'The Hobbit'], $reviews['data'][0]['batch_root']);
        self::assertSame(1, $reviews['data'][0]['depth']);
        // The count is the whole trash of the type, not the search result, so Admin2 needs no second request.
        $allReviews = $this->json($this->call('trashList', ['type' => 'reviews']));
        self::assertGreaterThan(count($reviews['data']), $allReviews['meta']['trash']['count']);
        self::assertSame($allReviews['meta']['trash']['count'], $reviews['meta']['trash']['count']);
        self::assertSame(count($allReviews['data']), $allReviews['meta']['trash']['count']);

        $page = $this->json($this->call('trashList', ['type' => 'books'], ['per_page' => 1, 'page' => 2]));
        self::assertSame(['hobbit'], array_column($page['data'], 'key'));
    }

    #[Test]
    public function listing_needs_delete_and_reading_needs_read_too(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $id = $this->entryOf('books', 'hobbit')['id'];
        $this->super = false;

        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read'];
        self::assertSame(403, $this->statusOf('trashList', ['type' => 'books']));

        $this->granted = ['api.access', 'flex.books.delete'];
        self::assertSame(200, $this->statusOf('trashList', ['type' => 'books']));
        self::assertSame(403, $this->statusOf('trashShow', ['type' => 'books', 'id' => $id]));
        // Without `list` the label is the key.
        self::assertSame('hobbit', $this->json($this->call('trashList', ['type' => 'books']))['data'][0]['label']);
    }

    #[Test]
    public function an_entry_is_serialised_as_show_would_with_field_access(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $id = $this->entryOf('books', 'hobbit')['id'];

        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.delete'];
        $body = $this->json($this->call('trashShow', ['type' => 'books', 'id' => $id]))['data'];

        self::assertSame('The Hobbit', $body['object']['__label']);
        self::assertSame('The Hobbit', $body['object']['title']);
        self::assertSame('tolkien', $body['object']['author']);
        self::assertArrayNotHasKey('secret', $body['object'], 'A password field never comes back');
        self::assertArrayNotHasKey('internal', $body['object'], 'A security@ field the caller fails stays out');
        self::assertArrayNotHasKey('__meta', $body['object']);
        self::assertArrayNotHasKey('row', $body);
        // The reviews of the batch are in a directory this caller may not list.
        self::assertSame([['id' => $id, 'type' => 'books', 'key' => 'hobbit', 'label' => 'The Hobbit', 'root' => true, 'depth' => 0]], $body['batch_entries']);
        self::assertSame(2, $body['batch_hidden']);
        self::assertSame([], $body['lost'], 'notes are not listable either');

        // A super admin sees the security@ field, never the password.
        $this->super = true;
        $this->controller = null;
        $body = $this->json($this->call('trashShow', ['type' => 'books', 'id' => $id]))['data'];
        self::assertSame('hidden', $body['object']['internal']);
        self::assertArrayNotHasKey('secret', $body['object']);
        self::assertCount(3, $body['batch_entries']);
        self::assertSame([['type' => 'notes', 'key' => 'n1']], $body['lost']);
    }

    #[Test]
    public function ids_must_be_uuids_of_the_type_and_accounts_have_no_trash(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $id = $this->entryOf('books', 'hobbit')['id'];

        self::assertSame(200, $this->statusOf('trashShow', ['type' => 'books', 'id' => $id]));
        self::assertSame(404, $this->statusOf('trashShow', ['type' => 'books', 'id' => '../reviews']));
        self::assertSame(404, $this->statusOf('trashShow', ['type' => 'books', 'id' => strtoupper($id)]));
        self::assertSame(404, $this->statusOf('trashShow', ['type' => 'reviews', 'id' => $id]));
        self::assertSame(404, $this->statusOf('trashRestore', ['type' => 'books', 'id' => '6fe29a92-4805-4dd0-86a7-30892b88874a']));
        self::assertSame(404, $this->statusOf('trashPurge', ['type' => 'books', 'id' => 'nope']));
        self::assertSame(404, $this->statusOf('trashList', ['type' => 'missing']));
    }

    #[Test]
    public function restore_answers_with_what_came_back_and_refuses_with_codes(): void
    {
        $this->seed();
        $this->delete('authors', 'tolkien');
        $id = $this->entryOf('authors', 'tolkien')['id'];

        self::assertSame(400, $this->statusOf('trashRestore', ['type' => 'authors', 'id' => $id], [], ['scope' => 'all']));

        $this->put('authors', 'tolkien', ['name' => 'Someone else']);
        $response = $this->call('trashRestore', ['type' => 'authors', 'id' => $id], [], []);
        self::assertSame(409, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame('flex_trash_conflict', $body['code']);
        self::assertSame([['type' => 'authors', 'key' => 'tolkien', 'label' => 'J.R.R. Tolkien']], $body['conflicts']);

        // The label comes from the stored row as the caller may see it, never the label stored at delete time.
        $stored = $this->entryOf('authors', 'tolkien');
        $stored['label'] = 'Stored label with hidden data';
        $this->trash->store()->update($stored);
        $body = $this->json($this->call('trashRestore', ['type' => 'authors', 'id' => $id], [], []));
        self::assertSame('J.R.R. Tolkien', $body['conflicts'][0]['label']);
        self::assertStringNotContainsString('hidden data', $body['detail']);

        $this->trash->withoutTrash(fn () => $this->delete('authors', 'tolkien'));
        $response = $this->call('trashRestore', ['type' => 'authors', 'id' => $id], [], ['scope' => 'batch']);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertSame([['type' => 'authors', 'key' => 'tolkien']], $data['restored']);
        self::assertCount(2, $data['relinked']);
        self::assertSame(['skipped' => [], 'dangling' => [], 'lost' => []], array_intersect_key($data, ['skipped' => 1, 'dangling' => 1, 'lost' => 1]));
        self::assertSame('flex-objects:authors:list, flex-objects:books:list', $response->getHeaderLine('X-Invalidates'));
    }

    #[Test]
    public function restore_needs_create_on_every_type_of_the_batch(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $id = $this->entryOf('books', 'hobbit')['id'];
        $this->super = false;

        $this->granted = ['api.access', 'flex.books.delete', 'flex.books.list'];
        self::assertSame(403, $this->statusOf('trashRestore', ['type' => 'books', 'id' => $id]));

        $this->granted = ['api.access', 'flex.books.create'];
        $response = $this->call('trashRestore', ['type' => 'books', 'id' => $id]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['code' => 'flex_trash_forbidden', 'types' => ['reviews']], array_intersect_key($this->json($response), ['code' => 1, 'types' => 1]));

        $this->granted = ['api.access', 'flex.books.create', 'flex.reviews.create'];
        $response = $this->call('trashRestore', ['type' => 'books', 'id' => $id]);
        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->get('reviews', 'r1'));
        self::assertSame([], $this->json($response)['data']['lost'], 'The lost note is in a directory this caller may not list');
    }

    #[Test]
    public function a_relink_needs_the_relation_field_to_be_visible_to_the_caller(): void
    {
        $this->seed();
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.update', 'flex.books.list'];
        $method = new ReflectionMethod(FlexApiController::class, 'trashMay');
        $may = $method->invoke($this->controller(), $this->request());

        self::assertTrue($may('update', 'books'));
        self::assertTrue($may('update', 'books', 'author'));
        self::assertFalse($may('update', 'books', 'internal'), 'A security@ field the caller fails is never written for it');
        self::assertFalse($may('update', 'books', 'secret'));
    }

    #[Test]
    public function the_root_of_a_batch_in_a_directory_the_caller_may_not_list_stays_unnamed(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->super = false;

        $this->granted = ['api.access', 'flex.reviews.delete', 'flex.reviews.list', 'flex.books.list'];
        $named = $this->json($this->call('trashList', ['type' => 'reviews']))['data'];
        self::assertSame(['type' => 'books', 'key' => 'hobbit', 'label' => 'The Hobbit'], $named[0]['batch_root']);

        $this->granted = ['api.access', 'flex.reviews.delete', 'flex.reviews.list'];
        $this->controller = null;
        $hidden = $this->json($this->call('trashList', ['type' => 'reviews']))['data'];
        self::assertCount(2, $hidden);
        foreach ($hidden as $item) {
            self::assertNull($item['batch_root']);
        }
    }

    #[Test]
    public function cleared_relations_are_named_only_where_the_caller_sees_the_relation_and_its_target(): void
    {
        $this->seed();
        $this->put('books', 'silmarillion', ['title' => 'The Silmarillion', 'author' => 'tolkien', 'editor' => 'herbert']);
        $this->delete('authors', 'herbert');
        $id = $this->entryOf('authors', 'herbert')['id'];

        // A super admin sees both: dune's author and the Silmarillion's guarded editor.
        $all = $this->json($this->call('trashShow', ['type' => 'authors', 'id' => $id]))['data']['nullified'];
        self::assertEqualsCanonicalizing(['dune:author', 'silmarillion:editor'], array_map(static fn (array $n): string => "{$n['key']}:{$n['relation']}", $all));

        // Not the editor, whose field `security@` takes away.
        $this->super = false;
        $this->granted = ['api.access', 'flex.authors.delete', 'flex.authors.read', 'flex.authors.list', 'flex.books.list'];
        $this->controller = null;
        $seen = $this->json($this->call('trashShow', ['type' => 'authors', 'id' => $id]))['data']['nullified'];
        self::assertSame(['dune:author'], array_map(static fn (array $n): string => "{$n['key']}:{$n['relation']}", $seen));

        // Nothing, without `list` on the authors the relation leads to.
        $this->granted = ['api.access', 'flex.authors.delete', 'flex.authors.read', 'flex.books.list'];
        $this->controller = null;
        self::assertSame([], $this->json($this->call('trashShow', ['type' => 'authors', 'id' => $id]))['data']['nullified']);
    }

    #[Test]
    public function a_refused_entry_restore_names_missing_objects_only_where_the_caller_may_list_them(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $id = $this->entryOf('reviews', 'r1')['id'];
        $this->super = false;

        $this->granted = ['api.access', 'flex.reviews.create', 'flex.books.list', 'flex.reviews.list'];
        $body = $this->json($this->call('trashRestore', ['type' => 'reviews', 'id' => $id], [], ['scope' => 'entry']));
        self::assertSame('flex_trash_dangling', $body['code']);
        self::assertSame([['type' => 'books', 'key' => 'hobbit', 'relation' => 'book']], $body['missing']);

        $this->granted = ['api.access', 'flex.reviews.create', 'flex.reviews.list'];
        $this->controller = null;
        $response = $this->call('trashRestore', ['type' => 'reviews', 'id' => $id], [], ['scope' => 'entry']);
        self::assertSame(409, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame('flex_trash_dangling', $body['code']);
        self::assertSame([], $body['missing']);
        self::assertStringNotContainsString('hobbit', (string) $response->getBody());
    }

    #[Test]
    public function purge_needs_delete_on_every_type_and_empty_on_the_type(): void
    {
        $this->seed();
        $this->delete('books', 'hobbit');
        $this->delete('books', 'dune');
        $id = $this->entryOf('books', 'hobbit')['id'];
        $this->super = false;

        $this->granted = ['api.access', 'flex.books.delete'];
        $response = $this->call('trashPurge', ['type' => 'books', 'id' => $id]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['reviews'], $this->json($response)['types']);

        $this->granted = ['api.access', 'flex.books.delete', 'flex.reviews.delete'];
        self::assertSame(['purged' => 3], $this->json($this->call('trashPurge', ['type' => 'books', 'id' => $id]))['data']);
        self::assertSame(['books/dune'], $this->trashed());

        $this->granted = ['api.access', 'flex.reviews.delete'];
        self::assertSame(403, $this->statusOf('trashEmpty', ['type' => 'books']));
        $this->granted = ['api.access', 'flex.books.delete'];
        self::assertSame(['purged' => 1], $this->json($this->call('trashEmpty', ['type' => 'books']))['data']);
        self::assertSame([], $this->trashed());
    }

    #[Test]
    public function a_delete_answers_with_its_trash_entry_unless_permanent(): void
    {
        $this->seed();
        $response = $this->call('delete', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame($this->entryOf('books', 'hobbit')['id'], $response->getHeaderLine('X-Flex-Trash-Entry'));

        $response = $this->call('delete', ['type' => 'books', 'key' => 'dune'], ['permanent' => '1']);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('X-Flex-Trash-Entry'));
        self::assertSame(['books/hobbit', 'reviews/r1', 'reviews/r2'], $this->trashed());
    }

    #[Test]
    public function a_batch_delete_gives_each_result_its_trash_entry_unless_permanent(): void
    {
        $this->seed();
        $body = $this->json($this->call('batch', ['type' => 'genres'], [], ['action' => 'delete', 'keys' => ['scifi', 'children']]))['data'];
        self::assertSame(2, $body['ok']);
        self::assertSame($this->entryOf('genres', 'scifi')['id'], $body['results'][0]['trash']);

        $body = $this->json($this->call('batch', ['type' => 'genres'], [], ['action' => 'delete', 'keys' => ['fantasy'], 'permanent' => true]))['data'];
        self::assertSame([['key' => 'fantasy', 'ok' => true]], $body['results']);
        self::assertSame(['genres/children', 'genres/scifi'], $this->trashed());
    }

    #[Test]
    public function a_delete_without_trash_gives_no_entry_when_its_cascade_went_to_another_trash(): void
    {
        $this->buildSite(['reviews' => true]);
        $this->seed();
        $response = $this->call('delete', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['reviews/r1', 'reviews/r2'], $this->trashed());
        self::assertSame('', $response->getHeaderLine('X-Flex-Trash-Entry'));

        $this->controller = null;
        $body = $this->json($this->call('batch', ['type' => 'books'], [], ['action' => 'delete', 'keys' => ['dune']]))['data'];
        self::assertSame([['key' => 'dune', 'ok' => true]], $body['results']);
    }

    #[Test]
    public function the_metadata_says_whether_the_directory_has_trash(): void
    {
        $this->seed();
        $this->delete('genres', 'scifi');
        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'trashMetadata');

        self::assertSame(['enabled' => true, 'days' => 30, 'count' => 1], $method->invoke($controller, $this->directories['genres'], $this->request()));
        self::assertSame(['enabled' => false, 'days' => 30, 'count' => 0], $method->invoke($controller, $this->directories['notes'], $this->request()));
        $this->super = false;
        $this->granted = ['api.access', 'flex.genres.list'];
        self::assertSame(['enabled' => true, 'days' => 30], $method->invoke($controller, $this->directories['genres'], $this->request()));
    }

    // ------------------------------------------------------------------ helpers

    private function controller(): FlexApiController
    {
        if ($this->controller !== null) {
            return $this->controller;
        }

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(fn (string $type) => $this->directories[$type] ?? null);
        $flex->method('getDirectories')->willReturnCallback(fn () => $this->directories);
        $flex->method('getRelationsTo')->willReturnCallback(static fn (string $type) => Grav::instance()['flex']->getRelationsTo($type));
        $flex->method('getInverseRelations')->willReturnCallback(static fn (string $type) => Grav::instance()['flex']->getInverseRelations($type));

        $grav = Grav::instance();
        unset($grav['flex_objects']);
        $grav['flex_objects'] = static fn () => $flex;

        /** @var FlexApiController&MockObject $controller */
        $controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission', 'resolvePermission', 'getPermissionResolver', 'fireAdminEvent'])
            ->getMock();
        $controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true)
            || ($this->super && !in_array($permission, ['admin.super', 'api.super'], true)));
        $controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('translateLabel')->willReturnArgument(0);
        $resolver = $this->createMock(PermissionResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $resolver->method('resolveExact')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $controller->method('getPermissionResolver')->willReturn($resolver);

        return $this->controller = $controller;
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function request(array $route = [], array $query = [], ?array $body = null): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        // `security@: admin.super` on the internal field: only a super admin passes it.
        $user->method('authorize')->willReturnCallback(fn (string $action) => $this->super);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => $route,
            'api_user' => $user,
            'json_body' => $body,
            default => $default,
        });

        return $request;
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function call(string $method, array $route, array $query = [], ?array $body = null): ResponseInterface
    {
        return $this->controller()->{$method}($this->request($route, $query, $body));
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function statusOf(string $method, array $route, array $query = [], ?array $body = null): int
    {
        try {
            return $this->call($method, $route, $query, $body)->getStatusCode();
        } catch (ApiException $e) {
            return $e->getStatusCode();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return (array)json_decode((string)$response->getBody(), true);
    }
}
