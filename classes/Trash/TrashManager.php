<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Trash;

use Closure;
use Grav\Common\Grav;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDeletePlan;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Plugin\FlexObjects\Migration\RowHash;
use RuntimeException;
use Throwable;
use function array_diff;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function time;
use function usort;

/**
 * Trash for Flex directories that turn it on (`trash: true` or `trash: { days: N }`, top level in the blueprint or
 * `trash` in the directory config or site config).
 *
 * Capturing: core fires `onFlexDeletePlan` once per top-level delete, then `onFlexObjectBeforeDelete` and
 * `onFlexObjectAfterDelete` for the object and every object the delete cascades to. Before each object of a directory
 * with trash is deleted, its stored row and a copy of its media are written to the {@see TrashStore}; when that fails
 * the listener throws and the object stays. One delete and everything it cascades to share a batch; the first entry
 * of the batch written also records the references the delete cleared (`nullified`) and the cascaded objects of
 * directories without trash (`lost`), so they are kept even when the cascade stops before the root is deleted.
 *
 * Restoring writes the rows back through `createObject()` and `save()`, so the usual events and hooks run, copies the
 * media back and re-links the cleared references that are still empty. Permissions are the caller's business: the API
 * passes a `$may(action, type)` check, the CLI runs as a super admin.
 */
final class TrashManager
{
    public const DEFAULT_DAYS = 30;

    /** Directories trash is never used for: their objects are deleted for good, as before. */
    public const REFUSED_TYPES = ['user-accounts', 'user-groups', 'pages'];

    /** The retention sweep runs at most this often per type, on a trash write or list. */
    private const SWEEP_INTERVAL = 3600;

    /** A pending entry older than this belongs to a delete that never finished. */
    private const PENDING_TTL = 3600;

    /** @var array{id: string, root: string, members: array<string, int>, size: int, root_trashed: bool, head: ?string, info: ?string, nullified: list<array<string, mixed>>, lost: list<array{type: string, key: string}>, batch_root: array{type: string, key: string, label: string}}|null */
    private ?array $batch = null;
    private int $skip = 0;
    /** @var array<string, array{type: string, id: string, head: bool, info: bool, root: string}> Pending entries by object id. */
    private array $pending = [];
    /** @var array<string, string> Head entry of the last trashed delete, by the deleted object's id. */
    private array $heads = [];
    /** @var array<string, array{enabled: bool, days: int}> */
    private array $settings = [];

    /**
     * @param Closure(string): ?FlexDirectory $directories Finds a directory by type.
     * @param (Closure(): ?string)|null $user Name of the account deleting.
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly TrashStore $store,
        private readonly Closure $directories,
        private readonly ?Closure $user = null,
        private readonly ?Closure $clock = null,
    ) {
    }

    public static function fromGrav(Grav $grav): ?self
    {
        $store = TrashStore::forSite($grav);
        if ($store === null) {
            return null;
        }

        return new self(
            $store,
            static function (string $type) use ($grav): ?FlexDirectory {
                $flex = isset($grav['flex']) ? $grav['flex'] : null;

                return $flex instanceof \Grav\Framework\Flex\Flex ? $flex->getDirectory($type) : null;
            },
            static function () use ($grav): ?string {
                $user = isset($grav['user']) ? $grav['user'] : null;

                return $user !== null && !empty($user->authenticated) ? (string)$user->username : null;
            },
        );
    }

    /**
     * Daily scheduler job `flex-objects-trash`: purge the batches whose newest entry is past its retention.
     */
    public static function scheduledSweep(): int
    {
        $grav = Grav::instance();
        $trash = isset($grav['flex_trash']) ? $grav['flex_trash'] : null;

        return $trash instanceof self ? $trash->sweepAll() : 0;
    }

    public function store(): TrashStore
    {
        return $this->store;
    }

    // ---------------------------------------------------------------- settings

    /**
     * Whether a directory uses the trash and for how many days it keeps entries (0: until purged by hand).
     *
     * @return array{enabled: bool, days: int}
     */
    public function settings(FlexDirectory $directory): array
    {
        $type = $directory->getFlexType();
        if (isset($this->settings[$type])) {
            return $this->settings[$type];
        }

        $off = ['enabled' => false, 'days' => self::DEFAULT_DAYS];
        if (in_array($type, self::REFUSED_TYPES, true) || !TrashStore::isType($type)) {
            return $this->settings[$type] = $off;
        }

        try {
            $value = $directory->getConfig('trash');
            if ($value === null) {
                $value = $directory->getBlueprint()->get('trash');
            }
        } catch (Throwable) {
            $value = null;
        }

        return $this->settings[$type] = self::parseSettings($value) ?? $off;
    }

    /**
     * @return array{enabled: bool, days: int}|null Null when trash is off.
     */
    public static function parseSettings(mixed $value): ?array
    {
        if ($value === true) {
            return ['enabled' => true, 'days' => self::DEFAULT_DAYS];
        }
        if (!is_array($value)) {
            return null;
        }
        if (array_key_exists('enabled', $value) && !$value['enabled']) {
            return null;
        }
        $days = $value['days'] ?? self::DEFAULT_DAYS;
        $days = is_int($days) || (is_string($days) && ctype_digit($days)) ? (int)$days : self::DEFAULT_DAYS;

        return ['enabled' => true, 'days' => max(0, $days)];
    }

    public function isEnabled(FlexDirectory $directory): bool
    {
        return $this->settings($directory)['enabled'];
    }

    // ---------------------------------------------------------------- capture

