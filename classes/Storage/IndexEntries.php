<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Framework\Flex\FlexIndex;

/**
 * The index field values of one row, worked out by core's own {@see FlexIndex::addIndexFields()}, so the `index_json` of database storage holds exactly what the index entry of a file storage would carry. Only the static helper is used; it is never instantiated.
 *
 * @internal
 */
final class IndexEntries extends FlexIndex
{
    /**
     * @param array<string, mixed> $row the stored row
     * @param list<string> $fields index fields
     * @param array<string, bool> $relations relation fields among them, `[field => multiple]`
     * @return array<string, mixed> `[field => value]`, plus {@see FlexIndex::UNINDEXED} when a value can't be kept
     */
    public static function values(array $row, array $fields, array $relations): array
    {
        $entry = [];
        static::addIndexFields($entry, $row, $fields, $relations);

        return $entry;
    }
}
