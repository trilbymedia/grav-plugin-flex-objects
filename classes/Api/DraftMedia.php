<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use FilesystemIterator;
use function is_array;
use function is_dir;
use function is_string;

/**
 * Media uploaded on the create screen, before the object exists.
 *
 * Files live in `<root>/<type>/<draft>/` (root is `tmp://flex-objects/drafts`), with the owner recorded in
 * `<root>/<type>/<draft>.json`, outside the folder the media list reads. Draft ids are UUID v4, so the path is
 * always built from checked parts.
 */
final class DraftMedia
{
    public const MAX_AGE = 86400;

    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /**
     * @param string $root
     * @param \Closure(string, string): bool|null $sameFilesystem Whether a file and a folder share a filesystem
     *                                                            (tests force the copy path with it).
     */
    public function __construct(private readonly string $root, private readonly ?\Closure $sameFilesystem = null)
    {
    }

    public static function isValidId(?string $draft): bool
    {
        return is_string($draft) && preg_match(self::UUID_V4, strtolower($draft)) === 1;
    }

    /**
     * Folder that holds the draft's files. The type is a registered Flex type, the id a checked UUID.
     */
    public function folder(string $type, string $draft): string
    {
        $this->assertParts($type, $draft);

        return $this->root . '/' . $type . '/' . strtolower($draft);
    }

    /**
     * Username that started the draft, or null when the draft does not exist yet. A draft folder whose owner
     * record is gone has no owner anybody can prove: the empty string, so nobody may use it.
     */
    public function owner(string $type, string $draft): ?string
    {
        $file = $this->metaFile($type, $draft);
        if (!is_file($file)) {
            return is_dir($this->folder($type, $draft)) ? '' : null;
        }

        $meta = json_decode((string) file_get_contents($file), true);

        return is_array($meta) && is_string($meta['user'] ?? null) ? $meta['user'] : '';
    }

    /**
     * Whether $username may use the draft: it does not exist yet, or they started it.
     */
    public function isUsableBy(string $type, string $draft, string $username): bool
    {
        $owner = $this->owner($type, $draft);

        return $owner === null || ($owner !== '' && hash_equals($owner, $username));
    }