    /**
     * Run a callable with the trash off: the objects it deletes are gone for good (`permanent`).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withoutTrash(callable $callback): mixed
    {
        $this->skip++;
        try {
            return $callback();
        } finally {
            $this->skip--;
        }
    }

    /**
     * `onFlexDeletePlan`: open a batch for the delete and everything it cascades to.
     */
    public function onDeletePlan(FlexDeletePlan $plan, FlexObjectInterface $object): void
    {
        // A new top-level plan replaces a batch left open by a delete that threw.
        $this->batch = null;
        if ($this->skip > 0) {
            return;
        }

        $members = [];
        $lost = [];
        $rootId = self::objectId($object->getFlexType(), (string)$object->getKey());
        foreach ($plan->getDeletes() as $delete) {
            $directory = ($this->directories)($delete['type']);
            if ($directory !== null && $this->isEnabled($directory)) {
                $members[self::objectId($delete['type'], $delete['key'])] = (int)$delete['depth'];
            } elseif ($delete['depth'] > 0) {
                $lost[] = ['type' => $delete['type'], 'key' => $delete['key']];
            }
        }
        if ($members === []) {
            return;
        }

        $nullified = [];
        foreach ($plan->getNullifies() as $update) {
            foreach ($update['changes'] as $relation => $removed) {
                $nullified[] = ['type' => $update['type'], 'key' => $update['key'], 'relation' => (string)$relation, 'removed' => array_values(array_map('strval', $removed))];
            }
        }

        $this->batch = [
            'id' => TrashStore::newId(),
            'root' => $rootId,
            'members' => $members,
            'size' => count($members),
            'root_trashed' => isset($members[$rootId]),
            'head' => null,
            'info' => null,
            'nullified' => $nullified,
            'lost' => $lost,
            'batch_root' => ['type' => $object->getFlexType(), 'key' => (string)$object->getKey(), 'label' => self::label($object)],
        ];
    }

    /**
     * `onFlexObjectBeforeDelete`: write the object's trash copy. Throws when it can't, so the object stays.
     */
    public function onBeforeDelete(FlexObjectInterface $object): void
    {
        if ($this->skip > 0) {
            return;
        }
        $directory = $object->getFlexDirectory();
        if (!$this->isEnabled($directory)) {
            return;
        }

        $type = $object->getFlexType();
        $key = (string)$object->getKey();
        $storageKey = $object->getStorageKey();
        if ($storageKey === '' || $key === '') {
            return;
        }
        $objectId = self::objectId($type, $key);

        // A copy left by an earlier attempt to delete the same object in this request.
        if (isset($this->pending[$objectId])) {
            $old = $this->pending[$objectId];
            $this->store->discard($type, $old['id']);
            unset($this->pending[$objectId]);
            if ($this->batch !== null) {
                if ($this->batch['head'] === $old['id']) {
                    $this->batch['head'] = null;
                }
                if ($this->batch['info'] === $old['id']) {
                    $this->batch['info'] = null;
                }
            }
        }

        $id = TrashStore::newId();
        $batch = $this->batch !== null && isset($this->batch['members'][$objectId]) ? $this->batch : null;
        if ($batch !== null) {
            $depth = $batch['members'][$objectId];
            $isRoot = $objectId === $batch['root'];
            $head = $isRoot ? $batch['root_trashed'] : (!$batch['root_trashed'] && $batch['head'] === null);
            if ($head) {
                $this->batch['head'] = $id;
            }
            // The cleared references and lost objects go with the first entry written: core deletes the cascaded
            // objects before the root, so a cascade that stops half way still leaves them in the trash.
            $info = $batch['info'] === null;
            if ($info) {
                $this->batch['info'] = $id;
            }
        } else {
            $batch = [
                'id' => TrashStore::newId(),
                'root' => $objectId,
                'size' => 1,
                'nullified' => [],
                'lost' => [],
                'batch_root' => ['type' => $type, 'key' => $key, 'label' => self::label($object)],
            ];
            $depth = 0;
            $isRoot = true;
            $head = true;
            $info = true;
        }

        $storage = $directory->getStorage();
        $row = null;
        try {
            $rows = $storage->readRows([$storageKey => null]);
            $row = $rows[$storageKey] ?? null;
        } catch (Throwable) {
            $row = null;
        }
        // The object's own data file, kept as it is so a restore can put back the same bytes.
        $dataFile = is_array($row) ? $this->dataFileOf($storage, $storageKey) : null;
        if (!is_array($row)) {
            $row = $object->prepareStorage();
        }
        $meta = is_array($row['__META'] ?? null) ? $row['__META'] : [];
        unset($row['__META'], $row['__ERROR']);

        $media = null;
        $exclude = null;
        try {
            $base = $storage->getMediaPath();
            $folder = $storage->getMediaPath($storageKey);
            if (is_string($folder) && $folder !== '' && $folder !== $base) {
                $media = self::absolute($folder);
                if (method_exists($storage, 'getPathFromKey')) {
                    $file = realpath(self::absolute($storage->getPathFromKey($storageKey)));
                    $exclude = $file !== false ? $file : null;
                }
            }
        } catch (Throwable) {
            $media = null;
        }

        $entry = [
            'id' => $id,
            'type' => $type,
            'key' => $key,
            'storage_key' => $storageKey,
            'label' => self::label($object),
            'deleted_at' => $this->now(),
            'deleted_by' => $this->user !== null ? ($this->user)() : null,
            'batch' => $batch['id'],
            'root' => $isRoot,
            'depth' => $depth,
            'batch_size' => $batch['size'],
            'batch_root' => $batch['batch_root'],
            'row' => $row,
            'created_timestamp' => isset($meta['created_timestamp']) ? (int)$meta['created_timestamp'] : null,
            'media' => false,
            'nullified' => $info ? $batch['nullified'] : [],
            'lost' => $info ? $batch['lost'] : [],
        ];

        // Throws when the copy can't be written: the delete doesn't happen.
        $this->store->begin($entry, $media, $exclude, $dataFile);
        $this->pending[$objectId] = ['type' => $type, 'id' => $id, 'head' => $head, 'info' => $info, 'root' => $batch['root']];
    }

