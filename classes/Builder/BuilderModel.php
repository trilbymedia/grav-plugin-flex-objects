<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Builder;

use Grav\Plugin\FlexObjects\Api\FieldAccess;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_scalar;
use function is_string;

/**
 * The collection builder's model: a flat, short-form blueprint as plain JSON, and the conversions between the two.
 *
 * Pure functions only: no Grav instance and no file access, so every rule is unit tested on its own.
 *
 * A known setting whose value the builder can't represent (a `list` hint written as a map, an `export` block,
 * a field type outside the palette) is never dropped: the model holds `null` for it and the value stays in the
 * `extra` map under its own name, to be written back exactly as read. A known setting with a value always wins
 * over an `extra` entry of the same name.
 */
final class BuilderModel
{
    /** Flex types the builder may look at: the rule for any path built from a type. */
    public const TYPE_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/D';

    /** Flex types a new collection may use. */
    public const NEW_TYPE_PATTERN = '/^[a-z][a-z0-9-]{1,47}$/D';

    /** Type names a new collection can't take: the API and Admin2 use them as fixed route segments. */
    public const RESERVED_TYPES = ['blueprints', 'builder', 'config', 'drafts', 'new', 'trash'];

    /** Field names a new field may use. */
    public const NAME_PATTERN = '/^[a-z_][a-z0-9_]{0,63}$/D';

    /** Names every Flex object already uses. */
    public const RESERVED_NAMES = ['key', 'storage_key', 'storage_timestamp', 'flex_key', 'created_timestamp', 'updated_timestamp', '__meta', '_translations'];

    /** Directories with their own index, storage and Admin2 screens. */
    public const BUILTIN_TYPES = ['user-accounts', 'user-groups', 'pages'];

