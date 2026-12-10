<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Plugin\FlexObjects\Builder\CandidateDirectory;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\DirectoryStats;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\SchemaGuard;
use Throwable;
use function array_column;
use function array_keys;
use function array_map;
use function array_sum;
use function count;
use function defined;
use function date;
use function file_exists;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function method_exists;
use function min;
use function number_format;
use function spl_object_id;
use function str_contains;
use function sprintf;
use function str_starts_with;
use function strlen;
use function time;

/**
 * The doctor's checks of Phase 3 features (Flex Objects 2.0): database storage, trash, moving data between storages,
 * and the size at which file storage gets slow. Used by {@see Doctor}.
 *
 * Nothing here opens a database for a directory that doesn't use one. Findings about the connection never include
 * credentials: only the engine, the target without user name and password, and messages {@see FlexDb} has scrubbed.
 */
trait DoctorStorage
{
    /** A file directory with more objects than this gets the note that database storage would keep its lists fast. */
    private const FILE_STORAGE_NOTE_AT = 5000;

    /** A migration lock older than this probably belongs to a run that is gone. */
    private const STALE_LOCK_SECONDS = 3600;

    /** Index entries always carry these, so ordering by them needs no index field. */
    private const ENTRY_KEYS = ['key', 'storage_key', 'storage_timestamp', 'flex_key'];

    /** @var array<int, list<array{level: string, message: string, hint: string}>> Findings about one database, by the object id of its FlexDb. */
    private array $databaseFindings = [];

    /**
     * What a failed load of a directory means for storage: the normaliser's own message says what is wrong, the hint
     * says what to do.
     */
    private function loadHint(string $message): string
    {
        if (str_contains($message, 'needs the flex-objects plugin 2.0 or newer')) {
            return 'Database storage needs Grav 2.2.43 or newer and the flex-objects plugin 2.0, enabled. Update both, or remove `storage: database`.';
        }
        if (str_contains($message, "can't use")) {
            return 'Accounts, groups and pages keep their own storage, and a directory whose index class loads its entries its own way can\'t use a registered storage type. Remove `storage: database` from the blueprint and from user/config/flex/<type>.yaml.';
        }

        return 'Check the blueprint against a working one, such as the Contacts sample.';
    }

