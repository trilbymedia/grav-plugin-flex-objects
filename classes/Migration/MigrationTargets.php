<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use FilesystemIterator;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use InvalidArgumentException;
use RuntimeException;
use function is_a;
use function is_array;
use function is_dir;
use function is_string;
use function preg_match;
use function str_contains;
use function strtolower;

/**
 * Works out the source and target storage of a `migrate-storage` run from the directory, and what `--switch` writes to the site config.
 *
 * Both storages are built the way the directory itself will build its storage after the switch: the directory's own fields, search and list columns run through core's normaliser with the new `data.storage`, so index fields, relations and options (for a folder storage the index file) are exactly the ones the site will use.
 */
final class MigrationTargets
{
    /**
     * @param string|null $path `--path`: a stream or folder for a file target
     * @return array{
     *     source: FlexStorageInterface, target: FlexStorageInterface, storage: string|array<string, mixed>, remove: bool,
     *     manual: bool, blueprint_storage: string|array<string, mixed>|null
     * }
     * @throws MigrationRefused
     */
    public static function resolve(FlexDirectory $directory, string $to, ?string $path = null): array
    {
        $type = $directory->getFlexType();
        if (in_array($type, FlexDirectoryConfig::OWN_STORAGE_TYPES, true)) {
            throw new MigrationRefused([sprintf('"%s" has a storage of its own and can\'t be moved.', $type)]);
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $type)) {
            throw new MigrationRefused([sprintf('"%s" is not a name migrate-storage can keep a lock for.', $type)]);
        }

        $source = $directory->getStorage();
        $blueprint = $directory->getBlueprint();
        // A blueprint's `get()` takes a path with `/` separators.
        $own = $blueprint->get('config/data/storage') ?? $blueprint->get('storage');
        $own = (is_string($own) && $own !== '') || (is_array($own) && $own !== []) ? $own : null;

        if ($to === 'database') {
            if ($path !== null) {
                throw new MigrationRefused(['--path is only for --to=files.']);
            }
            if ($source instanceof DatabaseStorage) {
                throw new MigrationRefused([sprintf('"%s" already uses database storage.', $type)]);
            }
            if (FlexDirectoryConfig::getStorageType('database') === null) {
                throw new MigrationRefused(['Database storage is not registered. It needs Grav 2.2.43 or later and the flex-objects plugin 2.0.']);
            }

            $target = self::build($directory, 'database', $source);

            return ['source' => $source, 'target' => $target, 'storage' => 'database', 'remove' => false, 'manual' => false, 'blueprint_storage' => $own];
        }

        if ($to !== 'files') {
            throw new MigrationRefused(['--to must be database or files.']);
        }
        if (!$source instanceof DatabaseStorage) {
            throw new MigrationRefused([sprintf('"%s" does not use database storage, so there is nothing to move to files.', $type)]);
        }

        $remove = false;
        if ($path !== null) {
            $spec = self::specFromPath($path);
        } elseif ($own !== null && !self::isDatabase($own)) {
            $spec = $own;
            $remove = true;
        } else {
            $spec = self::anyMedia($source)
                ? ['class' => FolderStorage::class, 'options' => ['folder' => "user-data://flex-objects/{$type}"]]
                : "user-data://flex-objects/{$type}.json";
        }

        $target = self::build($directory, $spec, $source);

        // A map in the site config merges into a map the blueprint has under `data.storage`, so the two can't be told apart: the line is changed by hand.
        $manual = !$remove && is_array($spec) && is_array($own);

        return ['source' => $source, 'target' => $target, 'storage' => $spec, 'remove' => $remove, 'manual' => $manual, 'blueprint_storage' => $own];
    }

    /**
     * @param string|array<string, mixed> $spec the `data.storage` value
     */
    private static function build(FlexDirectory $directory, string|array $spec, FlexStorageInterface $current): FlexStorageInterface
    {
        $type = $directory->getFlexType();
        $config = $directory->getConfig();
        $data = ['storage' => $spec];
        $search = $config->get('data.search.fields');
        if (is_array($search)) {
            $data['search'] = ['fields' => $search];
        }
        $admin = [];
        $list = $config->get('admin.list.fields');
        if (is_array($list)) {
            $admin['list'] = ['fields' => $list];
        }

        try {
            $normalized = FlexDirectoryConfig::normalize($type, [
                'title' => $directory->getTitle(),
                'config' => ['data' => $data, 'admin' => $admin],
                'form' => ['fields' => $directory->getBlueprint()->fields()],
            ], false);
        } catch (InvalidArgumentException $e) {
            throw new MigrationRefused([$e->getMessage()]);
        }

        $storage = $normalized['data']['storage'] ?? null;
        $storage = is_array($storage) ? $storage : ['options' => ['folder' => (string)$storage]];
        $class = $storage['class'] ?? SimpleStorage::class;
        $options = is_array($storage['options'] ?? null) ? $storage['options'] : [];

        // The storage option names the current storage has for keys carry over: the same objects have to get the same keys.
        $currentOptions = $config->get('data.storage.options');
        if (is_array($currentOptions)) {
            foreach (['key', 'key_len', 'case_sensitive'] as $name) {
                if (isset($currentOptions[$name]) && !isset($options[$name])) {
                    $options[$name] = $currentOptions[$name];
                }
            }
        }
        if (!empty($options['index_fields']) && !isset($options['index_relations'])) {
            $options['index_relations'] = $directory->getRelationFields();
        }
        // How the directory translates its content, as core's createStorage() passes it: a database target then
        // writes values per language without looking for the directory in Grav's `flex` service.
        $options['translate_config'] ??= static fn () => $directory->getTranslateConfig();

        if (!is_a($class, FlexStorageInterface::class, true)) {
            throw new MigrationRefused([sprintf('%s is not a Flex storage class.', $class)]);
        }

        try {
            return new $class($options);
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new MigrationRefused([sprintf('The target storage can\'t be set up: %s', $e->getMessage())]);
        }
    }

    /**
     * `--path`: a `.json`, `.yaml` or `.yml` file is one file for every object, anything else a folder per object.
     *
     * @return string|array<string, mixed>
     */
    private static function specFromPath(string $path): string|array
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
            throw new MigrationRefused(['--path must be a stream or folder without ".." in it.']);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['json', 'yaml', 'yml'], true)) {
            return $path;
        }

        return ['class' => FolderStorage::class, 'options' => ['folder' => rtrim($path, '/')]];
    }

    /**
     * Whether `$value` (a `data.storage` value) is database storage.
     */
    public static function isDatabase(mixed $value): bool
    {
        if (is_string($value)) {
            return $value === 'database';
        }
        if (!is_array($value)) {
            return false;
        }

        return ($value['type'] ?? null) === 'database'
            || (is_string($value['class'] ?? null) && is_a($value['class'], DatabaseStorage::class, true));
    }

    /**
     * Whether any object of a database directory has a media file: a folder under the directory's media folder that
     * isn't empty. Reads the media folder only, never the objects, so a large directory without media costs one
     * `is_dir()`.
     */
    public static function anyMedia(DatabaseStorage $storage): bool
    {
        $base = $storage->getMediaPath();
        if ($base === null || !is_dir($base)) {
            return false;
        }

        foreach (new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS) as $info) {
            if ($info instanceof \SplFileInfo && $info->isDir() && !$info->isLink() && (new FilesystemIterator($info->getPathname()))->valid()) {
                return true;
            }
        }

        return false;
    }
}