    /** Field types that group other fields. A blueprint with any of them is not flat. */
    public const CONTAINER_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'element'];

    public const ON_DELETE = ['restrict', 'nullify', 'cascade'];

    public const STORAGES = ['files', 'database'];

    /** A language code as Grav's `system.languages.supported` lists them (`en`, `fr`, `pt-br`, `zh_CN`). */
    public const LANGUAGE_PATTERN = '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})?$/D';

    /** Trash retention when `trash: true`. */
    public const TRASH_DAYS = 30;

    /**
     * Field types the builder edits, with the settings it edits for each. `translate` (one value per language, Grav
     * 2.2.47) is offered on the text-like and choice types only: never on numbers, toggles, colors, relations or
     * files, whose values are the same in every language.
     */
    public const PALETTE = [
        'text' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'filter', 'index', 'translate'],
        'textarea' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'translate'],
        'markdown' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'translate'],
        'email' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'filter', 'index', 'translate'],
        'url' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'filter', 'index', 'translate'],
        'tel' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'filter', 'index', 'translate'],
        'number' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'filter', 'index'],
        'toggle' => ['label', 'required', 'default', 'help', 'list', 'filter', 'index'],
        'select' => ['label', 'required', 'default', 'help', 'options', 'list', 'search', 'filter', 'index', 'translate'],
        'radio' => ['label', 'required', 'default', 'help', 'options', 'list', 'search', 'filter', 'index', 'translate'],
        'date' => ['label', 'required', 'default', 'help', 'list', 'filter', 'index', 'translate'],
        'datetime' => ['label', 'required', 'default', 'help', 'list', 'filter', 'index', 'translate'],
        'color' => ['label', 'required', 'default', 'help', 'list', 'filter', 'index'],
        'selectize' => ['label', 'required', 'default', 'placeholder', 'help', 'list', 'search', 'filter', 'index', 'translate'],
        'relation' => ['label', 'required', 'help', 'relation', 'list', 'search', 'filter'],
        'file' => ['label', 'required', 'help', 'list'],
    ];

    /** Field types offered only when every object keeps its own media folder. */
    public const MEDIA_TYPES = ['file'];

    /** Top-level keys in the order they are written; `form` always comes last. */
    private const TOP_KEYS = ['title', 'description', 'icon', 'label', 'storage', 'export', 'trash', 'translate'];

    /** Field keys in the order they are written. */
    private const FIELD_KEYS = ['type', 'label', 'validate', 'default', 'placeholder', 'help', 'options', 'to', 'multiple', 'on_delete', 'inverse', 'list', 'search', 'filter', 'index', 'translate'];

    /** Field keys owned by the relation settings. */
    private const RELATION_KEYS = ['to', 'multiple', 'on_delete', 'inverse'];

    /**
     * Why a blueprint can't be edited, or null when it can: `full_form` (a `config` key or any `@` directive) or
     * `layout` (containers, dotted names or a `form.fields` that isn't a map of fields).
     *
     * @param array<mixed> $blueprint
     */
    public static function refusal(array $blueprint): ?string
    {
        if (array_key_exists('config', $blueprint) || self::hasDirective($blueprint) || self::hasDataKey($blueprint['form']['fields'] ?? null)) {
            return 'full_form';
        }

        $form = $blueprint['form'] ?? [];
        if ($form === null) {
            return null;
        }
        if (!is_array($form)) {
            return 'layout';
        }
        $fields = $form['fields'] ?? [];
        if ($fields === null || $fields === []) {
            return null;
        }
        if (!is_array($fields) || array_is_list($fields)) {
            return 'layout';
        }
        foreach ($fields as $name => $field) {
            $name = (string) $name;
            if ($name === '' || str_contains($name, '.') || !is_array($field)) {
                return 'layout';
            }
            if (in_array($field['type'] ?? null, self::CONTAINER_TYPES, true)) {
                return 'layout';
            }
        }

        return null;
    }

    /**
     * Whether any key at any level is a blueprint directive (`extends@`, `data-options@`, `@security`, and the
     * numbered spellings such as `import@2` or `data-options@1`).
     *
     * @param array<mixed> $data
     */
    private static function hasDirective(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isDirectiveKey($key)) {
                return true;
            }
            if (is_array($value) && self::hasDirective($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the blueprint loaders would run a key as a directive. Mirrors their parsing: the schema takes a key
     * starting or ending with `@`; the form strips `@` from both ends (and a trailing `@<number>`) and takes the
     * part before the first `-` as the action. A key whose action still holds an `@` (an option value such as
     * `a@b.org`) names no action and stays a plain key; any other key with an `@` is a directive.
     */
    public static function isDirectiveKey(string $key): bool
    {
        if (!str_contains($key, '@')) {
            return false;
        }
        if ($key[0] === '@' || $key[-1] === '@') {
            return true;
        }
        if (preg_replace('/^(@*)?([^@]+)(@\d*)?$/', '\2', $key) !== $key) {
            return true;
        }

        return !str_contains(explode('-', $key, 2)[0], '@');
    }

    /**
     * Whether a field, at any depth, has a `data` map: the blueprint schema runs it like a `data-*@` directive.
     */
    private static function hasDataKey(mixed $fields): bool
    {
        if (!is_array($fields)) {
            return false;
        }
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (is_array($field['data'] ?? null)) {
                return true;
            }
            if (self::hasDataKey($field['fields'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read an editable blueprint (see {@see refusal()}) into the model.
     *
     * @param array<mixed> $blueprint
     * @param bool $media Whether objects keep their own media folder, which puts `file` fields in the palette.
     * @return array<string, mixed>
     */
    public static function fromBlueprint(string $type, array $blueprint, bool $media = false): array
    {
        $extra = [];
        foreach ($blueprint as $key => $value) {
            if (!in_array($key, self::TOP_KEYS, true) && $key !== 'form') {
                $extra[(string) $key] = $value;
            }
        }

        $model = [
            'type' => $type,
            'title' => self::readString($blueprint, 'title', $extra),
            'description' => self::readString($blueprint, 'description', $extra),
            'icon' => self::readString($blueprint, 'icon', $extra),
            'label' => self::readString($blueprint, 'label', $extra),
            'export' => false,
            'trash' => ['enabled' => false, 'days' => self::TRASH_DAYS],
            'storage' => 'files',
            'translate' => null,
            'fields' => [],
            'extra' => [],
        ];

        if (array_key_exists('export', $blueprint)) {
            $export = $blueprint['export'];
            if ($export === null || is_bool($export)) {
                $model['export'] = (bool) $export;
            } else {
                $model['export'] = null;
                $extra['export'] = $export;
            }
        }

        if (array_key_exists('trash', $blueprint)) {
            $trash = self::readTrash($blueprint['trash']);
            if ($trash === null) {
                $extra['trash'] = $blueprint['trash'];
            }
            $model['trash'] = $trash;
        }

        if (array_key_exists('storage', $blueprint)) {
            $storage = $blueprint['storage'];
            if ($storage === 'database') {
                $model['storage'] = 'database';
            } elseif ($storage !== null) {
                $model['storage'] = null;
                $extra['storage'] = $storage;
            }
        }

        if (array_key_exists('translate', $blueprint)) {
            $translate = self::readTranslate($blueprint['translate']);
            if ($translate === false) {
                $extra['translate'] = $blueprint['translate'];
            } else {
                $model['translate'] = $translate;
            }
        }

        $form = is_array($blueprint['form'] ?? null) ? $blueprint['form'] : [];
        $formExtra = [];
        foreach ($form as $key => $value) {
            if ($key !== 'fields') {
                $formExtra[(string) $key] = $value;
            }
        }
        if ($formExtra !== []) {
            $extra['form'] = $formExtra;
        }

        $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
        foreach ($fields as $name => $field) {
            $model['fields'][] = self::readField((string) $name, is_array($field) ? $field : [], $media);
        }

        $model['extra'] = self::sortExtra($extra, self::TOP_KEYS);

        return $model;
    }

    /**
     * @param array<mixed> $blueprint
     * @param array<string, mixed> $extra
     */
    private static function readString(array $blueprint, string $key, array &$extra): ?string
    {
        $value = $blueprint[$key] ?? null;
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        $extra[$key] = $value;

        return null;
    }

    /**
     * The top-level `translate` block: `{source}` (the language the base data is written in), null when there is
     * none, false when the builder can't represent it (other keys, a source that isn't a language code).
     *
     * @return array{source: ?string}|false|null
     */
    private static function readTranslate(mixed $translate): array|false|null
    {
        if ($translate === null) {
            return null;
        }
        if (!is_array($translate) || array_diff(array_keys($translate), ['source']) !== []) {
            return false;
        }
        $source = $translate['source'] ?? null;
        if ($source !== null && (!is_string($source) || !preg_match(self::LANGUAGE_PATTERN, $source))) {
            return false;
        }

        return ['source' => $source];
    }

    /**
     * @return array{enabled: bool, days: int}|null
     */
    private static function readTrash(mixed $trash): ?array
    {
        if ($trash === null || $trash === false) {
            return ['enabled' => false, 'days' => self::TRASH_DAYS];
        }
        if ($trash === true) {
            return ['enabled' => true, 'days' => self::TRASH_DAYS];
        }
        if (is_array($trash) && array_keys($trash) === ['days'] && is_int($trash['days']) && $trash['days'] >= 0) {
            return ['enabled' => true, 'days' => $trash['days']];
        }

        return null;
    }

    /**
     * @param array<mixed> $field
     * @return array<string, mixed>
     */
    private static function readField(string $name, array $field, bool $media): array
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : '';
        $model = self::emptyField($name, $type);
        $model['label'] = is_string($field['label'] ?? null) ? $field['label'] : '';

        $props = self::props($type, $media);
        if ($props === null || isset($field['fields']) || isset($field['name'])) {
            // Not in the palette (or a field holding other fields): moved and removed, never edited.
            $model['locked'] = true;
            $model['extra'] = $field;

            return $model;
        }

        $extra = $field;
        unset($extra['type']);

        // validate.required is the builder's; anything else in `validate` is kept. A tags field always gets
        // `validate.type: commalist`, so that isn't kept.
        if (array_key_exists('validate', $field)) {
            $validate = $field['validate'];
            unset($extra['validate']);
            if (is_array($validate) && !array_is_list($validate) || $validate === []) {
                $required = $validate['required'] ?? false;
                if (self::isBoolish($required)) {
                    $model['required'] = (bool) $required;
                    unset($validate['required']);
                } else {
                    $model['required'] = null;
                }
                if ($type === 'selectize' && ($validate['type'] ?? null) === 'commalist') {
                    unset($validate['type']);
                }
                if ($validate !== []) {
                    $extra['validate'] = $validate;
                }
            } else {
                $model['required'] = null;
                $extra['validate'] = $validate;
            }
        }

        foreach (['label', 'placeholder', 'help'] as $key) {
            if (!in_array($key, $props, true) || !array_key_exists($key, $field)) {
                continue;
            }
            $value = $field[$key];
            if ($value === null || is_string($value)) {
                $model[$key] = (string) $value;
                unset($extra[$key]);
            } else {
                $model[$key] = null;
            }
        }

        if (in_array('default', $props, true) && array_key_exists('default', $field)) {
            $value = $field['default'];
            if (self::isPlainValue($value)) {
                $model['default'] = $value === '' ? null : $value;
                unset($extra['default']);
            }
        }

        if (in_array('options', $props, true)) {
            $model['options'] = [];
            if (array_key_exists('options', $field)) {
                $options = self::readOptions($field['options']);
                if ($options !== null) {
                    $model['options'] = $options;
                    unset($extra['options']);
                } else {
                    $model['options'] = null;
                }
            }
        }

        if (in_array('relation', $props, true)) {
            $inverse = $field['inverse'] ?? null;
            $model['relation'] = [
                'to' => is_string($field['to'] ?? null) ? $field['to'] : '',
                'multiple' => !empty($field['multiple']),
                'on_delete' => is_string($field['on_delete'] ?? null) ? $field['on_delete'] : 'restrict',
                'inverse' => $inverse === false || (is_string($inverse) && $inverse !== '') ? $inverse : null,
            ];
            foreach (self::RELATION_KEYS as $key) {
                unset($extra[$key]);
            }
        }

        if (in_array('list', $props, true) && array_key_exists('list', $field)) {
            $list = $field['list'];
            $value = match (true) {
                $list === null, $list === false, $list === 0 => false,
                $list === true, $list === 1 => 'column',
                $list === 'link' => 'link',
                default => null,
            };
            $model['list'] = $value;
            if ($value !== null) {
                unset($extra['list']);
            }
        }

        foreach (['search' => false, 'filter' => true, 'index' => false, 'translate' => false] as $key => $default) {
            if (!in_array($key, $props, true)) {
                continue;
            }
            $model[$key] = $default;
            if (!array_key_exists($key, $field)) {
                continue;
            }
            if (self::isBoolish($field[$key]) || $field[$key] === null) {
                $model[$key] = $field[$key] === null ? $default : (bool) $field[$key];
                unset($extra[$key]);
            } else {
                $model[$key] = null;
            }
        }

        $model['extra'] = self::sortExtra($extra, self::FIELD_KEYS);

        return $model;
    }

    /**
     * Option pairs of a select or radio, or null when they are not a flat map of plain labels.
     *
     * @return list<array{value: string, label: string}>|null
     */
    private static function readOptions(mixed $options): ?array
    {
        if ($options === null) {
            return [];
        }
        if (!is_array($options)) {
            return null;
        }
        $list = [];
        foreach ($options as $value => $label) {
            if (!is_scalar($label) && $label !== null) {
                return null;
            }
            $list[] = ['value' => (string) $value, 'label' => (string) $label];
        }

        return $list;
    }

    /**
     * A field with every setting at its default.
     *
     * @return array<string, mixed>
     */
    public static function emptyField(string $name, string $type): array
    {
        return [
            'name' => $name,
            'type' => $type,
            'label' => '',
            'required' => false,
            'default' => null,
            'help' => '',
            'placeholder' => '',
            'options' => null,
            'list' => false,
            'search' => false,
            'filter' => true,
            'index' => false,
            'translate' => false,
            'relation' => null,
            'locked' => false,
            'extra' => [],
        ];
    }

    /**
     * Settings the builder edits for a field type, or null when the type isn't in the palette.
     *
     * @return list<string>|null
     */
    public static function props(string $type, bool $media): ?array
    {
        if (!isset(self::PALETTE[$type]) || (!$media && in_array($type, self::MEDIA_TYPES, true))) {
            return null;
        }

        return self::PALETTE[$type];
    }

    /**
     * Normalise a model sent by a client: every key present with the right type, unknown keys dropped. Problems
     * that make a value unusable are reported in `$errors` (`{code, message, field?}`) and the value is reset.
     *
     * @param array<mixed> $input
     * @param list<array{code: string, message: string, field?: string}> $errors
     * @return array<string, mixed>
     */
    public static function normalize(array $input, array &$errors = []): array
    {
        $model = [
            'type' => is_string($input['type'] ?? null) ? $input['type'] : '',
            'title' => self::optionalString($input, 'title'),
            'description' => self::optionalString($input, 'description'),
            'icon' => self::optionalString($input, 'icon'),
            'label' => self::optionalString($input, 'label'),
            'export' => array_key_exists('export', $input) && $input['export'] === null ? null : !empty($input['export']),
            'trash' => ['enabled' => false, 'days' => self::TRASH_DAYS],
            'storage' => array_key_exists('storage', $input) && $input['storage'] === null ? null : (is_string($input['storage'] ?? null) ? $input['storage'] : 'files'),
            'translate' => null,
            'fields' => [],
            'extra' => [],
        ];

        $translate = $input['translate'] ?? null;
        if (is_array($translate)) {
            $source = is_scalar($translate['source'] ?? null) ? trim((string) $translate['source']) : '';
            if ($source !== '' && !preg_match(self::LANGUAGE_PATTERN, $source)) {
                $errors[] = ['code' => 'translate', 'message' => "`{$source}` is not a language code such as `en` or `pt-br`."];
                $source = '';
            }
            $model['translate'] = ['source' => $source !== '' ? $source : null];
        } elseif ($translate !== null) {
            $errors[] = ['code' => 'translate', 'message' => 'The source language must be sent as `{ source }`.'];
        }

        $trash = $input['trash'] ?? null;
        if (array_key_exists('trash', $input) && $trash === null) {
            $model['trash'] = null;
        } elseif (is_bool($trash)) {
            $model['trash']['enabled'] = $trash;
        } elseif (is_array($trash)) {
            $model['trash']['enabled'] = !empty($trash['enabled']);
            $days = $trash['days'] ?? self::TRASH_DAYS;
            if (is_int($days) || (is_string($days) && ctype_digit($days))) {
                $model['trash']['days'] = (int) $days;
            } else {
                $errors[] = ['code' => 'trash_days', 'message' => 'Trash days must be a whole number.'];
            }
        }

        $extra = $input['extra'] ?? [];
        if (is_array($extra) && (!array_is_list($extra) || $extra === [])) {
            $model['extra'] = $extra;
        } else {
            $errors[] = ['code' => 'extra', 'message' => 'Other settings must be a map.'];
        }

        $fields = $input['fields'] ?? [];
        if (!is_array($fields) || !array_is_list($fields)) {
            $errors[] = ['code' => 'fields', 'message' => 'Fields must be a list.'];
            $fields = [];
        }
        foreach ($fields as $i => $field) {
            if (!is_array($field)) {
                $errors[] = ['code' => 'field', 'message' => sprintf('Field %d is not an object.', $i + 1)];
                continue;
            }
            $model['fields'][] = self::normalizeField($field, $errors);
        }

        return $model;
    }

    /**
     * @param array<mixed> $input
     */
    private static function optionalString(array $input, string $key): ?string
    {
        if (array_key_exists($key, $input) && $input[$key] === null) {
            return null;
        }

        return is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
    }

    /**
     * @param array<mixed> $input
     * @param list<array{code: string, message: string, field?: string}> $errors
     * @return array<string, mixed>
     */
    private static function normalizeField(array $input, array &$errors): array
    {
        $name = is_scalar($input['name'] ?? null) ? trim((string) $input['name']) : '';
        $type = is_string($input['type'] ?? null) ? $input['type'] : '';
        $field = self::emptyField($name, $type);
        $field['locked'] = !empty($input['locked']);

        foreach (['label', 'help', 'placeholder'] as $key) {
            $field[$key] = self::optionalString($input, $key);
        }
        foreach (['required', 'search', 'filter', 'index'] as $key) {
            if (array_key_exists($key, $input)) {
                $field[$key] = $input[$key] === null ? null : (bool) $input[$key];
            }
        }
        // A client from before translatable fields sends no `translate`: null keeps what the file has (see BlueprintBuilder).
        $field['translate'] = array_key_exists('translate', $input) && $input['translate'] !== null ? (bool) $input['translate'] : null;

        if (array_key_exists('default', $input)) {
            $default = $input['default'];
            if (self::isPlainValue($default)) {
                $field['default'] = $default === '' ? null : $default;
            } else {
                $errors[] = ['code' => 'default', 'message' => "The default of `{$name}` must be a plain value.", 'field' => $name];
            }
        }

        $list = array_key_exists('list', $input) ? $input['list'] : false;
        $field['list'] = match (true) {
            $list === null => null,
            $list === 'link' => 'link',
            $list === 'column', $list === true => 'column',
            default => false,
        };

        if (array_key_exists('options', $input) && $input['options'] !== null) {
            $options = $input['options'];
            $field['options'] = [];
            if (is_array($options) && array_is_list($options)) {
                foreach ($options as $option) {
                    if (is_array($option) && is_scalar($option['value'] ?? null)) {
                        $field['options'][] = [
                            'value' => trim((string) $option['value']),
                            'label' => is_scalar($option['label'] ?? null) ? (string) $option['label'] : '',
                        ];
                    } else {
                        $errors[] = ['code' => 'options', 'message' => "Every option of `{$name}` needs a value.", 'field' => $name];
                    }
                }
            } else {
                $errors[] = ['code' => 'options', 'message' => "The options of `{$name}` must be a list of value and label pairs.", 'field' => $name];
            }
        }

        $relation = $input['relation'] ?? null;
        if (is_array($relation)) {
            $inverse = $relation['inverse'] ?? null;
            $field['relation'] = [
                'to' => is_string($relation['to'] ?? null) ? $relation['to'] : '',
                'multiple' => !empty($relation['multiple']),
                'on_delete' => is_string($relation['on_delete'] ?? null) && $relation['on_delete'] !== '' ? $relation['on_delete'] : 'restrict',
                'inverse' => $inverse === false || (is_string($inverse) && trim($inverse) !== '') ? (is_string($inverse) ? trim($inverse) : false) : null,
            ];
        }

        $extra = $input['extra'] ?? [];
        if (is_array($extra) && (!array_is_list($extra) || $extra === [])) {
            $field['extra'] = $extra;
        } else {
            $errors[] = ['code' => 'extra', 'message' => "Other settings of `{$name}` must be a map.", 'field' => $name];
        }

        return $field;
    }

    /**
     * Check a normalised model. Returns `{code, message, field?}` errors; an empty list means it can be written.
     *
     * Context keys: `new` (bool), `existing` (names of the fields in the current file, which keep their names even
     * when they don't follow today's naming rule), `locked` (names of the locked rows in the current file),
     * `targets` (types a relation may point at), `media` (bool), `storages` (storages a new collection may use),
     * `storage` (the current storage of an existing collection, null when the builder can't represent it), `kept`
     * (the other settings the current file has: `top` for the blueprint, `fields` for each field by name; a new
     * collection keeps only `type: flex-objects`).
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $context
     * @return list<array{code: string, message: string, field?: string}>
     */
    public static function validate(array $model, array $context): array
    {
        $errors = [];
        $new = !empty($context['new']);
        $existing = (array) ($context['existing'] ?? []);
        $locked = (array) ($context['locked'] ?? []);
        $targets = (array) ($context['targets'] ?? []);
        $media = !empty($context['media']);

        $type = (string) $model['type'];
        if ($new && !preg_match(self::NEW_TYPE_PATTERN, $type)) {
            $errors[] = ['code' => 'type', 'message' => 'The type must start with a letter and use 2 to 48 lower case letters, numbers and dashes.'];
        } elseif ($new && in_array($type, self::RESERVED_TYPES, true)) {
            $errors[] = ['code' => 'type', 'message' => "`{$type}` is a reserved name; choose another type."];
        }

        foreach (['title' => 200, 'description' => 1000, 'label' => 500] as $key => $max) {
            if (is_string($model[$key]) && mb_strlen($model[$key]) > $max) {
                $errors[] = ['code' => $key, 'message' => ucfirst($key) . " is longer than {$max} characters."];
            }
        }
        if (is_string($model['icon']) && !preg_match('/^[a-zA-Z0-9 _-]{0,64}$/D', $model['icon'])) {
            $errors[] = ['code' => 'icon', 'message' => 'The icon must be an icon name such as `book` or `fa-book`.'];
        }

        if (is_array($model['trash']) && ($model['trash']['days'] < 0 || $model['trash']['days'] > 3650)) {
            $errors[] = ['code' => 'trash_days', 'message' => 'Trash days must be between 0 and 3650 (0 keeps entries until they are purged).'];
        }

        $storage = $model['storage'];
        if ($new) {
            if (!in_array($storage, (array) ($context['storages'] ?? ['files']), true)) {
                $errors[] = ['code' => 'storage', 'message' => sprintf('Storage `%s` is not available here.', is_string($storage) ? $storage : 'null')];
            }
        } elseif ($storage !== (array_key_exists('storage', $context) ? $context['storage'] : 'files')) {
            $target = $storage === 'database' ? 'database' : 'files';
            $errors[] = ['code' => 'storage', 'message' => "The storage of an existing collection is changed with `bin/plugin flex-objects migrate-storage {$type} --to={$target} --switch`, not in the builder."];
        }

        $kept = is_array($context['kept'] ?? null) ? $context['kept'] : [];
        $keptTop = is_array($kept['top'] ?? null) ? $kept['top'] : ($new ? ['type' => 'flex-objects'] : []);
        $keptFields = is_array($kept['fields'] ?? null) ? $kept['fields'] : [];

        $errors = array_merge($errors, self::checkExtra($model['extra'], true, null));
        $errors = array_merge($errors, self::checkKept($model['extra'], [$keptTop], null));

        if ($model['fields'] === []) {
            $errors[] = ['code' => 'fields', 'message' => 'Add at least one field.'];
        }

        $seen = [];
        foreach ($model['fields'] as $field) {
            $name = (string) $field['name'];
            $known = in_array($name, $existing, true);
            if ($name === '') {
                $errors[] = ['code' => 'name', 'message' => 'Every field needs a name.'];
                continue;
            }
            if (isset($seen[$name])) {
                $errors[] = ['code' => 'name', 'message' => "Two fields are named `{$name}`.", 'field' => $name];
            }
            $seen[$name] = true;

            if ($field['locked']) {
                if (!in_array($name, $locked, true)) {
                    $errors[] = ['code' => 'locked', 'message' => "`{$name}` is not a locked field of this blueprint.", 'field' => $name];
                }
                continue;
            }
            if (in_array($name, $locked, true)) {
                $errors[] = ['code' => 'locked', 'message' => "`{$name}` is locked: edit it in the YAML file, or remove it.", 'field' => $name];
                continue;
            }

            if (!$known && !preg_match(self::NAME_PATTERN, $name)) {
                $errors[] = ['code' => 'name', 'message' => "`{$name}` is not a valid field name: start with a letter or `_`, then up to 63 lower case letters, numbers or `_`.", 'field' => $name];
            }
            if (!$known && in_array(strtolower($name), self::RESERVED_NAMES, true)) {
                $errors[] = ['code' => 'name', 'message' => "`{$name}` is a name every object already uses; pick another.", 'field' => $name];
            }

            $fieldType = (string) $field['type'];
            if (self::props($fieldType, $media) === null) {
                $message = in_array($fieldType, self::MEDIA_TYPES, true)
                    ? "`{$name}` is a file field, which needs storage that keeps a media folder per object (database storage)."
                    : "`{$fieldType}` is not a field type the builder offers (`{$name}`).";
                $errors[] = ['code' => 'type', 'message' => $message, 'field' => $name];
                continue;
            }

            if (in_array($fieldType, ['select', 'radio'], true)) {
                $options = $field['options'];
                if ($options === []) {
                    $errors[] = ['code' => 'options', 'message' => "`{$name}` needs at least one option.", 'field' => $name];
                } elseif (is_array($options)) {
                    $values = [];
                    foreach ($options as $option) {
                        if ($option['value'] === '') {
                            $errors[] = ['code' => 'options', 'message' => "An option of `{$name}` has no value.", 'field' => $name];
                        } elseif (self::isDirectiveKey($option['value'])) {
                            $errors[] = ['code' => 'options', 'message' => "The option value `{$option['value']}` of `{$name}` reads as a blueprint directive; choose another.", 'field' => $name];
                        } elseif (isset($values[$option['value']])) {
                            $errors[] = ['code' => 'options', 'message' => "`{$name}` has the option value `{$option['value']}` twice.", 'field' => $name];
                        }
                        $values[$option['value']] = true;
                    }
                    if ($field['default'] !== null && is_scalar($field['default']) && !isset($values[(string) $field['default']])) {
                        $errors[] = ['code' => 'default', 'message' => "The default of `{$name}` is not one of its options.", 'field' => $name];
                    }
                }
            }

            if ($fieldType === 'relation') {
                $relation = $field['relation'];
                $to = is_array($relation) ? (string) $relation['to'] : '';
                if ($to === '') {
                    $errors[] = ['code' => 'relation', 'message' => "`{$name}` needs the collection it points at.", 'field' => $name];
                } elseif ($to !== $type && !in_array($to, $targets, true)) {
                    $errors[] = ['code' => 'relation', 'message' => "`{$name}` points at `{$to}`, which is not an enabled collection.", 'field' => $name];
                }
                if (is_array($relation) && !in_array($relation['on_delete'], self::ON_DELETE, true)) {
                    $errors[] = ['code' => 'relation', 'message' => "On delete of `{$name}` must be one of: " . implode(', ', self::ON_DELETE) . '.', 'field' => $name];
                }
                $inverse = is_array($relation) ? $relation['inverse'] : null;
                if (is_string($inverse) && !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $inverse)) {
                    $errors[] = ['code' => 'relation', 'message' => "The reverse name of `{$name}` may use lower case letters, numbers, dots, dashes and `_`.", 'field' => $name];
                }
            }

            if (in_array('translate', self::props($fieldType, $media) ?? [], true) && $field['translate'] === true) {
                if ($field['index'] === true) {
                    $errors[] = ['code' => 'translate', 'message' => "`{$name}` can't be translatable and indexed: the index keeps one value per object. Switch one of them off.", 'field' => $name];
                }
                if (FieldAccess::isForbiddenName($name)) {
                    $errors[] = ['code' => 'translate', 'message' => "`{$name}` can't be translatable: fields with that name are never read or written through the API.", 'field' => $name];
                }
            }

            $errors = array_merge($errors, self::checkExtra($field['extra'], false, $name));
            // A field keeps what the same field had in the file; a duplicated field what the field it copies had.
            $sources = isset($keptFields[$name]) && is_array($keptFields[$name]) ? [$keptFields[$name]] : [];
            foreach ($keptFields as $other) {
                if (is_array($other)) {
                    $sources[] = $other;
                }
            }
            $errors = array_merge($errors, self::checkKept($field['extra'], $sources, $name));
        }

        return $errors;
    }

    /**
     * Other settings are only ever written back as the file had them: every kept key must have the same value in
     * one of the sources (the current file's settings). The builder writes nothing a client makes up, so nothing
     * it can't express in the short form reaches a blueprint it writes.
     *
     * @param array<mixed> $extra
     * @param list<array<mixed>> $sources
     * @return list<array{code: string, message: string, field?: string}>
     */
    private static function checkKept(array $extra, array $sources, ?string $field): array
    {
        if ($extra === []) {
            return [];
        }
        foreach ($sources as $source) {
            $match = true;
            foreach ($extra as $key => $value) {
                if (!array_key_exists($key, $source) || self::canonical($source[$key]) !== self::canonical($value)) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return [];
            }
        }

        $keys = implode('`, `', array_map('strval', array_keys($extra)));
        $message = $field === null
            ? "Other settings (`{$keys}`) can only be kept as the blueprint file has them; edit the YAML file to change them."
            : "Other settings of `{$field}` (`{$keys}`) can only be kept as the blueprint file has them; edit the YAML file to change them.";

        return [$field === null ? ['code' => 'extra', 'message' => $message] : ['code' => 'extra', 'message' => $message, 'field' => $field]];
    }

    /**
     * A value with its map keys sorted at every level, so two equal settings compare equal in any key order.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonical($item);
        }

        return $value;
    }

    /**
     * Whether a blueprint the builder wrote is one it can read back as editable: no `config`, no directive at any
     * level, no `data` map on a field, no containers. The last check before anything is written.
     *
     * @param array<mixed> $blueprint
     */
    public static function isShortForm(array $blueprint): bool
    {
        return self::refusal($blueprint) === null;
    }

    /**
     * Kept settings may not turn a flat, short-form blueprint into something the builder refuses to edit.
     *
     * @param array<mixed> $extra
     * @return list<array{code: string, message: string, field?: string}>
     */
    private static function checkExtra(array $extra, bool $top, ?string $field): array
    {
        $errors = [];
        $where = $field === null ? '' : " of `{$field}`";
        $error = static function (string $message) use ($field): array {
            return $field === null ? ['code' => 'extra', 'message' => $message] : ['code' => 'extra', 'message' => $message, 'field' => $field];
        };

        if (self::hasDirective($extra)) {
            $errors[] = $error("Other settings{$where} may not use `@` directives.");
        }
        if ($top) {
            if (array_key_exists('config', $extra)) {
                $errors[] = $error('A `config` block makes this a full-form blueprint, which the builder does not write.');
            }
            if (array_key_exists('form', $extra) && (!is_array($extra['form']) || array_key_exists('fields', $extra['form']))) {
                $errors[] = $error('Other form settings may not hold fields.');
            }
        } elseif (array_key_exists('fields', $extra) || array_key_exists('name', $extra)) {
            $errors[] = $error("Other settings{$where} may not hold `fields` or `name`.");
        }

        return $errors;
    }

    /**
     * The blueprint the model describes, keys in the builder's order, empty and default values left out.
     *
     * @param array<string, mixed> $model A normalised model.
     * @param bool $media Whether `file` fields are in the palette.
     * @return array<string, mixed>
     */
    public static function toBlueprint(array $model, bool $media = false): array
    {
        $extra = is_array($model['extra']) ? $model['extra'] : [];
        $own = [];

        foreach (['title', 'description', 'icon', 'label'] as $key) {
            if ($model[$key] !== null) {
                $own[$key] = $model[$key] !== '' ? $model[$key] : null;
            }
        }
        if ($model['storage'] !== null) {
            $own['storage'] = $model['storage'] === 'database' ? 'database' : null;
        }
        if ($model['export'] !== null) {
            $own['export'] = $model['export'] ? true : null;
        }
        if ($model['trash'] !== null) {
            $trash = $model['trash'];
            $own['trash'] = !$trash['enabled'] ? null : ((int) $trash['days'] === self::TRASH_DAYS ? true : ['days' => (int) $trash['days']]);
        }
        if (is_array($model['translate'] ?? null)) {
            $source = $model['translate']['source'] ?? null;
            $own['translate'] = is_string($source) && $source !== '' ? ['source' => $source] : null;
        }

        $out = self::ordered(self::TOP_KEYS, $own, $extra, ['form']);

        $form = is_array($extra['form'] ?? null) ? $extra['form'] : [];
        unset($form['fields']);
        $fields = [];
        foreach ($model['fields'] as $field) {
            $fields[(string) $field['name']] = self::fieldToBlueprint($field, $media);
        }
        $form['fields'] = $fields;
        $out['form'] = $form;

        return $out;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function fieldToBlueprint(array $field, bool $media): array
    {
        $extra = is_array($field['extra']) ? $field['extra'] : [];
        if ($field['locked']) {
            return $extra;
        }

        $type = (string) $field['type'];
        $props = self::props($type, $media) ?? [];
        $own = ['type' => $type];

        if (in_array('label', $props, true) && $field['label'] !== null) {
            $own['label'] = $field['label'] !== '' ? $field['label'] : null;
        }

        // `validate`: what the other settings keep, plus the builder's own `required`.
        $validate = is_array($extra['validate'] ?? null) ? $extra['validate'] : null;
        if ($validate !== null || array_key_exists('validate', $extra) === false) {
            $validate ??= [];
            if (in_array('required', $props, true) && $field['required'] !== null) {
                unset($validate['required']);
                if ($field['required']) {
                    $validate['required'] = true;
                }
            }
            if ($type === 'selectize' && !isset($validate['type'])) {
                $validate['type'] = 'commalist';
            }
            // A toggle stores a real boolean, not the strings "0" and "1" the form posts.
            if ($type === 'toggle' && !isset($validate['type'])) {
                $validate['type'] = 'bool';
            }
            $own['validate'] = $validate !== [] ? $validate : null;
        }

        if (in_array('default', $props, true) && $field['default'] !== null) {
            $own['default'] = $field['default'];
        }
        foreach (['placeholder', 'help'] as $key) {
            if (in_array($key, $props, true) && $field[$key] !== null) {
                $own[$key] = $field[$key] !== '' ? $field[$key] : null;
            }
        }
        if (in_array('options', $props, true) && $field['options'] !== null) {
            $options = [];
            foreach ($field['options'] as $option) {
                $options[$option['value']] = $option['label'];
            }
            $own['options'] = $options !== [] ? $options : null;
        }
        if (in_array('relation', $props, true) && is_array($field['relation'])) {
            $relation = $field['relation'];
            $own['to'] = $relation['to'] !== '' ? $relation['to'] : null;
            $own['multiple'] = $relation['multiple'] ? true : null;
            $own['on_delete'] = $relation['on_delete'] !== 'restrict' ? $relation['on_delete'] : null;
            $own['inverse'] = $relation['inverse'];
        }
        if (in_array('list', $props, true) && $field['list'] !== null) {
            $own['list'] = match ($field['list']) {
                'link' => 'link',
                'column' => true,
                default => null,
            };
        }
        foreach (['search' => false, 'filter' => true, 'index' => false, 'translate' => false] as $key => $default) {
            if (in_array($key, $props, true) && ($field[$key] ?? null) !== null) {
                $own[$key] = $field[$key] !== $default ? $field[$key] : null;
            }
        }

        return self::ordered(self::FIELD_KEYS, $own, $extra, []);
    }

    /**
     * Known keys in their order (the builder's value when it has one, else a kept value of the same name), then the
     * other kept keys in their own order. A null value is left out.
     *
     * @param list<string> $order
     * @param array<string, mixed> $own Settings the builder owns; null means "owned, but left out".
     * @param array<string, mixed> $extra
     * @param list<string> $skip Kept keys written elsewhere.
     * @return array<string, mixed>
     */
    private static function ordered(array $order, array $own, array $extra, array $skip): array
    {
        $out = [];
        foreach ($order as $key) {
            if (array_key_exists($key, $own)) {
                if ($own[$key] !== null) {
                    $out[$key] = $own[$key];
                }
            } elseif (array_key_exists($key, $extra)) {
                $out[$key] = $extra[$key];
            }
        }
        foreach ($extra as $key => $value) {
            if (!in_array($key, $order, true) && !in_array($key, $skip, true)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Kept settings with the known names first (in the order they are written), then the others as found.
     *
     * @param array<string, mixed> $extra
     * @param list<string> $order
     * @return array<string, mixed>
     */
    private static function sortExtra(array $extra, array $order): array
    {
        $sorted = [];
        foreach ($order as $key) {
            if (array_key_exists($key, $extra)) {
                $sorted[$key] = $extra[$key];
            }
        }

        return $sorted + $extra;
    }

    /**
     * Names of the fields of a model, and of its locked rows.
     *
     * @param array<string, mixed> $model
     * @return array{names: list<string>, locked: list<string>}
     */
    public static function fieldNames(array $model): array
    {
        $names = [];
        $locked = [];
        foreach ($model['fields'] as $field) {
            $names[] = (string) $field['name'];
            if ($field['locked']) {
                $locked[] = (string) $field['name'];
            }
        }

        return ['names' => $names, 'locked' => $locked];
    }

    private static function isBoolish(mixed $value): bool
    {
        return is_bool($value) || $value === 0 || $value === 1;
    }

    /**
     * A scalar, null, or a list of scalars.
     */
    private static function isPlainValue(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                return false;
            }
        }

        return true;
    }
}