    /**
     * `onFlexObjectAfterDelete`: the object is gone, so its pending copy becomes a trash entry.
     */
    public function onAfterDelete(FlexObjectInterface $object): void
    {
        $type = $object->getFlexType();
        $objectId = self::objectId($type, (string)$object->getKey());

        $pending = $this->pending[$objectId] ?? null;
        if ($pending !== null) {
            unset($this->pending[$objectId]);
            // Only the root's own entry answers for the delete: when the root has no trash, the entries of a cascade
            // belong to the other collections and restore from their own trash.
            if ($this->store->commit($pending['type'], $pending['id']) && $pending['head'] && $objectId === $pending['root']) {
                $this->heads[$pending['root']] = $pending['id'];
            }
            $this->sweep($type);
        }

        if ($this->batch !== null && $this->batch['root'] === $objectId) {
            $this->batch = null;
        }
    }

    /**
     * The trash entry of the last delete of an object in this request (to restore the batch with), or null when the
     * object itself did not go to the trash, even if a cascade put objects of other collections there.
     */
    public function entryFor(string $type, string $key): ?string
    {
        return $this->heads[self::objectId($type, $key)] ?? null;
    }

    // ---------------------------------------------------------------- reading

    /**
     * Entries of a type, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(string $type): array
    {
        if (!TrashStore::isType($type)) {
            return [];
        }
        $this->sweep($type);
        $list = $this->store->entries($type);
        usort($list, static fn (array $a, array $b): int => [$b['deleted_at'] ?? 0, $a['id']] <=> [$a['deleted_at'] ?? 0, $b['id']]);

        return $list;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $type, string $id): ?array
    {
        return $this->store->read($type, $id);
    }

    /**
     * Every entry of a batch, in restore order: the root, then the cascaded entries shallowest first.
     *
     * @return list<array<string, mixed>>
     */
    public function batchEntries(string $batch): array
    {
        return self::restoreOrder(array_values(array_filter($this->store->entries(), static fn (array $entry): bool => ($entry['batch'] ?? null) === $batch)));
    }

    /**
     * Entries of several batches from one read of the store, each batch in restore order.
     *
     * @param list<string> $ids
     * @return array<string, list<array<string, mixed>>>
     */
    private function batchesOf(array $ids): array
    {
        $want = array_fill_keys($ids, true);
        $grouped = [];
        foreach ($this->store->entries() as $entry) {
            $batch = (string)($entry['batch'] ?? '');
            if (isset($want[$batch])) {
                $grouped[$batch][] = $entry;
            }
        }
        foreach ($grouped as $batch => $list) {
            $grouped[$batch] = self::restoreOrder($list);
        }

        return $grouped;
    }

    /**
     * The root, then the cascaded entries shallowest first.
     *
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     */
    private static function restoreOrder(array $list): array
    {
        usort($list, static fn (array $a, array $b): int => [empty($a['root']) ? 1 : 0, (int)($a['depth'] ?? 0), $a['deleted_at'] ?? 0, $a['id']]
            <=> [empty($b['root']) ? 1 : 0, (int)($b['depth'] ?? 0), $b['deleted_at'] ?? 0, $b['id']]);

        return $list;
    }

    /**
     * Number of entries of each batch.
     *
     * @return array<string, int>
     */
    public function batchSizes(): array
    {
        $sizes = [];
        foreach ($this->store->entries() as $entry) {
            $batch = (string)($entry['batch'] ?? '');
            $sizes[$batch] = ($sizes[$batch] ?? 0) + 1;
        }

        return $sizes;
    }

    public function count(string $type): int
    {
        return $this->store->count($type);
    }

    /**
     * An unsaved object built from an entry's row, for labels and serialising.
     *
     * @param array<string, mixed> $entry
     */
    public function objectOf(FlexDirectory $directory, array $entry): FlexObjectInterface
    {
        $object = $directory->createObject(is_array($entry['row'] ?? null) ? $entry['row'] : [], (string)$entry['key']);
        if (method_exists($object, 'setStorageKey')) {
            $object->setStorageKey((string)($entry['storage_key'] ?? $entry['key']));
        }

        return $object;
    }

    // ---------------------------------------------------------------- restore

