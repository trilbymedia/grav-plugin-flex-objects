<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use FilesystemIterator;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexIndex;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\AbstractFilesystemStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\IndexEntries;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use SplFileInfo;
use function array_chunk;
use function array_diff;
use function array_fill_keys;
use function array_flip;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_values;
use function end;
use function filemtime;
use function rtrim;
use function str_ends_with;
use function copy;
use function array_keys;
use function array_map;
use function array_slice;
use function count;
use function dirname;
use function filesize;
use function hash_file;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function ksort;
use function max;
use function method_exists;
use function mkdir;
use function preg_match;
use function rename;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcmp;
use function strlen;
use function substr;
use function touch;
use function unlink;

/**
 * Moves the objects of one flex type from one storage to another, checks the copy, and leaves the switch to the caller (`bin/plugin flex-objects migrate-storage`).
 *
 * The steps (spec 4.1):
 *
 * 1. {@see plan()}: counts, media, keys the target can't take, rows that can't be read, and whether the target is empty. Writes nothing; this is `--dry-run`.
 * 2. {@see run()} takes the freeze lock ({@see MigrationState}), then copies the source keys in sorted order, a batch at a time, with `replaceRows` (or {@see DatabaseStorage::importRows()}, which keeps the times) under the same keys, and copies the media. Progress (`last_key`) is noted after each batch, so an interrupted run carries on after it. Every write replaces the object under its key, so a run that stopped at any point can be run again.
 * 3. It verifies every key on both sides: the same canonical row hash ({@see RowHash}), the same index values where a database holds them, the same media files. Any difference leaves the lock in place and the caller must not switch.
 * 4. Only after a clean verify does it call `$beforeRelease` (the caller's switch) and release the lock.
 *
 * The source is never changed or deleted. The target only loses objects with `prune`, which removes keys the source doesn't have and replaces rows that differ.
 */
final class StorageMigration
{
    public const DIFFERENCES_SHOWN = 20;
    public const BATCH = 200;

    private const KEY_CHARACTERS = '/[\\/?*:;{}\\\\\n]/';

    private readonly int $batch;
    private readonly bool $quick;
    private readonly bool $prune;
    private readonly bool $restart;

    /** @var (callable(string $event, array<string, mixed> $info): void)|null */
    private $notify = null;
    /** @var (callable(int $batch, string $lastKey): void)|null */
    private $afterBatch = null;

    /** @var list<string>|null */
    private ?array $sourceKeys = null;

    /**
     * @param array{batch?: int, quick?: bool, prune?: bool, restart?: bool} $options `batch` objects per step, `quick` compares media by size only, `prune` lets the target lose rows the source doesn't have or has differently, `restart` ignores earlier progress
     */
    public function __construct(
        private readonly string $type,
        private readonly FlexStorageInterface $source,
        private readonly FlexStorageInterface $target,
        private readonly MigrationState $state,
        array $options = [],
    ) {
        $this->batch = max(1, (int)($options['batch'] ?? self::BATCH));
        $this->quick = !empty($options['quick']);
        $this->prune = !empty($options['prune']);
        $this->restart = !empty($options['restart']);
    }

    /**
     * Called with an event name and details while the run goes on: `copied` (done, total), `verified` (done, total).
     *
     * @param callable(string $event, array<string, mixed> $info): void $notify
     */
    public function onProgress(callable $notify): self
    {
        $this->notify = $notify;

        return $this;
    }

    /**
     * Called after each batch is written and noted in the progress file. Tests throw from it to stop a run the way a crash does.
     *
     * @param callable(int $batch, string $lastKey): void $afterBatch
     */
    public function afterBatch(callable $afterBatch): self
    {
        $this->afterBatch = $afterBatch;

        return $this;
    }

    public function direction(): string
    {
        return $this->target instanceof DatabaseStorage ? 'database' : 'files';
    }

    // ---------------------------------------------------------------- plan

