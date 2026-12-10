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
 * own blueprint. A save from that view leaves the fields it never had as they were, and the ETag changes with every
 * stored change.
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
    public function the_etag_changes_with_every_stored_change_without_telling_a_hidden_value(): void
    {
        $this->seed();

        [, , $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $etag = trim($response->getHeaderLine('ETag'), '"');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $etag);

        // A field the caller can not read changes: a new ETag, so a save from the earlier view conflicts.
        $this->rewriteBook('hobbit', ['secret' => 'other']);
        [, , $response] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $next = trim($response->getHeaderLine('ETag'), '"');
        self::assertNotSame($etag, $next);
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['secret' => 'mine'], ['If-Match' => '"' . $etag . '"']);
        self::assertSame(409, $status);
        self::assertSame('other', $this->storedBook('hobbit')['secret']);

        // It is keyed: a hash of the data the caller can see (or could guess) is not it.
        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        $visible = $body['data'];
        unset($visible['__label'], $visible['__related']);
        self::assertNotSame(md5((string) json_encode($visible)), $next);
        $stored = $this->storedBook('hobbit');
        self::assertNotSame(md5((string) json_encode($stored)), $next);

        // Two writers from one view: the first wins, the second conflicts, also when both set the secret.
        [$status, , $response] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['secret' => 'from-b'], ['If-Match' => '"' . $next . '"']);
        self::assertSame(200, $status);
        self::assertNotSame($next, trim($response->getHeaderLine('ETag'), '"'));
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['secret' => 'from-a'], ['If-Match' => '"' . $next . '"']);
        self::assertSame(409, $status);
        self::assertSame('from-b', $this->storedBook('hobbit')['secret']);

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

    #[Test]
    public function a_field_the_caller_may_not_read_is_not_written_for_it_either(): void
    {
        $this->seed();

        // `internal` is behind `security@: admin.super`: left out of the write, also as a dotted path, also when Grav's
        // own current user would pass the rule.
        $this->activeUser(true);
        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['title' => 'T', 'internal' => 'mine', 'internal.x' => 'y']);
        self::assertSame(200, $status);
        self::assertSame('hidden', $this->storedBook('hobbit')['internal']);
        self::assertSame('T', $this->storedBook('hobbit')['title']);

        [$status, $body] = $this->call('create', ['type' => 'books'], ['title' => 'Emma', 'internal' => 'mine']);
        self::assertSame(201, $status);
        self::assertArrayNotHasKey('internal', $this->storedBook($body['data']['key']));

        $this->call('batch', ['type' => 'books'], ['action' => 'update', 'keys' => ['dune'], 'data' => ['internal' => 'mine']]);
        self::assertArrayNotHasKey('internal', $this->storedBook('dune'));
    }

    #[Test]
    public function a_field_the_caller_is_shown_is_written_whatever_grav_s_current_user_may_do(): void
    {
        $this->seed();
        // An API super admin (or a key scoped to the rule) passes `security@: admin.super` in the API; Grav's current
        // user is a guest. Core's check used to drop the field without a word.
        $this->super = true;
        $this->activeUser(false);

        [, $body] = $this->call('show', ['type' => 'books', 'key' => 'hobbit']);
        self::assertSame('hidden', $body['data']['internal']);
        $this->nextRequest();

        [$status] = $this->call('update', ['type' => 'books', 'key' => 'hobbit'], ['internal' => 'changed']);
        self::assertSame(200, $status);
        self::assertSame('changed', $this->storedBook('hobbit')['internal']);

        [$status, $body] = $this->call('create', ['type' => 'books'], ['title' => 'Emma', 'internal' => 'new']);
        self::assertSame(201, $status);
        self::assertSame('new', $this->storedBook($body['data']['key'])['internal']);

        [, $body] = $this->call('batch', ['type' => 'books'], ['action' => 'update', 'keys' => ['dune'], 'data' => ['internal' => 'batch']]);
        self::assertSame([true], array_column($body['data']['results'], 'ok'));
        self::assertSame('batch', $this->storedBook('dune')['internal']);

        // Grav's own user is back afterwards.
        self::assertSame('guest-like', Grav::instance()['user']->get('username'));
    }

    #[Test]
    public function a_list_keeps_the_values_inside_its_entries_the_caller_is_not_sent(): void
    {
        $this->services([
            ['name' => 'Primary', 'api_key' => 'k1', 'cost' => 10],
            ['name' => 'Backup', 'api_key' => 'k2', 'cost' => 20],
            ['name' => 'Spare', 'api_key' => 'k3', 'cost' => 30],
        ]);
        $show = function (): array {
            // Each GET is a request of its own, after the last save.
            $this->nextRequest();
            [, $body, $response] = $this->call('show', ['type' => 'services', 'key' => 'acme']);

            return [$body['data']['connections'], trim($response->getHeaderLine('ETag'), '"')];
        };

        [$connections, $etag] = $show();
        self::assertSame([['name' => 'Primary'], ['name' => 'Backup'], ['name' => 'Spare']], $connections);

        // Admin2's round trip: rename one entry in place, send the whole list back.
        $connections[0]['name'] = 'Primary EU';
        [$status] = $this->call('update', ['type' => 'services', 'key' => 'acme'], ['connections' => $connections], ['If-Match' => '"' . $etag . '"']);
        self::assertSame(200, $status);
        self::assertSame([
            ['name' => 'Primary EU', 'api_key' => 'k1', 'cost' => 10],
            ['name' => 'Backup', 'api_key' => 'k2', 'cost' => 20],
            ['name' => 'Spare', 'api_key' => 'k3', 'cost' => 30],
        ], $this->storedService()['connections']);

        // Move and remove entries: each keeps its own values.
        [$connections] = $show();
        [$status] = $this->call('update', ['type' => 'services', 'key' => 'acme'], ['connections' => [$connections[2], $connections[0]]]);
        self::assertSame(200, $status);
        self::assertSame([['name' => 'Spare', 'api_key' => 'k3', 'cost' => 30], ['name' => 'Primary EU', 'api_key' => 'k1', 'cost' => 10]], $this->storedService()['connections']);

        // A new key typed in for one entry replaces its secret; a guarded value sent is not written.
        [$connections] = $show();
        $connections[1]['api_key'] = 'k1-new';
        $connections[1]['cost'] = 0;
        $connections[0]['name'] = 'Spare 2';
        [$status] = $this->call('update', ['type' => 'services', 'key' => 'acme'], ['connections' => $connections]);
        self::assertSame(200, $status);
        self::assertSame([['name' => 'Spare 2', 'api_key' => 'k3', 'cost' => 30], ['name' => 'Primary EU', 'api_key' => 'k1-new', 'cost' => 10]], $this->storedService()['connections']);

        // Edit an entry and add or remove another in one save: no telling which entry is which, so nothing is written.
        // (An entry replaced at the same position is an edit in place: it keeps that entry's hidden values.)
        [$connections] = $show();
        $connections[0]['name'] = 'Renamed';
        $before = $this->storedService();
        foreach ([[...$connections, ['name' => 'New']], [$connections[0]]] as $sent) {
            try {
                $this->controller()->update($this->request(['type' => 'services', 'key' => 'acme'], ['connections' => $sent]));
                self::fail('An ambiguous list was written');
            } catch (ValidationException $e) {
                self::assertSame(422, $e->getStatusCode());
                self::assertSame('connections', $e->getValidationErrors()[0]['field']);
            }
        }
        self::assertSame($before, $this->storedService());

        // A dotted path into an entry is no way around it.
        $this->call('update', ['type' => 'services', 'key' => 'acme'], ['connections.0.cost' => 99]);
        self::assertSame(30, $this->storedService()['connections'][0]['cost']);
    }

    /**
     * A directory whose `connections` list holds a password and a guarded field in each entry.
     *
     * @param list<array<string, mixed>> $connections
     */
    private function services(array $connections): void
    {
        // `array: true` is what the `list` field type this plugin registers gives every list.
        $file = self::$root . '/blueprints/services.yaml';
        file_put_contents($file, "title: Services\ntype: flex-objects\nform:\n  fields:\n    title:\n      type: text\n    connections:\n      type: list\n      array: true\n      fields:\n        .name:\n          type: text\n        .api_key:\n          type: password\n        .cost:\n          type: number\n          security@: admin.super\n");
        $this->directories['services'] = new FlexDirectory('services', $file, [
            'enabled' => true,
            'data' => ['storage' => ['class' => \Grav\Framework\Flex\Storage\FolderStorage::class, 'options' => ['folder' => self::$relative . '/data/services']]],
            'admin' => ['permissions' => ['flex.services' => ['type' => 'crudl']]],
        ]);
        mkdir(self::$root . '/data/services/acme', 0775, true);
        file_put_contents(self::$root . '/data/services/acme/item.json', json_encode(['title' => 'Acme', 'connections' => $connections]));
        array_push($this->granted, 'flex.services.read', 'flex.services.update', 'flex.services.list');
    }

    /**
     * The directories as the next request finds them: no object loaded yet.
     */
    private function nextRequest(): void
    {
        foreach ($this->directories as $directory) {
            $directory->clearCache();
            $directory->reloadIndex();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function storedService(): array
    {
        return (array) json_decode((string) file_get_contents(self::$root . '/data/services/acme/item.json'), true);
    }

    /**
     * Grav's own current user, which passes every `authorize()` or none.
     */
    private function activeUser(bool $passes): void
    {
        $user = new class (['username' => 'guest-like'], static fn () => new \Grav\Common\Data\Blueprint()) extends \Grav\Common\User\DataUser\User {
            public static bool $passes = false;

            public function authorize(string $action, ?string $scope = null): ?bool
            {
                return self::$passes;
            }
        };
        $user::$passes = $passes;
        $grav = Grav::instance();
        unset($grav['user']);
        $grav['user'] = $user;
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
