<?php

declare(strict_types=1);

use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Dialect\Dialect;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Migration;

/**
 * Values per language: `{prefix}values` gets a `lang` column, part of the primary key and of every index right after `field`.
 *
 * Shared values and the values of the source language have `lang = ''`; a translatable field has one more set of rows per other site language, holding the value after fallback (see `QueryValues::languageRows()`).
 *
 * The values table is derived from `{prefix}objects`, so the table is dropped and created again rather than altered (changing a primary key is spelled differently on every engine), and the reindex state of every directory is forgotten so the next request (or `bin/plugin flex-objects db reindex`) writes every object's values again. Until then queries fall back to loading objects, as they do for any field being backfilled. No object data is touched.
 *
 * Every step is idempotent, as MySQL commits DDL implicitly and a crash can land between steps: the drop only runs while the table has no `lang` column.
 */
return new class implements Migration {
    public function name(): string
    {
        return '0002_flex_values_lang';
    }

    public function steps(Dialect $d): array
    {
        $db = FlexDb::active();
        $values = $db->table('values');
        $kv = $db->tables()->kv;

        return [
            'drop_flex_values_without_lang' => function (Connection $c) use ($d, $values, $kv): void {
                if (!$d->tableExists($c->pdo(), $values) || $d->columnExists($c->pdo(), $values, 'lang')) {
                    return;
                }

                // The reindex state first: a crash after it leaves the old table, which this step drops on the next run.
                if ($d->tableExists($c->pdo(), $kv)) {
                    $c->execute("DELETE FROM {$kv} WHERE kv_key LIKE ?", ['values:%']);
                }
                $c->run("DROP TABLE {$values}");
            },
            'create_flex_values_lang' => function (Connection $c) use ($d, $values): void {
                if ($d->tableExists($c->pdo(), $values)) {
                    return;
                }

                $text = fn (string $type): string => $this->text($d, $type);

                $c->run("CREATE TABLE {$values} (
                    type {$text('VARCHAR(64)')} NOT NULL,
                    obj_key {$text('VARCHAR(191)')} NOT NULL,
                    field {$text('VARCHAR(191)')} NOT NULL,
                    lang {$text('VARCHAR(16)')} NOT NULL DEFAULT '',
                    pos INTEGER NOT NULL,
                    val_t {$text('VARCHAR(191)')} NULL,
                    val_b SMALLINT NULL,
                    val_n DOUBLE PRECISION NULL,
                    val_l {$text($d->textLong())} NULL,
                    sort_rank SMALLINT NOT NULL,
                    sort_n DOUBLE PRECISION NULL,
                    sort_s {$text('VARCHAR(191)')} NULL,
                    PRIMARY KEY (type, obj_key, field, lang, pos)
                ) {$d->tableOptions()}");
            },
            'index_flex_values_lang_text' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_text", ['type', 'field', 'lang', 'val_t']);
            },
            'index_flex_values_lang_number' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_number", ['type', 'field', 'lang', 'val_n']);
            },
            'index_flex_values_lang_bool' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_bool", ['type', 'field', 'lang', 'val_b']);
            },
            'index_flex_values_lang_sort' => function (Connection $c) use ($d, $values): void {
                $d->createIndexIfMissing($c->pdo(), $values, "ix_{$values}_sort", ['type', 'field', 'lang', 'sort_rank', 'sort_n', 'sort_s']);
            },
        ];
    }

    /** A text column type; byte-for-byte comparison on MySQL. */
    private function text(Dialect $d, string $type): string
    {
        return $d->name() === 'mysql' ? $type . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : $type;
    }
};
