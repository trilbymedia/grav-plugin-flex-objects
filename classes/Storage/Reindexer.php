<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Lease;
use function array_diff_key;
use function array_intersect_assoc;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function sha1;

/**
 * Keeps the stored values of one database directory in step with its blueprint.
 *
 * The fields the values and index entries are written for ({@see DatabaseStorage::getFieldSignatures()}) are fingerprinted. The fingerprint, the fields that are ready, the fields wanted and a backfill cursor live in the kv table under `values:{sha1 of type}`:
 *
 * - same fingerprint: nothing to do (one kv read per request);
 * - changed: fields with the same description stay ready, rows of fields that went away are deleted, and the new ones are backfilled in key order, a batch at a time, each batch rewriting those objects' values and index values and moving the cursor in one transaction. When the end is reached every wanted field is ready.
 *
 * A request that touches the directory backfills for at most {@see REQUEST_SECONDS} under the lease `reindex:{sha1 of type}`, taken without waiting: when another process holds it this request just carries on. `bin/plugin flex-objects db reindex` runs without a time limit. A crash loses at most the batch it was in; the next run continues after the cursor.
 */
final class Reindexer
{
    public const REQUEST_SECONDS = 2.0;
    public const BATCH = 500;
    private const LEASE_TTL = 60;

    private string $type;
    /** @var array{fp: ?string, ready: array<string, string>, target: array<string, string>, cursor: ?string, done: int}|null */
    private ?array $state = null;
    private ?string $fingerprint = null;
    /** Set by a batch that found the state written for another blueprint than this process has. */
    private bool $stale = false;

    public function __construct(
        private readonly DatabaseStorage $storage,
        private readonly FlexDb $db,
        private readonly int $batch = self::BATCH,
    ) {
        $this->type = $storage->getFlexType();
    }

    /** The kv key of this type's state: hashed, as kv keys are at most 64 bytes and a type may be 64 characters. */
    public function stateKey(): string
    {
        return 'values:' . sha1($this->type);
    }

    public function leaseName(): string
    {
        return 'reindex:' . sha1($this->type);
    }

    public function fingerprint(): string
    {
        return $this->fingerprint ??= sha1((string)json_encode([
            QueryValues::VERSION,
            $this->storage->getKeyField(),
            $this->storage->getFieldSignatures(),
        ]));
    }

    /**
     * Fields whose values are in place: `[field => signature]`.
     *
     * @return array<string, string>
     */
    public function readyFields(): array
    {
        return $this->state()['ready'];
    }

    /**
     * Fields still being backfilled.
     *
     * @return list<string>
     */
    public function pendingFields(): array
    {
        $state = $this->state();

        return array_map('strval', array_keys(array_diff_key($state['target'], array_intersect_assoc($state['ready'], $state['target']))));
    }

    public function isPending(): bool
    {
        $state = $this->state();

        return $state['fp'] !== $this->fingerprint() || $state['ready'] !== $state['target'];
    }

    /**
     * Objects rewritten by the backfill so far, and the key it continues after.
     *
     * @return array{done: int, cursor: ?string}
     */
    public function progress(): array
    {
        $state = $this->state();

        return ['done' => $state['done'], 'cursor' => $state['cursor']];
    }

    /**
     * Compare the stored fingerprint with the blueprint's and start a backfill when they differ.
     */
    public function sync(): void
    {
        $state = $this->state();
        if ($state['fp'] === $this->fingerprint()) {
            return;
        }

        $target = $this->storage->getFieldSignatures();
        $this->db->connection()->transaction(function (Connection $c) use ($target): void {
            // Read again inside the transaction, locked: another request may have got here first, and a backfill
            // batch must not write its older state over this one.
            $state = $this->load($c);
            if ($state['fp'] === $this->fingerprint()) {
                $this->state = $state;

                return;
            }

            $keep = array_intersect_assoc($state['ready'], $target);
            foreach (array_keys(array_diff_key($state['ready'] + $state['target'], $keep)) as $field) {
                $c->execute("DELETE FROM {$this->storage->valuesTable()} WHERE type = ? AND field = ?", [$this->type, (string)$field]);
            }

            $this->save(['fp' => $this->fingerprint(), 'ready' => $keep, 'target' => $target, 'cursor' => null, 'done' => 0]);
        });
    }

    /**
     * Rebuild every object's values, keeping the ready fields usable meanwhile: needed after the site's timezone changed, since the time form of a date depends on it.
     */
    public function restart(): void
    {
        $this->sync();
        $this->db->connection()->transaction(function (Connection $c): void {
            $state = $this->load($c);
            $state['cursor'] = null;
            $state['done'] = 0;
            $state['full'] = true;
            $this->save($state);
        });
    }

