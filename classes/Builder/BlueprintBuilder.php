<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Builder;

use Grav\Common\Yaml;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use function in_array;
use function is_array;
use function is_string;

/**
 * The collection builder: reads, previews, saves and creates flat, short-form blueprints in
 * `user/blueprints/flex-objects/`, and refuses everything else with a reason.
 *
 * Every write goes through the same pipeline as a preview: normalise and check the model, build block-style YAML,
 * parse it back and run the core normaliser and the doctor on the result. Saving keeps a backup of the old file
 * (the newest 20 per type), refuses a file that changed since it was read (a content hash), and writes atomically.
 *
 * Paths are only ever built from a type that passed {@see BuilderModel::TYPE_PATTERN}.
 */
final class BlueprintBuilder
{
    public const BACKUPS_KEPT = 20;

    /** Properties every object has, which a label template may name. */
    private const OBJECT_PROPERTIES = ['key', 'id', 'storage_key', 'timestamp', 'storage_timestamp', 'created_timestamp', 'updated_timestamp', 'published', 'flex_key'];

    public function __construct(private readonly BuilderSite $site)
    {
    }

    /**
     * Field types with the settings the builder edits for each, the collections a relation may point at and the
     * model a new collection starts from.
     *
     * @return array<string, mixed>
     */
    public function palette(): array
    {
        $types = [];
        foreach (BuilderModel::PALETTE as $type => $props) {
            $types[] = ['type' => $type, 'props' => $props, 'media' => in_array($type, BuilderModel::MEDIA_TYPES, true)];
        }

        return [
            'types' => $types,
            'directories' => $this->site->relationTargets(),
            'storages' => $this->site->storages(),
            'on_delete' => BuilderModel::ON_DELETE,
            'type_pattern' => self::jsPattern(BuilderModel::NEW_TYPE_PATTERN),
            'name_pattern' => self::jsPattern(BuilderModel::NAME_PATTERN),
            'reserved_names' => BuilderModel::RESERVED_NAMES,
            'reserved_types' => BuilderModel::RESERVED_TYPES,
            'defaults' => self::newModel(),
        ];
    }

    /**
     * A PCRE pattern without its delimiters and modifiers, for a client to build its own regular expression from.
     */
    private static function jsPattern(string $pattern): string
    {
        return substr($pattern, 1, (int) strrpos($pattern, '/') - 1);
    }

    /**
     * The model a new collection starts from: trash on, file storage, no fields yet.
     *
     * @return array<string, mixed>
     */
    public static function newModel(): array
    {
        return BuilderModel::fromBlueprint('', ['trash' => true]);
    }

    /**
     * Whether the builder may edit a type, and why not: `{ editable, reason }`.
     *
     * @return array{editable: bool, reason: ?string}
     */
    public function status(string $type): array
    {
        try {
            $found = $this->inspect($type);

            return ['editable' => $found['editable'], 'reason' => $found['reason']];
        } catch (Throwable) {
            return ['editable' => false, 'reason' => 'unreadable'];
        }
    }

    /**
     * `GET /flex-objects/{type}/builder`.
     *
     * @return array<string, mixed>
     * @throws BuilderException 404 for an unknown type.
     */
    public function load(string $type): array
    {
        $found = $this->inspect($type);
        $media = $this->site->hasObjectMedia($type);
        $model = $found['editable'] ? BuilderModel::fromBlueprint($type, $found['blueprint'], $media) : null;

        return [
            'type' => $type,
            'blueprint' => $found['url'],
            'enabled' => $found['enabled'],
            'editable' => $found['editable'],
            'reason' => $found['reason'],
            'model' => $model,
            'yaml' => $found['raw'],
            'hash' => $found['hash'],
            'media' => $media,
            'notes' => $this->notes($found, $model),
        ];
    }

    /**
     * `POST /flex-objects/builder/preview`: what a save would write, without writing.
     *
     * @param array<mixed> $input
     * @return array{yaml_old: string, yaml_new: string, doctor: list<array<string, mixed>>, warnings: list<array<string, mixed>>, model: array<string, mixed>, hash: ?string}
     */
    public function preview(string $type, array $input, bool $new): array
    {
        if ($new) {
            $input['type'] = $type;
            $result = $this->build($type, self::withNewDefaults($input), null);
            if (preg_match(BuilderModel::TYPE_PATTERN, $type) && $this->site->typeExists($type)) {
                array_unshift($result['doctor'], self::problem('exists', "A collection of type `{$type}` already exists."));
            }

            return ['yaml_old' => '', 'yaml_new' => $result['yaml'], 'doctor' => $result['doctor'], 'warnings' => $result['warnings'], 'model' => $result['model'], 'hash' => null];
        }

        $found = $this->editable($type);
        $result = $this->build($type, $input, $found);

        return ['yaml_old' => (string) $found['raw'], 'yaml_new' => $result['yaml'], 'doctor' => $result['doctor'], 'warnings' => $result['warnings'], 'model' => $result['model'], 'hash' => $found['hash']];
    }

