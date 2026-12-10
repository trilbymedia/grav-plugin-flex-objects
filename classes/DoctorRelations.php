<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\Storage\FileStorage;
use Grav\Framework\Flex\Storage\FolderStorage;
use Throwable;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * The doctor's relation checks (Flex Objects 2.0): relation fields, reverse names, `on_delete`, index fields and the
 * keys relation fields hold. Used by {@see Doctor}.
 */
trait DoctorRelations
{
    /** Keys every index entry has; a field of the same name can't be an index field. */
    private static array $indexKeys = ['key', 'storage_key', 'storage_timestamp', 'flex_key'];

    /** Field types whose values are structured, long or secret, so they don't belong in an index. */
    private static array $nonIndexTypes = ['list', 'array', 'elements', 'file', 'filepicker', 'pagemedia', 'media', 'editor', 'markdown', 'textarea', 'frontmatter', 'key-value', 'password', '2fa_secret', 'permissions'];

    /**
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkRelations(FlexDirectory $directory, Blueprint $blueprint, BlueprintSchema $schema): array
    {
        if (!method_exists($directory, 'getRelations')) {
            return [];
        }

        $type = $directory->getFlexType();
        /** @var Flex|null $flex */
        $flex = $this->grav['flex_objects'] ?? null;
        $relations = $directory->getRelations();
        $relationships = (array) $directory->getConfig('relationships', []);
        $items = [];

        [$nested, $indexed] = $this->walkFields((array) $blueprint->fields());
        foreach ($nested as $name) {
            $items[] = $this->error(
                "Relation field `{$name}` is inside a list or array field.",
                'Relations are read from the object itself: move the field out of the list, or keep the list items in their own directory with a relation back to this one.'
            );
        }

        // A site blueprint from the 1.x era that redefines the account groups field wins the merge: it keeps working,
        // without the relation.
        $groups = $type === 'user-accounts' ? $schema->get('groups') : null;
        if (is_array($groups) && ($groups['type'] ?? null) !== 'relation') {
            $items[] = $this->info(
                'The account `groups` field is redefined as `' . ($groups['type'] ?? 'text') . '`, so groups have no members panel and deleting a group leaves it on its members.',
                'Remove `groups` from user/blueprints/user/account.yaml to use the relation from core.'
            );
        }

        $clashes = [];
        foreach ($relations as $relation) {
            $field = $relation->field;
            $to = $relation->targetType;
            $target = $flex ? $flex->getDirectory($to) : null;
            if ($to === 'pages') {
                $items[] = $this->error("Relation field `{$field}` points at pages, which relations don't support.", 'Use a `pages` field to link pages.');
            } elseif (!$target || !$target->isEnabled()) {
                $items[] = $this->error("Relation field `{$field}` points at `{$to}`, which is not an enabled directory.", "Fix `to:`, or enable the `{$to}` directory in the Flex Objects settings.");
            }

            if (!empty($relationships[$relation->name]['inverse_clash'])) {
                $clashes[$to][] = "`{$field}`";
            }

            if ($type === 'user-accounts' && $relation->onDelete === 'cascade') {
                $items[] = $this->error(
                    "Relation field `{$field}` has `on_delete: cascade`: deleting a `{$to}` object would delete user accounts.",
                    'Use `nullify` or `restrict`.'
                );
            }

            $config = $schema->get($field);
            if ($relation->onDelete === 'nullify' && !$relation->multiple && !empty($config['validate']['required'])) {
                $items[] = $this->error(
                    "Relation field `{$field}` is required, so `on_delete: nullify` would leave objects that don't validate.",
                    'Use `restrict` or `cascade`, or make the field optional.'
                );
            }
        }
        foreach ($clashes as $to => $fields) {
            $items[] = $this->error(
                'Relation fields ' . implode(', ', $fields) . " all point at `{$to}` and would share the reverse name `{$type}`.",
                'Give each one its own `inverse:` name, or `inverse: false` to hide one.'
            );
        }

        // As a target: reverse names must be unique and differ from this directory's own relation fields.
        if ($flex) {
            $names = [];
            foreach ($flex->getRelationsTo($type) as $relation) {
                if ($relation->inverse !== null) {
                    $names[$relation->inverse][] = "`{$relation->sourceType}.{$relation->field}`";
                }
            }
            foreach ($names as $name => $fields) {
                if (count($fields) > 1) {
                    $items[] = $this->error(
                        "Reverse name `{$name}` of {$type} is claimed by " . implode(', ', $fields) . '.',
                        'Give each relation its own `inverse:` name.'
                    );
                } elseif (isset($relations[$name])) {
                    $items[] = $this->error(
                        "Reverse name `{$name}` ({$fields[0]}) is also a relation field of {$type}.",
                        "Set another `inverse:` name on {$fields[0]}."
                    );
                }
            }
        }

