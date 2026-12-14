<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Relations between directories in the Flex API (Flex Objects 2.0 with Grav 2.2.43): labels and related stubs on
 * every object, `include=`, the metadata `relations` block and the write rule for relation fields.
 *
 * A relation never tells the caller about an object, label or key it could not already read: a stub gets the
 * target's label (or `missing`) only when the caller may list the target, a relation field `FieldAccess` blocks
 * gets no stub, and an included object is cut down to what the caller may see of the target.
 */
trait ServesRelations
{
    /**
     * Relation fields of a directory by dotted field name. Empty on Grav before 2.2.43.
     *
     * @return array<string, FlexRelation>
     */
    private function relationFields(FlexDirectory $directory): array
    {
        if (!method_exists($directory, 'getRelations')) {
            return [];
        }

        try {
            $relations = $directory->getRelations();
        } catch (\Throwable $e) {
            return [];
        }

        $list = [];
        foreach ($relations as $relation) {
            if ($relation instanceof FlexRelation) {
                $list[$relation->field] = $relation;
            }
        }

        return $list;
    }

    /**
     * The relation fields of a directory the caller gets back: not blocked by its {@see FieldAccess}, and among
     * `$columns` when given.
     *
     * @param list<string>|null $columns
     * @return list<string>
     */
    private function visibleRelationFields(FlexDirectory $directory, FieldAccess $access, ?array $columns = null): array
    {
        $fields = [];
        foreach (array_keys($this->relationFields($directory)) as $field) {
            if (!$access->isBlocked($field) && ($columns === null || in_array($field, $columns, true))) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    private function targetDirectory(FlexRelation $relation): ?FlexDirectory
    {
        $target = $this->getFlex()->getDirectory($relation->targetType);

        return $target && $target->isEnabled() ? $target : null;
    }

    /**
     * Whether the caller may list a directory through the generic routes: what a relation needs before it shows a
     * label, an included object or the related list.
     */
    private function mayList(?FlexDirectory $directory, ServerRequestInterface $request): bool
    {
        return $directory !== null
            && !in_array($directory->getFlexType(), self::DEDICATED_ONLY_TYPES, true)
            && $this->hasFlexPermission($request, $directory, 'list');
    }

    /**
     * How this caller sees the objects of a directory by name: core's label ({@see FlexDirectory::getObjectLabel()})
     * built only from fields the caller may see there, the paths its {@see FieldAccess} blocks left out and, without
     * `read`, everything but the list columns. A caller who may not list the directory gets the key, and so does
     * one whose label would need a field it can not see. Worked out once per directory and request.
     *
     * @return \Closure(FlexObjectInterface): string
     */
    private function labeler(FlexDirectory $directory, ServerRequestInterface $request): \Closure
    {
        $keyOnly = static fn (FlexObjectInterface $object): string => (string) $object->getKey();
        if (!self::labelsTakeReader() || !$this->mayList($directory, $request)) {
            return $keyOnly;
        }

        $access = $this->fieldInfo($directory, $request)['access'];
        $mayRead = $this->hasFlexPermission($request, $directory, 'read') && !$access->hasFailed();
        $visible = static function (string $field) use ($access, $mayRead): bool {
            if (!FieldAccess::isPlainName($field) || $access->isBlocked($field)) {
                return false;
            }
            if ($mayRead) {
                return true;
            }
            // A list column, or a path inside one (the column returns it, stripped of what is blocked).
            $parts = explode('.', $field);
            for ($i = count($parts); $i > 0; $i--) {
                if ($access->isListColumn(implode('.', array_slice($parts, 0, $i)))) {
                    return true;
                }
            }

            return false;
        };

        return function (FlexObjectInterface $object) use ($directory, $visible): string {
            $reader = function (string $field) use ($object, $visible): mixed {
                if ($field === 'key') {
                    return $object->getKey();
                }

                return $visible($field) ? $this->getObjectValue($object, $field) : null;
            };

            return $directory->getObjectLabel($object, $reader);
        };
    }

    /**
     * Whether core's object label takes a value reader (Grav 2.2.43). Without one a label could use any field, so
     * the API answers keys instead.
     */
    private static function labelsTakeReader(): bool
    {
        static $takes = null;
        if ($takes === null) {
            try {
                $takes = (new \ReflectionMethod(FlexDirectory::class, 'getObjectLabel'))->getNumberOfParameters() > 1;
            } catch (\ReflectionException $e) {
                $takes = false;
            }
        }

        return $takes;
    }

    private function directoryTitle(FlexDirectory $directory): string
    {
        try {
            $title = $this->flexDirectoryTitle($directory, $directory->getConfig('admin.menu.list.title'));
        } catch (\Throwable $e) {
            $title = '';
        }

        return $title !== '' ? $title : $this->translateLabel($directory->getFlexType());
    }

    /**
     * Objects of a directory by key, loaded in one batch, the way the list endpoint reads `keys=`. Keys that do not
     * exist are left out.
     *
     * @param list<string> $keys
     * @return array<string, FlexObjectInterface>
     */
    private function loadByKeys(FlexDirectory $directory, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $list = [];
        try {
            foreach ($directory->getCollection($keys) as $object) {
                if ($object instanceof FlexObjectInterface) {
                    $list[(string) $object->getKey()] = $object;
                }
            }
        } catch (\Throwable $e) {
            // A broken target storage: the stubs say `missing`, the doctor says why.
        }

        return $list;
    }

    /**
     * Relation fields named by `include=a,b` among the ones the response returns: at most
     * {@see INCLUDE_NAME_LIMIT} names, unknown ones ignored.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private function includeNames(ServerRequestInterface $request, array $fields): array
    {
        $raw = $request->getQueryParams()['include'] ?? null;
        if (is_array($raw)) {
            $raw = implode(',', array_filter($raw, 'is_string'));
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $names = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), 'strlen'))), 0, self::INCLUDE_NAME_LIMIT);

        return array_values(array_intersect($names, $fields));
    }

    /**
     * `__label` and `__related` of objects of one directory, worked out in one batch: the targets each response
     * needs are loaded once per target directory, never per object.
     *
     * A stub is `{ key }`, plus `label` or `missing: true` when the caller may list the target, for the first
     * {@see RELATED_LABEL_LIMIT} keys of a field. Fields in `$include` also get `object`, the target as this caller
     * may see it, for the first {@see INCLUDE_OBJECT_LIMIT} keys; included objects never get includes of their own.
     *
     * @param array<array-key, FlexObjectInterface> $objects
     * @param list<string> $fields Relation fields the response returns to the caller.
     * @param list<string> $include
     * @return array<string, array<string, mixed>> `__label` and `__related` by object key.
     */
    private function relationData(FlexDirectory $directory, array $objects, array $fields, ServerRequestInterface $request, array $include = []): array
    {
        $relations = array_intersect_key($this->relationFields($directory), array_flip($fields));

        // The keys every object holds, and per target directory the ones to load.
        $keys = [];
        $targets = [];
        $wanted = [];
        foreach ($relations as $field => $relation) {
            $target = $this->targetDirectory($relation);
            $targets[$field] = $this->mayList($target, $request) ? $target : null;
            foreach ($objects as $object) {
                $list = FlexRelation::keysFromValue($this->getObjectValue($object, $field), $relation->multiple);
                $keys[$field][(string) $object->getKey()] = $list;
                if ($targets[$field] !== null) {
                    $wanted[$relation->targetType]['directory'] = $targets[$field];
                    foreach (array_slice($list, 0, self::RELATED_LABEL_LIMIT) as $key) {
                        $wanted[$relation->targetType]['keys'][$key] = true;
                    }
                }
            }
        }

        $loaded = [];
        $labels = [];
        foreach ($wanted as $type => $batch) {
            $loaded[$type] = $this->loadByKeys($batch['directory'], array_map('strval', array_keys($batch['keys'] ?? [])));
            $labels[$type] = $this->labeler($batch['directory'], $request);
        }

        // The included objects, serialized once per target directory.
        $included = [];
        foreach ($include as $field) {
            $target = $targets[$field] ?? null;
            if ($target === null) {
                continue;
            }
            $type = $relations[$field]->targetType;
            $members = [];
            foreach ($keys[$field] as $list) {
                foreach (array_slice($list, 0, self::INCLUDE_OBJECT_LIMIT) as $key) {
                    if (isset($loaded[$type][$key]) && !isset($included[$type][$key])) {
                        $members[$key] = $loaded[$type][$key];
                    }
                }
            }
            $included[$type] = ($included[$type] ?? []) + $this->includedObjects($target, $members, $request);
        }

        $label = $this->labeler($directory, $request);
        $result = [];
        foreach ($objects as $object) {
            $objectKey = (string) $object->getKey();
            $related = [];
            foreach ($relations as $field => $relation) {
                $type = $relation->targetType;
                $target = $targets[$field];
                $stubs = [];
                foreach ($keys[$field][$objectKey] as $i => $key) {
                    $stub = ['key' => $key];
                    if ($target !== null && $i < self::RELATED_LABEL_LIMIT) {
                        $found = $loaded[$type][$key] ?? null;
                        if ($found !== null) {
                            $stub['label'] = $labels[$type]($found);
                        } else {
                            $stub['missing'] = true;
                        }
                    }
                    if ($i < self::INCLUDE_OBJECT_LIMIT && in_array($field, $include, true) && isset($included[$type][$key])) {
                        $stub['object'] = $included[$type][$key];
                    }
                    $stubs[] = $stub;
                }
                $related[$field] = $relation->multiple ? $stubs : ($stubs[0] ?? null);
            }

            $result[$objectKey] = ['__label' => $label($object)];
            if ($relations !== []) {
                $result[$objectKey]['__related'] = $related;
            }
        }

        return $result;
    }

    /**
     * Target objects for `include=`, as this caller may see them: with `read` as `show` serializes them (without the
     * paths the target's {@see FieldAccess} blocks), with `list` only as rows of the target's list. Both carry their
     * own `__label` and `__related`, but no includes.
     *
     * @param array<string, FlexObjectInterface> $objects
     * @return array<string, array<string, mixed>>
     */
    private function includedObjects(FlexDirectory $target, array $objects, ServerRequestInterface $request): array
    {
        if ($objects === []) {
            return [];
        }

        $access = $this->fieldInfo($target, $request)['access'];
        $mayRead = $this->hasFlexPermission($request, $target, 'read') && !$access->hasFailed();
        $columns = array_map('strval', array_keys((array) ($target->getConfig('admin.list.fields') ?? [])));
        $extra = $this->relationData($target, $objects, $this->visibleRelationFields($target, $access, $mayRead ? null : $columns), $request);

        $list = [];
        foreach ($objects as $key => $object) {
            $data = $mayRead
                ? $access->stripRow($this->serializeObject($object))
                : $this->serializeForList($object, $columns, null, [], $access, false);
            $list[(string) $key] = array_merge($data, $extra[(string) $key] ?? []);
        }

        return $list;
    }

    /**
     * An object response (`show`, `create`, `update`): the object's data with `__label`, and `__related` for every
     * relation field the caller may see, plus `include=` targets.
     *
     * @return array<string, mixed>
     */
    private function objectBody(FlexDirectory $directory, FlexObjectInterface $object, ServerRequestInterface $request): array
    {
        $access = $this->fieldInfo($directory, $request)['access'];
        $fields = $this->visibleRelationFields($directory, $access);
        $extra = $this->relationData($directory, [$object], $fields, $request, $this->includeNames($request, $fields));

        $data = $this->readableObjectData($directory, $object, $request);
        // The language the object shows and the status of its translations (not in the ETag, see objectEtag()).
        $data['__meta'] = (is_array($data['__meta'] ?? null) ? $data['__meta'] : []) + $this->translationMeta($directory, $object, $access);

        return array_merge($data, $extra[(string) $object->getKey()] ?? []);
    }

    /**
     * The ETag of an object: a keyed hash (HMAC with the site's own secret) of its stored data, its key and the data the
     * caller gets back. It changes with every stored change, also to a field the caller can not read (a save from an
     * older view then conflicts instead of writing over it), and with the caller's view, while a caller who does not
     * know the key can't use it to guess a value it is not sent. `__label` and `__related` are not in it, so a label
     * changed elsewhere never makes a save fail its If-Match check. Used for both the ETag header and the check.
     *
     * A translatable object's source view leaves its translations out, and a language view (`?lang=`) is hashed over
     * that language's own values only ({@see translationEtag()}), so editors of different languages never conflict.
     */
    private function objectEtag(FlexDirectory $directory, FlexObjectInterface $object, ServerRequestInterface $request): string
    {
        if ($object instanceof \Grav\Framework\Flex\FlexObject && method_exists($object, 'isTranslation') && $object->isTranslation()) {
            return $this->translationEtag($directory, $object);
        }

        $data = $object->jsonSerialize();
        // The source view: its translations are not part of it, so saving one never conflicts with an edit here.
        if (is_array($data)) {
            unset($data[FieldAccess::OVERLAY]);
        }
        $view = $this->generateEtag($this->readableObjectData($directory, $object, $request));
        $json = json_encode([$directory->getFlexType(), (string) $object->getKey(), is_array($data) ? $data : [], $view], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return substr(hash_hmac('sha256', (string) $json, self::etagKey()), 0, 32);
    }

    /**
     * The key of {@see objectEtag()}: derived from the site's secret, so it is never the secret itself.
     */
    private static function etagKey(): string
    {
        static $key = null;

        return $key ??= hash_hmac('sha256', 'flex-objects:etag', \Grav\Common\Security::getNonceKey());
    }

    /**
     * An object's data as `show`, `create` and `update` return it: {@see serializeObject()} without the credentials,
     * password fields and fields whose `security@` the caller fails, as the list endpoints leave them out. When the
     * blueprint can not be initialised nobody can tell which fields those are, so only the list columns come back.
     *
     * @return array<string, mixed>
     */
    private function readableObjectData(FlexDirectory $directory, FlexObjectInterface $object, ServerRequestInterface $request): array
    {
        $access = $this->fieldInfo($directory, $request)['access'];
        if ($access->hasFailed()) {
            $columns = array_map('strval', array_keys((array) ($directory->getConfig('admin.list.fields') ?? [])));

            return ['__meta' => $this->objectMeta($object)] + $this->serializeForList($object, $columns, null, [], $access, false);
        }

        return $access->stripRow($this->serializeObject($object));
    }

    /**
     * The `relations` block of the directory metadata: the relation fields of the directory the caller may see
     * (`forward`), and the relations of other directories pointing at it whose source the caller may list and
     * filter by that field (`inverse`), each with the panel Admin2's detail table renders.
     *
     * @return array{forward: list<array<string, mixed>>, inverse: list<array<string, mixed>>}
     */
    private function relationsMetadata(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $user = $this->getUser($request);
        $access = $this->fieldInfo($directory, $request)['access'];

        $forward = [];
        foreach ($this->relationFields($directory) as $field => $relation) {
            if ($access->isBlocked($field)) {
                continue;
            }
            $target = $this->targetDirectory($relation);
            $can = $target ? $this->directoryCapabilities($target, $user, $request) : [];
            $forward[] = [
                'name'      => $field,
                'to'        => $relation->targetType,
                'to_title'  => $target ? $this->directoryTitle($target) : $relation->targetType,
                'multiple'  => $relation->multiple,
                'on_delete' => $relation->onDelete,
                'inverse'   => $relation->inverse,
                'can'       => ['list' => $can['list'] ?? false, 'read' => $can['read'] ?? false, 'create' => $can['create'] ?? false],
            ];
        }

        $inverse = [];
        foreach ($this->usableInverseRelations($directory, $request) as $name => [$relation, $source]) {
            $title = $this->directoryTitle($source);
            $panel = $this->normalizeDetailConfig($directory, [
                'enabled'  => true,
                'title'    => $title,
                'label'    => $title,
                'actions'  => !in_array($source->getFlexType(), self::DEDICATED_WRITE_ONLY_TYPES, true),
                'relation' => ['type' => $source->getFlexType(), 'local_key' => 'key', 'foreign_key' => $relation->field],
            ], $user, $request);

            $inverse[] = [
                'name'       => (string) $name,
                'from'       => $source->getFlexType(),
                'from_title' => $title,
                'field'      => $relation->field,
                'multiple'   => $relation->multiple,
                'on_delete'  => $relation->onDelete,
                'can'        => ['list' => true, 'create' => $this->directoryCapabilities($source, $user, $request)['create']],
                'panel'      => $panel !== null ? $this->translateConfigLabels($panel) : null,
            ];
        }

        return ['forward' => $forward, 'inverse' => $inverse];
    }

    /**
     * GET /flex-objects/{type}/{key}/related/{name}: the objects a relation of the object leads to, as rows of their
     * own directory's list (its columns, `__label`, `__related`, `__media`), with the same `page`, `per_page`, `sort`,
     * `order`, `search`, `filters[...]`, `fields` and `include` as that list, plus `meta.related`.
     *
     * - Forward (`name` is a relation field of `{type}`): the targets in stored order unless sorted, missing keys
     *   left out. The caller has to see the field (`read`, or `list` when it is a list column) and list the target.
     * - Inverse (`name` is an inverse name on `{type}`): the source objects whose field holds `{key}`. The caller has
     *   to list the source and filter it by that field.
     *
     * A caller who may not list `{type}` gets a 404, so the route tells nothing about which keys exist. A name the
     * caller may not use is a 404 too, the same as an unknown one, and lists only the relations it may use: a
     * relation to or from a directory the caller can not see is never named, nor the permission it lacks.
     */
    public function related(ServerRequestInterface $request): ResponseInterface
    {
        $type = (string) $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $key = (string) $this->getRouteParam($request, 'key');
        if (!$this->mayList($directory, $request)) {
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }
        $object = $this->resolveObject($directory, $request);
        $name = (string) $this->getRouteParam($request, 'name');
        $path = $type . '/' . rawurlencode($key) . '/related/' . rawurlencode($name);

        $forward = $this->usableForwardRelations($directory, $request);
        if (isset($forward[$name])) {
            [$relation, $target] = $forward[$name];
            $keys = FlexRelation::keysFromValue($this->getObjectValue($object, $name), $relation->multiple);

            return $this->listResponse($target, $request, ['keys' => $keys, 'keep_order' => true], [
                'related' => ['name' => $name, 'direction' => 'forward', 'type' => $target->getFlexType(), 'field' => $relation->field, 'multiple' => $relation->multiple],
            ], $path);
        }

        $inverse = $this->usableInverseRelations($directory, $request);
        if (isset($inverse[$name])) {
            [$relation, $source] = $inverse[$name];

            return $this->listResponse($source, $request, ['filter' => [$relation->field => (string) $object->getKey()]], [
                'related' => ['name' => $name, 'direction' => 'inverse', 'type' => $source->getFlexType(), 'field' => $relation->field, 'multiple' => $relation->multiple],
            ], $path);
        }

        $names = [...array_keys($forward), ...array_keys($inverse)];
        throw new NotFoundException(sprintf("'%s' has no relation '%s'. Relations: %s.", $type, $name, $names !== [] ? implode(', ', $names) : 'none'));
    }

    /**
     * Relation fields of a directory the caller may follow with the related list: the field is not blocked, the
     * caller reads it (`read`, or `list` when it is a list column) and may list the target.
     *
     * @return array<string, array{0: FlexRelation, 1: FlexDirectory}>
     */
    private function usableForwardRelations(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $access = $this->fieldInfo($directory, $request)['access'];
        $mayRead = $this->hasFlexPermission($request, $directory, 'read');

        $list = [];
        foreach ($this->relationFields($directory) as $field => $relation) {
            if ($access->isBlocked($field) || (!$mayRead && !$access->isListColumn($field))) {
                continue;
            }
            $target = $this->targetDirectory($relation);
            if ($target !== null && $this->mayList($target, $request)) {
                $list[$field] = [$relation, $target];
            }
        }

        return $list;
    }

    /**
     * Inverse relations of a directory the caller may follow: those the metadata lists (the caller may list the
     * source and filter it by the relation field).
     *
     * @return array<string, array{0: FlexRelation, 1: FlexDirectory}>
     */
    private function usableInverseRelations(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $list = [];
        foreach ($this->getFlex()->getInverseRelations($directory->getFlexType()) as $name => $relation) {
            $source = $this->getFlex()->getDirectory($relation->sourceType);
            if ($source && $source->isEnabled() && $this->mayList($source, $request) && $this->mayFilterRelation($source, $relation, $request)) {
                $list[(string) $name] = [$relation, $source];
            }
        }

        return $list;
    }

    /**
     * Whether the caller may filter the source directory by the relation field: what a backlink (an inverse panel,
     * the related list) runs on.
     */
    private function mayFilterRelation(FlexDirectory $source, FlexRelation $relation, ServerRequestInterface $request): bool
    {
        $access = $this->fieldInfo($source, $request)['access'];

        return $access->canFilter($relation->field, $this->hasFlexPermission($request, $source, 'read'))
            || $access->canFilterExact($relation->field);
    }

    /**
     * A write that changes a relation field needs `list` on the target, so a writer can not find out which keys
     * exist in a directory it can not see (an unknown key is a validation error). An unchanged value passes, but
     * only for a field the caller may read: for one it can not (blocked, or neither `read` nor a list column) any
     * value sent counts as a change, so the answer never tells whether a guess matched the stored value.
     *
     * @param array<string, mixed> $body
     */
    private function assertRelationChangesAllowed(FlexDirectory $directory, ?FlexObjectInterface $object, array $body, ServerRequestInterface $request): void
    {
        $access = null;
        $mayRead = null;
        foreach ($this->relationFields($directory) as $field => $relation) {
            if (!$this->bodyHasField($body, $field)) {
                continue;
            }
            $access ??= $this->fieldInfo($directory, $request)['access'];
            $mayRead ??= $this->hasFlexPermission($request, $directory, 'read') && !$access->hasFailed();
            $readable = !$access->isBlocked($field) && ($mayRead || $access->isListColumn($field));

            $changed = true;
            if ($readable) {
                $new = FlexRelation::keysFromValue($this->bodyGetField($body, $field), $relation->multiple);
                $old = $object !== null ? FlexRelation::keysFromValue($this->getObjectValue($object, $field), $relation->multiple) : [];
                $changed = $new !== $old;
            }
            if ($changed && !$this->mayList($this->targetDirectory($relation), $request)) {
                throw new ForbiddenException("Changing '{$field}' needs permission to list '{$relation->targetType}'.");
            }
        }
    }
}
