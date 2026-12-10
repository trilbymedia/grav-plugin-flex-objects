<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Plugin\FlexObjects\Tests\Unit\Trash\TrashTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../Trash/TrashTestCase.php';

/**
 * `show`, `create` and `update` answer with the object's data minus what the caller may not read (credentials,
 * password fields, fields whose `security@` the caller fails), on real directories: the trash test site's books
 * (`secret` a password field, `internal` behind `security@: admin.super`) and a user-accounts directory on core's
 * own blueprint. A save from that view leaves the fields it never had as they were, and the ETag follows the view.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerObjectResponseTest extends TrashTestCase
{
    private bool $super = false;
    /** @var list<string> */
    private array $granted = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = false;
        $this->granted = ['api.access', 'flex.books.list', 'flex.books.read', 'flex.books.create', 'flex.books.update', 'flex.authors.list'];
    }

    #[Test]
    public function show_leaves_out_password_fields_and_fields_the_caller_fails_security_for(): void
    {
        $this->seed();

        [$status, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame(200, $status);
        self::assertSame('The Hobbit', $body['data']['title']);
        self::assertSame('hobbit', $body['data']['__meta']['key']);
        self::assertArrayNotHasKey('secret', $body['data'], 'A password field never comes back');
        self::assertArrayNotHasKey('internal', $body['data'], 'A security@ field the caller fails stays out');

        // A super admin passes `security@: admin.super`; a password field stays out for everyone.
        $this->super = true;
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('hidden', $body['data']['internal']);
        self::assertArrayNotHasKey('secret', $body['data']);
    }

    #[Test]
    public function create_and_update_answer_with_the_same_view(): void
    {
        $this->seed();

        [$status, $body] = $this->call('create', ['type' => 'books'], ['title' => 'Emma', 'secret' => 'pw', 'internal' => 'x']);
        self::assertSame(201, $status);
        self::assertSame('Emma', $body['data']['title']);
        self::assertArrayNotHasKey('secret', $body['data']);
        self::assertArrayNotHasKey('internal', $body['data']);

        [$status, $body] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['title' => 'The Hobbit, or There and Back Again']);
        self::assertSame(200, $status);
        self::assertSame('The Hobbit, or There and Back Again', $body['data']['title']);
        self::assertArrayNotHasKey('secret', $body['data']);
        self::assertArrayNotHasKey('internal', $body['data']);
    }

    #[Test]
    public function saving_what_show_returned_keeps_the_fields_it_left_out(): void
    {
        $this->seed();

        // Admin2's round trip: GET, change a field, PATCH everything back with the ETag.
        [, $body, $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $etag = trim($response->getHeaderLine('ETag'), '"');
        $data = array_diff_key($body['data'], array_flip(['key', '__meta', '__label', '__related']));
        $data['title'] = 'There and Back Again';

        [$status, , $response] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], $data, ['If-Match' => '"' . $etag . '"']);
        self::assertSame(200, $status);

        $stored = $this->storedBook('hobbit');
        self::assertSame('There and Back Again', $stored['title']);
        self::assertSame('s3cret', $stored['secret'], 'The password field is still stored');
        self::assertSame('hidden', $stored['internal'], 'The security@ field is still stored');
        self::assertSame(['fantasy', 'children'], $stored['genres']);

        // The ETag of the update answer is the one the next show gives.
        $next = trim($response->getHeaderLine('ETag'), '"');
        [, , $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame($next, trim($response->getHeaderLine('ETag'), '"'));
    }

    #[Test]
    public function the_etag_follows_what_the_caller_reads(): void
    {
        $this->seed();

        [, , $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $etag = trim($response->getHeaderLine('ETag'), '"');

        // A field the caller can not read changes: same ETag, so the hash tells nothing about its value, and a save
        // from the earlier view still goes through (it does not write that field).
        $this->rewriteBook('hobbit', ['internal' => 'changed elsewhere', 'secret' => 'other']);
        [, , $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame($etag, trim($response->getHeaderLine('ETag'), '"'));
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['title' => 'Mine'], ['If-Match' => '"' . $etag . '"']);
        self::assertSame(200, $status);
        self::assertSame('changed elsewhere', $this->storedBook('hobbit')['internal']);

        // A field the caller reads changes: the old ETag is stale and the save is refused.
        $this->rewriteBook('hobbit', ['title' => 'Someone else']);
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['title' => 'Mine again'], ['If-Match' => '"' . $etag . '"']);
        self::assertSame(409, $status);
        self::assertSame('Someone else', $this->storedBook('hobbit')['title']);
    }

    #[Test]
    public function an_account_never_gives_its_password_hash_two_factor_secret_or_admin_only_fields(): void
    {
        $folder = self::$root . '/accounts';
        mkdir($folder, 0775, true);
        file_put_contents($folder . '/bilbo.yaml', Yaml::dump([
            'email' => 'bilbo@example.com',
            'fullname' => 'Bilbo Baggins',
            'hashed_password' => '$2y$10$abcdefghijklmnopqrstuuR0123456789abcdefghijklmnopqrstu',
            'twofa_enabled' => true,
            'twofa_secret' => 'JBSWY3DPEHPK3PXP',
            'access' => ['admin' => ['login' => true, 'super' => true]],
            'groups' => ['editors'],
            'state' => 'enabled',
        ]));
        $this->directories['user-accounts'] = new FlexDirectory('user-accounts', 'blueprints://flex/user-accounts.yaml', [
            'enabled' => true,
            'data' => ['storage' => ['options' => ['folder' => self::$relative . '/accounts']]],
        ]);
        $this->granted = ['api.access', 'admin.users.list', 'admin.users.read'];

        [$status, $body] = $this->call('show', ['type' => 'user-accounts', 'key' => 'bilbo']);
        self::assertSame(200, $status);
        self::assertSame('Bilbo Baggins', $body['data']['fullname']);
        foreach (['hashed_password', 'twofa_secret', 'access', 'groups'] as $field) {
            self::assertArrayNotHasKey($field, $body['data'], $field);
        }
        self::assertStringNotContainsString('$2y$', json_encode($body));
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', json_encode($body));
    }

    #[Test]
    public function an_unknown_relation_key_answers_422_in_plain_text(): void
    {
        $this->seed();

        $calls = [
            ['create', ['type' => 'books'], ['title' => 'Emma', 'author' => 'austen']],
            ['update', ['type' => 'books', 'key' => 'dune'], ['author' => 'austen']],
        ];
        foreach ($calls as [$method, $route, $body]) {
            try {
                $this->controller()->{$method}($this->request($route, $body));
                self::fail("{$method} with an unknown author was accepted");
            } catch (ValidationException $e) {
                self::assertSame(422, $e->getStatusCode());
                $prefix = $method === 'create' ? 'Failed to create object: ' : 'Failed to update object: ';
                // As batch results word it: plain text naming the field's label, and the field's key in `errors`.
                self::assertSame($prefix . 'Validation failed: Invalid input in "Author"', $e->getMessage());
                self::assertSame([['field' => 'author', 'message' => 'Invalid input in "Author"']], $e->getValidationErrors());
            }
        }
    }

    #[Test]
    public function a_create_answers_with_the_key_the_storage_gave(): void
    {
        $this->seed();

        // As in 1.4 the storage gives the key; a `key` in the body used to be saved as a stray property and come
        // back as the object's key, so the key the answer named pointed at no object.
        [$status, $body, $response] = $this->call('create', ['type' => 'books'], ['key' => 'emma', 'title' => 'Emma']);
        self::assertSame(201, $status);
        $key = $body['data']['key'];
        self::assertNotSame('emma', $key);
        self::assertStringEndsWith('/flex-objects/books/' . $key, $response->getHeaderLine('Location'));
        self::assertArrayNotHasKey('key', $this->storedBook($key));
        [$status, $shown] = $this->call('show', ['type' => 'books', 'key' => $key]);
        self::assertSame(200, $status);
        self::assertSame($key, $shown['data']['key']);

        // Nor does an update store one.
        $this->call('update', ['type' => 'books', 'key' => 'dune'], ['key' => 'other', 'title' => 'Dune Messiah']);
        self::assertArrayNotHasKey('key', $this->storedBook('dune'));
        self::assertSame('Dune Messiah', $this->storedBook('dune')['title']);
    }

    #[Test]
    public function a_directory_with_a_key_field_takes_the_key_from_it(): void
    {
        $file = self::$root . '/blueprints/tags.yaml';
        file_put_contents($file, "title: Tags\ntype: flex-objects\nform:\n  fields:\n    slug:\n      type: text\n    title:\n      type: text\n");
        $this->directories['tags'] = new FlexDirectory('tags', $file, [
            'enabled' => true,
            'data' => ['storage' => ['class' => \Grav\Framework\Flex\Storage\SimpleStorage::class, 'options' => ['folder' => self::$relative . '/data/tags.json', 'key' => 'slug']]],
            'admin' => ['permissions' => ['flex.tags' => ['type' => 'crudl']]],
        ]);
        $this->granted[] = 'flex.tags.create';
        $this->granted[] = 'flex.tags.read';

        [$status, $body] = $this->call('create', ['type' => 'tags'], ['slug' => 'sci-fi', 'title' => 'Science Fiction']);
        self::assertSame(201, $status);
        self::assertSame('sci-fi', $body['data']['key']);
        self::assertSame('Science Fiction', $this->directories['tags']->getObject('sci-fi')?->getProperty('title'));

        // A second object with the same key is refused instead of replacing the first.
        [$status] = $this->call('create', ['type' => 'tags'], ['slug' => 'sci-fi', 'title' => 'Other']);
        self::assertSame(422, $status);
        self::assertSame('Science Fiction', $this->directories['tags']->getObject('sci-fi')?->getProperty('title'));
    }

    /**
     * @return array<string, mixed>
     */
    private function storedBook(string $key): array
    {
        $file = self::$root . "/data/books/{$key}/item.json";
        self::assertFileExists($file);

        return (array) json_decode((string) file_get_contents($file), true);
    }

    /**
     * Change a stored book behind the API's back, as another request would.
     *
     * @param array<string, mixed> $changes
     */
    private function rewriteBook(string $key, array $changes): void
    {
        $file = self::$root . "/data/books/{$key}/item.json";
        file_put_contents($file, json_encode(array_replace($this->storedBook($key), $changes)));
        $this->directories['books']->clearCache();
        // A fresh directory object, as the next request would have.
        $this->directories['books']->reloadIndex();
    }

    private function controller(): FlexApiController
    {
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

        return $controller;
    }

    /**
     * Call a route on a fresh controller (one per request, as the API builds them) and decode its JSON body.
     *
     * @param array<string, string> $route
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: ResponseInterface|null}
     */
    private function call(string $method, array $route, ?array $body = null, array $headers = []): array
    {
        try {
            $response = $this->controller()->{$method}($this->request($route, $body, $headers));
        } catch (ApiException $e) {
            return [$e->getStatusCode(), [], null];
        }

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true), $response];
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     */
    private function request(array $route, ?array $body = null, array $headers = []): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('authorize')->willReturnCallback(fn (string $action) => $this->super);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([]);
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getHeaderLine')->willReturnCallback(static fn (string $name) => $headers[$name] ?? '');
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => $route,
            'api_user' => $user,
            'json_body' => $body,
            default => $default,
        });

        return $request;
    }
}