    /**
     * `PUT /flex-objects/{type}/builder`.
     *
     * @param array<mixed> $input
     * @return array<string, mixed> What {@see load()} returns after the write, plus `warnings`.
     * @throws BuilderException 409 `flex_builder_locked`, 409 `flex_builder_changed`, 422 `flex_builder_invalid`.
     */
    public function save(string $type, array $input, mixed $hash): array
    {
        $this->editable($type);
        if (!is_string($hash) || $hash === '') {
            throw new BuilderException(422, 'flex_builder_invalid', 'Send the `hash` the builder returned with the blueprint.');
        }

        $lock = $this->lock($type);
        try {
            // Read again under the lock, so two saves can't both pass the hash check.
            $found = $this->editable($type);
            if (!hash_equals((string) $found['hash'], $hash)) {
                throw new BuilderException(409, 'flex_builder_changed', 'The blueprint file changed since it was opened. Reload it, or copy your changes first.', ['hash' => $found['hash']]);
            }

            $result = $this->build($type, $input, $found);
            if (self::hasErrors($result['doctor'])) {
                throw new BuilderException(422, 'flex_builder_invalid', 'The blueprint has errors; nothing was saved.', ['doctor' => $result['doctor'], 'warnings' => $result['warnings']]);
            }

            $this->backup($type, (string) $found['raw']);
            $this->write((string) $found['path'], $result['yaml']);
            $this->site->clearCache();
        } finally {
            $this->unlock($lock);
        }

        return $this->load($type) + ['warnings' => $result['warnings']];
    }

    /**
     * `POST /flex-objects/builder`: write a new blueprint, and enable it when asked.
     *
     * @param array<mixed> $input
     * @return array<string, mixed> What {@see load()} returns for the new type, plus `warnings`.
     * @throws BuilderException 409 `flex_builder_exists`, 422 `flex_builder_invalid`.
     */
    public function create(array $input, bool $enable, ?ServerRequestInterface $request = null): array
    {
        $type = is_string($input['type'] ?? null) ? $input['type'] : '';
        if (!preg_match(BuilderModel::NEW_TYPE_PATTERN, $type)) {
            throw new BuilderException(422, 'flex_builder_invalid', 'The type must start with a letter and use 2 to 48 lower case letters, numbers and dashes.', [
                'doctor' => [self::problem('type', 'The type must start with a letter and use 2 to 48 lower case letters, numbers and dashes.')],
                'warnings' => [],
            ]);
        }
        if (in_array($type, BuilderModel::RESERVED_TYPES, true)) {
            throw new BuilderException(422, 'flex_builder_invalid', "`{$type}` is a reserved name; choose another type.", [
                'doctor' => [self::problem('type', "`{$type}` is a reserved name; choose another type.")],
                'warnings' => [],
            ]);
        }
        if ($this->site->typeExists($type)) {
            throw new BuilderException(409, 'flex_builder_exists', "A collection of type `{$type}` already exists.");
        }

        $folder = $this->site->userBlueprintFolder();
        $path = "{$folder}/{$type}.yaml";

        $lock = $this->lock($type);
        try {
            if (file_exists($path)) {
                throw new BuilderException(409, 'flex_builder_exists', "A collection of type `{$type}` already exists.");
            }

            $result = $this->build($type, self::withNewDefaults($input), null);
            if (self::hasErrors($result['doctor'])) {
                throw new BuilderException(422, 'flex_builder_invalid', 'The blueprint has errors; nothing was saved.', ['doctor' => $result['doctor'], 'warnings' => $result['warnings']]);
            }

            if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
                throw new BuilderException(500, 'flex_builder_write', "Can't create {$folder}.");
            }
            $this->write($path, $result['yaml']);

            if ($enable) {
                $this->site->enable("blueprints://flex-objects/{$type}.yaml", $request);
            }
            $this->site->clearCache();
        } finally {
            $this->unlock($lock);
        }

        $data = $this->load($type);
        $data['enabled'] = $enable || $data['enabled'];

