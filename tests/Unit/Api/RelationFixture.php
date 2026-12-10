<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\FlexObject;
use Grav\Common\Flex\Types\Generic\GenericCollection;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRelation;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * A site of Flex directories for the relation tests: authors, genres, books (author restrict, genres nullify, an
 * editor whose inverse is hidden) and reviews (book cascade), each a directory mock with a real {@see GenericIndex}
 * over its rows, so index-only work and object loads can be told apart.
 *
 * `$loads[type]` counts the objects loaded per directory, `$batches[type]` the batches they were loaded in.
 */
trait RelationFixture
{
    /** @var array<string, array{fields: array<string, array<string, mixed>>, rows: array<string, array<string, mixed>>, config: array<string, mixed>, index: list<string>}> */
    private array $site = [];
    /** @var array<string, FlexDirectory&MockObject> */
    private array $directories = [];
    /** @var array<string, int> */
    private array $loads = [];
    /** @var array<string, int> */
    private array $batches = [];
    private bool $super = true;
    /** @var list<string> Permissions of a caller that is not a super admin. */
    private array $granted = [];
    /** @var list<string>|null */
    private ?array $scopes = null;
    private FlexApiController&MockObject $controller;
    /** @var list<array{0: string, 1: array<string, mixed>}> Saves and deletes the objects saw: [action, data]. */
    private array $writes = [];
    /** @var (\Closure(FlexObject): array<string, mixed>)|null Another delete plan than the site's, see plan(). */
    private ?\Closure $planFor = null;
    /** Thrown by every object's delete(), as core does when the plan changed under the request. */
    private ?\Throwable $deleteError = null;

