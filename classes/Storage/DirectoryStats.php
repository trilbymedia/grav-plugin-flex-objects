<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Framework\Flex\FlexDirectory;
use function array_filter;
use function is_a;
use function is_string;
use function max;

/**
 * How many objects a directory holds and when one last changed, for the overview, the count endpoint and the sidebar badges. A database directory answers with one `COUNT(*)` ({@see DatabaseStorage::stats()}); any other reads its index, as before. No object is loaded either way, and the site's publish filter does not apply.
 */
final class DirectoryStats
{
    /**
     * @return array{count: int, updated: int|null}
     */
    public static function of(FlexDirectory $directory): array
    {
        $storage = self::databaseStorage($directory);
        if ($storage !== null) {
            return $storage->stats();
        }

        $index = $directory->getIndex();
        $timestamps = array_filter($index->getTimestamps(), 'is_numeric');

        return ['count' => $index->count(), 'updated' => $timestamps ? (int)max($timestamps) : null];
    }

    public static function count(FlexDirectory $directory): int
    {
        $storage = self::databaseStorage($directory);

        return $storage !== null ? $storage->stats()['count'] : $directory->getIndex()->count();
    }

    private static function databaseStorage(FlexDirectory $directory): ?DatabaseStorage
    {
        $class = $directory->getConfig('data.storage.class');
        if (!is_string($class) || !is_a($class, DatabaseStorage::class, true)) {
            return null;
        }
        $storage = $directory->getStorage();

        return $storage instanceof DatabaseStorage ? $storage : null;
    }
}