        $items = array_merge($items, $this->checkIndexFields($directory, $relations, $indexed));
        $items = array_merge($items, $this->checkRelationSorts($directory, $relations, $flex));

        if ($flex) {
            $items = array_merge($items, $this->checkDeleteCycles($flex, $type, $relations));
            $items = array_merge($items, $this->checkDanglingKeys($flex, $directory, $relations));

            $detail = $directory->getConfig('admin.list.detail');
            $pair = is_array($detail) && !empty($detail['enabled']) && is_array($detail['relation'] ?? null) ? $detail['relation'] : null;
            if ($pair && ($pair['local_key'] ?? null) === 'key' && is_string($pair['type'] ?? null) && is_string($pair['foreign_key'] ?? null)) {
                foreach ($flex->getRelationsTo($type) as $relation) {
                    if ($relation->sourceType === $pair['type'] && $relation->field === $pair['foreign_key'] && $relation->inverse !== null) {
                        $items[] = $this->info(
                            "`admin.list.detail` lists {$pair['type']} by `{$pair['foreign_key']}`, which is a relation field pointing here.",
                            "The relation's own panel (`{$relation->inverse}`) shows the same list; `admin.list.detail` can go."
                        );
                    }
                }
            }
        }

        return $items;
    }

    /**
     * A multiple relation holds a list of keys, which has no order of its own, so a list sorted by one is not sorted
     * at all: the directory's default order (`admin.list.options.order`) and the order of the rows a detail panel
     * lists (`admin.list.detail.relation.sort`, a field of the detail's directory) are then left out.
     *
     * @param array<string, FlexRelation> $relations
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkRelationSorts(FlexDirectory $directory, array $relations, ?Flex $flex): array
    {
        $items = [];
        $isMultiple = static fn (array $relations, mixed $field): bool => is_string($field) && isset($relations[$field]) && $relations[$field]->multiple;

        $order = $directory->getConfig('admin.list.options.order.by');
        if ($isMultiple($relations, $order)) {
            $items[] = $this->warning(
                "The default order is by `{$order}`, a relation that holds several keys, so the list keeps its storage order.",
                'Order by another field in `admin.list.options.order.by`, such as a title or a date.'
            );
        }

        $detail = $directory->getConfig('admin.list.detail');
        $relation = is_array($detail) && !empty($detail['enabled']) && is_array($detail['relation'] ?? null) ? $detail['relation'] : null;
        $sort = $relation['sort'] ?? null;
        $field = is_array($sort) ? ($sort['by'] ?? array_key_first($sort)) : null;
        $target = $flex && is_string($relation['type'] ?? null) ? $flex->getDirectory($relation['type']) : null;
        if ($target && method_exists($target, 'getRelations') && $isMultiple($target->getRelations(), $field)) {
            $items[] = $this->warning(
                "`admin.list.detail` sorts its {$relation['type']} rows by `{$field}`, a relation that holds several keys, so they keep their storage order.",
                'Sort the detail rows by another field in `admin.list.detail.relation.sort`.'
            );
        }

        return $items;
    }

    /**
     * Relation fields inside list or array fields, and the fields an index would hold (relation fields and
     * `index: true` fields) with their types.
     *
     * @param array<string, mixed> $fields
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function walkFields(array $fields, string $parent = '', bool $inList = false): array
    {
        $nested = [];
        $indexed = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field) || !is_string($key) || $key === '') {
                continue;
            }
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $name = $field['name'] ?? ($key[0] === '.' ? ltrim($parent . $key, '.') : $key);
            if ($type === 'relation' && $inList) {
                $nested[] = (string) $name;
            } elseif (!$inList && ($type === 'relation' || ($field['index'] ?? false) === true)) {
                $indexed[(string) $name] = $type;
            }
            if (is_array($field['fields'] ?? null)) {
                [$n, $i] = $this->walkFields($field['fields'], (string) $name, $inList || in_array($type, ['list', 'array'], true));
                $nested = array_merge($nested, $n);
                $indexed += $i;
            }
        }

        return [$nested, $indexed];
    }

    /**
     * @param array<string, FlexRelation> $relations
     * @param array<string, string> $indexed Index field names and their field types.
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkIndexFields(FlexDirectory $directory, array $relations, array $indexed): array
    {
        $items = [];
        foreach ($indexed as $name => $fieldType) {
            if (in_array($name, self::$indexKeys, true) || ($name === 'email' && $directory->getFlexType() === 'user-accounts')) {
                $items[] = $this->error("Index field `{$name}` has the name of a key every index entry has.", 'Rename the field.');
            } elseif (in_array($fieldType, self::$nonIndexTypes, true)) {
                $items[] = $this->warning(
                    "`index: true` on `{$name}`, a {$fieldType} field, which can't be indexed well.",
                    'Remove `index: true`: index fields are for short single values (text, number, select, date, toggle).'
                );
            }
        }

        if ($relations === [] && $indexed === []) {
            return $items;
        }

        $storage = $directory->getConfig('data.storage');
        $class = is_array($storage) ? ($storage['class'] ?? null) : null;
        $options = is_array($storage) && is_array($storage['options'] ?? null) ? $storage['options'] : [];
        $fileStorage = is_string($class) && (is_a($class, FolderStorage::class, true) || is_a($class, FileStorage::class, true));
        if ($fileStorage && ($options['indexed'] ?? null) === false) {
            $items[] = $this->warning(
                'The storage sets `indexed: false`, so filters, backlinks and delete checks on relation and index fields read every object.',
                'Remove `indexed: false` from config.data.storage.options.'
            );
        } elseif (self::indexFieldsOf($directory) === []) {
            $items[] = $this->warning(
                "This directory's storage can't keep index fields, so filters, backlinks and delete checks on relation and index fields read every object.",
                'Use file, folder or simple storage.'
            );
        }

        return $items;
    }

    /**
     * A cascade that comes back to the directory through other directories, and two directories restricting
     * each other's deletes.
     *
     * @param array<string, FlexRelation> $relations
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkDeleteCycles(Flex $flex, string $type, array $relations): array
    {
        $items = [];

        // Deleting a target deletes the sources of its cascade relations: follow those edges from here.
        $paths = [$type => [$type]];
        $queue = [$type];
        while ($queue) {
            $current = array_shift($queue);
            foreach ($flex->getRelationsTo($current) as $relation) {
                if ($relation->onDelete !== 'cascade' || $relation->sourceType === $current) {
                    continue;
                }
                $next = $relation->sourceType;
                if ($next === $type) {
                    $path = implode(' → ', [...$paths[$current], $type]);
                    $items[] = $this->warning("Deleting a {$type} object cascades back to {$type}: {$path}.", 'Make one relation of that loop `restrict` or `nullify`.');
                    break 2;
                }
                if (!isset($paths[$next])) {
                    $paths[$next] = [...$paths[$current], $next];
                    $queue[] = $next;
                }
            }
        }

        $restricted = [];
        foreach ($relations as $relation) {
            $other = $relation->targetType;
            if ($relation->onDelete !== 'restrict' || $other === $type || isset($restricted[$other])) {
                continue;
            }
            foreach ($flex->getRelationsTo($type) as $back) {
                if ($back->sourceType === $other && $back->onDelete === 'restrict') {
                    $restricted[$other] = true;
                    $items[] = $this->warning(
                        "{$type} and {$other} restrict each other's deletes (`{$relation->field}` and `{$other}.{$back->field}`).",
                        "Objects that point at each other can't be deleted until one side is cleared; make one of the two `nullify`."
                    );
                    break;
                }
            }
        }

        return $items;
    }

    /**
     * Keys relation fields hold that the target doesn't have, read from the indexes only.
     *
     * @param array<string, FlexRelation> $relations
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkDanglingKeys(Flex $flex, FlexDirectory $directory, array $relations): array
    {
        $items = [];
        // A storage that can't be built (checkStorage() says why) has no index to read.
        $indexFields = $relations !== [] ? (self::indexFieldsOf($directory) ?? []) : [];
        foreach ($relations as $relation) {
            $target = $flex->getDirectory($relation->targetType);
            if (!$target || !$target->isEnabled() || $relation->targetType === 'pages' || !in_array($relation->field, $indexFields, true)) {
                continue;
            }
            // Both indexes are read whole: a request leaves that to the `doctor` command when either side is a database.
            if ($this->quick && (self::usesDatabase($directory) || self::usesDatabase($target))) {
                continue;
            }
            try {
                $known = array_flip(array_map('strval', $target->getIndex()->getKeys()));
                $missing = [];
                foreach ($directory->getIndex()->getIndexMap($relation->field) as $value) {
                    foreach (FlexRelation::keysFromValue($value, $relation->multiple) as $key) {
                        if (!isset($known[$key])) {
                            $missing[$key] = $key;
                        }
                    }
                }
            } catch (Throwable $e) {
                continue;
            }
            if ($missing) {
                $first = implode(', ', array_slice(array_values($missing), 0, 5));
                $items[] = $this->warning(
                    sprintf('Relation field `%s` holds %d key(s) missing from %s: %s.', $relation->field, count($missing), $relation->targetType, $first),
                    'Fix or clear those values; the API and Admin2 show them as missing.'
                );
            }
        }

        return $items;
    }

    /**
     * The index fields of a directory, or null when its storage can't be built.
     *
     * @return list<string>|null
     */
    private static function indexFieldsOf(FlexDirectory $directory): ?array
    {
        try {
            return $directory->getIndexFields();
        } catch (Throwable $e) {
            return null;
        }
    }
}
