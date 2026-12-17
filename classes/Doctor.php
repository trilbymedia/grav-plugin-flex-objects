<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Common\Flex\Types\Generic\GenericObject;
use Grav\Common\Grav;
use Grav\Common\Utils;
use Grav\Common\Yaml;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexLabels;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Plugin\FlexObjects\Builder\BuilderModel;
use Grav\Plugin\FlexObjects\Builder\CandidateDirectory;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Throwable;
use function in_array;
use function is_a;
use function is_array;
use function is_string;

/**
 * Lints Flex directories: finds the mistakes that otherwise fail silently or with a vague error.
 *
 * Every finding is `['level' => 'error'|'warning'|'info', 'message' => string, 'hint' => string]`. Errors stop a
 * directory from working; warnings point at something that works but probably isn't what was meant; info notes
 * are normal on many sites (a single super admin, for one) and are not counted.
 */
class Doctor
{
    use DoctorRelations;
    use DoctorStorage;
    use DoctorTranslations;

    /** Properties every Flex object has without a form field. */
    /** Types with their own Admin2 screens. */
    private const DEDICATED_TYPES = ['pages', 'user-accounts', 'user-groups'];

    private const BUILT_IN_PROPERTIES = ['key', 'id', 'storage_key', 'timestamp', 'storage_timestamp', 'created_timestamp', 'updated_timestamp', 'published', 'flex_key'];

    /**
     * @param bool $quick For a request (the API's overview and metadata): leave out the checks that read every object
     *                    of a database directory. The `doctor` command runs them all.
     */
    public function __construct(private readonly Grav $grav, private readonly bool $quick = false)
    {
    }

    /**
     * Lint every directory the site uses: the blueprints listed in `plugins.flex-objects.directories` and any
     * directory registered by another plugin or theme.
     *
     * @return array<string, list<array{level: string, message: string, hint: string}>> Findings by flex type.
     */
    public function checkAll(): array
    {
        $results = [];
        $map = Flex::getLegacyBlueprintMap(false);
        foreach ((array) $this->grav['config']->get('plugins.flex-objects.directories', []) as $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }
            $url = $map[$url] ?? $url;
            $type = Utils::basename($url, '.yaml');
            $results[$type] = $this->checkBlueprintFile($url);
        }

        /** @var Flex|null $flex */
        $flex = $this->grav['flex_objects'] ?? null;
        foreach ($flex ? $flex->getDirectories() : [] as $type => $directory) {
            if ($directory instanceof FlexDirectory) {
                $results[$type] = $this->checkDirectory($directory);
            }
        }

        ksort($results);