    /**
     * What a run would do, and what would stop it. Reads the source and the target and writes nothing.
     *
     * @return array{
     *     direction: string, source: string, target: string, objects: int, resuming: string|null,
     *     media_objects: int, media_files: int, media_bytes: int, target_rows: int, target_extra: list<string>, target_differs: int,
     *     bad_keys: array<string, string>, bad_rows: array<string, string>, lock: array<string, mixed>|null, refusals: list<string>
     * }
     */
    public function plan(): array
    {
        $keys = $this->sourceKeys();
        $targetKeys = $this->targetKeys();
        $extra = array_values(array_diff($targetKeys, $keys));
        $resume = $this->resumeFrom();
        // A fresh run into a target that has rows compares them with the source, so rows of someone else are not replaced unknowingly.
        // Rows an earlier run of this same move left there are ours: the source is the truth, so they are replaced and trimmed.
        $owned = $this->owned();
        $compare = $resume === null && !$owned && $targetKeys !== [];

        $badKeys = [];
        foreach ($keys as $key) {
            $problem = $this->keyProblem($key);
            if ($problem !== null) {
                $badKeys[$key] = $problem;
            }
        }

        $badRows = [];
        $differs = 0;
        $mediaObjects = $mediaFiles = $mediaBytes = 0;
        $hasMediaPath = false;
        $targetHas = array_flip($targetKeys);
        foreach (array_chunk($keys, $this->batch) as $chunk) {
            $rows = $this->read($this->source, $chunk);
            $others = $compare ? $this->read($this->target, array_values(array_filter($chunk, static fn (string $key): bool => isset($targetHas[$key])))) : [];
            foreach ($chunk as $key) {
                $row = $rows[$key] ?? null;
                $hash = null;
                if (!is_array($row)) {
                    $badRows[$key] = 'the source has no such object';
                } elseif (isset($row['__ERROR'])) {
                    $badRows[$key] = 'the source can\'t read it: ' . (is_string($row['__ERROR']) ? $row['__ERROR'] : 'broken row');
                } else {
                    try {
                        $hash = RowHash::of($row);
                    } catch (JsonException $e) {
                        $badRows[$key] = 'it can\'t be written as JSON (' . $e->getMessage() . ')';
                    }
                }

                if ($compare && $hash !== null && isset($others[$key]) && is_array($others[$key])) {
                    try {
                        $differs += RowHash::of($others[$key]) === $hash ? 0 : 1;
                    } catch (JsonException) {
                        $differs++;
                    }
                }

                $files = $this->mediaFiles($this->source, $key);
                if ($files) {
                    $mediaObjects++;
                    $mediaFiles += count($files);
                    foreach ($files as $abs) {
                        $mediaBytes += (int)@filesize($abs);
                    }
                    $hasMediaPath = $hasMediaPath || $this->mediaDir($this->target, $key) !== null;
                }
            }
        }

        $lock = $this->state->readLock();
        $refusals = [];
        if ($lock !== null && !MigrationState::isStale($lock)) {
            $refusals[] = sprintf('Another migration of "%s" holds the lock (process %s, since %s). When that run is really gone, remove the lock with --unlock.', $this->type, (string)($lock['pid'] ?? '?'), (string)($lock['started_at'] ?? '?'));
        }
        if ($badKeys) {
            $refusals[] = sprintf('%d key(s) can\'t be stored by the target (%s): rename or remove these objects first.', count($badKeys), $this->describe($this->target));
        }
        if ($badRows) {
            $refusals[] = sprintf('%d object(s) can\'t be copied: they are listed below.', count($badRows));
        }
        if ($mediaObjects > 0 && !$hasMediaPath) {
            $refusals[] = sprintf('%d object(s) have media files, and the target (%s) has no media folder for objects. Use a folder storage as the target.', $mediaObjects, $this->describe($this->target));
        }
        if (!$this->prune && !$owned && ($extra || $differs)) {
            $refusals[] = sprintf(
                'The target already holds %d object(s) the source does not have and %d that differ from the source. Run again with --prune to remove the first and replace the second, after checking this is the right target.',
                count($extra),
                $differs
            );
        }

        return [
            'direction' => $this->direction(),
            'source' => $this->describe($this->source),
            'target' => $this->describe($this->target),
            'objects' => count($keys),
            'resuming' => $resume !== null ? (string)$resume['last_key'] : null,
            'media_objects' => $mediaObjects,
            'media_files' => $mediaFiles,
            'media_bytes' => $mediaBytes,
            'target_rows' => count($targetKeys),
            'target_extra' => $extra,
            'target_differs' => $differs,
            'bad_keys' => $badKeys,
            'bad_rows' => $badRows,
            'lock' => $lock,
            'refusals' => $refusals,
        ];
    }

