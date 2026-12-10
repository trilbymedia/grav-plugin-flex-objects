<?php

declare(strict_types=1);

use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Dialect\Dialect;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Migration;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Schema\InfraTables;

/**
 * Database storage for Flex directories: the kv table, one shared `objects` table and one shared `values` table.
 *
 * `{prefix}objects` holds one row per object (the stored row as JSON). `{prefix}values` holds one row per queryable field value, with every form of the value a filter, search or sort compares precomputed in PHP, so SQL only compares columns with bound values.
 *
 * Table names are the plugin's validated prefix plus a fixed suffix, read from the active FlexDb. Every step is idempotent, as MySQL commits DDL implicitly and a crash can land between steps.
 *
 * On MySQL every text column is `utf8mb4_bin`, so `=` and `LIKE` compare bytes on all three engines. Key lengths stay far below MySQL's 3,072-byte index limit.
 */
return new class implements Migration {
    public function name(): string
    {
        return '0001_flex_storage';
    }

    public function steps(Dialect $d): array
    {
        $db = FlexDb::active();
        $objects = $db->table('objects');
        $values = $db->table('values');

        return [
            'create_flex_kv' => InfraTables::kv($d, $db->tables()),
            'create_flex_objects' => function (Connection $c) use ($d, $objects): void {
                if ($d->tableExists($c->pdo(), $objects)) {
                    return;
                }

                $text = fn (string $type): string => $this->text($d, $type);

                $c->run("CREATE TABLE {$objects} (
                    type {$text('VARCHAR(64)')} NOT NULL,
                    obj_key {$text('VARCHAR(191)')} NOT NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    data {$text($d->textLong())} NOT NULL,
                    index_json {$text($d->textLong())} NULL,
                    PRIMARY KEY (type, obj_key)
                ) {$d->tableOptions()}");
            },
            'index_flex_objects_updated' => function (Connection $c) use ($d, $objects): void {
                $d->createIndexIfMissing($c->pdo(), $objects, "ix_{$objects}_updated", ['type', 'updated_at']);
            },
            'create_flex_values' => function (Connection $c) use ($d, $values): void {
                if ($d->tableExists($c->pdo(), $values)) {
                    return;
                }

                $text = fn (string $type): string => $this->text($d, $type);

                $c->run("CREATE TABLE {$values} (
                    type {$text('VARCHAR(64)')} NOT NULL,
                    obj_key {$text('VARCHAR(191)')} NOT NULL,
                    field {$text('VARCHAR(191)')} NOT NULL,
                    pos INTEGER NOT NULL,
                    val_t {$text('VARCHAR(191)')} NULL,
                    val_b SMALLINT NULL,
                    val_n DOUBLE PRECISION NULL,
                    val_l {$text($d->textLong())} NULL,
                    sort_rank SMALLINT NOT NULL,
                    sort_n DOUBLE PRECISION NULL,
                    sort_s {$text('VARCHAR(191)')} NULL,
                    PRIMARY KEY (type, obj_key, field, pos)
                ) {$d->tableOptions()}");
            },
            'index_flex_values_text' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_text", ['type', 'field', 'val_t']);
            },
            'index_flex_values_number' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_number", ['type', 'field', 'val_n']);
            },
            'index_flex_values_bool' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_bool", ['type', 'field', 'val_b']);
            },
            'index_flex_values_sort' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_sort", ['type', 'field', 'sort_rank', 'sort_n', 'sort_s']);
            },
        ];
    }

    /** A text column type; byte-for-byte comparison on MySQL. */
    private function text(Dialect $d, string $type): string
    {
        return $d->name() === 'mysql' ? $type . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : $type;
    }
};
