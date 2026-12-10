<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Trash;

use Grav\Common\Grav;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use function bin2hex;
use function chr;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function ord;
use function preg_match;
use function random_bytes;
use function rename;
use function rmdir;
use function scandir;
use function str_split;
use function str_starts_with;
use function substr;
use function touch;
use function unlink;
use function vsprintf;

/**
 * The trash on disk, the same for every storage type: `user-data://flex-objects/.trash/{type}/{id}/entry.json`, with a
 * copy of the object's media in `media/` next to it when it had any.
 *
 * Paths are built only from a type that matches {@see TYPE_PATTERN} and an id that is a UUID v4 this class generated
 * ({@see isId()}); keys never become paths. The folder starts with a dot, which every web server config Grav ships
 * refuses to serve, and lives under `user/data`, which they refuse as well.
 *
 * An entry is written to `.pending-{id}` first and renamed to `{id}` once the object is gone ({@see commit()}), so a
 * delete that fails after its copy was written leaves no entry for an object that still exists.
 */
final class TrashStore
{
    public const FOLDER = 'user-data://flex-objects/.trash';

    /** Flex types a trash folder can be named after. */
    public const TYPE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/D';

    /** A UUID v4, lower case. */
    public const ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const PENDING = '.pending-';
    private const SWEPT = '.swept';
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT;

    /** @var array<string, list<array<string, mixed>>>|null Entries per type, read once until the next write. */
    private ?array $entries = null;

    public function __construct(private readonly string $dir)
    {
    }

    /**
     * The site's trash, or null when the site has no user data stream.
     */
    public static function forSite(?Grav $grav = null): ?self
    {
        $grav ??= Grav::instance();
        if (!isset($grav['locator'])) {
            return null;
        }

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $dir = $locator->findResource(self::FOLDER, true, true);

        return is_string($dir) && $dir !== '' ? new self($dir) : null;
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public static function newId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1;
    }

    public static function isType(mixed $type): bool
    {
        return is_string($type) && preg_match(self::TYPE_PATTERN, $type) === 1;
    }

    /**
     * Write an entry as pending, with a copy of the media folder (every file but `$exclude`, the object's own data
     * file when it lives in that folder) and of the object's own data file (`$dataFile`), kept byte for byte under
     * `object/` and named in the entry's `data_file`.
     *
     * @param array<string, mixed> $entry Must hold a valid `type` and `id`.
     * @throws RuntimeException When anything can't be written; nothing is left behind.
     */
    public function begin(array $entry, ?string $mediaFolder = null, ?string $exclude = null, ?string $dataFile = null): void
    {
        $path = $this->pendingPath($entry['type'] ?? null, $entry['id'] ?? null);
        try {
            $this->makeDir($path);
            $entry['media'] = false;
            if ($mediaFolder !== null && is_dir($mediaFolder)) {
                $entry['media'] = $this->copyTree($mediaFolder, $path . '/media', $exclude) > 0;
            }
            unset($entry['data_file']);
            if ($dataFile !== null && is_file($dataFile)) {
                $this->makeDir($path . '/object');
                if (!@copy($dataFile, $path . '/object/' . basename($dataFile))) {
                    throw new RuntimeException('could not copy the data file');
                }
                $entry['data_file'] = basename($dataFile);
            }
            $this->writeJson($path . '/entry.json', $entry);
        } catch (\Throwable $e) {
            self::removeTree($path);

            throw new RuntimeException(sprintf('Flex trash: could not write the trash copy of %s/%s: %s', $entry['type'] ?? '?', $entry['key'] ?? '?', $e->getMessage()), 0, $e);
        }
        $this->entries = null;
    }

    /**
     * Turn a pending entry into a trash entry.
     */
    public function commit(string $type, string $id): bool
    {
        $from = $this->pendingPath($type, $id);
        if (!is_dir($from)) {
            return false;
        }
        $this->entries = null;

        return rename($from, $this->entryPath($type, $id));
    }

    /**
     * Drop a pending entry (the delete it was written for didn't happen).
     */
    public function discard(string $type, string $id): void
    {
        self::removeTree($this->pendingPath($type, $id));
    }

    /**
     * Pending entries of a type: `[id => modification time]`.
     *
     * @return array<string, int>
     */
    public function pending(string $type): array
    {
        $list = [];
        foreach ($this->children($this->typePath($type)) as $name) {
            if (str_starts_with($name, self::PENDING) && self::isId($id = substr($name, strlen(self::PENDING)))) {
                $list[$id] = (int)@filemtime($this->typePath($type) . '/' . $name);
            }
        }

        return $list;
    }