    // ----------------------------------------------------------------- run

    /**
     * Copy and verify. The lock is released, and progress marked done, only after a clean verify and after `$beforeRelease` returned. When anything fails the lock stays and writes to the type stay frozen.
     *
     * @param (callable(array<string, mixed> $result): void)|null $beforeRelease the caller's switch; if it throws, the lock stays
     * @return array{ok: bool, direction: string, objects: int, copied: int, resumed_after: string|null, took_over: array<string, mixed>|null, media_files: int, verify: array<string, mixed>, source: string, target: string}
     * @throws MigrationRefused before anything is written
     */
    public function run(?callable $beforeRelease = null): array
    {
        // Freeze first, then read: the keys and rows the plan, the copy and the verify see are the frozen ones, so
        // nothing saved while the plan reads the source can be left behind.
        $acquired = $this->state->acquire($this->direction());
        $this->sourceKeys = null;

        $plan = $this->plan();
        if ($plan['refusals']) {
            // A lock this run took fresh goes again; one taken over from a crashed run stays, as it was.
            if ($acquired['took_over'] === null) {
                $this->state->release();
            }
            throw new MigrationRefused($plan['refusals']);
        }

        $copy = $this->copy();
        $verify = $this->verify();

        $result = [
            'ok' => $verify['ok'],
            'direction' => $this->direction(),
            'objects' => $plan['objects'],
            'copied' => $copy['copied'],
            'resumed_after' => $copy['resumed_after'],
            'took_over' => $acquired['took_over'],
            'media_files' => $copy['media_files'],
            'verify' => $verify,
            'source' => $plan['source'],
            'target' => $plan['target'],
        ];

        if (!$verify['ok']) {
            $this->progress(['status' => 'failed']);

            return $result;
        }

        $this->progress(['status' => 'verified']);
        if ($beforeRelease !== null) {
            $beforeRelease($result);
        }
        $this->progress(['status' => 'done']);
        $this->state->release();

        return $result;
    }