    /**
     * Backfill for at most `$seconds` (null: until done) when fields are pending and nobody else is at it.
     *
     * @param (callable(int $done, ?string $cursor): void)|null $afterBatch called after each committed batch
     * @return bool whether everything is ready now
     */
    public function runFor(?float $seconds, ?callable $afterBatch = null): bool
    {
        $state = $this->state();
        if (!$this->needsWork($state)) {
            return true;
        }

        $lease = new Lease($this->db->connection(), $this->db->tables(), $this->db->options());
        if (!$lease->acquire($this->leaseName(), self::LEASE_TTL)) {
            return false;
        }

        $deadline = $seconds === null ? null : microtime(true) + $seconds;
        $renewed = microtime(true);
        try {
            $this->stale = false;
            while (true) {
                $finished = $this->batch();
                if ($finished) {
                    return true;
                }
                if ($this->stale) {
                    return false;
                }
                if ($afterBatch !== null) {
                    $state = $this->state();
                    $afterBatch($state['done'], $state['cursor']);
                }
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
                // Renewed once half the lease has gone by: MySQL counts an update that changes nothing (a renewal in
                // the same second) as no row, which the lease would read as lost. A batch that outlived the lease may
                // have been taken over by another process, so this one stops; a batch reads and writes the state
                // locked, so the two never undo each other's work either way.
                if (microtime(true) - $renewed >= self::LEASE_TTL / 2) {
                    if (!$lease->renew($this->leaseName(), self::LEASE_TTL)) {
                        return false;
                    }
                    $renewed = microtime(true);
                }
            }
        } finally {
            $lease->release($this->leaseName());
        }
    }

    /**
     * One batch: rewrite the next objects after the cursor and move it, in one transaction.
     *
     * @return bool whether the backfill reached the end
     */
    private function batch(): bool
    {
        try {
            return $this->db->connection()->transaction(fn (Connection $c): bool => $this->rewriteBatch($c));
        } catch (\Throwable $e) {
            // The transaction rolled back: forget what this batch thought it had saved.
            $this->state = null;

            throw $e;
        }
    }

    private function rewriteBatch(Connection $c): bool
    {
        $state = $this->load($c);
        if (!$this->needsWork($state)) {
            $this->state = $state;

            return true;
        }
        if ($state['fp'] !== $this->fingerprint()) {
            // The blueprint changed under this process: the request that has the new one carries on, not this one.
            $this->state = $state;
            $this->stale = true;

            return false;
        }

        // The rows are locked until the batch commits (MySQL, PostgreSQL), so a save of one of them waits and then
        // writes its own values after the batch, never before it; SQLite runs one write transaction at a time.
        $limit = max(1, $this->batch);
        $objects = $this->storage->objectsTable();
        $lock = $this->forUpdate($c);
        $rows = $state['cursor'] === null
            ? $c->fetchAll("SELECT obj_key, data FROM {$objects} WHERE type = ? ORDER BY obj_key LIMIT {$limit}{$lock}", [$this->type])
            : $c->fetchAll("SELECT obj_key, data FROM {$objects} WHERE type = ? AND obj_key > ? ORDER BY obj_key LIMIT {$limit}{$lock}", [$this->type, $state['cursor']]);

        foreach ($rows as $row) {
            $key = (string)$row['obj_key'];
            $data = json_decode((string)$row['data'], true);
            $data = $this->storage->readBack($key, is_array($data) ? $data : []);
            $index = $this->storage->writeValues($c, $key, $data);
            $c->execute("UPDATE {$objects} SET index_json = ? WHERE type = ? AND obj_key = ?", [$index, $this->type, $key]);
            $state['cursor'] = $key;
        }
        $state['done'] += count($rows);

        $finished = count($rows) < $limit;
        if ($finished) {
            $state['ready'] = $state['target'];
            $state['cursor'] = null;
            unset($state['full']);
        }
        $this->save($state);

        return $finished;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function needsWork(array $state): bool
    {
        return $state['ready'] !== $state['target'] || !empty($state['full']);
    }

    /**
     * @return array{fp: ?string, ready: array<string, string>, target: array<string, string>, cursor: ?string, done: int}
     */
    private function state(): array
    {
        return $this->state ??= $this->load();
    }

    /**
     * ` FOR UPDATE` on the engines that lock rows that way, else nothing.
     */
    private function forUpdate(Connection $c): string
    {
        return in_array($c->dialect()->name(), ['mysql', 'pgsql'], true) ? ' FOR UPDATE' : '';
    }

    /**
     * The state, read through the kv store, or inside a transaction straight from the kv table with its row locked
     * until the transaction ends (MySQL, PostgreSQL), so two transactions that change it take turns.
     *
     * @return array{fp: ?string, ready: array<string, string>, target: array<string, string>, cursor: ?string, done: int}
     */
    private function load(?Connection $c = null): array
    {
        if ($c !== null && $this->forUpdate($c) !== '') {
            $raw = $c->fetchValue("SELECT kv_value FROM {$this->db->tables()->kv} WHERE kv_key = ? FOR UPDATE", [$this->stateKey()]);
            $raw = $raw !== null ? (string)$raw : null;
        } else {
            $raw = $this->db->kv()->get($this->stateKey());
        }
        $state = is_string($raw) ? json_decode($raw, true) : null;
        $state = is_array($state) ? $state : [];

        $map = static function ($value): array {
            $list = [];
            foreach (is_array($value) ? $value : [] as $field => $signature) {
                $list[(string)$field] = (string)$signature;
            }
            ksort($list, SORT_STRING);

            return $list;
        };

        $loaded = [
            'fp' => is_string($state['fp'] ?? null) ? $state['fp'] : null,
            'ready' => $map($state['ready'] ?? []),
            'target' => $map($state['target'] ?? []),
            'cursor' => isset($state['cursor']) && is_scalar($state['cursor']) ? (string)$state['cursor'] : null,
            'done' => (int)($state['done'] ?? 0),
        ];
        if (!empty($state['full'])) {
            $loaded['full'] = true;
        }

        return $loaded;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save(array $state): void
    {
        $this->db->kv()->set($this->stateKey(), (string)json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->state = $state;
    }
}
