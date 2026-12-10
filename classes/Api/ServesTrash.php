<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\FlexObjects\Trash\TrashException;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Trash\TrashStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use function array_slice;
use function count;
use function in_array;
use function is_string;
use function mb_stripos;

/**
 * Trash endpoints (`/flex-objects/{type}/trash...`) and the trash side of deletes, for directories with `trash` on.
 *
 * Who may do what: listing needs `delete` on the type, reading an entry `delete` and `read`, restoring `create` on
 * every type the restore writes to (re-links need `update` on the referring type, else they are skipped), purging a
 * batch `delete` on every type in it, emptying `delete` on the type. API key scope caps apply as on every Flex route.
 * Accounts, groups and pages have no trash. Entry data comes back as `show` would serialise the object for the caller
 * ({@see FieldAccess}), labels as the caller may see them, and the other objects of a batch only from directories the
 * caller may list.
 *
 * Used by {@see FlexApiController}.
 */
trait ServesTrash
{
    /**
     * GET /flex-objects/{type}/trash — Entries of the type, newest first. `search` matches label or key.
     */
    public function trashList(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $trash] = $this->trashContext($request);
        $this->requireFlexPermission($request, $directory, 'delete');
        $type = $directory->getFlexType();

        $entries = $trash->entries($type);
        $labels = [];
        $search = trim((string) ($request->getQueryParams()['search'] ?? ''));
        if ($search !== '') {
            $entries = array_values(array_filter($entries, function (array $entry) use ($directory, $trash, $request, $search, &$labels): bool {
                $labels[$entry['id']] = $this->trashLabel($directory, $trash, $entry, $request);

                return mb_stripos($labels[$entry['id']], $search) !== false || mb_stripos((string) $entry['key'], $search) !== false;
            }));
        }

        $pagination = $this->getPagination($request);
        $page = array_slice($entries, $pagination['offset'], $pagination['limit']);
        $sizes = $trash->batchSizes();
        $data = [];
        foreach ($page as $entry) {
            $data[] = $this->trashItem($directory, $trash, $entry, $request, $sizes, $labels[$entry['id']] ?? null);
        }

