<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexIndex;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexStorageResult;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Framework\Flex\Storage\AbstractFilesystemStorage;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\Database\FlexDbException;
use Grav\Plugin\FlexObjects\Vendor\TrilbyMedia\GravDbKit\Database\Connection;
use InvalidArgumentException;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use PDOException;
use RuntimeException;
use function array_chunk;
use function array_fill;
use function array_slice;
use function array_key_exists;
use function array_keys;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_callable;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function strlen;

/**
 * Flex storage in the plugin's database (`storage: database`): one row per object in `{prefix}objects`, the stored row as JSON, and one row per queryable value in `{prefix}values` (see {@see QueryValues}).
 *
 * Keys follow SimpleStorage's rules (the `key` option names a data field to take the key from, otherwise a generated key), and a key also names the object's media folder, `{media_folder}/{key}/`, so it is checked as the folder storage checks it and may be at most 191 bytes.
 *
 * Every SQL value is bound. The only identifiers are the validated table prefix plus fixed suffixes and fixed column names; field names are values (`field = ?`).
 *
 * The set of query and index fields comes from the blueprint, so it can change. {@see Reindexer} keeps the stored values in step: until a new field is backfilled it is neither a query field nor an index field, and callers fall back to loading objects, which is correct, only slower.
 *
 * Translated content (fields with `translate: true` on a site with more than one language): a translatable query field has its source values in rows with `lang = ''`, like every shared field, and one more set of rows per other site language holding the value after fallback; each object also gets the {@see QueryValues::COMPLETE_FIELD} list of the languages its translation is complete in. A query reads the rows of the language the directory loads its objects in ({@see getQueryLanguage()}), so after `$directory->setContentLanguage('fr')` a filter, search or sort on a translatable field compares French values, and everything else compares what it always did.
 *
 * The translation settings and the language come from the directory that created the storage, through the `translate_config` and `content_language` options core passes (Grav 2.2.47+, {@see FlexDirectory::getTranslateConfig()} and {@see FlexDirectory::getContentLanguage()}), read when first needed. An older core passes neither: then they come from the directory of the same type in Grav's `flex` service. {@see setTranslateConfig()} and {@see setQueryLanguage()} set them instead, for a storage used outside a directory.
 */
class DatabaseStorage extends AbstractFilesystemStorage implements FlexQueryableStorageInterface
{
    /** Longest key and longest flex type, in bytes: the widths of `obj_key` and `type`. */
    public const KEY_MAX = 191;
    public const TYPE_MAX = 64;

    /** Keys per `IN (...)` list, well under every engine's bind limit. */
    private const CHUNK = 500;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    protected string $type;
    protected string $mediaFolder;
    protected ?string $mediaBase = null;
    /** @var list<string> */
    protected array $queryFields;
    /** @var list<string> */
    protected array $booleanFields;

    private ?FlexDb $db;
    private ?Reindexer $reindexer = null;
    private float $reindexSeconds;
    private int $reindexBatch;
    private bool $ready = false;
    /** Reads only: no schema step, no reindex and no backfill ({@see readOnly()}). */
    private bool $readOnly = false;
    private ?string $queryRefusal = null;
    private int $queryCalls = 0;
    private int $existingKeysCalls = 0;
    private ?FlexTranslateConfig $translateConfig = null;
    /** @var (callable(): FlexTranslateConfig)|null The `translate_config` option: the creating directory's settings. */
    private $translateConfigOption = null;
    /** @var (callable(): string)|null The `content_language` option: the language the creating directory loads objects in. */
    private $contentLanguageOption = null;
    /** Set with {@see setQueryLanguage()}; null follows the directory. */
    private ?string $queryLanguage = null;