    private function buildSite(): void
    {
        $this->site = [
            'authors' => [
                'fields' => ['name' => ['type' => 'text'], 'secret' => ['type' => 'password']],
                'rows' => [
                    'tolkien' => ['name' => 'J.R.R. Tolkien', 'secret' => 'x'],
                    'herbert' => ['name' => 'Frank Herbert', 'secret' => 'y'],
                    'le-guin' => ['name' => 'Ursula K. Le Guin', 'secret' => 'z'],
                ],
                'config' => ['admin.list.fields' => ['name' => null]],
                'index' => [],
            ],
            'genres' => [
                'fields' => ['title' => ['type' => 'text']],
                'rows' => ['fantasy' => ['title' => 'Fantasy'], 'scifi' => ['title' => 'Science Fiction'], 'crime' => ['title' => 'Crime']],
                'config' => ['admin.list.fields' => ['title' => null]],
                'index' => [],
            ],
            'books' => [
                'fields' => [
                    'title' => ['type' => 'text'],
                    'author' => ['type' => 'relation', 'to' => 'authors'],
                    'genres' => ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'on_delete' => 'nullify'],
                    'editor' => ['type' => 'relation', 'to' => 'authors', 'inverse' => false],
                    'year' => ['type' => 'number', 'index' => true],
                    'notes' => ['type' => 'text'],
                ],
                'rows' => [
                    'hobbit' => ['title' => 'The Hobbit', 'author' => 'tolkien', 'genres' => ['fantasy', 'gone'], 'editor' => 'herbert', 'year' => 1937, 'notes' => 'b'],
                    'dune' => ['title' => 'Dune', 'author' => 'herbert', 'genres' => ['scifi'], 'year' => 1965, 'notes' => 'a'],
                    'lotr' => ['title' => 'The Lord of the Rings', 'author' => 'tolkien', 'genres' => ['fantasy'], 'year' => 1954, 'notes' => 'c'],
                    'anon' => ['title' => 'Anonymous', 'year' => 1965, 'notes' => 'a'],
                ],
                'config' => ['admin.list.fields' => ['title' => null, 'author' => null, 'genres' => null, 'year' => null]],
                'index' => ['author', 'genres', 'editor', 'year'],
            ],
            'reviews' => [
                'fields' => ['title' => ['type' => 'text'], 'book' => ['type' => 'relation', 'to' => 'books', 'on_delete' => 'cascade']],
                'rows' => ['r1' => ['title' => 'Great', 'book' => 'hobbit'], 'r2' => ['title' => 'Long', 'book' => 'lotr']],
                'config' => ['admin.list.fields' => ['title' => null, 'book' => null]],
                'index' => ['book'],
            ],
        ];
    }

    /**
     * Relations of a type, from the `type: relation` fields, as core builds them.
     *
     * @return array<string, FlexRelation>
     */
    private function relationsOf(string $type): array
    {
        $list = [];
        foreach ($this->site[$type]['fields'] as $name => $field) {
            if (($field['type'] ?? null) === 'relation') {
                $inverse = array_key_exists('inverse', $field) ? ($field['inverse'] ?: null) : $type;
                $list[$name] = new FlexRelation($name, $type, $name, $field['to'], !empty($field['multiple']), $field['on_delete'] ?? 'restrict', $inverse);
            }
        }

        return $list;
    }

    private function boot(): void
    {
        $this->directories = [];
        foreach (array_keys($this->site) as $type) {
            $this->directories[$type] = $this->directoryMock($type);
        }

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(fn (string $type) => $this->directories[$type] ?? null);
        $flex->method('getDirectories')->willReturnCallback(fn () => $this->directories);
        $flex->method('getInverseRelations')->willReturnCallback(function (string $target): array {
            $list = [];
            foreach (array_keys($this->site) as $type) {
                foreach ($this->relationsOf($type) as $relation) {
                    if ($relation->targetType === $target && $relation->inverse !== null && !isset($list[$relation->inverse])) {
                        $list[$relation->inverse] = $relation;
                    }
                }
            }

            return $list;
        });
        $flex->method('getRelationsTo')->willReturnCallback(function (string $target): array {
            $list = [];
            foreach (array_keys($this->site) as $type) {
                foreach ($this->relationsOf($type) as $relation) {
                    if ($relation->targetType === $target) {
                        $list[] = $relation;
                    }
                }
            }

            return $list;
        });

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'flex_objects' ? $flex : null);

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'translateLabel', 'hasPermission', 'resolvePermission', 'fireAdminEvent', 'getPermissionResolver', 'planDelete'])
            ->getMock();
        $this->controller->method('planDelete')->willReturnCallback(fn ($object) => $this->planFor ? ($this->planFor)($object) : $this->plan($object));
        $this->controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        // As the real one: the super tiers are exact grants (an `api.super` account does not hold `admin.super`).
        $this->controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true)
            || ($this->super && !in_array($permission, ['admin.super', 'api.super'], true)));
        $this->controller->method('resolvePermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $this->controller->method('translateLabel')->willReturnArgument(0);
        $resolver = $this->createMock(PermissionResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $resolver->method('resolveExact')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true) ? true : null);
        $this->controller->method('getPermissionResolver')->willReturn($resolver);
    }

    private function directoryMock(string $type): FlexDirectory&MockObject
    {
        $site = $this->site[$type];
        $config = $site['config'] + ['admin.permissions' => ["flex.{$type}" => ['type' => 'crudl']]];

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('get')->willReturnCallback(fn (string $name) => $this->site[$type]['fields'][$name] ?? null);
        $schema->method('getState')->willReturn(['items' => []]);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);
        $blueprint->method('init')->willReturnSelf();
        $blueprint->method('fields')->willReturnCallback(fn () => $this->site[$type]['fields']);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('getTitle')->willReturn(ucfirst($type));
        $directory->method('isEnabled')->willReturn(true);
        $directory->method('getBlueprint')->willReturn($blueprint);
        $directory->method('getSearchProperties')->willReturn([]);
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $config[$key] ?? $default);
        $directory->method('getRelations')->willReturnCallback(fn () => $this->relationsOf($type));
        $directory->method('getRelation')->willReturnCallback(fn (string $name) => $this->relationsOf($type)[$name] ?? null);
        $directory->method('getRelationFields')->willReturnCallback(fn () => array_map(static fn (FlexRelation $r) => $r->multiple, $this->relationsOf($type)));
        $directory->method('getIndexFields')->willReturnCallback(fn () => $this->site[$type]['index']);
        // As core with a label template of `{{ object.title }}{{ object.name }}` (or `$site[type]['label']`, a list
        // of fields): each field read through the reader the API passes, the key when none has a value.
        $directory->method('getObjectLabel')->willReturnCallback(function ($object, ?callable $reader = null) use ($type): string {
            $reader ??= fn (string $field) => Utils::getDotNotation($this->site[$type]['rows'][$object->getKey()] ?? [], $field);
            foreach ($this->site[$type]['label'] ?? ['title', 'name'] as $field) {
                $value = $reader($field);
                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }

            return (string) $object->getKey();
        });
        $directory->method('getCollectionClass')->willReturn(GenericCollection::class);
        $directory->method('createObject')->willReturnCallback(fn () => $this->objectMock($type, '', []));
        $directory->method('getCollection')->willReturnCallback(fn (?array $keys = null) => $this->index($type, $keys));
        $directory->method('getIndex')->willReturnCallback(fn (?array $keys = null) => $this->index($type, $keys));
        $directory->method('getObject')->willReturnCallback(fn ($key) => isset($this->site[$type]['rows'][(string) $key]) ? $this->objectMock($type, (string) $key, $this->site[$type]['rows'][(string) $key]) : null);
        $directory->method('loadObjects')->willReturnCallback(function (array $entries) use ($type): array {
            $this->batches[$type] = ($this->batches[$type] ?? 0) + 1;
            $list = [];
            foreach (array_keys($entries) as $key) {
                $key = (string) $key;
                if (isset($this->site[$type]['rows'][$key])) {
                    $this->loads[$type] = ($this->loads[$type] ?? 0) + 1;
                    $list[$key] = $this->objectMock($type, $key, $this->site[$type]['rows'][$key]);
                }
            }

            return $list;
        });
        $directory->method('loadCollection')->willReturnCallback(fn (array $entries) => $this->collectionMock($type, $directory->loadObjects($entries)));

        return $directory;
    }

    /**
     * The directory index: one entry per row with the index field values, the way core writes them
     * (FlexIndex::addIndexFields()): relation fields as FlexRelation::indexValue() reads them, a value that is not
     * null, a scalar or a list of scalars as null with the field listed under `__unindexed`.
     *
     * @param list<string>|null $keys
     */
    private function index(string $type, ?array $keys = null): GenericIndex
    {
        $relations = $this->relationsOf($type);
        $entries = [];
        foreach ($this->site[$type]['rows'] as $key => $row) {
            $entry = ['key' => (string) $key, 'storage_key' => (string) $key, 'storage_timestamp' => 1];
            foreach ($this->site[$type]['index'] as $field) {
                $value = Utils::getDotNotation($row, $field);
                if (isset($relations[$field])) {
                    $value = FlexRelation::indexValue($value, $relations[$field]->multiple);
                } elseif (is_array($value) && (!array_is_list($value) || array_filter($value, static fn ($item) => $item !== null && !is_scalar($item)))) {
                    $value = null;
                    $entry['__unindexed'][] = $field;
                }
                $entry[$field] = $value;
            }
            $entries[(string) $key] = $entry;
        }
        $index = new GenericIndex($entries, $this->directories[$type]);

        return $keys !== null ? $index->select($keys) : $index;
    }

    /**
     * @param array<string, FlexObject> $objects
     */
    private function collectionMock(string $type, array $objects): GenericCollection&MockObject
    {
        $collection = $this->createMock(GenericCollection::class);
        $collection->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator($objects));
        $collection->method('count')->willReturn(count($objects));
        $collection->method('getKeys')->willReturn(array_map('strval', array_keys($objects)));
        $collection->method('filter')->willReturnCallback(fn (callable $test) => $this->collectionMock($type, array_filter($objects, $test)));
        $collection->method('select')->willReturnCallback(function (array $keys) use ($type, $objects) {
            $list = [];
            foreach ($keys as $key) {
                if (isset($objects[$key])) {
                    $list[$key] = $objects[$key];
                }
            }

            return $this->collectionMock($type, $list);
        });
        $collection->method('slice')->willReturnCallback(static fn (int $offset, ?int $length = null) => array_slice($objects, $offset, $length, true));
        $collection->method('sort')->willReturnSelf();
        $collection->method('search')->willReturnSelf();

        return $collection;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function objectMock(string $type, string $key, array $row): FlexObject&MockObject
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getKey')->willReturn($key);
        $object->method('getFlexType')->willReturn($type);
        $object->method('getStorageKey')->willReturn($key);
        $object->method('jsonSerialize')->willReturnCallback(fn () => $this->site[$type]['rows'][$key] ?? $row);
        $value = fn (string $name) => Utils::getDotNotation($this->site[$type]['rows'][$key] ?? $row, $name);
        $object->method('getFormValue')->willReturnCallback($value);
        $object->method('getNestedProperty')->willReturnCallback($value);
        $object->method('getProperty')->willReturnCallback($value);
        $object->method('getFlexDirectory')->willReturnCallback(fn () => $this->directories[$type]);
        $object->method('update')->willReturnCallback(function (array $data) use ($object, $type, $key) {
            $this->writes[] = ['update', $type, $key, $data];

            return $object;
        });
        $object->method('save')->willReturnCallback(function () use ($object, $type, $key) {
            $this->writes[] = ['save', $type, $key];

            return $object;
        });
        $object->method('delete')->willReturnCallback(function () use ($object, $type, $key) {
            if ($this->deleteError) {
                throw $this->deleteError;
            }
            $this->writes[] = ['delete', $type, $key];

            return $object;
        });

        return $object;
    }

    /**
     * What the delete plan of an object is in this site (see FlexDeletePlan): its blockers, nullified and cascaded
     * relations. Tests that need another plan set `$planFor`.
     *
     * @return array{blocked: bool, too_large: bool, writes: int, blockers: list<array<string, mixed>>, nullified: list<array<string, mixed>>, cascaded: list<array<string, mixed>>}
     */
    private function plan($object): array
    {
        $plan = ['blocked' => false, 'too_large' => false, 'writes' => 0, 'blockers' => [], 'nullified' => [], 'cascaded' => []];
        $target = $object->getFlexType();
        foreach (array_keys($this->site) as $type) {
            foreach ($this->relationsOf($type) as $relation) {
                if ($relation->targetType !== $target) {
                    continue;
                }
                $keys = [];
                foreach ($this->site[$type]['rows'] as $key => $row) {
                    if (in_array((string) $object->getKey(), FlexRelation::keysFromValue($row[$relation->field] ?? null, $relation->multiple), true)) {
                        $keys[] = (string) $key;
                    }
                }
                if ($keys === []) {
                    continue;
                }
                $group = match ($relation->onDelete) {
                    'restrict' => 'blockers',
                    'nullify' => 'nullified',
                    default => 'cascaded',
                };
                $plan[$group][] = ['relation' => $relation, 'keys' => $keys, 'count' => count($keys)];
                if ($group !== 'blockers') {
                    $plan['writes'] += count($keys);
                }
            }
        }
        $plan['blocked'] = $plan['blockers'] !== [];

        return $plan;
    }

    /**
     * A caller that is not a super admin, with these permissions (`api.access` is added).
     */
    private function caller(string ...$permissions): void
    {
        $this->super = false;
        $this->granted = ['api.access', ...$permissions];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $route
     * @param array<string, mixed>|null $body
     */
    private function request(array $query = [], array $route = [], ?array $body = null, array $headers = []): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getHeaderLine')->willReturnCallback(static fn (string $name) => $headers[$name] ?? '');
        $request->method('getAttribute')->willReturnCallback(fn (string $name, $default = null) => match ($name) {
            'route_params' => $route,
            'api_user' => $user,
            'api_key_scopes' => $this->scopes ?? $default,
            default => $default,
        });

        return $request;
    }

    /**
     * Call a route method and decode its JSON body.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $route
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: array<string, mixed>, 2: ResponseInterface}
     */
    private function call(string $method, array $route, array $query = [], ?array $body = null, array $headers = []): array
    {
        $response = $this->controller->{$method}($this->request($query, $route, $body, $headers));
        $decoded = json_decode((string) $response->getBody(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : [], $response];
    }

    /**
     * Call a private controller method.
     *
     * @param mixed ...$args
     * @return mixed
     */
    private function invoke(string $method, ...$args)
    {
        return (new ReflectionMethod($this->controller, $method))->invoke($this->controller, ...$args);
    }
}