        return $data + ['warnings' => $result['warnings']];
    }

    /**
     * A new collection gets trash unless the model turns it off, and the `type: flex-objects` marker the plugin's
     * own blueprints carry.
     *
     * @param array<mixed> $input
     * @return array<mixed>
     */
    private static function withNewDefaults(array $input): array
    {
        if (!array_key_exists('trash', $input)) {
            $input['trash'] = ['enabled' => true, 'days' => BuilderModel::TRASH_DAYS];
        }
        $extra = is_array($input['extra'] ?? null) ? $input['extra'] : [];
        if (!array_key_exists('type', $extra)) {
            $input['extra'] = ['type' => 'flex-objects'] + $extra;
        }

        return $input;
    }

    /**
     * The pipeline preview and save share: model, YAML, doctor findings (model errors first) and warnings.
     *
     * @param array<mixed> $input
     * @param array<string, mixed>|null $found The current file ({@see inspect()}), null for a new collection.
     * @return array{model: array<string, mixed>, yaml: string, doctor: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    private function build(string $type, array $input, ?array $found): array
    {
        $new = $found === null;
        $errors = [];
        $inputType = $input['type'] ?? null;
        $model = BuilderModel::normalize($input, $errors);
        if (!$new && is_string($inputType) && $inputType !== '' && $inputType !== $type) {
            $errors[] = ['code' => 'type', 'message' => 'The type of an existing collection can not be changed.'];
        }
        $model['type'] = $type;

        $current = null;
        $media = $model['storage'] === 'database';
        if (!$new) {
            $media = $this->site->hasObjectMedia($type);
            $current = BuilderModel::fromBlueprint($type, $found['blueprint'], $media);
            if (!array_key_exists('storage', $input)) {
                $model['storage'] = $current['storage'];
            }

            // Locked rows are written back exactly as the file has them, whatever the client sent.
            $locked = [];
            foreach ($current['fields'] as $field) {
                if ($field['locked']) {
                    $locked[$field['name']] = $field;
                }
            }
            foreach ($model['fields'] as $i => $field) {
                if ($field['locked'] && isset($locked[$field['name']])) {
                    $model['fields'][$i] = $locked[$field['name']];
                }
            }

            // A client from before translatable fields sends no `translate`: the file's settings stay as they are.
            if (!array_key_exists('translate', $input)) {
                $model['translate'] = $current['translate'];
            }
            $before = array_column($current['fields'], null, 'name');
            foreach ($model['fields'] as $i => $field) {
                $name = (string) $field['name'];
                if (!$field['locked'] && $field['translate'] === null && !array_key_exists('translate', (array) $field['extra']) && isset($before[$name]) && !$before[$name]['locked']) {
                    $model['fields'][$i]['translate'] = $before[$name]['translate'] ?? false;
                }
            }
        }

        // The first translatable field names the source language (the site's default), so changing the site's default
        // language later doesn't relabel the data already stored.
        if (self::hasTranslatable($model, $media) && ($model['translate']['source'] ?? null) === null && !array_key_exists('translate', (array) $model['extra'])) {
            $model['translate'] = ['source' => $this->site->defaultLanguage()];
        }

        $names = $current !== null ? BuilderModel::fieldNames($current) : ['names' => [], 'locked' => []];
        $kept = ['top' => ['type' => 'flex-objects'], 'fields' => []];
        if ($current !== null) {
            $kept['top'] = $current['extra'];
            foreach ($current['fields'] as $field) {
                if (!$field['locked']) {
                    $kept['fields'][(string) $field['name']] = $field['extra'];
                }
            }
        }
        $errors = array_merge($errors, BuilderModel::validate($model, [
            'new' => $new,
            'existing' => $names['names'],
            'locked' => $names['locked'],
            'targets' => array_column($this->site->relationTargets(), 'type'),
            'media' => $media,
            'storages' => $this->site->storages(),
            'storage' => $current === null ? 'files' : $current['storage'],
            'kept' => $kept,
        ]));

        $blueprint = BuilderModel::toBlueprint($model, $media);
        $shortForm = BuilderModel::isShortForm($blueprint);
        if (!$shortForm) {
            $errors[] = ['code' => 'short_form', 'message' => 'The result would not be a flat, short-form blueprint (directives, a `config` block, a `data` map or containers); nothing is written.'];
        }
        $yaml = Yaml::dump($blueprint, 10, 2);

        $doctor = [];
        $flagged = [];
        foreach ($errors as $error) {
            $doctor[] = self::problem($error['code'], $error['message'], $error['field'] ?? null);
            if ($error['code'] === 'translate' && isset($error['field'])) {
                $flagged[$error['field']] = true;
            }
        }

        // The doctor builds the storage, so it only runs for a type that is safe in a path, and loads the
        // candidate as a blueprint, so it only runs on one the builder would write.
        $file = $new ? $this->site->userBlueprintFolder() . "/{$type}.yaml" : (string) $found['path'];
        if ($shortForm && preg_match(BuilderModel::TYPE_PATTERN, $type)) {
            try {
                $parsed = Yaml::parse($yaml);
                foreach ($this->site->doctor()->checkBlueprintArray($type, is_array($parsed) ? $parsed : [], $file, $this->site->siteConfig($type)) as $item) {
                    // The model checks already named this field's translation problem.
                    if (($item['code'] ?? null) === 'translate' && isset($flagged[$item['field'] ?? ''])) {
                        continue;
                    }
                    $doctor[] = $item;
                }
            } catch (Throwable $e) {
                $doctor[] = ['level' => 'error', 'message' => $e->getMessage(), 'hint' => ''];
            }
        }

        return [
            'model' => $model,
            'yaml' => $yaml,
            'doctor' => $doctor,
            'warnings' => $this->warnings($type, $model, $current, $found),
        ];
    }

    /**
     * Whether a field of the model is translatable (and the builder offers `translate` on its type).
     *
     * @param array<string, mixed> $model
     */
    private static function hasTranslatable(array $model, bool $media): bool
    {
        foreach ($model['fields'] as $field) {
            if (!$field['locked'] && ($field['translate'] ?? null) === true && in_array('translate', BuilderModel::props((string) $field['type'], $media) ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Changes worth a second look before saving; none of them blocks the save.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed>|null $current
     * @param array<string, mixed>|null $found
     * @return list<array{code: string, message: string, field?: string}>
     */
    private function warnings(string $type, array $model, ?array $current, ?array $found): array
    {
        $warnings = [];
        $byName = static function (array $model): array {
            $list = [];
            foreach ($model['fields'] as $field) {
                $list[(string) $field['name']] = $field;
            }

            return $list;
        };
        $fields = $byName($model);

        if ($current !== null) {
            $before = $byName($current);
            if ($this->site->objectCount($type) !== 0) {
                foreach (array_diff_key($before, $fields) as $name => $field) {
                    $warnings[] = ['code' => 'field_removed', 'field' => (string) $name, 'message' => "`{$name}` is removed from the form. Values already stored in objects stay there."];
                }
            }
            foreach (array_intersect_key($before, $fields) as $name => $field) {
                if ($field['type'] !== $fields[$name]['type']) {
                    $warnings[] = ['code' => 'type_changed', 'field' => (string) $name, 'message' => "`{$name}` changes from {$field['type']} to {$fields[$name]['type']}. Existing values aren't converted."];
                }
            }

            if (($current['storage'] ?? null) === 'database' && self::queryFields($before) !== self::queryFields($fields)) {
                $warnings[] = ['code' => 'query_values', 'message' => "Changing which fields are listed, searched, filtered, indexed or translated rebuilds the query values of {$type}. Large collections finish it with `bin/plugin flex-objects db reindex {$type}`."];
            }

            if (self::hasComments((string) ($found['raw'] ?? ''))) {
                $warnings[] = ['code' => 'comments', 'message' => 'The file has comments. Saving rewrites it without them; the backup keeps them.'];
            }
        }

        if ($this->site->siteConfigFile($type) !== null) {
            $warnings[] = ['code' => 'config_override', 'message' => "user/config/flex/{$type}.yaml overrides settings of this collection; the builder doesn't change that file."];
        }

        if (is_string($model['label']) && preg_match_all('/\{\{\s*object\.([a-zA-Z0-9_]+)/', $model['label'], $matches)) {
            foreach (array_unique($matches[1]) as $name) {
                if (!isset($fields[$name]) && !in_array($name, self::OBJECT_PROPERTIES, true)) {
                    $warnings[] = ['code' => 'label_field', 'field' => $name, 'message' => "The label names `{$name}`, which is not a field of the collection."];
                }
            }
        }

        return $warnings;
    }

    /**
     * What decides the query values of a database directory, per field.
     *
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, list<mixed>>
     */
    private static function queryFields(array $fields): array
    {
        $list = [];
        foreach ($fields as $name => $field) {
            $list[$name] = [$field['type'], $field['index'], $field['search'], $field['list'] !== false, $field['filter'], $field['relation']['multiple'] ?? null, $field['locked'], $field['translate'] ?? false];
        }
        ksort($list);

        return $list;
    }

    /**
     * Whether a YAML file has a comment: a `#` at the start of a line or after a space, outside quotes.
     */
    private static function hasComments(string $yaml): bool
    {
        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            $line = preg_replace('/\'[^\']*\'|"(?:[^"\\\\]|\\\\.)*"/', '', $line) ?? $line;
            if (preg_match('/(^|\s)#/', $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $found
     * @param array<string, mixed>|null $model
     * @return list<array<string, mixed>>
     */
    private function notes(array $found, ?array $model): array
    {
        $type = $found['type'];
        $notes = [];
        if ($found['reason'] !== null) {
            $notes[] = ['code' => $found['reason'], 'message' => self::reasonMessage($found['reason'])];
        }
        if (!$found['enabled']) {
            $notes[] = ['code' => 'disabled', 'message' => 'This collection is not enabled yet.'];
        }
        if ($model !== null && $model['storage'] !== null) {
            $to = $model['storage'] === 'database' ? 'files' : 'database';
            $notes[] = [
                'code' => 'storage',
                'message' => "Stored in {$model['storage']}. Moving it to {$to} is done from the command line.",
                'storage' => $model['storage'],
                'command' => "bin/plugin flex-objects migrate-storage {$type} --to={$to} --switch",
            ];
        }
        if ($this->site->siteConfigFile($type) !== null) {
            $notes[] = ['code' => 'config_override', 'message' => "user/config/flex/{$type}.yaml overrides settings of this collection; the builder doesn't change that file."];
        }

        return $notes;
    }

    public static function reasonMessage(string $reason): string
    {
        return match ($reason) {
            'not_user_blueprint' => 'The blueprint belongs to a plugin, theme or Grav itself, not to user/blueprints/flex-objects.',
            'builtin' => 'Accounts, groups and pages have their own screens.',
            'full_form' => 'The blueprint uses the full form (a `config` block or `@` directives). Edit it in the YAML file.',
            'layout' => 'The form uses tabs, sections, columns or dotted field names. Edit it in the YAML file.',
            'unreadable' => "The blueprint file can't be read or isn't valid YAML.",
            default => 'The builder can not edit this blueprint.',
        };
    }

    /**
     * The current file behind a type: where it is, whether the builder may edit it and why not, its raw YAML and
     * content hash, and the parsed blueprint when it is editable.
     *
     * @return array{type: string, url: string, path: ?string, enabled: bool, editable: bool, reason: ?string, raw: ?string, hash: ?string, blueprint: ?array}
     * @throws BuilderException 404 for a type that isn't a valid name or has no blueprint.
     */
    private function inspect(string $type): array
    {
        if (!preg_match(BuilderModel::TYPE_PATTERN, $type)) {
            throw new BuilderException(404, 'flex_builder_not_found', 'No collection of that type.');
        }
        $info = $this->site->blueprintFor($type);
        if ($info === null) {
            throw new BuilderException(404, 'flex_builder_not_found', "No collection of type `{$type}`.");
        }

        $path = $info['path'];
        $found = [
            'type' => $type,
            'url' => $info['url'],
            'path' => $path,
            'enabled' => $info['enabled'],
            'editable' => false,
            'reason' => null,
            'raw' => null,
            'hash' => null,
            'blueprint' => null,
        ];

        $raw = $path !== null && is_readable($path) ? @file_get_contents($path) : false;
        if (is_string($raw)) {
            $found['raw'] = $raw;
            $found['hash'] = hash('sha256', $raw);
        }

        if (in_array($type, BuilderModel::BUILTIN_TYPES, true)) {
            $found['reason'] = 'builtin';
        } elseif (!$info['managed'] || ($path !== null && !$this->isUserBlueprint($path, $type))) {
            $found['reason'] = 'not_user_blueprint';
        } elseif (!is_string($raw)) {
            $found['reason'] = 'unreadable';
        } else {
            try {
                $blueprint = Yaml::parse($raw);
            } catch (Throwable) {
                $blueprint = null;
            }
            if (!is_array($blueprint) || ($blueprint !== [] && array_is_list($blueprint))) {
                $found['reason'] = 'unreadable';
            } else {
                $found['reason'] = BuilderModel::refusal($blueprint);
                $found['blueprint'] = $blueprint;
            }
        }
        $found['editable'] = $found['reason'] === null;

        return $found;
    }

    /**
     * @return array<string, mixed>
     * @throws BuilderException 409 `flex_builder_locked` when the builder may not edit the type.
     */
    private function editable(string $type): array
    {
        $found = $this->inspect($type);
        if (!$found['editable']) {
            throw new BuilderException(409, 'flex_builder_locked', self::reasonMessage((string) $found['reason']), ['reason' => $found['reason']]);
        }

        return $found;
    }

    /**
     * Whether a file is `user/blueprints/flex-objects/<type>.yaml` itself (symlinks resolved).
     */
    private function isUserBlueprint(string $path, string $type): bool
    {
        $expected = $this->site->userBlueprintFolder() . "/{$type}.yaml";
        $real = realpath($path);
        $realExpected = realpath($expected);

        return $real !== false && $realExpected !== false && $real === $realExpected;
    }

    /**
     * Copy the current file to the backups (`{YmdHis}.yaml`) and keep the newest {@see BACKUPS_KEPT}.
     *
     * @throws BuilderException 500 when the backup can't be written; the blueprint is then left alone.
     */
    private function backup(string $type, string $raw): void
    {
        $folder = $this->site->backupFolder($type);
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new BuilderException(500, 'flex_builder_write', "Can't create the backup folder {$folder}; nothing was saved.");
        }

        // A second save within the same second gets `-2`, `-3`... after the highest number taken, so a name
        // freed by pruning is never reused for a newer backup.
        $stamp = date('YmdHis');
        $file = "{$folder}/{$stamp}.yaml";
        $taken = glob("{$folder}/{$stamp}-*.yaml") ?: [];
        if ($taken !== [] || file_exists($file)) {
            $n = 1;
            foreach ($taken as $name) {
                $n = max($n, (int) substr(basename($name, '.yaml'), strlen($stamp) + 1));
            }
            $file = "{$folder}/{$stamp}-" . ($n + 1) . '.yaml';
        }
        if (@file_put_contents($file, $raw) !== strlen($raw)) {
            throw new BuilderException(500, 'flex_builder_write', "Can't write the backup {$file}; nothing was saved.");
        }

        $this->pruneBackups($folder);
    }

    private function pruneBackups(string $folder): void
    {
        $files = glob($folder . '/*.yaml') ?: [];
        // Newest first; `{stamp}-2` sorts after `{stamp}` with a natural compare.
        usort($files, static fn (string $a, string $b): int => strnatcmp(basename($b, '.yaml'), basename($a, '.yaml')));
        foreach (array_slice($files, self::BACKUPS_KEPT) as $file) {
            @unlink($file);
        }
    }

    /**
     * Write through a temporary file in the same folder and a rename, so the file is never half written and a
     * failed write leaves the old one in place.
     *
     * @throws BuilderException 500 when the file can't be written.
     */
    private function write(string $path, string $content): void
    {
        $folder = dirname($path);
        $temp = $folder . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temp, $content) !== strlen($content)) {
            @unlink($temp);
            throw new BuilderException(500, 'flex_builder_write', "Can't write {$path}; the file was left as it was.");
        }
        if (is_file($path)) {
            $mode = @fileperms($path);
            if ($mode !== false) {
                @chmod($temp, $mode & 0777);
            }
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new BuilderException(500, 'flex_builder_write', "Can't write {$path}; the file was left as it was.");
        }
        clearstatcache(true, $path);
    }

    /**
     * An exclusive lock per type, so two builder writes never interleave. Null when no lock file can be made
     * (a read-only data folder); the hash check still guards the common case then.
     *
     * @return resource|null
     */
    private function lock(string $type)
    {
        $folder = $this->site->backupFolder($type);
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
        $handle = @fopen($folder . '/.lock', 'c');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_EX);

        return $handle;
    }

    /**
     * @param resource|null $handle
     */
    private function unlock($handle): void
    {
        if ($handle !== null) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * A blocking model problem, in the doctor's format so one list holds everything that blocks a save.
     *
     * @return array{level: string, message: string, hint: string, code: string, field?: string}
     */
    private static function problem(string $code, string $message, ?string $field = null): array
    {
        $item = ['level' => 'error', 'message' => $message, 'hint' => '', 'code' => $code];
        if ($field !== null) {
            $item['field'] = $field;
        }

        return $item;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private static function hasErrors(array $items): bool
    {
        foreach ($items as $item) {
            if (($item['level'] ?? null) === 'error') {
                return true;
            }
        }

        return false;
    }
}