    /**
     * Restore an entry with its batch (`batch`) or on its own (`entry`).
     *
     * An entry leaves the trash only once everything of it is back: the object, its media and the re-links it
     * carries. When the object is saved but its media can't be copied, or a re-link can't be saved, the entry stays,
     * marked as written back, and `failed` says what is missing; restoring it again finishes the job without
     * counting its own object as a conflict.
     *
     * @param (Closure(string, string, ?string=): bool)|null $may `$may(action, type, field)` with action `create` or `update`, and for a re-link the relation field it writes; null allows everything.
     * @param (Closure(array<string, mixed>): string)|null $label The label of an entry as the caller may see it, for conflicts; the stored label when null.
     * @return array{restored: list<array{type: string, key: string}>, relinked: list<array{type: string, key: string, relation: string}>, skipped: list<array{type: string, key: string, relation: string, reason: string}>, dangling: list<array{type: string, key: string, relation: string, keys: list<string>}>, lost: list<array{type: string, key: string}>, failed: list<array{type: string, key: string, part: string, relation?: string, message: string}>}
     * @throws TrashException
     */
    public function restore(string $type, string $id, string $scope = 'batch', ?Closure $may = null, ?Closure $label = null): array
    {
        $may ??= static fn (): bool => true;
        $label ??= static fn (array $item): string => (string)($item['label'] ?? $item['key']);
        $entry = $this->store->read($type, $id) ?? throw TrashException::notFound($type, $id);
        $batch = $this->batchEntries((string)$entry['batch']);
        $entries = $scope === 'entry' ? [$entry] : $batch;

        // Every directory has to be there, and the caller may create in each.
        $directories = [];
        $missing = [];
        foreach ($entries as $item) {
            $directory = ($this->directories)((string)$item['type']);
            if ($directory === null || !$directory->isEnabled()) {
                $missing[$item['type']] = $item['type'];
                continue;
            }
            $directories[$item['type']] = $directory;
        }
        if ($missing) {
            throw new TrashException(409, TrashException::UNAVAILABLE, 'These directories are not available, so their items cannot be restored: ' . implode(', ', $missing) . '.', ['types' => array_values($missing)]);
        }
        $denied = array_values(array_filter(array_keys($directories), static fn (string $t): bool => !$may('create', $t)));
        if ($denied) {
            throw new TrashException(403, TrashException::FORBIDDEN, 'Restoring needs permission to create items in: ' . implode(', ', $denied) . '.', ['types' => $denied]);
        }

        // Nothing is restored over a live object (one an earlier restore already wrote back is its own).
        $conflicts = [];
        foreach ($entries as $item) {
            if (!self::isWrittenBack($item) && $this->isLive($directories[$item['type']], $item)) {
                $conflicts[] = ['type' => $item['type'], 'key' => $item['key'], 'label' => $label($item)];
            }
        }
        if ($conflicts) {
            throw new TrashException(409, TrashException::CONFLICT, count($conflicts) === 1
                ? sprintf('"%s" exists again, so it cannot be restored. Delete or rename the live item first.', $conflicts[0]['label'])
                : sprintf('%d items exist again, so they cannot be restored. Delete or rename the live items first.', count($conflicts)), ['conflicts' => $conflicts]);
        }

        // On its own, an entry can't come back while an object it cascades from is gone.
        if ($scope === 'entry') {
            $dangling = [];
            foreach ($this->relationKeys($directories[$entry['type']], $entry, true) as $relation => [$targetType, $keys]) {
                $absent = array_values(array_filter($keys, fn (string $k): bool => !$this->exists($targetType, $k)));
                foreach ($absent as $k) {
                    $dangling[] = ['type' => $targetType, 'key' => $k, 'relation' => $relation];
                }
            }
            if ($dangling) {
                throw new TrashException(409, TrashException::DANGLING, 'This item belongs to items that are not there. Restore its whole batch instead.', ['missing' => $dangling]);
            }
        }

        // What the batch recorded: cleared references and lost objects, from every entry still in the trash.
        $nullified = [];
        $lost = [];
        foreach ($batch as $item) {
            foreach ((array)($item['nullified'] ?? []) as $n) {
                $nullified[] = $n;
            }
            foreach ((array)($item['lost'] ?? []) as $l) {
                $lost[] = $l;
            }
        }

        $restored = [];
        $failed = [];
        /** @var array<string, true> $done Entries whose object and media are back. */
        $done = [];
        // Each directory rebuilds its index once after the objects are back, not after every one.
        foreach ($directories as $directory) {
            $directory->deferIndexReload(true);
        }
        try {
            foreach ($entries as $item) {
                try {
                    $problem = $this->writeBack($directories[$item['type']], $item);
                } catch (Throwable $e) {
                    $this->settle($batch, $done, $nullified, $lost);

                    throw new TrashException(500, TrashException::RESTORE_FAILED, sprintf('Restoring stopped at %s/%s: %s. Restored before it: %d item(s); the rest is still in the trash, and restoring again finishes the job.', $item['type'], $item['key'], $e->getMessage(), count($restored)), ['restored' => $restored, 'failed' => $failed], $e);
                }
                $restored[] = ['type' => (string)$item['type'], 'key' => (string)$item['key']];
                if ($problem === null) {
                    $done[$item['id']] = true;
                } else {
                    // The object is back, its media is not: the entry keeps the media copy for the next try.
                    $failed[] = ['type' => (string)$item['type'], 'key' => (string)$item['key'], 'part' => 'media', 'message' => $problem];
                    $this->markWrittenBack($item, false);
                }
            }
        } finally {
            foreach ($directories as $directory) {
                $directory->deferIndexReload(false);
            }
        }

        // Re-link the references the delete cleared, to the objects that are back.
        $back = [];
        foreach ($restored as $r) {
            $back[$r['type']][$r['key']] = true;
        }
        $relinked = [];
        $skipped = [];
        $open = [];
        $unsaved = false;
        foreach ($this->relinkAll($nullified, $back, $may) as $i => $result) {
            $item = $nullified[$i];
            if ($result === null) {
                $open[] = $item;
                continue;
            }
            if ($result['skipped'] === 'failed') {
                // Kept for the next restore, like a key still in the trash.
                $failed[] = ['type' => (string)$item['type'], 'key' => (string)$item['key'], 'part' => 'relink', 'relation' => (string)$item['relation'], 'message' => (string)($result['message'] ?? '')];
                $open[] = $item;
                $unsaved = true;
                continue;
            }
            if ($result['skipped'] !== null) {
                $skipped[] = ['type' => $item['type'], 'key' => $item['key'], 'relation' => $item['relation'], 'reason' => $result['skipped']];
            } elseif ($result['relinked']) {
                $relinked[] = ['type' => $item['type'], 'key' => $item['key'], 'relation' => $item['relation']];
            }
            if ($result['open'] !== []) {
                $open[] = ['removed' => $result['open']] + $item;
            }
        }

        // A re-link that couldn't be saved needs an entry to stay in the trash with it: keep one of the restored ones.
        if ($unsaved && count($done) === count($batch)) {
            foreach ($entries as $item) {
                if (isset($done[$item['id']])) {
                    unset($done[$item['id']]);
                    $this->markWrittenBack($item, true);
                    break;
                }
            }
        }
        $this->settle($batch, $done, $open, $lost);

        // Relations of the restored objects that point at objects that are gone.
        $dangling = [];
        foreach ($entries as $item) {
            foreach ($this->relationKeys($directories[$item['type']], $item, false) as $relation => [$targetType, $keys]) {
                $absent = array_values(array_filter($keys, fn (string $k): bool => !$this->exists($targetType, $k)));
                if ($absent) {
                    $dangling[] = ['type' => (string)$item['type'], 'key' => (string)$item['key'], 'relation' => $relation, 'keys' => $absent];
                }
            }
        }

        return ['restored' => $restored, 'relinked' => $relinked, 'skipped' => $skipped, 'dangling' => $dangling, 'lost' => $lost, 'failed' => $failed];
    }