    /**
     * A pending entry as written, for deciding what to do with one left behind.
     *
     * @return array<string, mixed>|null
     */
    public function readPending(string $type, string $id): ?array
    {
        return $this->readJson($this->pendingPath($type, $id) . '/entry.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(string $type, string $id): ?array
    {
        if (!self::isType($type) || !self::isId($id)) {
            return null;
        }
        $entry = $this->readJson($this->entryPath($type, $id) . '/entry.json');

        return $entry !== null && ($entry['type'] ?? null) === $type && ($entry['id'] ?? null) === $id ? $entry : null;
    }

    /**
     * Rewrite an entry's `entry.json` (the folder and its media stay).
     *
     * @param array<string, mixed> $entry
     */
    public function update(array $entry): void
    {
        $path = $this->entryPath($entry['type'] ?? null, $entry['id'] ?? null);
        if (!is_dir($path)) {
            throw new RuntimeException('Flex trash: no such entry');
        }
        $this->writeJson($path . '/entry.json', $entry);
        $this->entries = null;
    }

    public function remove(string $type, string $id): void
    {
        self::removeTree($this->entryPath($type, $id));
        $this->entries = null;
    }

    /**
     * The folder of an entry's media copy, or null when it has none.
     */
    public function mediaPath(string $type, string $id): ?string
    {
        $path = $this->entryPath($type, $id) . '/media';

        return is_dir($path) ? $path : null;
    }

    /**
     * The copy of an entry's data file as it was stored, or null when it has none.
     *
     * @param array<string, mixed> $entry
     */
    public function dataFile(array $entry): ?string
    {
        $name = $entry['data_file'] ?? null;
        if (!is_string($name) || $name === '' || $name !== basename($name)) {
            return null;
        }
        $file = $this->entryPath($entry['type'] ?? null, $entry['id'] ?? null) . '/object/' . $name;

        return is_file($file) ? $file : null;
    }

    /**
     * Types that have a trash folder.
     *
     * @return list<string>
     */
    public function types(): array
    {
        $list = [];
        foreach ($this->children($this->dir) as $name) {
            if (self::isType($name) && is_dir($this->dir . '/' . $name)) {
                $list[] = $name;
            }
        }

        return $list;
    }

    /**
     * Every entry of a type, or of every type.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(?string $type = null): array
    {
        if ($this->entries === null) {
            $this->entries = [];
            foreach ($this->types() as $name) {
                $list = [];
                foreach ($this->children($this->typePath($name)) as $id) {
                    if (self::isId($id) && ($entry = $this->read($name, $id)) !== null) {
                        $list[] = $entry;
                    }
                }
                $this->entries[$name] = $list;
            }
        }

        if ($type !== null) {
            return $this->entries[$type] ?? [];
        }

        return $this->entries === [] ? [] : array_merge(...array_values($this->entries));
    }

    /**
     * Number of entries of a type, counted from the folder names (no entry is read).
     */
    public function count(string $type): int
    {
        if (!self::isType($type)) {
            return 0;
        }
        $count = 0;
        foreach ($this->children($this->typePath($type)) as $name) {
            if (self::isId($name)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * When the retention sweep last ran for a type (0: never).
     */
    public function sweptAt(string $type): int
    {
        $file = $this->typePath($type) . '/' . self::SWEPT;

        return is_file($file) ? (int)@filemtime($file) : 0;
    }

    public function markSwept(string $type, int $time): void
    {
        $path = $this->typePath($type);
        if (is_dir($path)) {
            @touch($path . '/' . self::SWEPT, $time);
        }
    }

    /**
     * Copy a folder, every file but `$exclude`, into another (created as needed). Returns the number of files copied.
     */
    public function copyTree(string $from, string $to, ?string $exclude = null): int
    {
        $count = 0;
        foreach ($this->children($from) as $name) {
            $source = $from . '/' . $name;
            if (is_link($source)) {
                continue;
            }
            if (is_dir($source)) {
                $count += $this->copyTree($source, $to . '/' . $name, $exclude);
                continue;
            }
            if ($exclude !== null && realpath($source) === $exclude) {
                continue;
            }
            $this->makeDir($to);
            if (!@copy($source, $to . '/' . $name)) {
                throw new RuntimeException("could not copy {$name}");
            }
            $count++;
        }

        return $count;
    }

    private function typePath(string $type): string
    {
        if (!self::isType($type)) {
            throw new RuntimeException('Flex trash: bad type');
        }

        return $this->dir . '/' . $type;
    }

    private function entryPath(mixed $type, mixed $id): string
    {
        if (!self::isId($id)) {
            throw new RuntimeException('Flex trash: bad entry id');
        }

        return $this->typePath((string)$type) . '/' . $id;
    }

    private function pendingPath(mixed $type, mixed $id): string
    {
        if (!self::isId($id)) {
            throw new RuntimeException('Flex trash: bad entry id');
        }

        return $this->typePath((string)$type) . '/' . self::PENDING . $id;
    }

    /**
     * @return list<string>
     */
    private function children(string $path): array
    {
        if (!is_dir($path)) {
            return [];
        }
        $names = @scandir($path);

        return $names === false ? [] : array_values(array_filter($names, static fn (string $name): bool => $name !== '.' && $name !== '..'));
    }

    private function makeDir(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('could not create a folder');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $file, array $data): void
    {
        // A name of its own per write, so two writes of the same entry never share a temporary file.
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($data, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
            @unlink($tmp);

            throw new RuntimeException('could not write entry.json');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (@scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