        return $results;
    }

    /**
     * Lint a blueprint file on its own: it has to exist, be readable and parse as YAML.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    public function checkBlueprintFile(string $url): array
    {
        $path = $this->resolve($url);
        if ($path === null || !is_file($path)) {
            return [$this->error(
                "Blueprint file {$url} is missing.",
                'Restore the file, or remove it from plugins.flex-objects.directories.'
            )];
        }

        if (!is_readable($path)) {
            return [$this->error("Blueprint file {$url} can't be read.", 'Check the file permissions so the web server can read it.')];
        }

        try {
            $content = Yaml::parse((string) file_get_contents($path));
        } catch (Throwable $e) {
            return [$this->error("Blueprint {$url} has a YAML error: {$e->getMessage()}", 'Fix the YAML syntax; `bin/grav yamllinter` can point at the line.')];
        }

        // Grav's YAML reader turns a scalar document into a list, and an empty one into [].
        if (!is_array($content) || $content === [] || array_is_list($content)) {
            return [$this->error("Blueprint {$url} is empty or not a YAML map.", 'A Flex blueprint needs at least a `title` and `form.fields`.')];
        }

        return [];
    }

    /**
     * Lint a registered directory.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    public function checkDirectory(FlexDirectory $directory): array
    {
        $url = $directory->getBlueprintFile();
        // A builder candidate has no file yet: its blueprint is the array it was built from.
        $items = $directory instanceof CandidateDirectory ? [] : $this->checkBlueprintFile($url);
        if ($items !== []) {
            return $items;
        }

        try {
            $directory->getConfig();
            $blueprint = $directory->getBlueprint();
            $schema = $blueprint->schema();
        } catch (Throwable $e) {
            return [$this->error(
                "Directory {$directory->getFlexType()} fails to load: {$e->getMessage()}",
                $this->loadHint($e->getMessage())
            )];
        }

        $type = $directory->getFlexType();
        if (in_array($type, BuilderModel::RESERVED_TYPES, true)) {
            $items[] = $this->warning(
                "Type `{$type}` is a reserved name: the API and Admin2 use it in their own routes, so some of this directory's endpoints and screens can't be reached.",
                'Rename the blueprint file (and `user/config/flex/' . $type . '.yaml`, if there is one) to another type name, such as `my-' . $type . '`.'
            );
        }

        $items = array_merge($items, $this->checkStorage($directory));
        $items = array_merge($items, $this->checkDatabase($directory));
        $items = array_merge($items, $this->checkTrash($directory));
        $items = array_merge($items, $this->checkMigration($directory));
        $items = array_merge($items, $this->checkScale($directory));
        $items = array_merge($items, $this->checkRelations($directory, $blueprint, $schema));
        $items = array_merge($items, $this->checkLabels($directory, (array) $blueprint->fields()));
        $items = array_merge($items, $this->checkTranslations($directory, (array) $blueprint->fields()));

        // A custom object class can answer for properties no form field declares (a page's `menu` or `full_route`),
        // so only directories using the generic object class get their column and search names checked.
        if ($this->usesGenericObject($directory)) {
            $hasField = static function (string $name) use ($schema): bool {
                return in_array($name, self::BUILT_IN_PROPERTIES, true) || $schema->get($name) !== null;
            };

            foreach (array_keys((array) $directory->getConfig('admin.list.fields', [])) as $name) {
                if (!$hasField((string) $name)) {
                    $items[] = $this->warning(
                        "List column `{$name}` is not a field of the blueprint.",
                        'Rename the column to a field in form.fields, or add that field.'
                    );
                }
            }

            foreach ((array) $directory->getConfig('data.search.fields', []) as $name) {
                if (is_string($name) && !$hasField($name)) {
                    $items[] = $this->warning(
                        "Search field `{$name}` is not a field of the blueprint.",
                        'Rename it in data.search.fields, or mark the right field with `search: true`.'
                    );
                }
            }
        }

        if ($blueprint->get('config/admin/views/list') !== null) {
            $items[] = $this->warning(
                'The blueprint uses `admin.views.list`, the old spelling.',
                'Rename `config.admin.views.list` to `config.admin.list`.'
            );
        }

        // Accounts, groups and pages are managed through Admin2's own screens and `api.*` permissions; their
        // classic `admin.*` groups being unused is normal.
        $prefixes = array_map('strval', array_keys((array) $directory->getConfig('admin.permissions', [])));
        if ($prefixes !== [] && !in_array($directory->getFlexType(), self::DEDICATED_TYPES, true)) {
            $granted = array_filter($prefixes, fn (string $prefix): bool => $this->isGrantedToAnyGroup($prefix));
            if ($granted === []) {
                $names = '`' . implode('`, `', $prefixes) . '`';
                $items[] = $this->info(
                    "No user group is granted {$names}, so only super admins can use this directory.",
                    "Grant `{$prefixes[0]}.list` (and the other actions you need) to a group in Admin2."
                );
            }
        }

        return $items;
    }

    /**
     * Lint a blueprint that isn't written yet, given as the array its YAML parses to. The collection builder runs
     * this on what it is about to save; the core normaliser runs first, so its errors come back as findings too.
     *
     * @param array<string, mixed> $blueprint
     * @param string $file Where the blueprint would be written, for the messages.
     * @param array<string, mixed> $siteConfig The site's `user/config/flex/<type>.yaml` settings.
     * @return list<array{level: string, message: string, hint: string}>
     */
    public function checkBlueprintArray(string $type, array $blueprint, string $file, array $siteConfig = []): array
    {
        if ($blueprint === [] || array_is_list($blueprint)) {
            return [$this->error("Blueprint {$file} is empty or not a YAML map.", 'A Flex blueprint needs at least a `title` and `form.fields`.')];
        }

        return $this->checkDirectory(new CandidateDirectory($type, $file, $blueprint, $siteConfig));
    }

    /**
     * Label keys (`FLEX_<TYPE>.…`, Grav 2.2.47) that can't be told apart: two directory types that give the same
     * `FLEX_<TYPE>` (`a-b` and `a_b`), and option values of one field that give no key or the same one. Those options
     * keep their plain label; the two directories share one set of translations.
     *
     * @param array<string, mixed> $formFields
     * @return list<array{level: string, message: string, hint: string}>
     */
    public function checkLabels(FlexDirectory $directory, array $formFields): array
    {
        if (!DirectoryLabels::available()) {
            return [];
        }

        $items = [];
        $type = $directory->getFlexType();
        $typeKey = FlexLabels::typeKey($type);

        /** @var Flex|null $flex */
        $flex = $this->grav['flex_objects'] ?? null;
        foreach ($flex ? $flex->getDirectories() : [] as $other => $otherDirectory) {
            $other = (string) $other;
            if ($other !== $type && FlexLabels::typeKey($other) === $typeKey) {
                $items[] = $this->info(
                    "Directories `{$type}` and `{$other}` share the label keys `{$typeKey}.*`, so a translation of one also changes the other.",
                    'Rename one of the types if their titles and field labels need different translations.'
                );
            }
        }

        foreach (FlexDirectoryConfig::flattenFields($formFields) as $name => $field) {
            $options = DirectoryLabels::staticOptions($field['options'] ?? null);
            if ($options === null) {
                continue;
            }

            $byPart = [];
            $empty = [];
            foreach (array_keys($options) as $value) {
                $part = FlexLabels::optionPart($value);
                if ($part === null) {
                    $empty[] = (string) $value;
                } else {
                    $byPart[$part][] = (string) $value;
                }
            }

            if ($empty !== []) {
                $items[] = $this->info(
                    "Field `{$name}`: option " . $this->quoteList($empty) . ' gives no label key, so its label can\'t be translated.',
                    'Use option values with at least one letter or digit, or write the label as a language key.'
                );
            }
            foreach ($byPart as $part => $values) {
                if (count($values) > 1) {
                    $items[] = $this->info(
                        "Field `{$name}`: options " . $this->quoteList($values) . " give the same label key (`OPTIONS.{$part}`), so their labels can't be translated.",
                        'Give the options values that differ in more than punctuation, or write their labels as language keys.'
                    );
                }
            }
        }

        return $items;
    }

    /**
     * @param list<string> $values
     */
    private function quoteList(array $values): string
    {
        return implode(', ', array_map(static fn (string $value): string => '`' . $value . '`', $values));
    }

    private function usesGenericObject(FlexDirectory $directory): bool
    {
        $class = ltrim((string) $directory->getObjectClass(), '\\');

        return in_array($class, [GenericObject::class, \Grav\Framework\Flex\FlexObject::class], true);
    }

    /**
     * @param list<array{level: string}> $items
     * @return array{errors: int, warnings: int}
     */
    public static function counts(array $items): array
    {
        $counts = ['errors' => 0, 'warnings' => 0];
        foreach ($items as $item) {
            $level = $item['level'] ?? '';
            if ($level === 'error') {
                $counts['errors']++;
            } elseif ($level === 'warning') {
                $counts['warnings']++;
            }
        }

        return $counts;
    }

    /**
     * @return list<array{level: string, message: string, hint: string}>
     */
    private function checkStorage(FlexDirectory $directory): array
    {
        $storage = $directory->getConfig('data.storage');
        $class = is_array($storage) ? ($storage['class'] ?? null) : null;
        if (is_string($class) && $class !== '') {
            if (!class_exists($class)) {
                return [$this->error("Storage class {$class} does not exist.", 'Check the class name in config.data.storage.class, or leave it out to use SimpleStorage.')];
            }
            if (!is_a($class, FlexStorageInterface::class, true)) {
                return [$this->error("Storage class {$class} is not a FlexStorageInterface.", 'Use one of the Flex storage classes, such as SimpleStorage or FolderStorage.')];
            }
        }

        // A database has no folder: checkDatabase() looks at it.
        if (is_string($class) && is_a($class, DatabaseStorage::class, true)) {
            return [];
        }

        try {
            $path = $directory->getStorageFolder();
        } catch (Throwable $e) {
            return [$this->error("Storage of {$directory->getFlexType()} can't be opened: {$e->getMessage()}", 'Check config.data.storage.')];
        }

        if (!is_string($path) || $path === '') {
            return [];
        }

        $resolved = $this->resolve($path, true) ?? $path;
        $target = file_exists($resolved) ? $resolved : dirname($resolved);
        while (!file_exists($target) && $target !== dirname($target)) {
            $target = dirname($target);
        }

        if (!is_writable($target)) {
            return [$this->error("Storage {$path} is not writable.", 'Let the web server write to that folder, or change config.data.storage.')];
        }

        return [];
    }

    private function isGrantedToAnyGroup(string $prefix): bool
    {
        foreach ((array) $this->grav['config']->get('groups', []) as $group) {
            $access = is_array($group) ? ($group['access'] ?? null) : null;
            if (is_array($access) && $this->grants($access, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an access map grants the permission prefix itself, one of its actions, or a parent of it.
     *
     * @param array<string, mixed> $access
     */
    private function grants(array $access, string $prefix): bool
    {
        foreach ($this->flatten($access) as $key => $value) {
            if (!Utils::isPositive($value)) {
                continue;
            }
            if ($key === $prefix || str_starts_with($key, $prefix . '.') || str_starts_with($prefix, $key . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $access
     * @return array<string, mixed>
     */
    private function flatten(array $access, string $parent = ''): array
    {
        $flat = [];
        foreach ($access as $key => $value) {
            $name = $parent === '' ? (string) $key : $parent . '.' . $key;
            if (is_array($value)) {
                $flat += $this->flatten($value, $name);
            } else {
                $flat[$name] = $value;
            }
        }

        return $flat;
    }

    private function resolve(string $path, bool $create = false): ?string
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        if ($locator->isStream($path)) {
            $found = $locator->findResource($path, true, $create);

            return is_string($found) && $found !== '' ? $found : null;
        }

        return $path;
    }

    /**
     * @return array{level: string, message: string, hint: string}
     */
    private function error(string $message, string $hint): array
    {
        return ['level' => 'error', 'message' => $message, 'hint' => $hint];
    }

    /**
     * @return array{level: string, message: string, hint: string}
     */
    private function warning(string $message, string $hint): array
    {
        return ['level' => 'warning', 'message' => $message, 'hint' => $hint];
    }

    /**
     * @return array{level: string, message: string, hint: string}
     */
    private function info(string $message, string $hint): array
    {
        return ['level' => 'info', 'message' => $message, 'hint' => $hint];
    }
}