    /**
     * Remove the entries that are fully back, and move the batch's open re-links and lost list onto one that stays.
     *
     * @param list<array<string, mixed>> $batch
     * @param array<string, true> $done
     * @param list<array<string, mixed>> $nullified
     * @param list<array<string, mixed>> $lost
     */
    private function settle(array $batch, array $done, array $nullified, array $lost): void
    {
        foreach ($batch as $item) {
            if (isset($done[$item['id']])) {
                $this->store->remove((string)$item['type'], (string)$item['id']);
            }
        }
        $this->keepBatchInfo(array_map(fn (array $e): array => $this->store->read((string)$e['type'], (string)$e['id']) ?? $e, $batch), $done, $nullified, $lost);
    }

    /**
     * Note on an entry that stays in the trash that its object was written back (and whether its media was).
     *
     * @param array<string, mixed> $item
     */
    private function markWrittenBack(array $item, bool $media): void
    {
        $current = $this->store->read((string)$item['type'], (string)$item['id']) ?? $item;
        $current['written_back'] = ['object' => true, 'media' => $media];
        try {
            $this->store->update($current);
        } catch (Throwable) {
            // The entry stays as it was; a later restore then sees its object as a conflict, which is safe.
        }
    }

    /**
     * Whether an earlier restore already wrote an entry's object back.
     *
     * @param array<string, mixed> $item
     */
    private static function isWrittenBack(array $item): bool
    {
        return !empty($item['written_back']['object']);
    }

    /**
     * Write one entry back as a new object with its old key, then its media. An entry an earlier restore wrote back
     * whose object is still there only gets the part that is missing.
     *
     * @param array<string, mixed> $entry
     * @return string|null Why the media could not be copied back, or null when everything is back.
     * @throws Throwable When the object can't be saved.
     */
    private function writeBack(FlexDirectory $directory, array $entry): ?string
    {
        $written = self::isWrittenBack($entry) && $this->isLive($directory, $entry);
        if ($written) {
            $object = $directory->getObject((string)$entry['key']) ?? $this->objectOf($directory, $entry);
            if (!empty($entry['written_back']['media'])) {
                return null;
            }
        } else {
            $object = $this->objectOf($directory, $entry);
            $object->save();
            $this->putBackDataFile($directory, $object, $entry);
        }

        $media = $this->store->mediaPath((string)$entry['type'], (string)$entry['id']);
        if ($media === null) {
            return null;
        }
        try {
            $storage = $directory->getStorage();
            $folder = $storage->getMediaPath($object->getStorageKey());
            if (is_string($folder) && $folder !== '' && $folder !== $storage->getMediaPath()) {
                $this->store->copyTree($media, self::absolute($folder));
            }
        } catch (Throwable $e) {
            $grav = Grav::instance();
            if (isset($grav['log'])) {
                $grav['log']->error(sprintf('Flex trash: %s/%s was restored without its media, which stays in the trash: %s', $entry['type'], $entry['key'], $e->getMessage()));
            }

            return 'its media could not be copied back (' . $e->getMessage() . '); the copy stays in the trash, and restoring again tries once more';
        }

        return null;
    }

    /**
     * The file a storage keeps one object's data in (folder and file storages), or null when the object has none of
     * its own: a single-file storage keeps every object in one file, a database has no file.
     */
    private function dataFileOf(FlexStorageInterface $storage, string $storageKey): ?string
    {
        if (!$storage instanceof FolderStorage) {
            return null;
        }
        try {
            $file = self::absolute($storage->getPathFromKey($storageKey));
        } catch (Throwable) {
            return null;
        }

        return is_file($file) ? $file : null;
    }