        return ApiResponse::paginated(
            data: $data,
            total: count($entries),
            page: $pagination['page'],
            perPage: $pagination['per_page'],
            baseUrl: $this->getApiBaseUrl() . '/flex-objects/' . $type . '/trash',
            extraMeta: ['trash' => $trash->settings($directory) + ['count' => $trash->count($type)]],
            query: $search !== '' ? ['search' => $search] : [],
        );
    }

    /**
     * GET /flex-objects/{type}/trash/{id} — One entry: what the list gives, plus `object` (the stored data as `show`
     * would serialise it for the caller), `batch_entries` (the batch in restore order, from directories the caller
     * may list; `batch_hidden` counts the others), and the batch's `nullified` references and `lost` objects.
     */
    public function trashShow(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $trash] = $this->trashContext($request);
        $this->requireFlexPermission($request, $directory, 'delete');
        $this->requireFlexPermission($request, $directory, 'read');
        $entry = $this->trashEntry($directory, $trash, $request);

        $item = $this->trashItem($directory, $trash, $entry, $request, $trash->batchSizes());

        $object = $trash->objectOf($directory, $entry);
        $access = $this->fieldInfo($directory, $request)['access'];
        if ($access->hasFailed()) {
            $columns = array_map('strval', array_keys((array) ($directory->getConfig('admin.list.fields') ?? [])));
            $data = $this->serializeForList($object, $columns, null, [], $access, false);
        } else {
            $data = $access->stripRow($this->serializeObject($object));
        }
        unset($data['__meta']);
        $item['object'] = ['__label' => $item['label']] + $data;

        $visible = [];
        $hidden = 0;
        $nullified = [];
        $lost = [];
        $mayFollow = $this->trashRelationVisible($request);
        foreach ($trash->batchEntries((string) $entry['batch']) as $member) {
            foreach ((array) ($member['nullified'] ?? []) as $n) {
                if ($mayFollow((string) ($n['type'] ?? ''), (string) ($n['relation'] ?? ''))) {
                    $nullified[] = ['type' => (string) $n['type'], 'key' => (string) $n['key'], 'relation' => (string) $n['relation'], 'removed' => array_values((array) ($n['removed'] ?? []))];
                }
            }
            foreach ((array) ($member['lost'] ?? []) as $l) {
                if ($this->mayList($this->getFlex()->getDirectory((string) ($l['type'] ?? '')), $request)) {
                    $lost[] = ['type' => (string) $l['type'], 'key' => (string) $l['key']];
                }
            }
            $memberDirectory = $this->getFlex()->getDirectory((string) $member['type']);
            if (!$this->mayList($memberDirectory, $request)) {
                $hidden++;
                continue;
            }
            $visible[] = [
                'id' => (string) $member['id'],
                'type' => (string) $member['type'],
                'key' => (string) $member['key'],
                'label' => $this->trashLabel($memberDirectory, $trash, $member, $request),
                'root' => !empty($member['root']),
                'depth' => (int) ($member['depth'] ?? 0),
            ];
        }
        $item['batch_entries'] = $visible;
        $item['batch_hidden'] = $hidden;
        $item['nullified'] = $nullified;
        $item['lost'] = $lost;

        return ApiResponse::create($item);
    }

    /**
     * POST /flex-objects/{type}/trash/{id}/restore — Body `{ scope: "batch" | "entry" }` (default `batch`).
     *
     * 200 `{ restored, relinked, skipped, dangling, lost, failed }` (`failed`: parts of restored objects that are not back
     * yet, `media` or `relink`; their entries stay in the trash); 409 `flex_trash_conflict` (`conflicts`), `flex_trash_dangling`
     * (`missing`) or `flex_trash_unavailable` (`types`); 403 `flex_trash_forbidden` (`types`); 500
     * `flex_trash_restore_failed` (`restored`).
     */
    public function trashRestore(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $trash] = $this->trashContext($request);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'create');
        $entry = $this->trashEntry($directory, $trash, $request);

        $scope = $this->getRequestBody($request)['scope'] ?? 'batch';
        if (!in_array($scope, ['batch', 'entry'], true)) {
            throw new ApiException(400, 'Bad Request', "Restore scope must be 'batch' or 'entry'.");
        }

        $label = function (array $item) use ($trash, $request): string {
            $itemDirectory = $this->getFlex()->getDirectory((string) $item['type']);

            return $itemDirectory !== null ? $this->trashLabel($itemDirectory, $trash, $item, $request) : (string) $item['key'];
        };
        try {
            $result = $trash->restore($directory->getFlexType(), (string) $entry['id'], $scope, $this->trashMay($request), $label);
        } catch (TrashException $e) {
            return $this->trashRefusal($e, $directory, $request);
        }
        $result = $this->visibleRestoreResult($result, $request);

        // One list tag per directory written to: a batch can hold hundreds of objects.
        $tags = [];
        foreach ([...$result['restored'], ...$result['relinked']] as $written) {
            $tags['flex-objects:' . $written['type'] . ':list'] = true;
        }

        return ApiResponse::create($result, 200, $this->invalidationHeaders(array_keys($tags)));
    }

    /**
     * The parts of a restore result about other directories, as the caller may see them: re-links it skipped and
     * objects that were lost only from directories it may list, and relations that point at objects that are gone
     * only when it may see the relation field and list the directory it points at.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function visibleRestoreResult(array $result, ServerRequestInterface $request): array
    {
        $listable = [];
        $mayList = function (string $type) use (&$listable, $request): bool {
            return $listable[$type] ??= $this->mayList($this->getFlex()->getDirectory($type), $request);
        };

        foreach (['skipped', 'lost', 'failed'] as $part) {
            $result[$part] = array_values(array_filter((array) ($result[$part] ?? []), static fn (array $item): bool => $mayList((string) $item['type'])));
        }
        $mayFollow = $this->trashRelationVisible($request);
        $result['dangling'] = array_values(array_filter((array) ($result['dangling'] ?? []), static fn (array $item): bool => $mayFollow((string) $item['type'], (string) $item['relation'])));

        return $result;
    }

    /**
     * Whether the caller may see a relation of a directory named in a trash response: it may list the directory and
     * the one the relation points at, and see the relation field.
     *
     * @return \Closure(string, string): bool
     */
    private function trashRelationVisible(ServerRequestInterface $request): \Closure
    {
        $listable = [];
        $mayList = function (string $type) use (&$listable, $request): bool {
            return $listable[$type] ??= $this->mayList($this->getFlex()->getDirectory($type), $request);
        };

        return function (string $type, string $name) use ($mayList, $request): bool {
            $directory = $this->getFlex()->getDirectory($type);
            $relation = $directory?->getRelation($name);
            if ($relation === null || !$mayList($type) || !$mayList($relation->targetType)) {
                return false;
            }

            return !$this->fieldInfo($directory, $request)['access']->isBlocked($relation->field);
        };
    }

    /**
     * DELETE /flex-objects/{type}/trash/{id} — Purge the entry's whole batch for good. 200 `{ purged }` (the number of
     * entries removed); 403 `flex_trash_forbidden` (`types`) without `delete` on every type of the batch.
     */
    public function trashPurge(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $trash] = $this->trashContext($request);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'delete');
        $entry = $this->trashEntry($directory, $trash, $request);

        try {
            $purged = $trash->purge($directory->getFlexType(), (string) $entry['id'], $this->trashMay($request));
        } catch (TrashException $e) {
            return $this->trashRefusal($e);
        }

        return ApiResponse::create(['purged' => count($purged)]);
    }

    /**
     * DELETE /flex-objects/{type}/trash — Empty the type's trash. Entries of other types in the same batches stay.
     * 200 `{ purged }`.
     */
    public function trashEmpty(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $trash] = $this->trashContext($request);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'delete');

        return ApiResponse::create(['purged' => $trash->emptyType($directory->getFlexType())]);
    }

    /**
     * The `trash` block of the directory metadata: `{ enabled, days }`, plus `count` for callers with `delete`.
     *
     * @return array{enabled: bool, days: int, count?: int}
     */
    private function trashMetadata(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $trash = $this->trashManager();
        if ($trash === null || in_array($directory->getFlexType(), TrashManager::REFUSED_TYPES, true)) {
            return ['enabled' => false, 'days' => TrashManager::DEFAULT_DAYS];
        }
        $data = $trash->settings($directory);
        if ($this->hasFlexPermission($request, $directory, 'delete')) {
            $data['count'] = $trash->count($directory->getFlexType());
        }

        return $data;
    }

    /**
     * Delete an object, to the trash unless `$permanent` (or the directory has no trash). Returns the trash entry to
     * restore the delete with (the head of its batch), or null when nothing went to the trash.
     */
    private function deleteToTrash(FlexObjectInterface $object, bool $permanent): ?string
    {
        $trash = $this->trashManager();
        if ($trash === null) {
            $object->delete();

            return null;
        }
        if ($permanent) {
            $trash->withoutTrash(static fn () => $object->delete());

            return null;
        }
        $object->delete();

        return $trash->entryFor($object->getFlexType(), (string) $object->getKey());
    }

    /**
     * `?permanent=1` (or `true`) on a delete: skip the trash.
     */
    private function isPermanentDelete(ServerRequestInterface $request): bool
    {
        $value = $request->getQueryParams()['permanent'] ?? null;

        return in_array(is_string($value) ? strtolower($value) : $value, ['1', 'true', 'yes', 1, true], true);
    }

    private function trashManager(): ?TrashManager
    {
        $trash = isset($this->grav['flex_trash']) ? $this->grav['flex_trash'] : null;

        return $trash instanceof TrashManager ? $trash : null;
    }

    /**
     * The directory of the route and the trash, or a 404 for the directories that never have a trash.
     *
     * @return array{0: FlexDirectory, 1: TrashManager}
     */
    private function trashContext(ServerRequestInterface $request): array
    {
        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $trash = $this->trashManager();
        if ($trash === null || in_array($directory->getFlexType(), TrashManager::REFUSED_TYPES, true)) {
            throw new NotFoundException("Flex directory '{$directory->getFlexType()}' has no trash.");
        }

        return [$directory, $trash];
    }

    /**
     * The entry named by the route's `{id}`: a UUID v4 of this type, else 404.
     *
     * @return array<string, mixed>
     */
    private function trashEntry(FlexDirectory $directory, TrashManager $trash, ServerRequestInterface $request): array
    {
        $id = (string) $this->getRouteParam($request, 'id');
        $type = $directory->getFlexType();
        $entry = TrashStore::isId($id) ? $trash->get($type, $id) : null;
        if ($entry === null) {
            throw new NotFoundException("Trash entry '{$id}' not found in '{$type}'.");
        }

        return $entry;
    }

    /**
     * A list item of an entry.
     *
     * @param array<string, mixed> $entry
     * @param array<string, int> $sizes Entries per batch.
     * @return array<string, mixed>
     */
    private function trashItem(FlexDirectory $directory, TrashManager $trash, array $entry, ServerRequestInterface $request, array $sizes, ?string $label = null): array
    {
        $root = (array) ($entry['batch_root'] ?? []);
        $rootType = (string) ($root['type'] ?? $directory->getFlexType());
        $rootKey = (string) ($root['key'] ?? $entry['key']);
        if (!empty($entry['root'])) {
            $rootLabel = $label ?? $this->trashLabel($directory, $trash, $entry, $request);
        } else {
            // The root's label as the caller may see it: from its entry when it is in the trash, else its key.
            $rootLabel = $rootKey;
            $rootDirectory = $this->getFlex()->getDirectory($rootType);
            if ($this->mayList($rootDirectory, $request)) {
                foreach ($trash->batchEntries((string) $entry['batch']) as $member) {
                    if (!empty($member['root'])) {
                        $rootLabel = $this->trashLabel($rootDirectory, $trash, $member, $request);
                        break;
                    }
                }
            }
        }

        // The root of a batch from a directory the caller may not list stays unnamed.
        $batchRoot = ['type' => $rootType, 'key' => $rootKey, 'label' => $rootLabel];
        if (empty($entry['root']) && !$this->mayList($this->getFlex()->getDirectory($rootType), $request)) {
            $batchRoot = null;
        }

        return [
            'id' => (string) $entry['id'],
            'key' => (string) $entry['key'],
            'label' => $label ?? $this->trashLabel($directory, $trash, $entry, $request),
            'deleted_at' => (int) ($entry['deleted_at'] ?? 0),
            'deleted_by' => isset($entry['deleted_by']) ? (string) $entry['deleted_by'] : null,
            'batch' => (string) $entry['batch'],
            'root' => !empty($entry['root']),
            'depth' => (int) ($entry['depth'] ?? 0),
            'batch_size' => $sizes[(string) $entry['batch']] ?? 1,
            'batch_root' => $batchRoot,
            'media' => !empty($entry['media']),
        ];
    }

    /**
     * An entry's label as the caller may see it ({@see labeler()}), built from the stored row.
     *
     * @param array<string, mixed> $entry
     */
    private function trashLabel(FlexDirectory $directory, TrashManager $trash, array $entry, ServerRequestInterface $request): string
    {
        try {
            return $this->labeler($directory, $request)($trash->objectOf($directory, $entry));
        } catch (\Throwable) {
            return (string) $entry['key'];
        }
    }

    /**
     * The permission check the trash runs for each type a restore or purge writes to: the generic routes' rules
     * (no accounts, groups or pages), the API key scope cap, and the directory permission. A re-link also names the
     * relation field it writes, which the caller must be able to see, as a delete never clears one it can't.
     *
     * @return \Closure(string, string, ?string=): bool
     */
    private function trashMay(ServerRequestInterface $request): \Closure
    {
        return function (string $action, string $type, ?string $field = null) use ($request): bool {
            $directory = $this->getFlex()->getDirectory($type);
            if ($directory === null || !$directory->isEnabled()
                || in_array($type, self::DEDICATED_WRITE_ONLY_TYPES, true) || in_array($type, self::DEDICATED_ONLY_TYPES, true)) {
                return false;
            }
            if (!$this->hasFlexPermission($request, $directory, $action)) {
                return false;
            }

            return $field === null || !$this->fieldInfo($directory, $request)['access']->isBlocked($field);
        };
    }

    /**
     * The problem response of a refused restore or purge. The objects a restore of one entry is missing are named
     * only where the caller may see the relation that leads to them ({@see trashRelationVisible()}).
     */
    private function trashRefusal(TrashException $e, ?FlexDirectory $directory = null, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $details = $e->getDetails();
        if ($e->getErrorCode() === TrashException::DANGLING && isset($details['missing'])) {
            $mayFollow = $directory !== null && $request !== null ? $this->trashRelationVisible($request) : null;
            $details['missing'] = array_values(array_filter((array) $details['missing'], static fn ($item): bool => is_array($item)
                && $mayFollow !== null && $mayFollow($directory->getFlexType(), (string) ($item['relation'] ?? ''))));
        }
        $status = $e->getStatus();
        $title = match ($status) {
            403 => 'Forbidden',
            404 => 'Not Found',
            409 => 'Conflict',
            default => 'Internal Server Error',
        };
        $body = ['status' => $status, 'title' => $title, 'code' => $e->getErrorCode(), 'detail' => $e->getMessage()] + $details;

        return new Response($status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store, max-age=0'], (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