    /**
     * Options: `type` (required), `key`, `key_len`, `case_sensitive`, `media_folder` (a `user-data://` path, like `index_file`), `reindex_seconds` (how long a request may backfill new fields, default 2, 0 leaves it to `bin/plugin flex-objects db reindex`), `reindex_batch` (objects per backfill batch, default 500), from the core normaliser `fields`, `index_fields`, `index_relations`, `search_fields`, `list_fields`, and from `FlexDirectory::createStorage()` `translate_config` and `content_language` (callables). Tests may pass `db`, a {@see FlexDb}; otherwise the site's `flex_db` service is used.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array $options)
    {
        $type = $options['type'] ?? null;
        if (!is_string($type) || $type === '') {
            throw new InvalidArgumentException('Database storage needs the `type` option: the flex type');
        }
        if (strlen($type) > self::TYPE_MAX) {
            throw new InvalidArgumentException(sprintf('Flex type "%s" is longer than %d characters, which database storage can keep', $type, self::TYPE_MAX));
        }

        $this->type = $type;
        $this->keyField = is_string($options['key'] ?? null) && $options['key'] !== '' ? $options['key'] : 'storage_key';
        $this->keyLen = (int)($options['key_len'] ?? 32);
        $this->caseSensitive = (bool)($options['case_sensitive'] ?? true);
        $this->mediaFolder = is_string($options['media_folder'] ?? null) && $options['media_folder'] !== ''
            ? rtrim($options['media_folder'], '/')
            : "user-data://flex-objects/.media/{$type}";
        if (!static::isAllowedIndexFile($this->mediaFolder)) {
            throw new InvalidArgumentException(sprintf('Storage option `media_folder` of flex type "%s" must be a user-data:// path without `..`', $type));
        }

        $this->initIndexOptions($options);
        $fields = QueryValues::queryFields($options);
        $this->queryFields = $fields['fields'];
        $this->booleanFields = $fields['boolean'];

        $this->reindexSeconds = max(0.0, (float)($options['reindex_seconds'] ?? Reindexer::REQUEST_SECONDS));
        $this->reindexBatch = max(1, (int)($options['reindex_batch'] ?? Reindexer::BATCH));

        $db = $options['db'] ?? null;
        $this->db = $db instanceof FlexDb ? $db : null;

        // The creating directory's translation settings and content language, from core 2.2.47 on.
        $this->translateConfigOption = is_callable($options['translate_config'] ?? null) ? $options['translate_config'] : null;
        $this->contentLanguageOption = is_callable($options['content_language'] ?? null) ? $options['content_language'] : null;
    }

    // ------------------------------------------------------------------ meta

    public function getFlexType(): string
    {
        return $this->type;
    }

    /**
     * The index fields whose values every entry carries now: the declared ones that are backfilled.
     *
     * @return string[]
     */
    public function getIndexFields(): array
    {
        if (!$this->indexFields) {
            return [];
        }

        $this->conn();
        $ready = $this->reindexer()->readyFields();

        return array_values(array_filter($this->indexFields, static fn (string $field): bool => isset($ready[$field])));
    }

    /**
     * Index fields as the blueprint declares them, ready or not.
     *
     * @return list<string>
     */
    public function getDeclaredIndexFields(): array
    {
        return array_values($this->indexFields);
    }

    /**
     * Query fields whose values are in the values table now. Push-down may only use these.
     *
     * @return list<string>
     */
    public function getQueryFields(): array
    {
        $this->conn();
        $ready = $this->reindexer()->readyFields();

        return array_values(array_filter($this->getDeclaredQueryFields(), static fn (string $field): bool => isset($ready[$field]) && str_contains($ready[$field], 'q')));
    }

    /**
     * Query fields as the blueprint asks for them, ready or not, with {@see QueryValues::COMPLETE_FIELD} in a translatable directory.
     *
     * @return list<string>
     */
    public function getDeclaredQueryFields(): array
    {
        if (!$this->getTranslateConfig()->isEnabled()) {
            return $this->queryFields;
        }

        return [...$this->queryFields, QueryValues::COMPLETE_FIELD];
    }

    /**
     * The query fields that hold one value per language: the translatable ones, in a translatable directory.
     *
     * @return list<string>
     */
    public function getTranslatedQueryFields(): array
    {
        return QueryValues::translatedFields($this->queryFields, $this->getTranslateConfig());
    }

    /**
     * How the directory translates its content: from {@see setTranslateConfig()}, else from the directory that created the storage (the `translate_config` option), else from the directory of this type in Grav's `flex` service; not translatable when there is none.
     */
    public function getTranslateConfig(): FlexTranslateConfig
    {
        if (null !== $this->translateConfig) {
            return $this->translateConfig;
        }

        if (null !== $this->translateConfigOption) {
            $config = ($this->translateConfigOption)();
            if ($config instanceof FlexTranslateConfig) {
                return $this->translateConfig = $config;
            }
        }

        $directory = $this->directory();
        if (null === $directory) {
            return FlexTranslateConfig::disabled();
        }

        return $this->translateConfig = $directory->getTranslateConfig();
    }

    /**
     * Use these translation settings instead of the directory's (null: the directory's again).
     */
    public function setTranslateConfig(?FlexTranslateConfig $config): void
    {
        $this->translateConfig = $config;
        // The rows and the field signatures depend on it: check the stored values again on next use.
        $this->reindexer = null;
        $this->ready = false;
    }

    /**
     * The language queries read translatable fields in: '' for the source language (and in a directory that isn't translatable), else a supported language. The directory's content language ({@see FlexDirectory::getContentLanguage()}) unless {@see setQueryLanguage()} set one.
     */
    public function getQueryLanguage(): string
    {
        $config = $this->getTranslateConfig();
        if (!$config->isEnabled()) {
            return '';
        }

        $lang = $this->queryLanguage;
        if (null === $lang) {
            try {
                $lang = null !== $this->contentLanguageOption ? ($this->contentLanguageOption)() : $this->directory()?->getContentLanguage();
            } catch (\Throwable) {
                $lang = null;
            }
        }

        return is_string($lang) && $lang !== '' && $lang !== $config->getSource() && $config->isSupported($lang) ? $lang : '';
    }