    /**
     * After a restored object is saved, put back the bytes its data file had when it was deleted, so the file comes
     * back exactly as it was (pretty printing, YAML quoting and key order included) and not as the formatter writes it.
     * Done only when the save wrote exactly the trashed data under the same key and to a file of the same name (the
     * directory's format did not change): when a save listener or the object's own save changed a value or the key,
     * the file the save wrote stays. Its modification time stays the one the save gave it, so the index sees no
     * change. A re-link of the object later in the restore saves it again as usual.
     *
     * @param array<string, mixed> $entry
     */
    private function putBackDataFile(FlexDirectory $directory, FlexObjectInterface $object, array $entry): void
    {
        $original = $this->store->dataFile($entry);
        if ($original === null) {
            return;
        }
        $storageKey = (string)$object->getStorageKey();
        if ($storageKey !== (string)($entry['storage_key'] ?? $entry['key']) || (string)$object->getKey() !== (string)$entry['key']) {
            return;
        }
        $storage = $directory->getStorage();
        $file = $this->dataFileOf($storage, $storageKey);
        if ($file === null || basename($file) !== basename($original)) {
            return;
        }
        try {
            $saved = $storage->readRows([$storageKey => null])[$storageKey] ?? null;
            if (!is_array($saved) || RowHash::of($saved) !== RowHash::of(is_array($entry['row'] ?? null) ? $entry['row'] : [])) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $bytes = @file_get_contents($original);
        if (!is_string($bytes)) {
            return;
        }
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $file)) {
            // The file the save wrote stays: the same data, formatted anew.
            @unlink($tmp);

            return;
        }
        if ($mtime !== false) {
            @touch($file, $mtime);
        }
        clearstatcache(true, $file);
    }

    /**
     * Re-link the cleared references of a batch ({@see relink()}), with the objects of each directory loaded together
     * and saved together ({@see FlexDirectory::saveObjects()}): one storage write and one index rebuild per directory
     * instead of one per reference. Each object fires its save events once. When a directory's write fails part way,
     * the objects stored before the failure keep their re-links, the objects the batch never reached are saved one by
     * one, and the re-links of an object whose save started but was not stored (or that still can't be saved) are
     * reported as failed, with the object left as stored, for the next restore.
     *
     * @param list<array<string, mixed>> $nullified
     * @param array<string, array<string, true>> $back
     * @param Closure(string, string, ?string=): bool $may
     * @return array<int, array{relinked: bool, skipped: ?string, open: list<string>, message?: string}|null> By index in `$nullified`.
     */
    private function relinkAll(array $nullified, array $back, Closure $may): array
    {
        // The objects to re-link, one load per directory.
        $wanted = [];
        foreach ($nullified as $item) {
            $wanted[(string)$item['type']][(string)$item['key']] = true;
        }
        $objects = [];
        foreach ($wanted as $type => $keys) {
            $directory = ($this->directories)($type);
            if ($directory === null) {
                continue;
            }
            try {
                foreach ($directory->getIndex(array_map('strval', array_keys($keys)), 'key')->getCollection() as $key => $object) {
                    if ($object instanceof FlexObjectInterface) {
                        // A directory loading another language gives translated objects, which never write a
                        // relation (a shared field): the re-link changes the base object.
                        $objects[$type][(string)$key] = method_exists($object, 'getTranslationBase') ? $object->getTranslationBase() : $object;
                    }
                }
            } catch (Throwable) {
                // Each re-link then finds its object missing.
            }
        }

        $results = [];
        /** @var array<string, array<string, FlexObjectInterface>> $changed */
        $changed = [];
        /** @var array<string, array<string, list<array{0: int, 1: string, 2: mixed}>>> $undo Per type and key: index, field, value before. */
        $undo = [];
        foreach ($nullified as $i => $item) {
            $type = (string)$item['type'];
            $key = (string)$item['key'];
            $results[$i] = $this->relink($item, $back, $may, $objects[$type][$key] ?? null, $previous);
            if ($results[$i] !== null && $results[$i]['relinked']) {
                $changed[$type][$key] = $objects[$type][$key];
                $undo[$type][$key][] = [$i, (string)$previous[0], $previous[1]];
            }
        }

        foreach ($changed as $type => $list) {
            $directory = ($this->directories)($type);
            if ($directory === null) {
                continue;
            }
            // Which objects the batch started to save: their save events ran, so they are never saved again here.
            $began = [];
            $track = static function ($event) use (&$began): void {
                $object = $event['object'] ?? null;
                if (is_object($object)) {
                    $began[spl_object_id($object)] = true;
                }
            };
            $events = Grav::instance()['events'] ?? null;
            $events?->addListener('onFlexObjectBeforeSave', $track, PHP_INT_MAX);
            $failure = null;
            try {
                $directory->saveObjects(array_values($list));
            } catch (Throwable $e) {
                // One object refused (a listener, a file that can't be written).
                $failure = $e;
            } finally {
                $events?->removeListener('onFlexObjectBeforeSave', $track);
            }
            if ($failure === null) {
                continue;
            }
            // An object stored before the failure keeps its re-links. One whose save started and did not get stored
            // keeps them open for the next restore. Only one the batch never reached is saved on its own now.
            foreach ($list as $key => $object) {
                try {
                    if ($this->isStoredAsChanged($directory, $object, $undo[$type][$key])) {
                        continue;
                    }
                    if (isset($began[spl_object_id($object)])) {
                        throw $failure;
                    }
                    $object->save();
                } catch (Throwable $e) {
                    // The object may be the directory's cached one: leave it as stored, not as the failed save had it.
                    foreach (array_reverse($undo[$type][$key]) as [$i, $field, $stored]) {
                        $object->setNestedProperty($field, $stored);
                        $results[$i] = ['relinked' => false, 'skipped' => 'failed', 'open' => $results[$i]['open'], 'message' => $e->getMessage()];
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Whether the storage holds an object's re-linked fields as the object has them now: a batch save that failed
     * part way stored it before it failed.
     *
     * @param list<array{0: int, 1: string, 2: mixed}> $changes Index, field, value before.
     */
    private function isStoredAsChanged(FlexDirectory $directory, FlexObjectInterface $object, array $changes): bool
    {
        try {
            $storageKey = (string)$object->getStorageKey();
            $row = $directory->getStorage()->readRows([$storageKey => null])[$storageKey] ?? null;
        } catch (Throwable) {
            return false;
        }
        if (!is_array($row) || isset($row['__ERROR'])) {
            return false;
        }
        foreach ($changes as [, $field]) {
            $stored = FlexRelation::keysFromValue(Utils::getDotNotation($row, $field), true);
            if ($stored !== FlexRelation::keysFromValue($object->getNestedProperty($field), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Re-link one cleared reference: the keys of objects restored now go back where the field is still empty (single)
     * or missing them (multiple). Null when none of its keys came back (they may come back with a later restore).
     * Changes the object only; {@see relinkAll()} saves it.
     *
     * @param array<string, mixed> $item
     * @param array<string, array<string, true>> $back
     * @param Closure(string, string, ?string=): bool $may
     * @param array{0: string, 1: mixed}|null $previous Set to the field and its value before the change, when changed.
     * @return array{relinked: bool, skipped: ?string, open: list<string>, message?: string}|null
     */
    private function relink(array $item, array $back, Closure $may, ?FlexObjectInterface $object, ?array &$previous = null): ?array
    {
        $previous = null;
        $directory = ($this->directories)((string)$item['type']);
        $relation = $directory?->getRelation((string)$item['relation']);
        $removed = array_values(array_map('strval', (array)($item['removed'] ?? [])));
        $target = $relation?->targetType;
        if ($relation === null) {
            return ['relinked' => false, 'skipped' => 'missing', 'open' => []];
        }

        $keys = array_values(array_filter($removed, static fn (string $k): bool => isset($back[$target][$k])));
        // Keys of objects still in the trash stay open; the others are gone for good.
        $open = array_values(array_filter($removed, fn (string $k): bool => !isset($back[$target][$k]) && $this->inTrash($target, $k)));
        if ($keys === []) {
            return $open === [] ? ['relinked' => false, 'skipped' => null, 'open' => []] : null;
        }
        if (!$may('update', (string)$item['type'], $relation->field)) {
            return ['relinked' => false, 'skipped' => 'forbidden', 'open' => $open];
        }
        if ($object === null) {
            return ['relinked' => false, 'skipped' => 'missing', 'open' => []];
        }

        $stored = $object->getNestedProperty($relation->field);
        $current = FlexRelation::keysFromValue($stored, $relation->multiple);
        if ($relation->multiple) {
            $add = array_values(array_diff($keys, $current));
            if ($add === []) {
                return ['relinked' => false, 'skipped' => null, 'open' => $open];
            }
            $value = [...$current, ...$add];
            $object->setNestedProperty($relation->field, is_string($stored) ? implode(', ', $value) : $value);
        } else {
            if ($current !== []) {
                return ['relinked' => false, 'skipped' => in_array($keys[0], $current, true) ? null : 'changed', 'open' => []];
            }
            $object->setNestedProperty($relation->field, $keys[0]);
        }
        $previous = [$relation->field, $stored];

        return ['relinked' => true, 'skipped' => null, 'open' => $open];
    }

    /**
     * Move the batch's open re-links and lost list onto an entry that stays in the trash, after the entries that held
     * them were restored or purged.
     *
     * @param list<array<string, mixed>> $batch
     * @param array<string, true> $removed Ids of entries no longer in the trash.
     * @param list<array<string, mixed>> $nullified
     * @param list<array<string, mixed>> $lost
     */
    private function keepBatchInfo(array $batch, array $removed, array $nullified, array $lost): void
    {
        $remaining = array_values(array_filter($batch, static fn (array $e): bool => !isset($removed[$e['id']])));
        if ($remaining === []) {
            return;
        }
        $head = null;
        foreach ($remaining as $e) {
            if (!empty($e['nullified']) || !empty($e['lost'])) {
                $head ??= $e;
            }
        }
        $head ??= $remaining[0];
        foreach ($remaining as $e) {
            $want = $e['id'] === $head['id'] ? [$nullified, $lost] : [[], []];
            if ([(array)($e['nullified'] ?? []), (array)($e['lost'] ?? [])] !== $want) {
                $e['nullified'] = $want[0];
                $e['lost'] = $want[1];
                $this->store->update($e);
            }
        }
    }

    // ---------------------------------------------------------------- purge and retention

    /**
     * Purge an entry's whole batch for good.
     *
     * @param (Closure(string, string): bool)|null $may `$may('delete', type)` for every type of the batch.
     * @return list<array{type: string, key: string}>
     * @throws TrashException
     */
    public function purge(string $type, string $id, ?Closure $may = null): array
    {
        $entry = $this->store->read($type, $id) ?? throw TrashException::notFound($type, $id);
        $batch = $this->batchEntries((string)$entry['batch']);
        if ($may !== null) {
            $types = array_values(array_unique(array_map(static fn (array $e): string => (string)$e['type'], $batch)));
            $denied = array_values(array_filter($types, static fn (string $t): bool => !$may('delete', $t)));
            if ($denied) {
                throw new TrashException(403, TrashException::FORBIDDEN, 'Purging this batch needs permission to delete items in: ' . implode(', ', $denied) . '.', ['types' => $denied]);
            }
        }

        $purged = [];
        foreach ($batch as $item) {
            $this->store->remove((string)$item['type'], (string)$item['id']);
            $purged[] = ['type' => (string)$item['type'], 'key' => (string)$item['key']];
        }

        return $purged;
    }

    /**
     * Empty a type's trash. Entries of other types in the same batches stay.
     */
    public function emptyType(string $type): int
    {
        $entries = $this->store->entries($type);
        $byBatch = [];
        foreach ($entries as $entry) {
            $byBatch[(string)$entry['batch']][$entry['id']] = true;
        }
        // Every batch read once, before anything is removed: removing clears the store's cache.
        $batches = $this->batchesOf(array_keys($byBatch));
        foreach ($byBatch as $batch => $ids) {
            $all = $batches[(string)$batch] ?? [];
            $nullified = [];
            $lost = [];
            foreach ($all as $e) {
                $nullified = [...$nullified, ...(array)($e['nullified'] ?? [])];
                $lost = [...$lost, ...(array)($e['lost'] ?? [])];
            }
            foreach ($all as $e) {
                if (isset($ids[$e['id']])) {
                    $this->store->remove((string)$e['type'], (string)$e['id']);
                }
            }
            $this->keepBatchInfo($all, $ids, $nullified, $lost);
        }

        return count($entries);
    }

    /**
     * Retention for one type, at most once an hour unless forced: batches with an entry of this type are purged when
     * every entry is past its directory's `days`; pending copies of deletes that never finished are settled.
     *
     * @return int Entries purged.
     */
    public function sweep(string $type, bool $force = false): int
    {
        if (!TrashStore::isType($type)) {
            return 0;
        }
        $now = $this->now();
        if (!$force && $now - $this->store->sweptAt($type) < self::SWEEP_INTERVAL) {
            return 0;
        }
        $this->store->markSwept($type, $now);

        // A pending copy whose delete never finished: an entry when the object is gone, dropped when it is still there.
        foreach ($this->store->pending($type) as $id => $time) {
            if ($now - $time < self::PENDING_TTL) {
                continue;
            }
            $entry = $this->store->readPending($type, $id);
            $directory = ($this->directories)($type);
            if ($entry !== null && $directory !== null && !$this->isLive($directory, $entry)) {
                $this->store->commit($type, $id);
            } else {
                $this->store->discard($type, $id);
            }
        }

        $purged = 0;
        $ids = [];
        foreach ($this->store->entries($type) as $entry) {
            $ids[(string)$entry['batch']] = true;
        }
        $batches = $this->batchesOf(array_keys($ids));
        foreach ($batches as $all) {
            if ($all === [] || array_filter($all, fn (array $e): bool => !$this->isExpired($e, $now)) !== []) {
                continue;
            }
            foreach ($all as $e) {
                $this->store->remove((string)$e['type'], (string)$e['id']);
                $purged++;
            }
        }

        return $purged;
    }

    /**
     * Retention for every type with a trash folder.
     */
    public function sweepAll(): int
    {
        $purged = 0;
        foreach ($this->store->types() as $type) {
            $purged += $this->sweep($type, true);
        }

        return $purged;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $entry
     */
    private function isExpired(array $entry, int $now): bool
    {
        $directory = ($this->directories)((string)$entry['type']);
        $days = $directory !== null ? $this->settings($directory)['days'] : self::DEFAULT_DAYS;

        return $days > 0 && (int)($entry['deleted_at'] ?? 0) + $days * 86400 <= $now;
    }

    /**
     * Whether the object of an entry exists in its directory.
     *
     * @param array<string, mixed> $entry
     */
    private function isLive(FlexDirectory $directory, array $entry): bool
    {
        $storageKey = (string)($entry['storage_key'] ?? $entry['key'] ?? '');
        try {
            if ($storageKey !== '' && $directory->getStorage()->hasKey($storageKey)) {
                return true;
            }

            return $directory->getObject((string)$entry['key']) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function exists(string $type, string $key): bool
    {
        $directory = ($this->directories)($type);
        try {
            return $directory !== null && $directory->getObject($key) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function inTrash(string $type, string $key): bool
    {
        foreach ($this->store->entries($type) as $entry) {
            if ((string)$entry['key'] === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * The relation keys an entry's row holds: `[relation name => [target type, keys]]`, only `cascade` relations when
     * asked.
     *
     * @param array<string, mixed> $entry
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function relationKeys(FlexDirectory $directory, array $entry, bool $cascadeOnly): array
    {
        $row = is_array($entry['row'] ?? null) ? $entry['row'] : [];
        $list = [];
        try {
            $relations = $directory->getRelations();
        } catch (Throwable) {
            return [];
        }
        foreach ($relations as $relation) {
            if ($cascadeOnly && $relation->onDelete !== 'cascade') {
                continue;
            }
            $keys = FlexRelation::keysFromValue(Utils::getDotNotation($row, $relation->field), $relation->multiple);
            if ($keys !== []) {
                $list[$relation->name] = [$relation->targetType, array_values(array_map('strval', $keys))];
            }
        }

        return $list;
    }

    private static function label(FlexObjectInterface $object): string
    {
        try {
            return $object->getFlexDirectory()->getObjectLabel($object);
        } catch (Throwable) {
            return (string)$object->getKey();
        }
    }

    private static function absolute(string $path): string
    {
        if (str_contains($path, '://')) {
            $locator = Grav::instance()['locator'] ?? null;
            $found = $locator?->findResource($path, true, true);
            if (is_string($found) && $found !== '') {
                return $found;
            }
        }

        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) ? $path : rtrim(GRAV_WEBROOT, '/') . '/' . ltrim($path, '/');
    }

    private static function objectId(string $type, string $key): string
    {
        return "{$type}/{$key}";
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