    /**
     * Create the draft folder and record its owner, if not done yet. Returns the folder.
     *
     * The owner record is written before the folder exists, so a draft folder never lacks one.
     */
    public function open(string $type, string $draft, string $username): string
    {
        $folder = $this->folder($type, $draft);
        $file = $this->metaFile($type, $draft);

        if (!is_file($file)) {
            if (is_dir($folder)) {
                throw new \RuntimeException('This draft has no owner record.');
            }
            $parent = dirname($file);
            if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
                throw new \RuntimeException('Unable to create the draft media folder.');
            }
            if (file_put_contents($file, (string) json_encode(['user' => $username, 'created' => time()]), LOCK_EX) === false) {
                throw new \RuntimeException('Unable to record the draft owner.');
            }
        }

        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new \RuntimeException('Unable to create the draft media folder.');
        }

        return $folder;
    }

    /**
     * File names in the draft (dot files excluded).
     *
     * @return list<string>
     */
    public function files(string $type, string $draft): array
    {
        $folder = $this->folder($type, $draft);
        if (!is_dir($folder)) {
            return [];
        }

        $names = [];
        foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $info) {
            if ($info->isFile() && !$info->isLink() && $info->getFilename()[0] !== '.') {
                $names[] = $info->getFilename();
            }
        }
        sort($names);

        return $names;
    }

    /**
     * Move every draft file into $target and remove the draft. Files that already exist in the target, and names
     * for which $skip returns true, are left out (and removed with the draft).
     *
     * A file that can't be moved keeps the whole draft in place, so nothing the user uploaded is thrown away: the
     * names are returned in `failed` and the draft is left to be tried again or to age out.
     *
     * @param callable(string): bool|null $skip
     * @return array{moved: list<string>, failed: list<string>}
     */
    public function moveTo(string $type, string $draft, string $target, ?callable $skip = null): array
    {
        $moved = [];
        $failed = [];
        $files = $this->files($type, $draft);
        if ($files !== []) {
            if (!is_dir($target) && !mkdir($target, 0775, true) && !is_dir($target)) {
                throw new \RuntimeException('Unable to create the object media folder.');
            }

            $folder = $this->folder($type, $draft);
            foreach ($files as $name) {
                $destination = $target . '/' . $name;
                if (($skip !== null && $skip($name)) || file_exists($destination)) {
                    continue;
                }
                if ($this->moveFile($folder . '/' . $name, $destination)) {
                    $moved[] = $name;
                } else {
                    $failed[] = $name;
                }
            }
        }

        if ($failed === []) {
            $this->remove($type, $draft);
        }

        return ['moved' => $moved, 'failed' => $failed];
    }

    /**
     * rename() within one filesystem, copy and unlink across two: rename() across filesystems copies anyway and
     * then chowns the copy, which warns on many shared hosts (the same rule the API's media uploads follow).
     */
    private function moveFile(string $from, string $to): bool
    {
        $same = $this->sameFilesystem !== null
            ? ($this->sameFilesystem)($from, dirname($to))
            : (($a = @stat($from)) && ($b = @stat(dirname($to))) && $a['dev'] === $b['dev']);

        if ($same && @rename($from, $to)) {
            return true;
        }

        if (!@copy($from, $to)) {
            @unlink($to);

            return false;
        }

        // The copy gets the mode any new file gets under the umask; the temporary upload may be 0600.
        @chmod($to, 0666 & ~umask());
        @unlink($from);

        return true;
    }

    public function remove(string $type, string $draft): void
    {
        $this->removeFolder($this->folder($type, $draft));
        $file = $this->metaFile($type, $draft);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Remove drafts that have been idle for MAX_AGE seconds, for every type. A draft is its folder and its owner
     * record together: the newest change of either keeps both, and both go together.
     *
     * @return int Number of drafts removed.
     */
    public function prune(?int $now = null): int
    {
        $now ??= time();
        $removed = 0;
        if (!is_dir($this->root)) {
            return 0;
        }

        foreach (new FilesystemIterator($this->root, FilesystemIterator::SKIP_DOTS) as $typeDir) {
            if (!$typeDir->isDir() || $typeDir->isLink()) {
                continue;
            }

            /** @var array<string, int> $newest Draft id => newest change of its folder and owner record. */
            $newest = [];
            foreach (new FilesystemIterator($typeDir->getPathname(), FilesystemIterator::SKIP_DOTS) as $entry) {
                $name = $entry->getFilename();
                $id = $entry->isDir() ? $name : (str_ends_with($name, '.json') ? substr($name, 0, -5) : null);
                if ($id === null || !self::isValidId($id) || ($entry->isLink() && $entry->isDir())) {
                    continue;
                }
                $newest[$id] = max($newest[$id] ?? 0, $entry->getMTime());
            }

            foreach ($newest as $id => $mtime) {
                if ($mtime > $now - self::MAX_AGE) {
                    continue;
                }
                $path = $typeDir->getPathname() . '/' . $id;
                $this->removeFolder($path);
                if (is_file($path . '.json')) {
                    @unlink($path . '.json');
                }
                $removed++;
            }
        }

        return $removed;
    }

    private function metaFile(string $type, string $draft): string
    {
        return $this->folder($type, $draft) . '.json';
    }

    private function assertParts(string $type, string $draft): void
    {
        if (!self::isValidId($draft)) {
            throw new \InvalidArgumentException('Invalid draft id.');
        }
        if ($type === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $type)) {
            throw new \InvalidArgumentException('Invalid flex type.');
        }
    }

    private function removeFolder(string $folder): void
    {
        if (!is_dir($folder) || is_link($folder)) {
            return;
        }

        foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $info) {
            if ($info->isDir() && !$info->isLink()) {
                $this->removeFolder($info->getPathname());
            } else {
                @unlink($info->getPathname());
            }
        }
        @rmdir($folder);
    }
}