    /**
     * Read translatable fields in this language from now on (null: follow the directory's content language again).
     */
    public function setQueryLanguage(?string $lang): void
    {
        $this->queryLanguage = $lang;
    }

    /**
     * @return list<string>
     */
    public function getBooleanFields(): array
    {
        return $this->booleanFields;
    }

    /**
     * Every field the values and the index entries are written for, with what it is: `q` query field, `b` compared as a boolean, `r` its values read as relation keys, `t` one value per language, `c` the list of complete translations, `i` index field, `r0`/`r1` single or multiple relation, `k` the row of the object's own key; each prefixed with the {@see QueryValues::VERSION}. `t` and `c` carry a hash of the source language, the translatable fields, the site languages and their fallback, since the rows depend on all of them. A field whose description changes is rebuilt.
     *
     * @return array<string, string>
     */
    public function getFieldSignatures(): array
    {
        $translate = $this->getTranslateConfig();
        $translated = $this->getTranslatedQueryFields();
        $languages = $translate->isEnabled() ? self::translationHash($translate) : '';

        $list = [];
        foreach ($this->queryFields as $field) {
            $list[$field] = 'q' . (in_array($field, $this->booleanFields, true) ? 'b' : '') . (isset($this->indexRelations[$field]) ? 'r' : '') . (in_array($field, $translated, true) ? 't' . $languages : '');
        }
        if ($translate->isEnabled()) {
            $list[QueryValues::COMPLETE_FIELD] = 'qc' . $languages;
        }
        foreach ($this->indexFields as $field) {
            $list[$field] = ($list[$field] ?? '') . 'i' . (isset($this->indexRelations[$field]) ? ($this->indexRelations[$field] ? 'r1' : 'r0') : '');
        }
        // The row of each object's own key (natural order, key filters and search), see QueryValues::keyRow().
        $list[QueryValues::KEY_FIELD] = 'k';
        // A new version of the computed values rebuilds every field.
        foreach ($list as $field => $signature) {
            $list[$field] = 'v' . QueryValues::VERSION . $signature;
        }
        ksort($list, SORT_STRING);

        return $list;
    }

    /**
     * What the translated rows depend on: the source language, the translatable fields, and each site language with the languages it falls back to.
     */
    private static function translationHash(FlexTranslateConfig $config): string
    {
        $languages = $config->getLanguages();
        sort($languages, SORT_STRING);
        $chains = [];
        foreach ($languages as $lang) {
            $chains[$lang] = $config->getChain($lang);
        }
        $fields = $config->getFields();
        sort($fields, SORT_STRING);

        return substr(sha1((string)json_encode([$config->getSource(), $fields, $chains])), 0, 12);
    }

    /**
     * The directory of this type in Grav's `flex` service, if there is one: where the translation settings and language come from when core passed no options. Never boots Grav for it: a storage built outside a running site (a script, a test) has no directory to ask.
     */
    private function directory(): ?FlexDirectory
    {
        try {
            $grav = (new \ReflectionProperty(Grav::class, 'instance'))->getValue();
            if (!$grav instanceof Grav) {
                return null;
            }
            $flex = isset($grav['flex']) ? $grav['flex'] : null;
            $directory = is_object($flex) && method_exists($flex, 'getDirectory') ? $flex->getDirectory($this->type) : null;
        } catch (\Throwable) {
            return null;
        }

        return $directory instanceof FlexDirectory ? $directory : null;
    }

    public function getStorageId(): string
    {
        $db = $this->db();

        return sha1($db->engine() . '|' . $db->target() . '|' . $db->prefix() . '|' . $this->type);
    }

    public function getDb(): FlexDb
    {
        return $this->db();
    }

    public function reindexer(): Reindexer
    {
        return $this->reindexer ??= new Reindexer($this, $this->db(), $this->reindexBatch);
    }

    /**
     * Number of objects and the newest update, for counts and badges.
     *
     * @return array{count: int, updated: int|null}
     */
    public function stats(): array
    {
        $c = $this->conn();
        $row = $c->fetchRow("SELECT COUNT(*) AS n, MAX(updated_at) AS updated FROM {$this->objectsTable()} WHERE type = ?", [$this->type]);

        return [
            'count' => (int)($row['n'] ?? 0),
            'updated' => isset($row['updated']) ? (int)$row['updated'] : null,
        ];
    }