    /**
     * Copy every source key after the last one noted, in sorted order.
     *
     * @return array{copied: int, resumed_after: string|null, media_files: int}
     */
    private function copy(): array
    {
        $keys = $this->sourceKeys();
        $resume = $this->resumeFrom();
        $after = $resume !== null ? (string)$resume['last_key'] : null;
        $done = $resume !== null ? (int)($resume['copied'] ?? 0) : 0;
        $mediaFiles = $resume !== null ? (int)($resume['media_files'] ?? 0) : 0;
        $newest = $resume !== null ? (int)($resume['newest'] ?? 0) : 0;
        $started = $resume !== null ? (int)($resume['started'] ?? time()) : time();

        $remaining = $after === null ? $keys : array_values(array_filter($keys, static fn (string $key): bool => strcmp($key, $after) > 0));
        $total = count($keys);
        $this->progress([
            'status' => 'copying',
            'direction' => $this->direction(),
            'source' => $this->describe($this->source),
            'target' => $this->describe($this->target),
            'last_key' => $after,
            'copied' => $done,
            'total' => $total,
            'media_files' => $mediaFiles,
            'newest' => $newest,
            'started' => $started,
        ]);

        $n = 0;
        foreach (array_chunk($remaining, $this->batch) as $chunk) {
            $rows = $this->read($this->source, $chunk);
            $write = [];
            foreach ($chunk as $key) {
                $row = $rows[$key] ?? null;
                if (!is_array($row) || isset($row['__ERROR'])) {
                    throw new RuntimeException(sprintf('Object "%s" can\'t be read from the source now, so the move stopped. Nothing was lost; fix it and run the command again.', $key));
                }
                $write[$key] = $row;
            }

            $this->write($write);
            foreach ($write as $key => $row) {
                $newest = max($newest, (int)($row['__META']['storage_timestamp'] ?? 0));
                $mediaFiles += $this->copyMedia((string)$key);
            }

            $done += count($chunk);
            $last = (string)end($chunk);
            $this->progress(['last_key' => $last, 'copied' => $done, 'media_files' => $mediaFiles, 'newest' => $newest]);
            $this->emit('copied', ['done' => $done, 'total' => $total]);
            if ($this->afterBatch !== null) {
                ($this->afterBatch)(++$n, $last);
            }
        }

        $this->finishTarget($newest);

        return ['copied' => $done, 'resumed_after' => $after, 'media_files' => $mediaFiles];
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     */
    private function write(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        if ($this->target instanceof DatabaseStorage) {
            $this->target->importRows($rows);

            return;
        }

        $stamps = [];
        foreach ($rows as $key => $row) {
            $stamps[$key] = (int)($row['__META']['storage_timestamp'] ?? 0);
            unset($rows[$key]['__META']);
        }
        $this->target->replaceRows($rows);

        // File targets keep an object's update time as the time of its file.
        if (method_exists($this->target, 'getPathFromKey')) {
            foreach ($stamps as $key => $stamp) {
                if ($stamp > 0) {
                    @touch($this->absolute($this->target->getPathFromKey((string)$key)), $stamp);
                }
            }
        }
        if (method_exists($this->target, 'clearCache')) {
            $this->target->clearCache();
        }
    }

    /**
     * After the last batch: a single file target takes the newest update time, and a stale index file of a file target is removed (it is only a cache, and is rebuilt on the next load).
     */
    private function finishTarget(int $newest): void
    {
        if ($this->target instanceof SimpleStorage) {
            $path = $this->target->getStoragePath();
            if ($newest > 0 && is_string($path) && is_file($this->absolute($path))) {
                @touch($this->absolute($path), $newest);
            }
        }

        if ($this->target instanceof AbstractFilesystemStorage && !$this->target instanceof DatabaseStorage) {
            $index = $this->target->getIndexFilePath();
            if ($index !== null) {
                $file = $this->absolute($index);
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        if (method_exists($this->target, 'clearCache')) {
            $this->target->clearCache();
        }
    }

    // -------------------------------------------------------------- verify

    /**
     * Compare every key on both sides. With `prune`, keys only the target has are removed first.
     *
     * @return array{ok: bool, checked: int, pruned: int, differences: int, shown: list<array{key: string, what: string, detail: string}>}
     */
    public function verify(): array
    {
        $keys = $this->sourceKeys();
        $differences = [];
        $count = 0;
        $record = function (string $key, string $what, string $detail = '') use (&$differences, &$count): void {
            $count++;
            if (count($differences) < self::DIFFERENCES_SHOWN) {
                $differences[] = ['key' => $key, 'what' => $what, 'detail' => $detail];
            }
        };

        $targetKeys = $this->targetKeys();
        $targetSet = array_flip($targetKeys);
        $extra = array_values(array_diff($targetKeys, $keys));
        $pruned = 0;
        if ($extra && ($this->prune || $this->owned())) {
            $this->target->deleteRows(array_fill_keys($extra, null));
            $pruned = count($extra);
            $extra = [];
        }
        foreach ($extra as $key) {
            $record($key, 'extra in the target', 'the source has no such object');
        }

        // Index values live with the objects in a database, so they are checked on whichever side is one.
        $indexed = $this->target instanceof DatabaseStorage ? $this->target : ($this->source instanceof DatabaseStorage ? $this->source : null);
        $indexFields = $indexed?->getIndexFields() ?? [];

        $checked = 0;
        foreach (array_chunk($keys, $this->batch) as $chunk) {
            $mine = $this->read($this->source, $chunk);
            $theirs = $this->read($this->target, array_values(array_filter($chunk, static fn (string $key): bool => isset($targetSet[$key]))));
            $meta = $indexed !== null && $indexFields ? $indexed->getMetaData($chunk) : [];

            foreach ($chunk as $key) {
                $checked++;
                $a = $mine[$key] ?? null;
                $b = $theirs[$key] ?? null;
                if (!is_array($a)) {
                    $record($key, 'unreadable in the source');
                    continue;
                }
                if (!is_array($b) || isset($b['__ERROR'])) {
                    $record($key, 'missing in the target', isset($b['__ERROR']) ? (string)$b['__ERROR'] : '');
                    continue;
                }

                try {
                    if (RowHash::of($a) !== RowHash::of($b)) {
                        $record($key, 'row differs', $this->differingFields($a, $b));
                    }
                } catch (JsonException $e) {
                    $record($key, 'row can\'t be compared', $e->getMessage());
                    continue;
                }

                if ($indexed !== null && $indexFields) {
                    $expected = $this->indexValues($indexed, $a, $indexFields);
                    $actual = $this->indexValues($indexed, $meta[$key] ?? [], $indexFields, true);
                    if (RowHash::canonical($expected) !== RowHash::canonical($actual)) {
                        $record($key, 'index values differ', 'run bin/plugin flex-objects db reindex --full and try again');
                    }
                }

                foreach ($this->mediaDifferences($key) as $detail) {
                    $record($key, 'media', $detail);
                }
            }
            $this->emit('verified', ['done' => $checked, 'total' => count($keys)]);
        }

        return ['ok' => $count === 0, 'checked' => $checked, 'pruned' => $pruned, 'differences' => $count, 'shown' => $differences];
    }

    /**
     * The index entry values of a row for the given fields: computed from a stored row, or taken from an entry the storage reports.
     *
     * @param array<string, mixed> $source
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function indexValues(DatabaseStorage $db, array $source, array $fields, bool $entry = false): array
    {
        if (!$entry) {
            unset($source['__META']);
            $source = IndexEntries::values($source, $fields, $db->getIndexRelations());
        }

        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $source[$field] ?? null;
        }
        $unindexed = $source[FlexIndex::UNINDEXED] ?? [];
        $unindexed = is_array($unindexed) ? array_values(array_intersect($unindexed, $fields)) : [];
        sort($unindexed);
        if ($unindexed) {
            $values[FlexIndex::UNINDEXED] = $unindexed;
        }

        return $values;
    }

    /**
     * Top level fields whose values differ, for the report.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function differingFields(array $a, array $b): string
    {
        unset($a['__META'], $a['__ERROR'], $b['__META'], $b['__ERROR']);
        $names = [];
        foreach (array_keys($a + $b) as $name) {
            $left = array_key_exists($name, $a) ? RowHash::canonical([$name => $a[$name]]) : null;
            $right = array_key_exists($name, $b) ? RowHash::canonical([$name => $b[$name]]) : null;
            if ($left !== $right) {
                $names[] = (string)$name;
            }
        }
        $shown = array_slice($names, 0, 5);

        return $shown ? 'fields: ' . implode(', ', $shown) . (count($names) > 5 ? ', ...' : '') : '';
    }

    /**
     * @return list<string>
     */
    private function mediaDifferences(string $key): array
    {
        $from = $this->mediaDir($this->source, $key);
        $to = $this->mediaDir($this->target, $key);
        if ($from === null || $to === null || $from === $to) {
            return [];
        }

        $mine = $this->mediaFiles($this->source, $key);
        $theirs = $this->mediaFiles($this->target, $key);
        $problems = [];
        foreach ($mine as $rel => $abs) {
            if (!isset($theirs[$rel])) {
                $problems[] = "{$rel} is missing in the target";
            } elseif (filesize($abs) !== filesize($theirs[$rel])) {
                $problems[] = "{$rel} has another size in the target";
            } elseif (!$this->quick && hash_file('sha256', $abs) !== hash_file('sha256', $theirs[$rel])) {
                $problems[] = "{$rel} has other content in the target";
            }
        }
        foreach ($theirs as $rel => $abs) {
            if (isset($mine[$rel])) {
                continue;
            }
            if ($this->prune || $this->owned()) {
                @unlink($abs);
            } else {
                $problems[] = "{$rel} is in the target only";
            }
        }

        return $problems;
    }

    // ---------------------------------------------------------------- keys

    /**
     * Why the target can't take a key, or null.
     */
    private function keyProblem(string $key): ?string
    {
        if ($key === '') {
            return 'the key is empty';
        }
        if (str_contains($key, '@@')) {
            return 'the key contains @@, which marks a key still to be made';
        }
        if ($this->target instanceof SimpleStorage) {
            return null;
        }
        if ($this->target instanceof DatabaseStorage && strlen($key) > DatabaseStorage::KEY_MAX) {
            return sprintf('the key is %d bytes, at most %d fit', strlen($key), DatabaseStorage::KEY_MAX);
        }
        if (preg_match(self::KEY_CHARACTERS, $key)) {
            return 'the key has a character that can\'t be in a folder name (/ \\ ? * : ; { } or a line break)';
        }
        if (str_contains($key, '..')) {
            return 'the key contains ..';
        }
        if (str_starts_with($key, '.')) {
            return 'the key starts with a dot';
        }
        if ($this->target instanceof AbstractFilesystemStorage && $this->target->normalizeKey($key) !== $key) {
            return sprintf('the target would store it as "%s"', $this->target->normalizeKey($key));
        }

        return null;
    }

    /**
     * @return list<string> sorted as strings
     */
    private function sourceKeys(): array
    {
        if ($this->sourceKeys === null) {
            $keys = array_map('strval', array_keys($this->source->getExistingKeys()));
            sort($keys, SORT_STRING);
            $this->sourceKeys = $keys;
        }

        return $this->sourceKeys;
    }

    /**
     * @return list<string>
     */
    private function targetKeys(): array
    {
        $keys = array_map('strval', array_keys($this->target->getExistingKeys()));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Rows of the given keys as the storage reads them, keyed by string key. A key the storage doesn't have is null.
     *
     * @param list<string> $keys
     * @return array<string, array<string, mixed>|null>
     */
    private function read(FlexStorageInterface $storage, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $list = [];
        foreach ($storage->readRows(array_fill_keys($keys, null)) as $key => $row) {
            $list[(string)$key] = is_array($row) ? $row : null;
        }

        return $list;
    }

    // --------------------------------------------------------------- media

    /**
     * Copy one object's media files into the target's folder for it. Files already there with the same size and content are left alone.
     *
     * @return int files copied
     */
    private function copyMedia(string $key): int
    {
        $from = $this->mediaDir($this->source, $key);
        $to = $this->mediaDir($this->target, $key);
        if ($from === null || $to === null || $from === $to) {
            return 0;
        }

        $copied = 0;
        foreach ($this->mediaFiles($this->source, $key) as $rel => $abs) {
            $dest = $to . '/' . $rel;
            if (is_file($dest) && filesize($dest) === filesize($abs) && ($this->quick || hash_file('sha256', $dest) === hash_file('sha256', $abs))) {
                continue;
            }

            $folder = dirname($dest);
            if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
                throw new RuntimeException(sprintf('Cannot create the media folder %s', $folder));
            }

            // Copy beside the file and rename, so a stop never leaves half a file under the real name.
            $tmp = $dest . '.migrating';
            if (!@copy($abs, $tmp)) {
                throw new RuntimeException(sprintf('Cannot copy media file %s', $abs));
            }
            @touch($tmp, (int)filemtime($abs));
            if (!rename($tmp, $dest)) {
                @unlink($tmp);
                throw new RuntimeException(sprintf('Cannot move media file into place: %s', $dest));
            }
            $copied++;
        }

        return $copied;
    }

    /**
     * The media files of an object: `[path inside the folder => absolute path]`, without the object's own data file and without links.
     *
     * @return array<string, string>
     */
    private function mediaFiles(FlexStorageInterface $storage, string $key): array
    {
        $dir = $this->mediaDir($storage, $key);
        if ($dir === null || !is_dir($dir)) {
            return [];
        }

        $skip = method_exists($storage, 'getPathFromKey') ? $this->absolute((string)$storage->getPathFromKey($key)) : null;
        $list = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
        /** @var SplFileInfo $info */
        foreach ($iterator as $info) {
            if (!$info->isFile() || $info->isLink() || $info->getPathname() === $skip || str_ends_with($info->getFilename(), '.migrating')) {
                continue;
            }
            $list[substr($info->getPathname(), strlen($dir) + 1)] = $info->getPathname();
        }
        ksort($list, SORT_STRING);

        return $list;
    }

    private function mediaDir(FlexStorageInterface $storage, string $key): ?string
    {
        $path = $storage->getMediaPath($key);

        return is_string($path) && $path !== '' ? rtrim($this->absolute($path), '/') : null;
    }

    private function absolute(string $path): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)) {
            /** @var UniformResourceLocator $locator */
            $locator = Grav::instance()['locator'];
            $resolved = $locator->findResource($path, true, true);

            return is_string($resolved) ? $resolved : $path;
        }
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return rtrim(GRAV_WEBROOT, '/') . '/' . $path;
    }

