<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use Grav\Common\Yaml;
use RuntimeException;
use function array_is_list;
use function copy;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function unlink;

/**
 * Sets or removes `data.storage` in a directory's site config (`user/config/flex/{type}.yaml`), the one key `migrate-storage --switch` changes. The other keys of the file are kept, and the file as it was is copied to `{type}.yaml.bak` first (comments in the old file live on there only).
 *
 * A site config wins over what the blueprint says, so this switches a directory whether or not its blueprint names a storage.
 */
final class StorageSwitch
{
    public function __construct(private readonly string $file)
    {
    }

    /**
     * Read the file; a missing file is an empty config.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        $data = Yaml::parse((string)file_get_contents($this->file));
        if ((!is_array($data) && $data !== null) || (is_array($data) && $data !== [] && array_is_list($data))) {
            throw new RuntimeException(sprintf('%s is not a YAML map, so it was left alone', $this->file));
        }

        return is_array($data) ? $data : [];
    }

    /**
     * What the file says `data.storage` is now: a string, a map or null.
     */
    public function current(): mixed
    {
        $data = $this->read();

        return is_array($data['data'] ?? null) ? ($data['data']['storage'] ?? null) : null;
    }

    /**
     * Set `data.storage`.
     *
     * @param string|array<string, mixed> $storage `database`, a path, or a `{ class, options }` map
     * @return string|null the backup written, if there was a file to back up
     */
    public function set(string|array $storage): ?string
    {
        $data = $this->read();
        $backup = $this->backup();
        if (!is_array($data['data'] ?? null)) {
            $data['data'] = [];
        }
        $data['data']['storage'] = $storage;
        $this->write($data);

        return $backup;
    }

    /**
     * Remove `data.storage`, so the blueprint's own storage applies again. A file left with nothing in it is deleted (the backup stays).
     *
     * @return string|null the backup written, if there was a file to back up
     */
    public function remove(): ?string
    {
        $data = $this->read();
        $backup = $this->backup();
        if (is_array($data['data'] ?? null)) {
            unset($data['data']['storage']);
            if ($data['data'] === []) {
                unset($data['data']);
            }
        }

        if ($data === []) {
            if (is_file($this->file)) {
                unlink($this->file);
            }

            return $backup;
        }

        $this->write($data);

        return $backup;
    }

    private function backup(): ?string
    {
        if (!is_file($this->file)) {
            return null;
        }

        $backup = $this->file . '.bak';
        if (!copy($this->file, $backup)) {
            throw new RuntimeException(sprintf('Cannot back up %s', $this->file));
        }

        return $backup;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Cannot create the folder %s', $dir));
        }

        $tmp = $this->file . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, Yaml::dump($data, 5, 2)) === false || !rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new RuntimeException(sprintf('Cannot write %s', $this->file));
        }
    }
}