    /**
     * Database storage: the type, the connection, the schema, the query values and what a database directory is
     * better off without.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkDatabase(FlexDirectory $directory): array
    {
        $type = $directory->getFlexType();
        $storage = $directory->getConfig('data.storage');
        $class = is_array($storage) ? ($storage['class'] ?? null) : null;

        if (!is_string($class) || !is_a($class, DatabaseStorage::class, true)) {
            return $this->checkDatabaseAlias($directory);
        }

        if (strlen($type) > DatabaseStorage::TYPE_MAX) {
            return [$this->error(
                sprintf('The flex type `%s` is %d characters long, and database storage keeps at most %d.', $type, strlen($type), DatabaseStorage::TYPE_MAX),
                'Give the collection a shorter type name.'
            )];
        }

        $candidate = $directory instanceof CandidateDirectory;
        $db = null;
        $databaseStorage = null;
        if (!$candidate) {
            try {
                $built = $directory->getStorage();
                if ($built instanceof DatabaseStorage) {
                    $databaseStorage = $built;
                    $db = $built->getDb();
                }
            } catch (Throwable $e) {
                return [$this->error("Database storage of {$type} can't be opened: {$e->getMessage()}", 'Check the database settings of the flex-objects plugin.')];
            }
        } else {
            $service = isset($this->grav['flex_db']) ? $this->grav['flex_db'] : null;
            $db = $service instanceof FlexDb ? $service : null;
        }

        $items = [];
        $ready = false;
        if ($db !== null) {
            $found = $this->databaseFindings($db, !$candidate);
            $items = $found;
            $ready = !$candidate && array_column($found, 'level') === [];
        }

        if ($ready && $databaseStorage !== null) {
            $items = array_merge($items, $this->checkQueryValues($databaseStorage));
        }

        $indexFields = is_array($storage['options'] ?? null) && is_array($storage['options']['index_fields'] ?? null)
            ? array_map('strval', $storage['options']['index_fields'])
            : [];
        foreach (array_keys((array) $directory->getConfig('data.ordering', [])) as $field) {
            $field = (string) $field;
            if (!in_array($field, $indexFields, true) && !in_array($field, self::ENTRY_KEYS, true)) {
                $items[] = $this->warning(
                    "`data.ordering` sorts by `{$field}`, which is not an index field, so every full index load reads every object.",
                    "Add `index: true` to `{$field}`, or remove it from `data.ordering`."
                );
            }
        }

        if (!$this->usesGenericObject($directory)) {
            $items[] = $this->info(
                "{$type} uses its own object class on database storage, so filters and sorts use the stored values, not what `getFormValue()` returns.",
                'Nothing to fix unless the class changes a value on the way out; then filter and sort on the stored field.'
            );
        }

        return $items;
    }

    /**
     * `storage: database` asked for, but the alias isn't registered, so the directory quietly uses files.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkDatabaseAlias(FlexDirectory $directory): array
    {
        try {
            $requested = $directory->getBlueprint()->get('storage');
        } catch (Throwable) {
            return [];
        }
        $type = is_array($requested) ? ($requested['type'] ?? null) : $requested;
        if ($type !== 'database') {
            return [];
        }

        $registered = method_exists(FlexDirectoryConfig::class, 'getStorageType') && FlexDirectoryConfig::getStorageType('database') !== null;
        if ($registered) {
            // Site config (`data.storage`) names another storage and wins over the blueprint.
            return [];
        }

        return [$this->error(
            "{$directory->getFlexType()} asks for `storage: database`, but the database storage type is not registered, so it uses file storage.",
            'Update Grav to 2.2.43 or newer and make sure the flex-objects plugin 2.0 is enabled.'
        )];
    }

    /**
     * Findings about the site's one database, once per request: settings, driver, connection, schema.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function databaseFindings(FlexDb $db, bool $live): array
    {
        $key = spl_object_id($db);
        if ($live && isset($this->databaseFindings[$key])) {
            return $this->databaseFindings[$key];
        }

        $items = [];
        $error = $db->configError();
        if ($error !== null) {
            $items[] = $this->error(
                $error,
                $db->prefixError() !== null
                    ? 'Set `database.prefix` in the flex-objects settings to lower case letters, digits and underscores, ending in an underscore, such as `flex_`.'
                    : 'Fix the `database` settings of the flex-objects plugin.'
            );
        } elseif (($error = $db->driverError()) !== null) {
            $items[] = $this->error(
                $error,
                'Install that PHP extension, or change `database.type` in the flex-objects settings.'
            );
        } elseif ($live) {
            $items = $this->connectionFindings($db);
            $this->databaseFindings[$key] = $items;
        }

        return $items;
    }

    /**
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function connectionFindings(FlexDb $db): array
    {
        try {
            $db->connection();
        } catch (FlexDbException $e) {
            return [$this->error($e->getMessage(), 'Check the `database` settings of the flex-objects plugin, and that the server is running.')];
        } catch (Throwable) {
            return [$this->error(
                sprintf('Flex: could not connect to the %s database at %s.', $db->engine(), $db->target()),
                'Check the `database` settings of the flex-objects plugin, and that the server is running.'
            )];
        }

        try {
            $pending = array_sum(array_map('count', $db->status()['pending']));
        } catch (Throwable) {
            return [$this->error(
                sprintf('Flex: the schema of the %s database at %s could not be read.', $db->engine(), $db->target()),
                'Run `bin/plugin flex-objects db status` for the details.'
            )];
        }

        if ($pending > 0 && !SchemaGuard::allows($db->policy(), $db->engine())) {
            return [$this->error(
                sprintf('The flex-objects database has %d pending schema step(s), and `auto_migrate: %s` does not apply them on %s.', $pending, $db->policy(), $db->engine()),
                'Run `bin/plugin flex-objects db migrate`.'
            )];
        }

        return [];
    }

    /**
     * Query values of a database directory being rebuilt after its blueprint changed.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkQueryValues(DatabaseStorage $storage): array
    {
        try {
            $count = $storage->stats()['count'];
            $reindexer = $storage->reindexer();
            if ($count === 0 || !$reindexer->isPending()) {
                return [];
            }
            $pending = $reindexer->pendingFields();
            $done = $reindexer->progress()['done'];
        } catch (Throwable) {
            return [];
        }

        return [$this->warning(
            sprintf(
                'The query values of %s are being rebuilt (%s; %s of %s done). Until then filters and sorts on those fields read every object.',
                $storage->getFlexType(),
                $pending !== [] ? 'fields ' . implode(', ', $pending) : 'every field',
                number_format($done),
                number_format($count)
            ),
            'Requests rebuild them a little at a time; `bin/plugin flex-objects db reindex ' . $storage->getFlexType() . '` finishes the job in one go.'
        )];
    }

    /**
     * `trash` on the directories that never have one, and what the trash holds.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkTrash(FlexDirectory $directory): array
    {
        $type = $directory->getFlexType();
        $refused = in_array($type, TrashManager::REFUSED_TYPES, true);

        try {
            $value = $directory->getConfig('trash');
            if ($value === null) {
                $value = $directory->getBlueprint()->get('trash');
            }
        } catch (Throwable) {
            $value = null;
        }

        if ($refused) {
            if (TrashManager::parseSettings($value) === null) {
                return [];
            }

            return [$this->error(
                "`trash` is set on {$type}, which never has a trash, so deletes there stay permanent.",
                "Remove `trash` from the blueprint and from user/config/flex/{$type}.yaml."
            )];
        }

        $manager = isset($this->grav['flex_trash']) ? $this->grav['flex_trash'] : null;
        if (!$manager instanceof TrashManager) {
            return [];
        }

        try {
            $count = $manager->count($type);
            if ($count === 0) {
                return [];
            }
            // Straight from the store: the manager's own list also runs the retention sweep, and a linter changes nothing.
            $entries = $manager->store()->entries($type);
            $oldest = $entries !== [] ? min(array_map(static fn (array $entry): int => (int) ($entry['deleted_at'] ?? 0), $entries)) : null;
            $settings = $manager->settings($directory);
        } catch (Throwable) {
            return [];
        }

        $when = $oldest !== null && $oldest > 0 ? sprintf('; the oldest was deleted on %s', date('Y-m-d', $oldest)) : '';
        if (!$settings['enabled']) {
            $hint = "Trash is off for {$type} now, so these entries stay until purged: `bin/plugin flex-objects trash purge {$type} --all`.";
        } elseif ($settings['days'] > 0) {
            $hint = "Entries are purged {$settings['days']} days after the delete. `bin/plugin flex-objects trash list {$type}` shows them.";
        } else {
            $hint = "Entries stay until purged by hand. `bin/plugin flex-objects trash list {$type}` shows them.";
        }

        return [$this->info(sprintf('The trash of %s holds %s %s%s.', $type, number_format($count), $count === 1 ? 'entry' : 'entries', $when), $hint)];
    }

    /**
     * A migration lock that freezes the directory, and the source data of a finished move.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkMigration(FlexDirectory $directory): array
    {
        if ($directory instanceof CandidateDirectory) {
            return [];
        }

        $type = $directory->getFlexType();
        $state = MigrationState::forType($type, $this->grav);
        if ($state === null) {
            return [];
        }

        $items = [];
        $lock = $state->readLock();
        if ($lock !== null) {
            $started = (int) ($lock['started'] ?? 0);
            $since = $started > 0 ? date('Y-m-d H:i', $started) : (string) ($lock['started_at'] ?? 'an unknown time');
            $stale = $started > 0 && time() - $started > self::STALE_LOCK_SECONDS;
            $items[] = $this->warning(
                sprintf(
                    'Writes to %s are frozen: a move to %s storage started %s (process %s on %s) and has not finished.',
                    $type,
                    (string) ($lock['direction'] ?? '?'),
                    $since,
                    (string) ($lock['pid'] ?? '?'),
                    (string) ($lock['host'] ?? '?')
                ),
                $stale
                    ? "That is over an hour ago. If no run is active, remove the lock with `bin/plugin flex-objects migrate-storage {$type} --unlock`."
                    : 'The lock is released when the run finishes. After a crash, run the same command again.'
            );

            return $items;
        }

        $progress = $state->readProgress();
        $source = is_array($progress) && ($progress['status'] ?? null) === 'done' ? ($progress['source'] ?? null) : null;
        if (is_string($source) && $source !== '' && !str_starts_with($source, 'database ')) {
            $path = $this->resolve($source);
            if ($path !== null && !str_starts_with($path, '/') && defined('GRAV_ROOT')) {
                $path = GRAV_ROOT . '/' . $path;
            }
            if ($path !== null && file_exists($path) && !$this->isLiveStorage($directory, $source, $path)) {
                $items[] = $this->info(
                    "The data {$type} had before its move to {$progress['direction']} storage is still at {$source}.",
                    'It was not deleted. Remove it once the site looks right.'
                );
            }
        }

        return $items;
    }

    /**
     * Whether the directory still reads and writes the place a finished move copied from (a run without `--switch`).
     */
    private function isLiveStorage(FlexDirectory $directory, string $source, string $path): bool
    {
        try {
            $live = $directory->getStorageFolder();
        } catch (Throwable) {
            return false;
        }
        if (!is_string($live) || $live === '') {
            return false;
        }

        return $live === $source || $this->resolve($live) === $path;
    }

    /**
     * A directory on file storage that has grown past the size where database storage pays off.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    private static function usesDatabase(FlexDirectory $directory): bool
    {
        $storage = $directory->getConfig('data.storage');
        $class = is_array($storage) ? ($storage['class'] ?? null) : null;

        return is_string($class) && is_a($class, DatabaseStorage::class, true);
    }

    private function checkScale(FlexDirectory $directory): array
    {
        $type = $directory->getFlexType();
        if ($directory instanceof CandidateDirectory || in_array($type, self::DEDICATED_TYPES, true)) {
            return [];
        }
        if (self::usesDatabase($directory)) {
            return [];
        }

        try {
            $count = DirectoryStats::count($directory);
        } catch (Throwable) {
            return [];
        }
        if ($count <= self::FILE_STORAGE_NOTE_AT) {
            return [];
        }

        return [$this->info(
            sprintf('%s holds %s objects on file storage. Database storage keeps lists fast at this size.', $type, number_format($count)),
            "`bin/plugin flex-objects migrate-storage {$type} --to=database --dry-run` shows what the move would do."
        )];
    }
}
