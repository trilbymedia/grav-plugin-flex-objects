<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use Grav\Common\Grav;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function gethostname;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function posix_get_last_error;
use function posix_kill;
use function preg_match;
use function rename;
use function unlink;

/**
 * The two files `migrate-storage` keeps in `user-data://flex-objects/.migrate/`: `{type}.lock`, which freezes writes to the type while it is being moved, and `{type}.json`, where the run notes how far it got.
 *
 * A lock names the process that took it. When that process is gone (a crash, Ctrl-C), a rerun of the same command takes the lock over and carries on from the progress file; until then the type stays frozen, so nothing can change under a half-finished copy. A lock of another host, or of a process still running, is never taken over: `--unlock` removes it.
 */
final class MigrationState
{
    public const FOLDER = 'user-data://flex-objects/.migrate';

    /** Types the state files can be named after. Anything else can't be migrated, and has no lock. */
    private const TYPE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D';

    /** A folder to use instead of the site's, for tests. */
    private static ?string $directoryOverride = null;

    public function __construct(private readonly string $dir, private readonly string $type)
    {
    }

    /**
     * The state of a type in this site's `.migrate` folder, or null when the site has no user data stream.
     *
     * @param Grav|null $grav the container of the caller; the site's own when not given
     */
    public static function forType(string $type, ?Grav $grav = null): ?self
    {
        $dir = self::directory($grav);

        return $dir !== null && preg_match(self::TYPE_PATTERN, $type) === 1 ? new self($dir, $type) : null;
    }

    /**
     * @internal For tests, which have no site: use this folder for the state files. Null goes back to the site's.
     */
    public static function useDirectory(?string $dir): void
    {
        self::$directoryOverride = $dir;
    }

    public static function directory(?Grav $grav = null): ?string
    {
        if (self::$directoryOverride !== null) {
            return self::$directoryOverride;
        }

        $grav ??= Grav::instance();
        if (!isset($grav['locator'])) {
            return null;
        }

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $dir = $locator->findResource(self::FOLDER, true, true);

        return is_string($dir) && $dir !== '' ? $dir : null;
    }

    /**
     * The lock of a type, or null when it can be written to. One `is_file()` for a type that isn't being moved.
     *
     * @return array<string, mixed>|null
     */
    public static function frozen(string $type, ?Grav $grav = null): ?array
    {
        return self::forType($type, $grav)?->readLock();
    }

    /**
     * Throws while the type is frozen. Called before every save and delete of an object.
     *
     * @throws StorageMigratingException
     */
    public static function assertWritable(string $type, ?Grav $grav = null): void
    {
        $lock = self::frozen($type, $grav);
        if ($lock !== null) {
            throw new StorageMigratingException($type, $lock);
        }
    }

    public function lockPath(): string
    {
        return "{$this->dir}/{$this->type}.lock";
    }

    public function progressPath(): string
    {
        return "{$this->dir}/{$this->type}.json";
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readLock(): ?array
    {
        return $this->readJson($this->lockPath());
    }

    /**
     * Take the lock. Refused when a live run holds it; a lock left by a process that is gone is taken over.
     *
     * @return array{lock: array<string, mixed>, took_over: array<string, mixed>|null}
     * @throws MigrationRefused
     */
    public function acquire(string $direction): array
    {
        $this->ensureDir();
        $lock = [
            'type' => $this->type,
            'direction' => $direction,
            'pid' => getmypid(),
            'host' => (string)gethostname(),
            'started' => time(),
            'started_at' => date('c'),
        ];

        $path = $this->lockPath();
        $took = null;
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            $held = $this->readLock();
            if ($held !== null && !self::isStale($held)) {
                throw new MigrationRefused([sprintf(
                    'Another migration of "%s" holds the lock (%s, process %s on %s, since %s). When that run is really gone, remove the lock with --unlock.',
                    $this->type,
                    (string)($held['direction'] ?? '?'),
                    (string)($held['pid'] ?? '?'),
                    (string)($held['host'] ?? '?'),
                    (string)($held['started_at'] ?? '?')
                )]);
            }
            $took = $held;
            $this->writeJson($path, $lock);
        } else {
            fwrite($handle, (string)json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            fclose($handle);
        }

        return ['lock' => $lock, 'took_over' => $took];
    }

    public function release(): void
    {
        $path = $this->lockPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * `--unlock`: remove the lock whoever holds it. Returns what it said, or null when there was none.
     *
     * @return array<string, mixed>|null
     */
    public function forceUnlock(): ?array
    {
        $lock = $this->readLock();
        if (is_file($this->lockPath())) {
            @unlink($this->lockPath());
            $lock ??= [];
        }

        return $lock;
    }

    /**
     * A lock whose process can no longer be running: this very process (it came back to the lock it left), or a process of this host that doesn't exist any more.
     *
     * @param array<string, mixed> $lock
     */
    public static function isStale(array $lock): bool
    {
        $pid = (int)($lock['pid'] ?? 0);
        if ($pid <= 0) {
            return false;
        }
        if ($pid === getmypid() && ($lock['host'] ?? null) === gethostname()) {
            return true;
        }
        if (($lock['host'] ?? null) !== gethostname() || !function_exists('posix_kill')) {
            return false;
        }

        // Signal 0 only checks. EPERM means the process exists and belongs to someone else.
        return !posix_kill($pid, 0) && posix_get_last_error() !== 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readProgress(): ?array
    {
        return $this->readJson($this->progressPath());
    }

    /**
     * @param array<string, mixed> $progress
     */
    public function writeProgress(array $progress): void
    {
        $this->ensureDir();
        $this->writeJson($this->progressPath(), $progress);
    }

    public function clearProgress(): void
    {
        if (is_file($this->progressPath())) {
            @unlink($this->progressPath());
        }
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException(sprintf('Cannot create the folder %s', $this->dir));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($path), true);

        // A lock that can't be read still freezes the type: say so rather than let writes through.
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $path, array $data): void
    {
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(sprintf('Cannot write %s', $path));
        }
    }
}
