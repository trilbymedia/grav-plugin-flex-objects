<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use function in_array;
use function is_array;
use function is_string;

/**
 * Describes the data fields of a Flex directory for Admin2: the flattened
 * field list in form order, with the kind of filter each one supports.
 */
final class DirectoryFields
{
    private const BOOLEAN_TYPES = ['toggle', 'checkbox', 'switch'];
    private const SELECT_TYPES = ['select', 'radio', 'radios', 'checkboxes', 'selectize', 'select_optgroup'];
    private const DATE_TYPES = ['date', 'datetime', 'time', 'month', 'week'];
    private const NUMBER_TYPES = ['number', 'range', 'int', 'float'];
    private const TEXT_TYPES = ['text', 'email', 'url', 'tel', 'textarea', 'slug', 'hidden', 'selectize'];
    private const SORTABLE_TYPES = [
        'text', 'email', 'url', 'tel', 'slug', 'hidden',
        'number', 'range', 'int', 'float',
        'date', 'datetime', 'time', 'month', 'week',
        'toggle', 'checkbox', 'switch', 'select', 'radio', 'radios',
        // A single relation sorts by key; a multiple one (its `multiple`) does not sort.
        'relation',
    ];

    /** Data fields that live in another field's value or can't be filtered by a plain value. */
    private const NO_FILTER_TYPES = ['file', 'avatar', 'pagemedia', 'filepicker', 'pagemediaselect', 'media', 'markdown', 'editor', 'list', 'array', 'elements', 'frontmatter', 'password', 'key-value', 'ignore', 'value'];

    /**
     * Flatten a blueprint's form fields (in form order) into data fields.
     *
     * @param array<string, mixed> $formFields Raw `form.fields`.
     * @return array<string, array<string, mixed>>
     */
    public static function flatten(array $formFields): array
    {
        if (class_exists(FlexDirectoryConfig::class)) {
            return FlexDirectoryConfig::flattenFields($formFields);
        }

        // Grav older than 2.2.43: top-level fields only.
        $list = [];
        foreach ($formFields as $name => $field) {
            if (is_string($name) && $name !== '' && $name[0] !== '_' && is_array($field)) {
                $list[$name] = $field + ['type' => 'text', 'name' => $name];
            }
        }

        return $list;
    }

    /**
     * @param array<string, array<string, mixed>> $fields Flattened data fields.
     * @param callable(string): ?array<string, mixed> $resolved Returns the initialised schema item for a name (resolved
     *                                                         dynamic options), or null.
     * @param array<string, mixed> $listFields `admin.list.fields`.
     * @param callable(string, string): string $translate Gets the label and the field name.
     * @param callable(mixed, string): ?array<string, string> $options Normalises a field's options into a value => label
     *                                                              map; gets the options and the field name.
     * @return list<array<string, mixed>>
     */
    public static function describe(array $fields, callable $resolved, array $listFields, callable $translate, callable $options): array
    {
        $described = [];
        foreach ($fields as $name => $field) {
            $name = (string) $name;
            $schema = $resolved($name);
            if (is_array($schema)) {
                // Resolved values (data-options@ and friends) win, the raw field keeps the hints.
                $field = array_replace($field, array_intersect_key($schema, ['options' => true, 'label' => true, 'type' => true]));
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $optionMap = $options($field['options'] ?? null, $name);

            $entry = [
                'name' => $name,
                'label' => $translate(is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : self::humanize($name), $name),
                'type' => $type,
            ];
            if ($optionMap !== null) {
                $entry['options'] = $optionMap;
            }
            if ($type === 'relation') {
                $entry['relation'] = ['to' => is_string($field['to'] ?? null) ? $field['to'] : '', 'multiple' => !empty($field['multiple'])];
            }
            $entry['filter'] = self::filterKind($type, $field, $optionMap !== null);
            $entry['list'] = array_key_exists($name, $listFields);
            $entry['sortable'] = in_array($type, self::SORTABLE_TYPES, true) && empty($field['multiple']);

            $described[] = $entry;
        }

        return $described;
    }

    /**
     * Which filter control a field supports: boolean, select, date, number, text, relation (a key picker, or the
     * field's options when it has them), or null for none.
     *
     * Only `filter: false` turns a field's filter off. Other `filter` values belong to existing field types (the
     * form plugin's `value` field reads `filter: date|raw` as a display format) and are left alone.
     *
     * @param array<string, mixed> $field
     */
    public static function filterKind(string $type, array $field, bool $hasOptions): ?string
    {
        if (($field['filter'] ?? null) === false) {
            return null;
        }

        if ($type === 'relation') {
            return 'relation';
        }
        if (in_array($type, self::NO_FILTER_TYPES, true)) {
            return null;
        }
        if (in_array($type, self::BOOLEAN_TYPES, true)) {
            return 'boolean';
        }
        if (in_array($type, self::SELECT_TYPES, true) && $hasOptions) {
            return 'select';
        }
        if (in_array($type, self::DATE_TYPES, true)) {
            return 'date';
        }
        if (in_array($type, self::NUMBER_TYPES, true)) {
            return 'number';
        }
        if (in_array($type, self::TEXT_TYPES, true)) {
            return 'text';
        }

        return null;
    }

    private static function humanize(string $name): string
    {
        return DirectoryLabels::humanize($name);
    }
}