    /**
     * {@inheritdoc}
     *
     * Compiled by {@see QueryCompiler} from the query fields whose values are in place; anything else (a field still being backfilled, a value too long for the columns, a case-sensitive search...) returns null, and {@see getQueryRefusal()} says why.
     */
    public function query(FlexStorageQuery $query): ?FlexStorageResult
    {
        $this->queryCalls++;
        $c = $this->conn();
        $ready = $this->reindexer()->readyFields();
        $compiler = new QueryCompiler(
            $c->dialect()->name(),
            $this->objectsTable(),
            $this->valuesTable(),
            $this->type,
            $this->getQueryFields(),
            isset($ready[QueryValues::KEY_FIELD]),
            array_map('boolval', $this->indexRelations),
            max(100, $c->dialect()->maxBindParameters($c->pdo()) - 10),
            $this->getTranslatedQueryFields(),
            $this->getQueryLanguage(),
        );

        $compiled = $compiler->compile($query);
        $this->queryRefusal = $compiler->reason();
        if ($compiled === null) {
            return null;
        }

        $keys = [];
        $total = null;
        foreach ($c->fetchAll($compiled['sql'], $compiled['params']) as $row) {
            $keys[] = (string)$row['obj_key'];
            $total ??= isset($row['flex_total']) ? (int)$row['flex_total'] : null;
        }
        if ($compiled['total'] === 'rows') {
            $total = count($keys);
        } elseif ($compiled['total'] === 'window' && $total === null) {
            // A page past the last match has no rows to carry the total.
            $total = (int)$c->fetchValue((string)$compiled['count'], $compiled['countParams']);
        }
        if ($compiled['slice'] !== null) {
            $keys = array_slice($keys, $compiled['slice'][0], $compiled['slice'][1]);
        }

        return new FlexStorageResult($keys, $total);
    }

    /**
     * Why the last {@see query()} returned null, naming the field when one caused it; null after an answered query.
     */
    public function getQueryRefusal(): ?string
    {
        return $this->queryRefusal;
    }

    /**
     * Calls to {@see query()} and {@see getExistingKeys()} on this storage, for tests and timings.
     *
     * @return array{query: int, existing_keys: int}
     * @internal
     */
    public function getCallCounts(): array
    {
        return ['query' => $this->queryCalls, 'existing_keys' => $this->existingKeysCalls];
    }

    // ------------------------------------------------------------- reading

    /**
     * {@inheritdoc}
     */
    public function getExistingKeys(): array
    {
        $this->existingKeysCalls++;
        if ($this->readOnly && !$this->db()->tablesExist()) {
            // Tables that are not there yet hold no objects.
            return [];
        }
        $c = $this->conn();
        $fields = $this->getIndexFields();
        $list = [];
        foreach ($c->fetchAll("SELECT obj_key, updated_at, index_json FROM {$this->objectsTable()} WHERE type = ?", [$this->type]) as $row) {
            $key = (string)$row['obj_key'];
            $list[$key] = $this->entry($key, $row, $fields);
        }

        // The order of a file directory's index (natural, case-insensitive), keys that compare equal in byte order: the order query() gives.
        ksort($list, SORT_STRING);
        ksort($list, SORT_NATURAL | SORT_FLAG_CASE);

        return $list;
    }

    /**
     * {@inheritdoc}
     *
     * Keys that don't exist are left out.
     */
    public function getMetaData(array $keys, bool $reload = false): array
    {
        $keys = $this->cleanKeys($keys);
        if (!$keys) {
            return [];
        }

        $c = $this->conn();
        $fields = $this->getIndexFields();
        $found = [];
        foreach (array_chunk($keys, self::CHUNK) as $chunk) {
            $sql = "SELECT obj_key, updated_at, index_json FROM {$this->objectsTable()} WHERE type = ? AND obj_key IN (" . self::placeholders(count($chunk)) . ')';
            foreach ($c->fetchAll($sql, [$this->type, ...$chunk]) as $row) {
                $key = (string)$row['obj_key'];
                $found[$key] = $this->entry($key, $row, $fields);
            }
        }

        $list = [];
        foreach ($keys as $key) {
            if (isset($found[$key])) {
                $list[$key] = $found[$key];
            }
        }

        return $list;
    }

    public function hasKey(string $key): bool
    {
        return $this->hasKeys([$key])[$key] ?? false;
    }