    // ------------------------------------------------------------ progress

    /**
     * The progress of an interrupted copy this run can carry on from, or null for a fresh start.
     *
     * @return array<string, mixed>|null
     */
    private function resumeFrom(): ?array
    {
        if ($this->restart) {
            return null;
        }

        $progress = $this->state->readProgress();
        if (
            $progress === null
            || ($progress['status'] ?? null) !== 'copying'
            || ($progress['direction'] ?? null) !== $this->direction()
            || ($progress['target'] ?? null) !== $this->describe($this->target)
            || ($progress['source'] ?? null) !== $this->describe($this->source)
            || !isset($progress['last_key']) || !is_string($progress['last_key'])
        ) {
            return null;
        }

        return $progress;
    }

    /**
     * Whether the target's rows are from an earlier, unfinished run of this same move (the progress file names this
     * source and target, and the run never got to `done`). A finished move's rows belong to the site from then on:
     * a later run compares them like anyone else's, and only `--prune` replaces or removes them.
     */
    private function owned(): bool
    {
        $progress = $this->state->readProgress();

        return $progress !== null
            && in_array($progress['status'] ?? null, ['copying', 'failed', 'verified'], true)
            && ($progress['direction'] ?? null) === $this->direction()
            && ($progress['source'] ?? null) === $this->describe($this->source)
            && ($progress['target'] ?? null) === $this->describe($this->target);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function progress(array $changes): void
    {
        $progress = $changes + ($this->state->readProgress() ?? []);
        $progress['updated'] = time();
        $this->state->writeProgress($progress);
    }

    private function emit(string $event, array $info): void
    {
        if ($this->notify !== null) {
            ($this->notify)($event, $info);
        }
    }

    /**
     * Where a storage keeps its objects, for messages and for telling progress files apart.
     */
    public function describe(FlexStorageInterface $storage): string
    {
        if ($storage instanceof DatabaseStorage) {
            $db = $storage->getDb();

            return sprintf('database %s (%s, tables %s*)', $storage->getFlexType(), $db->target(), $db->prefix());
        }

        $path = $storage->getStoragePath();

        return $path !== null ? $path : $storage::class;
    }
}