    /**
     * {@inheritdoc}
     */
    public function hasKeys(array $keys): array
    {
        $list = [];
        foreach ($keys as $key) {
            $list[(string)$key] = false;
        }

        $clean = $this->cleanKeys($keys);
        if (!$clean) {
            return $list;
        }

        $c = $this->conn();
        foreach (array_chunk($clean, self::CHUNK) as $chunk) {
            $sql = "SELECT obj_key FROM {$this->objectsTable()} WHERE type = ? AND obj_key IN (" . self::placeholders(count($chunk)) . ')';
            foreach ($c->fetchAll($sql, [$this->type, ...$chunk]) as $row) {
                $list[(string)$row['obj_key']] = true;
            }
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function readRows(array $rows, ?array &$fetched = null): array
    {
        $load = [];
        foreach ($rows as $key => $row) {
            if (null === $row || is_scalar($row)) {
                $load[] = (string)$key;
            }
        }

        $loaded = [];
        $clean = $this->cleanKeys($load);
        if ($clean) {
            $c = $this->conn();
            foreach (array_chunk($clean, self::CHUNK) as $chunk) {
                $sql = "SELECT obj_key, created_at, updated_at, data FROM {$this->objectsTable()} WHERE type = ? AND obj_key IN (" . self::placeholders(count($chunk)) . ')';
                foreach ($c->fetchAll($sql, [$this->type, ...$chunk]) as $row) {
                    $key = (string)$row['obj_key'];
                    $loaded[$key] = $this->decodeRow($key, $row);
                }
            }
        }

        $list = [];
        foreach ($rows as $key => $row) {
            if (null === $row || is_scalar($row)) {
                $key = (string)$key;
                $list[$key] = $loaded[$key] ?? null;
                if (null !== $fetched) {
                    $fetched[$key] = $list[$key];
                }
            } else {
                $list[$key] = $row;
            }
        }

        return $list;
    }

    // ------------------------------------------------------------- writing

    /**
     * Write rows moved here from another storage (`bin/plugin flex-objects migrate-storage`), keeping their times: `__META.storage_timestamp` becomes the update time and `__META.created_timestamp` (the update time when the source has none) the creation time. A normal save ignores `__META` times and uses the clock.
     *
     * Rows are written under the key they are given, and a key that this storage would change (a case-insensitive storage lower cases it) or refuse is an error, so a moved object never lands under another key. Writing an object again replaces it, creation time included, so an interrupted move can be run again.
     *
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>> the rows as saved, with their `__META`
     */
    public function importRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)$key;
            $meta = is_array($row['__META'] ?? null) ? $row['__META'] : [];
            $updated = (int)($meta['storage_timestamp'] ?? 0);
            $updated = $updated > 0 ? $updated : time();
            $created = (int)($meta['created_timestamp'] ?? 0);
            $created = $created > 0 ? min($created, $updated) : $updated;

            if (str_contains($key, '@@') || $this->normalizeKey($key) !== $key) {
                throw new InvalidArgumentException(sprintf('Storage key "%s" would be stored as "%s"', $key, str_contains($key, '@@') ? 'a new key' : $this->normalizeKey($key)));
            }
            // The key is the one given, whatever the key field of the row says.
            unset($row[$this->keyField], $row['__META']);

            $list[$key] = $this->saveRow($key, $row, ['created' => $created, 'updated' => $updated]);
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function createRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $list[$key] = $this->saveRow('@@', (array)$row);
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function updateRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)$key;
            $list[$key] = $this->hasKey($key) ? $this->saveRow($key, (array)$row) : null;
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function replaceRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $list[$key] = $this->saveRow((string)$key, (array)$row);
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     *
     * The objects row and its values go in one transaction, then the media folder.
     */
    public function deleteRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $key => $row) {
            $key = (string)$key;
            if (!$this->hasKey($key)) {
                $list[$key] = null;
                continue;
            }

            $this->conn()->transaction(function (Connection $c) use ($key): void {
                $c->execute("DELETE FROM {$this->valuesTable()} WHERE type = ? AND obj_key = ?", [$this->type, $key]);
                $c->execute("DELETE FROM {$this->objectsTable()} WHERE type = ? AND obj_key = ?", [$this->type, $key]);
            });

            $media = $this->mediaFolderOf($key);
            if ($media !== null && is_dir($media)) {
                Folder::delete($media, true);
            }

            $list[$key] = $row;
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     */
    public function copyRow(string $src, string $dst): bool
    {
        $dst = $this->normalizeKey($dst);
        $this->assertKey($dst);
        if ($this->hasKey($dst)) {
            throw new RuntimeException("Cannot copy object: key '{$dst}' is already taken");
        }
        if (!$this->hasKey($src)) {
            return false;
        }

        $now = time();
        $this->conn()->transaction(function (Connection $c) use ($src, $dst, $now): void {
            $c->execute(
                "INSERT INTO {$this->objectsTable()} (type, obj_key, created_at, updated_at, data, index_json)
                 SELECT type, ?, ?, ?, data, index_json FROM {$this->objectsTable()} WHERE type = ? AND obj_key = ?",
                [$dst, $now, $now, $this->type, $src]
            );
            $this->rewriteValues($c, $dst);
        });

        $from = $this->mediaFolderOf($src);
        $to = $this->mediaFolderOf($dst);
        if ($from !== null && $to !== null && is_dir($from)) {
            Folder::copy($from, $to);
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function renameRow(string $src, string $dst): bool
    {
        if (!$this->hasKey($src)) {
            return false;
        }
        $dst = $this->normalizeKey($dst);
        if ($src === $dst) {
            return true;
        }
        $this->assertKey($dst);
        if ($this->hasKey($dst)) {
            throw new RuntimeException("Cannot rename object '{$src}': key '{$dst}' is already taken");
        }

        $this->conn()->transaction(function (Connection $c) use ($src, $dst): void {
            $c->execute("UPDATE {$this->objectsTable()} SET obj_key = ? WHERE type = ? AND obj_key = ?", [$dst, $this->type, $src]);
            $c->execute("DELETE FROM {$this->valuesTable()} WHERE type = ? AND obj_key = ?", [$this->type, $src]);
            $this->rewriteValues($c, $dst);
        });

        $from = $this->mediaFolderOf($src);
        $to = $this->mediaFolderOf($dst);
        if ($from !== null && $to !== null && is_dir($from)) {
            Folder::move($from, $to);
        }

        return true;
    }

    // --------------------------------------------------------------- paths

    /**
     * Not filesystem based.
     */
    public function getStoragePath(?string $key = null): ?string
    {
        return null;
    }

    /**
     * `{media_folder}/{key}`, or the media folder itself without a key. Null for a key that can't name a folder.
     */
    public function getMediaPath(?string $key = null): ?string
    {
        if (null === $key || $key === '') {
            return $this->mediaBase();
        }

        return $this->mediaFolderOf($key);
    }

    // ---------------------------------------------------------- internals

    /**
     * Write the values rows and the index values of one object for every field the blueprint asks for, ready or not. Runs inside the caller's transaction.
     *
     * @param array<string, mixed> $data the row as it reads back
     * @internal Used by {@see Reindexer}.
     */
    public function writeValues(Connection $c, string $key, array $data): ?string
    {
        $c->execute("DELETE FROM {$this->valuesTable()} WHERE type = ? AND obj_key = ?", [$this->type, $key]);

        // A relation field is compared as the index keeps it (string keys; a comma-separated string is a list), as the list endpoint reads it.
        $values = $data;
        foreach ($this->indexRelations as $field => $multiple) {
            if (in_array($field, $this->queryFields, true)) {
                Utils::setDotNotation($values, $field, FlexRelation::indexValue(Utils::getDotNotation($data, $field), (bool)$multiple));
            }
        }

        $rows = [];
        $all = [...QueryValues::rows($values, $this->queryFields, $this->booleanFields), QueryValues::keyRow($key)];
        foreach ($all as $i => $row) {
            $all[$i] = QueryValues::withLanguage($row, '');
        }
        // Translated values, and the languages whose translation is complete: nothing when the directory isn't translatable.
        $all = [...$all, ...QueryValues::languageRows($values, $this->queryFields, $this->booleanFields, $this->getTranslateConfig())];
        foreach ($all as $row) {
            // Numbers as exact text: a bound float would keep only 14 digits.
            $row['val_n'] = QueryValues::numberText($row['val_n']);
            $row['sort_n'] = QueryValues::numberText($row['sort_n']);
            $rows[] = [$this->type, $key, ...array_values($row)];
        }
        if ($rows) {
            $c->insertMany($this->valuesTable(), ['type', 'obj_key', ...QueryValues::COLUMNS], $rows);
        }

        if (!$this->indexFields) {
            return null;
        }

        return json_encode(IndexEntries::values($data, array_values($this->indexFields), $this->indexRelations), self::JSON_FLAGS);
    }

    /**
     * Write the values of a stored object again from its row: after a rename or copy, since a key field (`key: slug`) reads back as the new key.
     */
    private function rewriteValues(Connection $c, string $key): void
    {
        $json = $c->fetchValue("SELECT data FROM {$this->objectsTable()} WHERE type = ? AND obj_key = ?", [$this->type, $key]);
        $data = is_string($json) ? json_decode($json, true) : null;
        $index = $this->writeValues($c, $key, $this->readBack($key, is_array($data) ? $data : []));
        $c->execute("UPDATE {$this->objectsTable()} SET index_json = ? WHERE type = ? AND obj_key = ?", [$index, $this->type, $key]);
    }

    /**
     * The row as it is stored and reads back (JSON round trip), with the key field put back as `readRows()` does, so values are computed from exactly what a later read returns.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     * @internal
     */
    public function readBack(string $key, array $stored): array
    {
        if ($this->keyField !== 'storage_key') {
            $stored[$this->keyField] = $key;
        }

        return $stored;
    }

    /**
     * Names of the tables, from the validated prefix.
     *
     * @internal
     */
    public function objectsTable(): string
    {
        return $this->db()->table('objects');
    }

    /**
     * @internal
     */
    public function valuesTable(): string
    {
        return $this->db()->table('values');
    }

    /**
     * The connection, with the schema in place and the stored values in step with the blueprint. Done once per storage, which is once per request.
     */
    protected function conn(): Connection
    {
        return $this->prepare(true);
    }

    /**
     * From now on this storage only reads, for a dry run: it applies no schema step, does not bring the stored values
     * in step with the blueprint and backfills nothing. Without the plugin's tables it has no keys, and anything else
     * refuses with the message a missing schema gives.
     */
    public function readOnly(): void
    {
        $this->readOnly = true;
    }

    private function prepare(bool $backfill): Connection
    {
        $db = $this->db();
        if ($this->readOnly) {
            if (!$db->tablesExist()) {
                throw new FlexDbException(sprintf('Flex: the flex-objects database tables are not installed (flex type "%s")', $this->type));
            }

            return $db->connection();
        }
        if (!$this->ready) {
            try {
                $db->assertReady();
            } catch (FlexDbException $e) {
                throw new FlexDbException(sprintf('%s (flex type "%s")', $e->getMessage(), $this->type), 0, $e);
            }
            $this->ready = true;
            $this->reindexer()->sync();
            if ($backfill && $this->reindexSeconds > 0) {
                $this->reindexer()->runFor($this->reindexSeconds);
            }
        }

        return $db->connection();
    }

    /**
     * Backfill pending fields without a time limit, as `bin/plugin flex-objects db reindex` does. With `$full` every object's values are rebuilt, while the fields that are ready stay usable.
     *
     * @param (callable(int $done, ?string $cursor): void)|null $afterBatch called after each committed batch
     * @return bool whether everything is ready; false when another process holds the reindex lease
     */
    public function reindex(bool $full = false, ?callable $afterBatch = null): bool
    {
        $this->prepare(false);
        if ($full) {
            $this->reindexer()->restart();
        }

        return $this->reindexer()->runFor(null, $afterBatch);
    }

    protected function db(): FlexDb
    {
        if (null === $this->db) {
            $db = Grav::instance()['flex_db'] ?? null;
            if (!$db instanceof FlexDb) {
                throw new FlexDbException('Flex: database storage needs the flex-objects plugin database service');
            }
            $this->db = $db;
        }

        return $this->db;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{created: int, updated: int}|null $stamps times to store instead of the clock, for {@see importRows()}
     * @return array<string, mixed>
     */
    protected function saveRow(string $key, array $row, ?array $stamps = null): array
    {
        if (isset($row[$this->keyField]) && is_scalar($row[$this->keyField])) {
            $key = (string)$row[$this->keyField];
        }
        if (str_contains($key, '@@')) {
            $key = $this->getNewKey();
        }
        $key = $this->normalizeKey($key);
        $this->assertKey($key);

        // A changed key copies the stored object first, or renames it in the same transaction as the write below, so
        // a write that fails leaves the object under its old key. Its media folder moves once that has committed.
        $oldKey = $row['__META']['storage_key'] ?? null;
        $rename = null;
        if (is_string($oldKey) && $oldKey !== '' && $oldKey !== $key) {
            if (!empty($row['__META']['copy'])) {
                $this->copyRow($oldKey, $key);
            } elseif ($this->hasKey($oldKey)) {
                if ($this->hasKey($key)) {
                    throw new RuntimeException("Cannot rename object '{$oldKey}': key '{$key}' is already taken");
                }
                $rename = $oldKey;
            }
        }
        // A new object (core marks it) is inserted, never written over one that another request created meanwhile.
        $create = $stamps === null && $rename === null && !empty($row['__META']['create']) && !isset($row['__META']['storage_key']);

        unset($row[$this->keyField], $row['__META'], $row['__ERROR']);

        $json = json_encode($row, self::JSON_FLAGS);
        /** @var array<string, mixed> $stored */
        $stored = (array)json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $data = $this->readBack($key, $stored);
        $now = time();
        $created = $stamps['created'] ?? $now;
        $updated = $stamps['updated'] ?? $now;

        // The objects row and its values change together. `created_at` is set on insert only, except for an import, which sets both times.
        try {
            $this->conn()->transaction(function (Connection $c) use ($key, $json, $data, $created, $updated, $stamps, $rename, $create): void {
                if ($rename !== null) {
                    $c->execute("UPDATE {$this->objectsTable()} SET obj_key = ? WHERE type = ? AND obj_key = ?", [$key, $this->type, $rename]);
                    $c->execute("DELETE FROM {$this->valuesTable()} WHERE type = ? AND obj_key = ?", [$this->type, $rename]);
                }
                $row = ['type' => $this->type, 'obj_key' => $key, 'created_at' => $created, 'updated_at' => $updated, 'data' => $json];
                if ($create) {
                    // The row goes in first: a key taken meanwhile fails here, before any values are written.
                    $row['index_json'] = null;
                    $c->insertMany($this->objectsTable(), array_keys($row), [$row]);
                    $c->execute("UPDATE {$this->objectsTable()} SET index_json = ? WHERE type = ? AND obj_key = ?", [$this->writeValues($c, $key, $data), $this->type, $key]);

                    return;
                }
                $index = $this->writeValues($c, $key, $data);
                $c->upsert(
                    $this->objectsTable(),
                    $row + ['index_json' => $index],
                    ['type', 'obj_key'],
                    $stamps === null ? ['updated_at', 'data', 'index_json'] : ['created_at', 'updated_at', 'data', 'index_json']
                );
            });
        } catch (PDOException $e) {
            if ($create && $this->conn()->isUniqueViolation($e)) {
                throw new RuntimeException('Cannot create new object (Already exists)', 0, $e);
            }
            throw $e;
        }

        if ($rename !== null) {
            $from = $this->mediaFolderOf($rename);
            $to = $this->mediaFolderOf($key);
            if ($from !== null && $to !== null && is_dir($from)) {
                Folder::move($from, $to);
            }
        }

        $result = $stored;
        $result['__META'] = $this->getMetaData([$key])[$key] ?? ['storage_key' => $key, 'storage_timestamp' => $now];
        $result['__META']['key'] = $key;

        return $result;
    }

    protected function getNewKey(): string
    {
        do {
            $key = $this->generateKey();
        } while ($this->hasKey($key));

        return $key;
    }

    /**
     * The key may name a media folder and must fit the key column.
     */
    protected function assertKey(string $key): void
    {
        if (strlen($key) > self::KEY_MAX) {
            throw new InvalidArgumentException(sprintf('Storage key is longer than %d bytes: "%s"', self::KEY_MAX, $key));
        }
        $this->assertValidKey($key);
    }

    /**
     * An index entry: storage key and timestamp, plus the values of the ready index fields (every one, null when the object has none).
     *
     * @param array<string, mixed> $row
     * @param list<string> $fields the ready index fields
     * @return array<string, mixed>
     */
    private function entry(string $key, array $row, array $fields): array
    {
        $entry = ['storage_key' => $key, 'storage_timestamp' => (int)$row['updated_at']];

        if (!$fields) {
            return $entry;
        }

        $values = isset($row['index_json']) && is_string($row['index_json']) && $row['index_json'] !== ''
            ? json_decode($row['index_json'], true)
            : [];
        $values = is_array($values) ? $values : [];

        foreach ($fields as $field) {
            if (!array_key_exists($field, $entry)) {
                $entry[$field] = $values[$field] ?? null;
            }
        }

        $unindexed = $values[FlexIndex::UNINDEXED] ?? null;
        if (is_array($unindexed)) {
            $unindexed = array_values(array_intersect($unindexed, $fields));
            if ($unindexed) {
                $entry[FlexIndex::UNINDEXED] = $unindexed;
            }
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeRow(string $key, array $row): array
    {
        $data = json_decode((string)$row['data'], true);
        if (!is_array($data)) {
            $data = ['__ERROR' => 'Broken object row'];
        }
        $data = $this->readBack($key, $data);
        $data['__META'] = [
            'storage_key' => $key,
            'storage_timestamp' => (int)$row['updated_at'],
            'created_timestamp' => (int)$row['created_at'],
        ];

        return $data;
    }

    /**
     * Keys as strings, without duplicates or keys that can't be stored.
     *
     * @param array<int|string, mixed> $keys
     * @return list<string>
     */
    private function cleanKeys(array $keys): array
    {
        $list = [];
        foreach ($keys as $key) {
            if (!is_scalar($key)) {
                continue;
            }
            $key = (string)$key;
            if ($key !== '' && strlen($key) <= self::KEY_MAX && !str_contains($key, '@@')) {
                $list[$key] = true;
            }
        }

        return array_map('strval', array_keys($list));
    }

    private function mediaBase(): string
    {
        if (null === $this->mediaBase) {
            $folder = $this->mediaFolder;
            if (str_contains($folder, '://')) {
                /** @var UniformResourceLocator $locator */
                $locator = Grav::instance()['locator'];
                $resolved = $locator->findResource($folder, true, true);
                $folder = is_string($resolved) && $resolved !== '' ? $resolved : $folder;
            } elseif (!str_starts_with($folder, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $folder)) {
                $folder = rtrim(GRAV_WEBROOT, '/') . '/' . $folder;
            }
            $this->mediaBase = rtrim($folder, '/');
        }

        return $this->mediaBase;
    }

    private function mediaFolderOf(string $key): ?string
    {
        if (strlen($key) > self::KEY_MAX || !$this->validateKey($key)) {
            return null;
        }

        return $this->mediaBase() . '/' . $key;
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
