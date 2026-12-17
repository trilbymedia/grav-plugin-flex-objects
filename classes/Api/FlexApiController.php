<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Common\Page\Media;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexIndex;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Controllers\HandlesMediaUploads;
use Grav\Plugin\Api\Controllers\TranslatesAdminLabels;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Flex;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class FlexApiController extends AbstractApiController
{
    use HandlesMediaUploads;
    use TranslatesAdminLabels;
    use ResolvesFlexLabels;
    use ServesRelations;
    use ChecksDeletes;
    use ServesTrash;
    use ServesTranslations;

    /**
     * Admin-config keys whose string values are user-facing labels and should
     * be translated against the signed-in user's admin language. Everything
     * else (Twig templates in `value`, formatters, field `type`, etc.) is left
     * untouched, matching how blueprint serialization only translates labels.
     */
    private const TRANSLATABLE_LABEL_KEYS = ['label', 'title', 'text', 'help', 'placeholder', 'description'];

    /**
     * Flex types with dedicated Admin Next pages. They can still expose
     * metadata to those pages, but they do not have the generic Flex edit route.
     */
    private const ADMIN_NEXT_DEDICATED_TYPES = ['pages', 'user-accounts', 'user-groups'];

    /**
     * User/group directories must NOT be written through the generic Flex route.
     * That route authorizes only against the directory blueprint permission
     * (e.g. admin.users.update) and skips the super-admin-target and per-field
     * (password/access/state/groups) guards the dedicated Users and Groups API
     * controllers enforce — so a delegated user-manager could otherwise reset a
     * super-admin's password or elevate an account to super (GHSA-pc8m-jxvh-vmrc).
     * Admin Next edits these types through their dedicated endpoints, not this
     * route, so refusing generic writes here changes no legitimate flow.
     */
    private const DEDICATED_WRITE_ONLY_TYPES = ['user-accounts', 'user-groups'];

    /**
     * Pages are not served by the generic Flex object routes at all. Those
     * routes authorize against the directory blueprint permission only
     * (`admin.pages.<action>`), so they skip what the Pages API applies to every
     * page: the `api.pages.*` permissions and the page's own `permissions`
     * frontmatter. Admin Next reads and writes pages through `/pages`, so
     * refusing them here changes no flow of its own. Directory metadata and the
     * blueprint stay available.
     */
    private const DEDICATED_ONLY_TYPES = ['pages'];

    /** Most keys a batch request may name. */
    private const BATCH_LIMIT = 500;

    /** Above this many keys a batch response names the list and the action in X-Invalidates, not every key. */
    private const BATCH_TAG_LIMIT = 20;

    /** Labels a multiple relation field gets per object; the keys after these are plain stubs. */
    private const RELATED_LABEL_LIMIT = 100;

    /** Relation names `include=` takes. */
    private const INCLUDE_NAME_LIMIT = 10;

    /** Objects `include=` adds per multiple relation field per object. */
    private const INCLUDE_OBJECT_LIMIT = 25;

    /** Objects a delete answer lists by key and label per relation; the rest are counted. */
    private const DELETE_ITEM_LIMIT = 10;

    /** Most other objects the deletes of one batch request may update or delete, all keys together. */
    private const BATCH_DELETE_WRITE_LIMIT = 500;

    /** A storage key used only to ask the storage where an object's files would go. */
    private const PROBE_KEY = '0123456789abcdef0123456789abcdef';

    /** @var array<string, array{access: FieldAccess, flat: array<string, array<string, mixed>>, resolved: callable}> */
    private array $fieldInfo = [];

    /**
     * Recursively translate language-key-looking label values within an admin
     * config subtree. {@see translateLabel()} is a no-op for anything that
     * isn't a translation key, so non-label strings pass through unchanged.
     *
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function translateConfigLabels(array $node): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->translateConfigLabels($value);
            } elseif (is_string($value) && in_array($key, self::TRANSLATABLE_LABEL_KEYS, true)) {
                $node[$key] = $this->translateLabel($value);
            }
        }

        return $node;
    }

    /**
     * Flatten a blueprint field's `options` into a translated value→label map
     * the frontend can use to render select/checkbox/radio list cells as their
     * configured labels instead of raw stored keys.
     *
     * Only static option arrays are handled. Dynamic options (`data-options@`
     * callables) and non-scalar shapes return null, so the frontend falls back
     * to showing the raw value rather than a wrong label.
     *
     * With the directory type and field name, plain option labels are looked up under their option keys
     * (`FLEX_<TYPE>.FIELDS.<FIELD>.OPTIONS.<OPTION>`) first.
     *
     * @param mixed $options
     * @param bool $translate Whether the labels are translated (not needed to tell whether options exist).
     * @return array<string, string>|null
     */
    private function normalizeOptionLabels($options, bool $translate = true, ?string $type = null, ?string $field = null): ?array
    {
        if (!is_array($options) || $options === []) {
            return null;
        }

        $map = [];
        foreach ($options as $value => $label) {
            // Reject grouped/nested option arrays — only flat maps are supported.
            if (is_array($label)) {
                return null;
            }
            $map[(string) $value] = (string) $label;
        }

        if (!$translate) {
            return $map;
        }
        if ($type !== null && $field !== null && $field !== '') {
            return $this->flexOptionLabels($type, $field, $map);
        }

        return array_map(fn (string $label): string => $this->translateLabel($label), $map);
    }

    /**
     * The admin language chain primed for this request ({@see primeAdminLanguages()}).
     *
     * @return string[]|null
     */
    protected function flexLabelLanguages(): ?array
    {
        return $this->adminLabelLanguages;
    }

    /**
     * GET /flex-objects/config
     *
     * Returns UI-relevant plugin configuration for admin-next. Never returns
     * secrets or backend-only data. The flex directories list is exposed
     * separately via GET /flex-objects so callers that just need config stay
     * lightweight.
     */
    public function config(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');

        $cfg = $this->config->get('plugins.flex-objects', []);

        return ApiResponse::create([
            'enabled'      => (bool) ($cfg['enabled'] ?? true),
            'built_in_css' => (bool) ($cfg['built_in_css'] ?? true),
            'admin_list'   => [
                'per_page' => (int) ($cfg['admin_list']['per_page'] ?? 15),
                'order'    => [
                    'by'  => (string) ($cfg['admin_list']['order']['by'] ?? 'updated_timestamp'),
                    'dir' => (string) ($cfg['admin_list']['order']['dir'] ?? 'desc'),
                ],
            ],
        ]);
    }

    /**
     * GET /flex-objects — List all enabled flex directories with their admin config.
     */
    public function directories(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');

        $flex = $this->getFlex();
        $user = $this->getUser($request);
        $result = [];
        $isSuper = $this->isSuperWithinScope($request);
        $include = array_map('trim', explode(',', (string) ($request->getQueryParams()['include'] ?? '')));

        // Resolve the signed-in user's admin language once so the directory
        // labels below come back localized instead of as raw PLUGIN_* keys
        // (matching how the blueprint endpoints translate their labels).
        $this->primeAdminLanguages($request);

        $enabledTypes = [];
        foreach ($flex->getDirectories() as $directory) {
            if (!$directory->isEnabled()) {
                continue;
            }
            $enabledTypes[$directory->getFlexType()] = true;

            if (in_array($directory->getFlexType(), self::ADMIN_NEXT_DEDICATED_TYPES, true)) {
                continue;
            }

            try {
                $config = $directory->getConfig('admin');
            } catch (\Throwable $e) {
                // A blueprint that fails to load: only super admins see it, with the doctor's findings.
                if ($isSuper) {
                    $result[] = $this->brokenDirectoryItem($directory, true);
                }
                continue;
            }
            if (empty($config) || !empty($config['disabled'])) {
                continue;
            }

            // Skip directories the user cannot list
            if (!$this->isDirectoryAuthorized($directory, 'list', $user, $request)) {
                continue;
            }

            $item = $this->serializeDirectoryMetadata($directory, $user, $request);
            $item += $this->directoryOverview($directory);
            $item['storage'] = $this->storageKind($directory);
            $item['enabled'] = true;
            $item['blueprint'] = $directory->getBlueprintFile();
            $item['can'] = $this->directoryCapabilities($directory, $user, $request);
            $item['export']['enabled'] = $item['can']['export'];
            $item['export']['formats'] = $item['can']['export'] ? ExportWriter::FORMATS : [];
            if ($isSuper) {
                $item['doctor'] = Doctor::counts($this->doctorItems($directory));
            }

            $result[] = $item;
        }

        // Blueprints dropped into blueprints://flex-objects that are not enabled yet, for whoever may enable them
        // (the same permission the plugin-config save route asks for).
        if (in_array('available', $include, true) && $this->mayWritePluginConfig($request)) {
            foreach ($this->availableBlueprints($enabledTypes) as $available) {
                $result[] = $available;
            }
        }

        // What this plugin version can do, so Admin2 shows only the UI that has a server behind it. The builder is
        // offered to super admins who may also save the plugin config.
        $features = ['relations', 'trash'];
        if ($isSuper && $this->mayWritePluginConfig($request)) {
            $features[] = 'builder';
            $builder = new \Grav\Plugin\FlexObjects\Builder\BlueprintBuilder(new \Grav\Plugin\FlexObjects\Builder\BuilderSite($this->grav));
            foreach ($result as $i => $item) {
                $result[$i]['builder'] = $builder->status((string) $item['type']);
            }
        }
        $features[] = 'database';

        return ApiResponse::create($result, 200, [], ['features' => $features]);
    }

    /**
     * Stand-in for a directory whose blueprint fails to load, so a super admin can see what is wrong instead of
     * the directory silently missing. Every capability is off.
     *
     * @return array<string, mixed>
     */
    private function brokenDirectoryItem(FlexDirectory $directory, bool $counts): array
    {
        $doctor = $this->doctorItems($directory);
        $type = $directory->getFlexType();

        return [
            'type'          => $type,
            'title'         => $type,
            'description'   => '',
            'icon'          => 'fa-triangle-exclamation',
            'list'          => ['fields' => (object) []],
            'edit'          => (object) [],
            'search'        => (object) [],
            'field_types'   => (object) [],
            'field_options' => (object) [],
            'export'        => ['enabled' => false, 'formats' => []],
            'count'         => null,
            'updated'       => null,
            'enabled'       => true,
            'blueprint'     => $directory->getBlueprintFile(),
            'can'           => array_fill_keys(['list', 'read', 'create', 'update', 'delete', 'export'], false),
            'doctor'        => $counts ? Doctor::counts($doctor) : $doctor,
        ];
    }

    /**
     * Object count and last change of a directory, read from its index (no object is loaded).
     *
     * @return array{count: int|null, updated: int|null}
     */
    private function directoryOverview(FlexDirectory $directory): array
    {
        $count = null;
        $updated = null;
        try {
            // The index, like /count (one COUNT(*) for a database directory): no object is loaded and the site's
            // publish filter does not apply.
            ['count' => $count, 'updated' => $updated] = \Grav\Plugin\FlexObjects\Storage\DirectoryStats::of($directory);
        } catch (\Throwable $e) {
            // Non-critical: a broken storage is reported by the doctor.
        }

        return ['count' => $count, 'updated' => $updated];
    }

    /**
     * What the current user may do with a directory through the generic Flex routes.
     *
     * @param mixed $user
     * @return array{list: bool, read: bool, create: bool, update: bool, delete: bool, export: bool}
     */
    private function directoryCapabilities(FlexDirectory $directory, $user, ServerRequestInterface $request): array
    {
        $type = $directory->getFlexType();
        $routed = !in_array($type, self::DEDICATED_ONLY_TYPES, true);
        $writable = $routed && !in_array($type, self::DEDICATED_WRITE_ONLY_TYPES, true);

        $can = [];
        foreach (['list', 'read', 'create', 'update', 'delete'] as $action) {
            $allowed = in_array($action, ['list', 'read'], true) ? $routed : $writable;
            $can[$action] = $allowed && $this->hasFlexPermission($request, $directory, $action);
        }
        $can['export'] = $can['read'] && $this->isExportEnabled($directory);

        return $can;
    }

    private function isExportEnabled(FlexDirectory $directory): bool
    {
        return !empty(($directory->getConfig('admin.export') ?? [])['enabled']);
    }

    /**
     * Doctor findings for a directory; the doctor never throws.
     *
     * @return list<array{level: string, message: string, hint: string}>
     */
    /**
     * `database` when the directory keeps its objects in the flex-objects database, else `files`. Read from the
     * config, so no storage is opened.
     */
    private function storageKind(FlexDirectory $directory): string
    {
        try {
            return \Grav\Plugin\FlexObjects\Migration\MigrationTargets::isDatabase($directory->getConfig('data.storage')) ? 'database' : 'files';
        } catch (\Throwable $e) {
            return 'files';
        }
    }

    /**
     * The engine of the flex-objects database (`sqlite`, `mysql`, `pgsql`), or null when the service is missing.
     */
    private function databaseEngine(): ?string
    {
        try {
            $db = $this->grav['flex_db'] ?? null;

            return $db instanceof \Grav\Plugin\FlexObjects\Database\FlexDb ? $db->engine() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function doctorItems(FlexDirectory $directory): array
    {
        try {
            return (new Doctor($this->grav, quick: true))->checkDirectory($directory);
        } catch (\Throwable $e) {
            return [['level' => 'error', 'message' => $e->getMessage(), 'hint' => '']];
        }
    }

    /**
     * Whether the caller may save the flex-objects plugin config, which is how Admin2 enables a directory.
     */
    private function mayWritePluginConfig(ServerRequestInterface $request): bool
    {
        try {
            $this->requirePermission($request, 'api.config.write');

            return true;
        } catch (\Grav\Plugin\Api\Exceptions\ApiException $e) {
            return false;
        }
    }

    /**
     * Blueprints in blueprints://flex-objects that are not enabled, as `{type, title, description, icon, blueprint,
     * enabled: false}`. The dedicated types (pages, accounts, groups) have their own Admin2 screens and are left out.
     *
     * @param array<string, bool> $enabledTypes
     * @return list<array<string, mixed>>
     */
    private function availableBlueprints(array $enabledTypes): array
    {
        $items = [];
        foreach ($this->getFlex()->getBlueprints() as $directory) {
            $type = $directory->getFlexType();
            if (isset($enabledTypes[$type]) || in_array($type, self::ADMIN_NEXT_DEDICATED_TYPES, true)) {
                continue;
            }

            try {
                $title = $this->flexDirectoryTitle($directory);
                $description = $this->flexDirectoryDescription($directory);
                $icon = $directory->getConfig('admin.menu.list.icon') ?? 'fa-list';
            } catch (\Throwable $e) {
                $title = $type;
                $description = '';
                $icon = 'fa-list';
            }

            $items[] = [
                'type'        => $type,
                'title'       => $title,
                'description' => $description,
                'icon'        => is_string($icon) ? $icon : 'fa-list',
                'blueprint'   => $directory->getBlueprintFile(),
                'enabled'     => false,
            ];
        }

        return $items;
    }

    /**
     * GET /flex-objects/{type}/count: the number of objects, read from the directory index. Admin2 uses it as the
     * sidebar item's `badgeEndpoint`, so the count refreshes without reloading the sidebar.
     */
    public function count(ServerRequestInterface $request): ResponseInterface
    {
        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $this->requireFlexPermission($request, $directory, 'list');

        try {
            $count = \Grav\Plugin\FlexObjects\Storage\DirectoryStats::count($directory);
        } catch (\Throwable $e) {
            $count = 0;
        }

        return ApiResponse::create(['count' => $count]);
    }

    /**
     * GET /flex-objects/{type}/metadata — Get one directory's Admin Next metadata.
     *
     * Unlike GET /flex-objects this endpoint also serves built-in directories
     * such as user-accounts, so dedicated Admin Next pages can opt into the
     * Flex list/detail configuration without exposing duplicate Flex sidebar
     * entries.
     */
    public function metadata(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');

        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $user = $this->getUser($request);

        try {
            $directory->getConfig();
        } catch (\Throwable $e) {
            if (!$this->isSuperWithinScope($request)) {
                throw new NotFoundException("Flex directory '{$directory->getFlexType()}' could not be loaded.");
            }

            $broken = $this->brokenDirectoryItem($directory, false);
            $broken['fields'] = [];
            $broken['media'] = ['per_object' => false];

            return ApiResponse::create($broken);
        }

        if (!$this->isDirectoryAuthorized($directory, 'list', $user, $request)) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException('Missing required permission to list this Flex directory.');
        }

        $this->primeAdminLanguages($request);

        $data = $this->serializeDirectoryMetadata($directory, $user, $request);
        $data['fields'] = $this->describeFields($directory, $request);
        $data['can'] = $this->directoryCapabilities($directory, $user, $request);
        $data['export']['enabled'] = $data['can']['export'];
        $data['export']['formats'] = $data['can']['export'] ? ExportWriter::FORMATS : [];
        $data['media'] = ['per_object' => $this->supportsObjectMedia($directory)];
        $data['relations'] = $this->relationsMetadata($directory, $request);
        $data['trash'] = $this->trashMetadata($directory, $request);
        $data['storage'] = ['type' => $this->storageKind($directory)];
        if ($data['storage']['type'] === 'database' && $this->isSuperWithinScope($request)) {
            $engine = $this->databaseEngine();
            if ($engine !== null) {
                $data['storage']['engine'] = $engine;
            }
        }
        $data['doctor'] = $this->isSuperWithinScope($request) ? $this->doctorItems($directory) : [];
        // Translatable content: the language of the base data and the translatable fields.
        $translate = $this->translateMetadata($directory, $this->fieldInfo($directory, $request)['access']);
        if ($translate !== null) {
            $data['translate'] = $translate;
        }

        return ApiResponse::create($data);
    }

    /**
     * Every data field of the directory, flattened in form order, for the Admin2 filter bar and column chooser.
     * Secret fields and the ones `security@` takes away from the current user are listed without a filter.
     *
     * Without `read` only the list columns keep a filter, since those are all a list-only caller can filter or sort by.
     *
     * @return list<array<string, mixed>>
     */
    private function describeFields(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $info = $this->fieldInfo($directory, $request);
        if ($info['flat'] === []) {
            return [];
        }
        $mayRead = $this->hasFlexPermission($request, $directory, 'read');
        $indexFields = method_exists($directory, 'getIndexFields') ? $directory->getIndexFields() : [];
        $type = $directory->getFlexType();

        // `selectable`: whether `fields=` would return the field as a column for this caller, the answer the column
        // chooser needs (it does not follow `filter`, which `filter: false` turns off). `index`: the value is kept in
        // the directory index, so filters and sorting on it load no objects.
        return array_map(static function (array $entry) use ($info, $mayRead, $indexFields): array {
            $entry = $info['access']->restrictEntry($entry, $mayRead);
            $entry['selectable'] = $info['access']->canSelect((string) ($entry['name'] ?? ''), $mayRead);
            if (in_array((string) ($entry['name'] ?? ''), $indexFields, true)) {
                $entry['index'] = true;
            }

            return $entry;
        }, DirectoryFields::describe(
            $info['flat'],
            $info['resolved'],
            (array) ($directory->getConfig('admin.list.fields') ?? []),
            fn (string $label, string $name = ''): string => $this->flexFieldLabel($type, $name, 'LABEL', $label),
            fn ($options, string $name = ''): ?array => $this->normalizeOptionLabels($options, true, $type, $name),
        ));
    }

    /**
     * The blueprint of the directory with its dynamic fields resolved: `data-options@` gets its options, as it does
     * for an object's own blueprint. The directory hands out an uninitialised one.
     */
    private function initializeBlueprint(\Grav\Common\Data\Blueprint $blueprint, FlexDirectory $directory): \Grav\Common\Data\Blueprint
    {
        $blueprint->setScope('object');
        $blueprint->setObject($directory->createObject([], ''));
        $blueprint->init();

        return $blueprint;
    }

    /**
     * What the list endpoints may do with the directory's fields: one {@see FieldAccess} for the directory and the
     * caller, used for filters, sort, search, `fields=`, list columns, the list without columns, export and the
     * metadata. Worked out once per request and directory, without translating anything. Which fields are blocked
     * comes from the blueprint's fields as declared and the caller's `security@` checks; the filter kinds come from
     * the initialised blueprint. The built-in account and group directories are held to their list columns.
     *
     * @return array{access: FieldAccess, flat: array<string, array<string, mixed>>, resolved: callable(string): ?array<string, mixed>}
     */
    private function fieldInfo(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $type = $directory->getFlexType();
        if (isset($this->fieldInfo[$type])) {
            return $this->fieldInfo[$type];
        }

        $listColumns = array_map('strval', array_keys((array) ($directory->getConfig('admin.list.fields') ?? [])));

        $declared = null;
        try {
            $blueprint = $directory->getBlueprint();
            $declared = $blueprint->fields();
            $blueprint = $this->initializeBlueprint($blueprint, $directory);
            $schema = $blueprint->schema();
            $fields = $blueprint->fields();
            $flat = DirectoryFields::flatten($fields);
            $resolved = static function (string $name) use ($schema): ?array {
                $item = $schema->get($name);

                return is_array($item) ? $item : null;
            };
            $described = DirectoryFields::describe(
                $flat,
                $resolved,
                (array) ($directory->getConfig('admin.list.fields') ?? []),
                static fn (string $label): string => $label,
                fn ($options): ?array => $this->normalizeOptionLabels($options, false),
            );
            $access = FieldAccess::fromFields($declared, $described, $listColumns, $this->detailForeignKeys($directory, $request), $this->securityCheck($request));
        } catch (\Throwable $e) {
            // Broken blueprint, or one that can't be initialised: fail closed.
            $access = FieldAccess::failed($listColumns, is_array($declared) ? $declared : null);
            $flat = [];
            $resolved = static fn (string $name): ?array => null;
        }
        if (in_array($type, self::DEDICATED_WRITE_ONLY_TYPES, true)) {
            // Relation fields stay usable as filters there (a group's members), each still behind its own rules.
            $access = $access->onlyListColumns(array_keys($this->relationFields($directory)));
        }

        return $this->fieldInfo[$type] = ['access' => $access, 'flat' => $flat, 'resolved' => $resolved];
    }

    /**
     * The check a `security@` / `@security` rule on a field runs for this request: the rule's actions are read the way
     * core reads them (a list of actions all pass, `or:` / `and:` groups as written), and each one has to be granted
     * to the account (or one of its groups) the same way the API checks every other permission, so an API key is
     * checked against its own account. A scoped API key also has to carry each action in its scopes.
     *
     * @return callable(mixed): bool
     */
    private function securityCheck(ServerRequestInterface $request): callable
    {
        $user = $this->getUser($request);
        // A super admin passes `admin.super` / `api.super` rules, as requireSuper() lets it through the dedicated
        // controllers that gate the same fields (an account's groups); other actions need the account's own grant.
        $allows = fn (string $action): bool => $this->scopeAllows($request, $action)
            && ($this->hasPermission($user, $action) || (in_array($action, ['admin.super', 'api.super'], true) && $this->isSuperAdmin($user)));

        $resolve = static function (array $actions, string $op) use (&$resolve, $allows): bool {
            $count = $left = count($actions);
            foreach ($actions as $key => $action) {
                if (!is_int($key)) {
                    $left -= (int) $resolve((array) $action, (string) $key);
                } elseif (is_string($action) && $allows($action)) {
                    $left--;
                }
            }

            return $op === 'and' ? $left === 0 : $count !== $left;
        };

        return static fn ($rule): bool => $resolve((array) $rule, 'and');
    }

    /**
     * The fields of the directory that another enabled directory's `admin.list.detail` matches its rows by
     * (`relation.foreign_key` of a detail whose `relation.type` is this directory). Admin2 loads the rows of a detail
     * with an exact filter on one of them, so it has to work for a caller who may list, whatever the field's filter.
     * Only directories the caller may list count, and not one switched off in the admin.
     *
     * @return list<string>
     */
    private function detailForeignKeys(FlexDirectory $directory, ServerRequestInterface $request): array
    {
        $type = $directory->getFlexType();
        $user = $this->getUser($request);
        $keys = [];
        foreach ($this->getFlex()->getDirectories() as $other) {
            try {
                if (!$other->isEnabled() || !empty($other->getConfig('admin.disabled'))) {
                    continue;
                }
                $detail = $other->getConfig('admin.list.detail');
                if (!is_array($detail) || empty($detail['enabled']) || !is_array($detail['relation'] ?? null)
                    || ($detail['relation']['type'] ?? null) !== $type
                    || !$this->isDirectoryAuthorized($other, 'list', $user, $request)) {
                    continue;
                }
            } catch (\Throwable $e) {
                // Broken blueprint: reported by the doctor, it names no relation.
                continue;
            }
            $foreignKey = $detail['relation']['foreign_key'] ?? null;
            if (is_string($foreignKey) && $foreignKey !== '') {
                $keys[] = $foreignKey;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Whether objects of the directory get their own media folder (folder or file storage, not a single file).
     */
    private function supportsObjectMedia(FlexDirectory $directory): bool
    {
        try {
            return $directory->getMediaFolder(self::PROBE_KEY) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * GET /flex-objects/blueprints — List every available flex directory blueprint.
     *
     * Powers the `directories` field on the flex-objects plugin settings page:
     * one toggle per available blueprint, value is the array of enabled
     * blueprint URLs. Includes hidden + currently-disabled blueprints because
     * they're the things the admin is choosing to enable. The legacy URL
     * (pre-rc.4 alias) is included so the field can match saved values that
     * still reference the old form.
     */
    public function blueprints(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');
        $this->primeAdminLanguages($request);

        $flex = $this->getFlex();
        $newToOld = Flex::getLegacyBlueprintMap(false); // [newUrl => oldUrl]

        $items = [];
        foreach ($flex->getBlueprints() as $directory) {
            $url = $directory->getBlueprintFile();
            // A blueprint that fails to load is still listed (so it can be found and disabled), under its type.
            try {
                $title = $this->flexDirectoryTitle($directory);
                $description = $this->flexDirectoryDescription($directory);
            } catch (\Throwable $e) {
                $title = $directory->getFlexType();
                $description = '';
            }
            $items[] = [
                'url'         => $url,
                'legacy_url'  => $newToOld[$url] ?? null,
                'type'        => $directory->getFlexType(),
                'title'       => $title,
                'description' => $description,
            ];
        }

        return ApiResponse::create($items);
    }

    /**
     * GET /flex-objects/{type} — List objects with pagination, search, sort.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->requireFlexPermission($request, $directory, 'list');

        return $this->listResponse($directory, $request);
    }

    /**
     * A page of a directory's list for the caller, as GET /flex-objects/{type} returns it. `$scope` narrows the list
     * before the request's own parameters apply (see {@see viewCollection()}); the related list uses it.
     *
     * @param array{keys?: list<string>, filter?: array<string, string>, keep_order?: bool} $scope
     * @param array<string, mixed> $extraMeta
     */
    private function listResponse(FlexDirectory $directory, ServerRequestInterface $request, array $scope = [], array $extraMeta = [], ?string $path = null): ResponseInterface
    {
        $type = $directory->getFlexType();

        // Per-directory list defaults (admin.list.options). Explicit client
        // query params always win; these only fill the gaps so non-Admin2 API
        // consumers get the same initial page size and ordering Admin2 shows.
        $listOptions = $directory->getConfig('admin.list.options') ?? [];

        $defaultPerPage = isset($listOptions['per_page']) ? (int) $listOptions['per_page'] : null;
        $pagination = $this->getPagination($request, $defaultPerPage);

        $mayRead = $this->hasFlexPermission($request, $directory, 'read');
        $access = $this->fieldInfo($directory, $request)['access'];
        $this->contentLanguage($directory, $request);
        $translated = $this->translateConfig($directory) !== null;
        $total = null;
        $collection = $this->viewCollection($directory, $request->getQueryParams(), $access, $mayRead, $scope, $pagination, $total);

        if ($total === null) {
            $total = $collection->count();
            // Slice for pagination
            $objects = $collection->slice($pagination['offset'], $pagination['limit']);
        } else {
            // The storage answered with the page itself and the number of matches.
            $objects = $collection->slice(0, null);
        }

        // Columns: the configured list fields, or the ones the client chose with `fields=a,b,c`.
        $columns = $this->requestedListColumns($directory, $request->getQueryParams(), $request)
            ?? (array) ($directory->getConfig('admin.list.fields') ?? []);
        $listFields = array_keys($columns);
        $detail = $this->normalizeDetailConfig($directory, $directory->getConfig('admin.list.detail'), $this->getUser($request), $request);
        $mediaColumns = $this->listMediaColumns($directory, $columns);

        // Relation columns get their stubs, a list without columns (only for `read`) every relation field.
        $relationFields = $this->visibleRelationFields($directory, $access, $listFields !== [] ? array_map('strval', $listFields) : ($mayRead && !$access->hasFailed() ? null : []));
        $related = $this->relationData($directory, $objects, $relationFields, $request, $this->includeNames($request, $relationFields));

        $data = [];
        foreach ($objects as $object) {
            $row = $this->serializeForList($object, $listFields, $detail, $mediaColumns, $access, $mayRead);
            if ($translated) {
                // The status of each language, for this page's rows only.
                $row['__meta'] = $this->translationMeta($directory, $object, $access) + (is_array($row['__meta'] ?? null) ? $row['__meta'] : []);
            }
            $data[] = array_merge($row, $related[(string) $object->getKey()] ?? []);
        }

        return ApiResponse::paginated(
            data: $data,
            total: $total,
            page: $pagination['page'],
            perPage: $pagination['per_page'],
            baseUrl: $this->getApiBaseUrl() . '/flex-objects/' . ($path ?? $type),
            extraMeta: $extraMeta,
        );
    }

    /**
     * List columns chosen by the client with `fields=a,b,c` (dotted names for nested data), or null when the request
     * names none or none of its names can be used. A column must be one of the directory's configured list columns
     * or a data field the filter bar can use (never a password, 2FA or media field, or one `security@` hides from
     * the caller); anything outside the configured list columns also takes `read`, which `list` does not include
     * (GHSA-3v3h). Names that fail are dropped without an error. The built-in account and group directories always
     * use their configured columns.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null Column name => its `admin.list.fields` entry (null when not configured).
     */
    private function requestedListColumns(FlexDirectory $directory, array $query, ServerRequestInterface $request): ?array
    {
        $raw = $query['fields'] ?? null;
        if (is_array($raw)) {
            $raw = implode(',', array_filter($raw, 'is_string'));
        }
        if (!is_string($raw) || trim($raw) === '' || in_array($directory->getFlexType(), self::DEDICATED_WRITE_ONLY_TYPES, true)) {
            return null;
        }

        $configured = (array) ($directory->getConfig('admin.list.fields') ?? []);
        $access = $this->fieldInfo($directory, $request)['access'];
        $mayRead = $this->hasFlexPermission($request, $directory, 'read');

        $columns = [];
        foreach (explode(',', $raw) as $name) {
            $name = trim($name);
            if ($name === '' || array_key_exists($name, $columns) || in_array($name, ['storage_key', 'storage_timestamp', '__meta', '__META'], true)) {
                continue;
            }
            if ($access->canSelect($name, $mayRead)) {
                $columns[$name] = $configured[$name] ?? null;
            }
        }

        // Nothing usable: the configured columns, never every stored field.
        return $columns ?: null;
    }

    /**
     * The collection a list view shows: `keys`, `filters[...]`, `search`, `sort` and `order` applied the same way
     * for the list and the export, with the directory's default ordering when the request names none.
     *
     * Filters on index fields run on the index entries first (no object is loaded), then the other filters and the
     * search on what is left. A sort by an index field also reads the index while nothing else has loaded the
     * objects, so a list with index-backed filters and sort loads only the page it returns.
     *
     * `$scope` comes from the server, never the query: `keys` replaces the request's keys (an empty list is an empty
     * list), `filter` adds exact matches the request can not override, and `keep_order` keeps the order of the keys
     * unless the request sorts.
     *
     * A directory whose storage answers queries itself (database storage) gets the whole view as one query built
     * from the filters, search fields and sort checked here, nothing else ({@see pushDown()}); with `$page` it
     * returns that page only and sets `$total` to the number of matches. When the storage can't answer every part,
     * the parts it can answer narrow the keys first and the rest runs here, with the same result.
     *
     * @param array<string, mixed> $query
     * @param bool $mayRead The caller has `read`; without it filters and sort are limited to the list columns.
     * @param array{keys?: list<string>, filter?: array<string, string>, keep_order?: bool} $scope
     * @param array{offset: int, limit: int}|null $page
     * @param int|null $total set when the result is already the page
     */
    private function viewCollection(FlexDirectory $directory, array $query, FieldAccess $access, bool $mayRead, array $scope = [], ?array $page = null, ?int &$total = null): FlexCollectionInterface
    {
        $listOptions = $directory->getConfig('admin.list.options') ?? [];

        $search = $query['search'] ?? null;

        // The sort field is checked against the fields the caller may use; anything else (a secret, an expression
        // such as `length(hashed_password)`, an unknown name) falls back to the directory's default order, unless
        // that one is blocked for the caller as well.
        $sortField = $query['sort'] ?? null;
        if (!is_string($sortField) || $sortField === '' || !$access->canSort($sortField, $mayRead)) {
            $sortField = null;
        }
        // A multiple relation holds a list of keys, which has no order of its own.
        if ($sortField !== null && ($this->relationFields($directory)[$sortField] ?? null)?->multiple) {
            $sortField = null;
        }
        $sortOrder = strtolower(is_string($query['order'] ?? null) ? $query['order'] : '');
        $keepOrder = !empty($scope['keep_order']) && $sortField === null;
        if ($sortField === null && !$keepOrder && !empty($listOptions['order']['by']) && !$access->isBlocked((string) $listOptions['order']['by'])) {
            $sortField = (string) $listOptions['order']['by'];
            $sortOrder = $sortOrder !== '' ? $sortOrder : strtolower((string) ($listOptions['order']['dir'] ?? 'asc'));
            // A multiple relation as the default order has no order of its own either.
            if (($this->relationFields($directory)[$sortField] ?? null)?->multiple) {
                $sortField = null;
            }
        }
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'asc';
        }
        // A data field is sorted by value whether the request or the directory's default names it, so the default
        // order and a click on the same column agree; the storage properties sort as the collection does.
        $byValue = $sortField !== null && !in_array($sortField, FieldAccess::SORT_PROPERTIES, true);

        $keys = array_key_exists('keys', $scope) ? $scope['keys'] : $this->parseKeys($query['keys'] ?? null);

        $filters = $this->knownFilters($access, ListFilters::parse($query['filters'] ?? []), $mayRead);
        foreach ($scope['filter'] ?? [] as $field => $value) {
            $filters[$field] = ['eq' => $value];
        }

        $properties = is_string($search) && $search !== '' ? $this->searchProperties($directory, $access, $mayRead) : [];

        // `untranslated=xx`: objects whose translation into xx isn't complete. Every object is complete in the
        // source language, so nothing matches there.
        $untranslated = null;
        // The status counts the translatable fields the caller may read (null: all of them, as the database keeps it).
        $statusFields = null;
        $translate = $this->translateConfig($directory);
        $readable = $translate !== null ? $this->translatablePaths($directory, $access) : [];
        // A caller who may read no translatable field has nothing to translate: `untranslated` is ignored, as `lang` is.
        if ($translate !== null && $readable !== []) {
            $untranslated = $this->requestedLanguage($translate, $query['untranslated'] ?? null, 'untranslated');
            if ($untranslated !== null && $untranslated === $translate->getSource()) {
                $untranslated = null;
                $keys = [];
            }
            if (count($readable) < count($translate->getFields())) {
                $statusFields = $readable;
            }
        }

        // The database's list of complete translations counts every field: a caller who may not read some of them
        // gets `untranslated` from the objects themselves.
        if ($this->hasQueryableStorage($directory) && ($untranslated === null || $statusFields === null)) {
            $orderBy = $sortField !== null ? [$sortField => $sortOrder] : [];
            $pushFilters = $filters;
            if ($untranslated !== null) {
                $pushFilters[self::COMPLETE_FIELD] = ['not_in' => [$untranslated]];
            }
            $pushed = $this->pushDown($directory, $pushFilters, is_string($search) ? $search : null, $properties, $orderBy, $keys, $page);
            if ($pushed['index'] !== null) {
                if ($page !== null) {
                    $total = $pushed['index']->getQueryTotal();
                }

                return $pushed['index'];
            }
            // Narrowed by the conditions the storage could answer: the rest runs on those keys only.
            if ($pushed['keys'] !== null) {
                $keys = $pushed['keys'];
                $filters = $pushed['filters'];
                if (!isset($filters[self::COMPLETE_FIELD])) {
                    // The storage answered the language condition.
                    $untranslated = null;
                }
                unset($filters[self::COMPLETE_FIELD]);
            }
        }

        $collection = $keys !== null ? $directory->getCollection($keys) : $directory->getCollection();

        $indexed = $this->indexedFields($directory, $collection);
        $byIndex = array_intersect_key($filters, array_flip($indexed));
        if ($byIndex) {
            $collection = $this->filterIndex($collection, $byIndex, $access);
            $filters = array_diff_key($filters, $byIndex);
        }
        if ($filters) {
            $collection = $this->applyFilters($collection, $filters, $access, $this->relationFields($directory));
        }
        if ($untranslated !== null) {
            $collection = $collection->filter(static fn (FlexObjectInterface $object): bool => !method_exists($object, 'getTranslationStatus')
                || ($object->getTranslationStatus($statusFields)[$untranslated] ?? null) !== 'complete');
        }

        // Search the directory's search fields the caller may read; with none of those left there is no search.
        if (is_string($search) && $search !== '' && $properties !== []) {
            $collection = $collection->search($search, $properties);
        }

        // A field the caller chose is sorted by the value filters see, an array counting as empty; the directory's
        // own order and the storage properties sort as the collection does.
        if ($byValue) {
            $collection = $this->sortByValue($collection, (string) $sortField, $sortOrder, $collection instanceof FlexIndex && in_array($sortField, $indexed, true), $this->relationFields($directory)[(string) $sortField] ?? null);
        } elseif (is_string($sortField) && $sortField !== '') {
            // The storage properties are read from the index: loaded objects don't give `storage_timestamp` to the
            // collection's sort, which then left a filtered list in key order.
            if (!$collection instanceof FlexIndex && method_exists($collection, 'getIndex')) {
                $index = $collection->getIndex();
                $collection = $index instanceof FlexIndex ? $index : $collection;
            }
            $collection = $collection->sort([$sortField => $sortOrder]);
        }

        return $collection;
    }

    /**
     * Whether the directory's storage answers queries itself. Asked of the configured class, so a file directory
     * never builds anything here.
     */
    private function hasQueryableStorage(FlexDirectory $directory): bool
    {
        if (!method_exists($directory, 'queryIndex')) {
            return false;
        }
        $class = $directory->getConfig('data.storage.class');

        return is_string($class) && is_a($class, FlexQueryableStorageInterface::class, true);
    }

    /**
     * Ask the storage for the view: the filters, the search and the sort {@see viewCollection()} checked, the keys
     * and the page. Every field in the query comes from those checks, nothing from the request directly.
     *
     * Returns the index of the result (the page, with the number of matches, when `$page` is given), or when the
     * storage can't answer it all, the keys matching the filters it can answer (in the view's order) and the filters
     * left over, for the in-memory path to finish. Both null: nothing could be answered.
     *
     * @param array<string, array<string, mixed>> $filters
     * @param list<string> $searchFields
     * @param array<string, string> $orderBy
     * @param list<string>|null $keys
     * @param array{offset: int, limit: int}|null $page
     * @return array{index: FlexIndex|null, keys: list<string>|null, filters: array<string, array<string, mixed>>}
     */
    private function pushDown(FlexDirectory $directory, array $filters, ?string $search, array $searchFields, array $orderBy, ?array $keys, ?array $page): array
    {
        $none = ['index' => null, 'keys' => null, 'filters' => $filters];
        $conditions = [];
        foreach ($filters as $field => $operators) {
            $conditions[(string) $field] = $this->storageConditions((string) $field, $operators);
        }

        $searchOptions = (array) ($directory->getConfig('data.search.options') ?? []);
        $all = array_merge([], ...array_values($conditions));
        $query = new FlexStorageQuery(
            conditions: $all,
            search: $searchFields !== [] && $search !== null && $search !== '' ? $search : null,
            searchFields: $search !== null && $search !== '' ? $searchFields : [],
            searchOptions: $searchOptions,
            orderBy: $orderBy,
            offset: $page['offset'] ?? 0,
            limit: $page['limit'] ?? null,
            keys: $keys,
            withTotal: $page !== null,
        );

        try {
            $index = $directory->queryIndex($query);
        } catch (\Throwable $e) {
            $this->debugMessage($directory, 'the storage query failed: ' . $e->getMessage());

            return $none;
        }
        if ($index instanceof FlexIndex) {
            return ['index' => $index, 'keys' => null, 'filters' => $filters];
        }

        $storage = $directory->getStorage();
        $this->debugMessage($directory, method_exists($storage, 'getQueryRefusal') ? (string) $storage->getQueryRefusal() : 'not answered');

        // The conditions the storage can answer narrow the keys; the search, the sort and the rest run in memory.
        $answerable = [];
        $rest = [];
        foreach ($conditions as $field => $list) {
            $probe = new FlexStorageQuery(conditions: $list, limit: 0);
            if ($list !== [] && $directory->queryIndex($probe) !== null) {
                $answerable = [...$answerable, ...$list];
            } else {
                $rest[$field] = $filters[$field];
            }
        }
        if ($answerable === []) {
            return $none;
        }

        $narrowed = $directory->queryIndex(new FlexStorageQuery(conditions: $answerable, keys: $keys));
        if ($narrowed === null) {
            return $none;
        }

        return ['index' => null, 'keys' => array_map('strval', $narrowed->getKeys()), 'filters' => $rest];
    }

    /**
     * The conditions of one filter field as a {@see FlexStorageQuery} takes them.
     *
     * @param array<string, mixed> $operators
     * @return list<array{field: string, op: string, value: string|list<string>}>
     */
    private function storageConditions(string $field, array $operators): array
    {
        $list = [];
        foreach ($operators as $op => $value) {
            $op = (string) $op;
            if ($op === 'in' || $op === 'not_in') {
                $list[] = ['field' => $field, 'op' => $op, 'value' => array_values(array_map('strval', (array) $value))];
            } elseif (is_scalar($value)) {
                $list[] = ['field' => $field, 'op' => $op, 'value' => (string) $value];
            }
        }

        return $list;
    }

    private function debugMessage(FlexDirectory $directory, string $reason): void
    {
        try {
            $debugger = $this->grav['debugger'] ?? null;
            if (is_object($debugger) && method_exists($debugger, 'addMessage')) {
                $debugger->addMessage(sprintf('Flex %s: list not answered by the storage (%s), using the index', $directory->getFlexType(), $reason));
            }
        } catch (\Throwable $e) {
            // Debugging only.
        }
    }

    /**
     * The directory's search fields (configured, or the ones core derives) without the blocked ones and, for a caller
     * without `read`, without anything but the list columns and the key.
     *
     * @return list<string>
     */
    private function searchProperties(FlexDirectory $directory, FieldAccess $access, bool $mayRead): array
    {
        $properties = [];
        foreach ((array) $directory->getSearchProperties() as $property) {
            if (!is_string($property) || $property === '' || $access->isBlocked($property)) {
                continue;
            }
            if ($mayRead || $property === 'key' || $access->isListColumn($property)) {
                $properties[] = $property;
            }
        }

        return array_values(array_unique($properties));
    }

    /**
     * Index fields the entries of an index carry, so filters and sorting on them can read the index. None when the
     * list is no longer an index (a site filter loaded it) or the storage keeps no index fields. A field some entry
     * lacks, or holds a value the index could not store (core lists it under `__unindexed`, a map for example), is
     * left out: filters and sorting on it read the objects, so both ways find the same rows.
     *
     * @return list<string>
     */
    private function indexedFields(FlexDirectory $directory, FlexCollectionInterface $collection): array
    {
        if (!$collection instanceof FlexIndex || !method_exists($directory, 'getIndexFields')) {
            return [];
        }

        $entries = $collection->getIndexMap();
        $first = reset($entries);
        if (!is_array($first)) {
            return $first === false ? $directory->getIndexFields() : [];
        }

        $unindexed = defined(FlexIndex::class . '::UNINDEXED') ? FlexIndex::UNINDEXED : '__unindexed';
        $fields = array_fill_keys(array_map('strval', $directory->getIndexFields()), true);
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return [];
            }
            foreach (array_keys($fields) as $field) {
                if (!array_key_exists($field, $entry)) {
                    unset($fields[$field]);
                }
            }
            foreach ((array) ($entry[$unindexed] ?? []) as $field) {
                unset($fields[(string) $field]);
            }
            if ($fields === []) {
                break;
            }
        }

        return array_keys($fields);
    }

    /**
     * Filter an index on the values of its index fields, with the same rule as {@see applyFilters()}: no object is
     * loaded.
     *
     * @param array<string, array<string, mixed>> $filters
     */
    private function filterIndex(FlexIndex $index, array $filters, FieldAccess $access): FlexIndex
    {
        $maps = [];
        foreach (array_keys($filters) as $field) {
            $maps[$field] = $index->getIndexMap((string) $field);
        }

        $keys = [];
        foreach (array_keys(reset($maps) ?: []) as $key) {
            foreach ($filters as $field => $conditions) {
                $value = $access->columnValue((string) $field, $maps[$field][$key] ?? null);
                if (!ListFilters::matches($value, $conditions, $access->isBoolean((string) $field))) {
                    continue 2;
                }
            }
            $keys[] = (string) $key;
        }

        return $index->select($keys);
    }

    /**
     * Sort by a field's value the way the collection sorts (ObjectExpressionVisitor::sortByField(): strings in natural
     * case-insensitive order, other values with `>`), made total so pages never overlap: an array, or an object that
     * is not Stringable, counts as null, nulls come first (last in descending order), numbers and booleans come
     * before strings, and equal values keep the order of their keys. `$fromIndex` reads the values from the index
     * entries of an index field instead of the objects.
     */
    private function sortByValue(FlexCollectionInterface $collection, string $field, string $order, bool $fromIndex = false, ?FlexRelation $relation = null): FlexCollectionInterface
    {
        $values = [];
        if ($fromIndex && $collection instanceof FlexIndex) {
            foreach ($collection->getIndexMap($field) as $key => $value) {
                $values[(string) $key] = self::sortValue($value);
            }
        } else {
            foreach ($collection as $key => $object) {
                $values[(string) $key] = self::sortValue($this->comparedValue($object, $field, $relation));
            }
        }

        $direction = $order === 'desc' ? -1 : 1;
        uksort($values, static function (string $a, string $b) use ($values, $direction): int {
            $result = self::compareSortValues($values[$a], $values[$b]) * $direction;

            return $result !== 0 ? $result : strcmp($a, $b);
        });

        return $collection->select(array_map('strval', array_keys($values)));
    }

    /**
     * A value as {@see sortByValue()} compares it: null, a number, or a string.
     */
    private static function sortValue(mixed $value): int|float|string|null
    {
        if (is_bool($value)) {
            return (int) $value;
        }
        if (is_int($value) || is_string($value) || (is_float($value) && !is_nan($value))) {
            return $value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return null;
    }

    private static function compareSortValues(int|float|string|null $a, int|float|string|null $b): int
    {
        $rank = static fn ($value): int => $value === null ? 0 : (is_string($value) ? 2 : 1);
        if ($rank($a) !== $rank($b)) {
            return $rank($a) <=> $rank($b);
        }
        if (is_string($a) && is_string($b)) {
            return strnatcasecmp($a, $b) <=> 0;
        }

        return $a <=> $b;
    }

    /**
     * `keys=a,b,c` (or `keys[]=a`) as a list of object keys, or null when the request names none.
     *
     * @param mixed $keys
     * @return list<string>|null
     */
    private function parseKeys($keys): ?array
    {
        if (is_string($keys)) {
            $keys = explode(',', $keys);
        }
        if (!is_array($keys)) {
            return null;
        }

        $list = [];
        foreach ($keys as $key) {
            if (is_scalar($key) && ($key = trim((string) $key)) !== '') {
                $list[] = $key;
            }
        }

        return $list !== [] ? array_values(array_unique($list)) : null;
    }

    /**
     * Keep the filters on fields the caller may filter by: the data fields the filter bar offers (not password, 2FA,
     * media or editor fields, `filter: false`, or fields `security@` takes away) and the configured list columns; a
     * caller without `read` is held to the list columns, like `fields=`. Anything else is ignored, not an error, and
     * must not empty the list; it is also never evaluated, which would make it an oracle on values the caller may not
     * read.
     *
     * @param array<string, array<string, mixed>> $filters
     * @return array<string, array<string, mixed>>
     */
    private function knownFilters(FieldAccess $access, array $filters, bool $mayRead): array
    {
        foreach (array_keys($filters) as $field) {
            if ($access->canFilter((string) $field, $mayRead)) {
                continue;
            }

            // The field another directory's detail rows are matched by: an exact match, and nothing else.
            if ($access->canFilterExact((string) $field) && isset($filters[$field]['eq'])) {
                $filters[$field] = ['eq' => $filters[$field]['eq']];
                continue;
            }

            unset($filters[$field]);
        }

        return $filters;
    }

    /**
     * GET /flex-objects/{type}/{key} — Get a single object.
     */
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->requireFlexPermission($request, $directory, 'read');
        $lang = $this->contentLanguage($directory, $request);

        $key = $this->getRouteParam($request, 'key');
        $object = $directory->getObject($key);

        if (!$object) {
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }
        $object = $this->inLanguage($object, $lang);

        return $this->withContentLanguageHeader(
            $directory,
            $this->respondWithEtag($this->objectBody($directory, $object, $request), 200, [], $this->objectEtag($directory, $object, $request)),
            $lang,
        );
    }

    /**
     * `Content-Language` of an object response from a translatable directory: the language it shows.
     */
    private function withContentLanguageHeader(FlexDirectory $directory, ResponseInterface $response, ?string $lang): ResponseInterface
    {
        $config = $this->translateConfig($directory);

        return $config === null ? $response : $response->withHeader('Content-Language', $lang ?? $config->getSource());
    }

    /**
     * POST /flex-objects/{type} — Create a new object.
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'create');

        // A new item is written in the source language; it can be translated once it exists.
        $lang = $this->contentLanguage($directory, $request);
        if ($lang !== null) {
            $source = (string) $this->translateConfig($directory)?->getSource();
            throw new ValidationException("A new item of '{$type}' is created in its source language ({$source}): create it without `lang`, then translate it.", [['field' => 'lang', 'message' => 'Items are created in the source language.']]);
        }

        $body = $this->getRequestBody($request);

        // Files uploaded on the create screen wait in a draft until the object exists. Checked before the object
        // is created, so a bad or foreign draft id creates nothing.
        $draft = $body['_draft'] ?? null;
        unset($body['_draft']);
        if ($draft !== null && $draft !== '' && $this->supportsObjectMedia($directory)) {
            $draft = $this->assertDraftUsable($directory, is_string($draft) ? $draft : '', $request);
        } else {
            $draft = null;
        }

        // A relation it may not set refuses the write (403); any other field it may not write is left out.
        $this->assertRelationChangesAllowed($directory, null, $body, $request);
        $body = $this->writableBody($directory, $body, [], $request);

        try {
            $object = $this->withFieldDecisions($request, fn () => $this->createObjectFromRequest($directory, $body));
            $object->save();
        } catch (\Exception $e) {
            throw $this->saveFailure('Failed to create object: ', $e);
        }

        // The object is saved either way. Draft files that could not be moved stay in the draft, and the response
        // names them in `meta.media_failed` so the client can tell the user.
        $failedMedia = $draft !== null ? $this->adoptDraftMedia($directory, $draft, $object) : [];

        $this->fireAdminEvent('onAdminAfterSave', ['object' => $object]);

        $key = $object->getKey();

        return ApiResponse::create(
            $this->objectBody($directory, $object, $request),
            201,
            array_merge(
                ['Location' => $this->getApiBaseUrl() . '/flex-objects/' . $type . '/' . $key],
                $this->invalidationHeaders([
                    'flex-objects:' . $type . ':list',
                    'flex-objects:' . $type . ':create:' . $key,
                ]),
            ),
            $failedMedia !== [] ? ['media_failed' => array_values($failedMedia)] : null,
        );
    }

    /**
     * Build a new object from submitted data, validated against the directory's blueprint.
     *
     * The data describes the new object and nothing else: the storage metadata (`__META`) and the storage key
     * and timestamp are not the client's to choose, or the object could be stored under, and replace, another one.
     *
     * @param FlexDirectory $directory
     * @param array<string, mixed> $data
     * @return FlexObjectInterface
     */
    private function createObjectFromRequest(FlexDirectory $directory, array $data): FlexObjectInterface
    {
        return $directory->createObject($this->withoutObjectKey($directory, $this->withoutStorageFields($data)), '', true);
    }

    /**
     * A create or update body as this caller may write it ({@see FieldAccess::writable()}): no field it may not write,
     * and the values it is not sent kept where an array it sends back would replace them. A list it changes in a way
     * that leaves its hidden values without an owner answers 422.
     *
     * @param array<string, mixed> $body
     * @param array<array-key, mixed> $stored
     * @return array<string, mixed>
     */
    private function writableBody(FlexDirectory $directory, array $body, array $stored, ServerRequestInterface $request): array
    {
        try {
            return $this->fieldInfo($directory, $request)['access']->writable($body, $stored);
        } catch (FieldWriteConflict $e) {
            throw new \Grav\Plugin\Api\Exceptions\ValidationException($e->getMessage(), [['field' => $e->field, 'message' => $e->getMessage()]]);
        }
    }

    /**
     * Update an object with a {@see writableBody()}. Core's filter drops a value the caller may not write from inside
     * an array it sends (a list entry's field behind a `security@` rule), so the stored values the merge kept there are
     * put back after it.
     *
     * @param array<string, mixed> $body
     * @param array<array-key, mixed> $files
     */
    private function updateObject(FlexDirectory $directory, FlexObjectInterface $object, array $body, array $files, ServerRequestInterface $request): void
    {
        $object->update($body, $files);
        if (!method_exists($object, 'setNestedProperty') || !method_exists($object, 'getNestedProperty')) {
            return;
        }
        foreach ($this->fieldInfo($directory, $request)['access']->keptValues($body) as $path => $value) {
            $parent = substr($path, 0, (int) strrpos($path, '.'));
            if (is_array($object->getNestedProperty($parent))) {
                $object->setNestedProperty($path, $value);
            }
        }
    }

    /**
     * The data an object has stored, as an update merges into it.
     *
     * @return array<array-key, mixed>
     */
    private function storedData(FlexObjectInterface $object): array
    {
        $data = $object->jsonSerialize();

        return is_array($data) ? $data : [];
    }

    /**
     * Initialise the object's own blueprint, which core's validation of an update uses, with the caller's field
     * decisions ({@see withFieldDecisions()}). Done before anything else asks the object for it.
     */
    private function prepareObjectBlueprint(FlexObjectInterface $object, ServerRequestInterface $request): void
    {
        if (method_exists($object, 'getBlueprint')) {
            $this->withFieldDecisions($request, static fn () => $object->getBlueprint());
        }
    }

    /**
     * Run core's part of a write (initialising the blueprint, validating, filtering) with Grav's current user standing
     * in for the caller, whose `authorize()` answers with {@see securityCheck()}: core's `security@` check on the
     * fields then agrees with what the API shows the caller and lets it write, and never drops a field the caller was
     * shown. Grav's own user is back as soon as it returns.
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    private function withFieldDecisions(ServerRequestInterface $request, callable $run): mixed
    {
        $grav = $this->grav;
        $had = isset($grav['user']);
        $previous = $had ? $grav['user'] : null;
        $check = $this->securityCheck($request);
        $stand = FieldDecisionUser::of($previous instanceof UserInterface ? $previous : null, static fn (string $action): bool => $check($action));

        unset($grav['user']);
        $grav['user'] = $stand;
        try {
            return $run();
        } finally {
            unset($grav['user']);
            if ($had) {
                $grav['user'] = $previous;
            }
        }
    }

    /**
     * Drop `key` from submitted data unless the directory stores it. The object key is the storage's to give (a
     * hash, or the value of the storage's key field such as an account's `username`), as in 1.4. A `key` value that
     * no field declares was otherwise saved as a stray property, and read back as the object's key in every answer,
     * so the key a create answered with pointed at no object.
     *
     * Kept when the blueprint declares a `key` field, or the storage takes its keys from a `key` field
     * (`data.storage.options.key: key`).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withoutObjectKey(FlexDirectory $directory, array $data): array
    {
        if (!array_key_exists('key', $data) || $directory->getConfig('data.storage.options.key') === 'key') {
            return $data;
        }
        try {
            if ($directory->getBlueprint()->schema()->get('key') !== null) {
                return $data;
            }
        } catch (\Throwable $e) {
            // No blueprint to tell: the key is not a field of it either.
        }
        unset($data['key']);

        return $data;
    }

    /**
     * Drop the storage metadata (`__META`), storage key and storage timestamp from submitted data. They belong to
     * the stored object, so a request can neither choose where a new object is stored nor change where an
     * existing one is.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withoutStorageFields(array $data): array
    {
        // The translation overlay is the server's to write: a client sends one language at a time with `?lang=`.
        // A dotted name is a path into its first part (core's update() sets it as a nested property), so
        // `_translations.fr` or `storage_key.x` goes too.
        $reserved = ['__META', '__meta', 'storage_key', 'storage_timestamp', FieldAccess::OVERLAY];
        foreach (array_keys($data) as $name) {
            if (in_array(explode('.', (string) $name, 2)[0], $reserved, true)) {
                unset($data[$name]);
            }
        }

        return $data;
    }

    /**
     * Keep only the values that belong to a field of the directory's blueprint; a nested value is kept only where
     * the blueprint has a field for it.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function onlyBlueprintFields(FlexDirectory $directory, array $data): array
    {
        try {
            $schema = $directory->getBlueprint()->schema();
        } catch (\Throwable $e) {
            return [];
        }

        $filter = static function (array $values, string $prefix) use (&$filter, $schema): array {
            $kept = [];
            foreach ($values as $key => $value) {
                $name = $prefix . $key;
                $item = $schema->get($name);
                if (!is_array($item) || (is_string($key) && str_starts_with($key, '_'))) {
                    continue;
                }
                if (($item['type'] ?? null) === '_parent') {
                    // A container takes its children only: a scalar would overwrite the whole group.
                    if (!is_array($value)) {
                        continue;
                    }
                    $value = $filter($value, $name . '.');
                    if ($value === []) {
                        continue;
                    }
                }
                $kept[$key] = $value;
            }

            return $kept;
        };

        return $filter($data, '');
    }

    /**
     * The 422 a failed create or update answers with. Grav's validation messages carry HTML for the classic admin
     * (`<b>Validation failed:</b> <br/>Invalid input in &quot;Author&quot;`); the API answers in plain text, as batch
     * results do, and names each field that failed by its key in `errors`.
     */
    private function saveFailure(string $prefix, \Throwable $e): \Grav\Plugin\Api\Exceptions\ValidationException
    {
        $errors = [];
        if ($e instanceof \Grav\Common\Data\ValidationException) {
            foreach ($e->getMessages() as $field => $messages) {
                foreach (array_unique((array) $messages) as $message) {
                    $errors[] = ['field' => (string) $field, 'message' => self::plainText((string) $message)];
                }
            }
        }

        return new \Grav\Plugin\Api\Exceptions\ValidationException($prefix . self::plainText($e->getMessage()), $errors);
    }

    /**
     * A message without its HTML: tags dropped, entities decoded, white space collapsed.
     */
    private static function plainText(string $message): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    /**
     * PATCH /flex-objects/{type}/{key} — Update an existing object.
     */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'update');
        $lang = $this->contentLanguage($directory, $request);

        $key = $this->getRouteParam($request, 'key');
        $object = $directory->getObject($key);

        if (!$object) {
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }
        $object = $this->inLanguage($object, $lang);
        if ($lang !== null && $object instanceof \Grav\Framework\Flex\FlexObject && $object->isTranslation()) {
            return $this->updateTranslation($directory, $object, $lang, $request);
        }

        $this->prepareObjectBlueprint($object, $request);

        // ETag validation
        $this->validateEtag($request, $this->objectEtag($directory, $object, $request));

        $body = $this->withoutObjectKey($directory, $this->withoutStorageFields($this->getRequestBody($request)));
        $this->assertRelationChangesAllowed($directory, $object, $body, $request);
        $body = $this->writableBody($directory, $body, $this->storedData($object), $request);

        try {
            // Diff the incoming media-field values against what's stored so core
            // physically unlinks any file the user removed. Without the second
            // $files argument, update() only rewrites the field property and
            // leaves the file orphaned on disk — admin-next has no form-flash
            // delete queue like classic admin's FlexForm::submit().
            $removedFiles = $this->collectRemovedMediaFiles($object, $body);
            $this->updateObject($directory, $object, $body, $removedFiles, $request);
            $object->save();
        } catch (\Exception $e) {
            throw $this->saveFailure('Failed to update object: ', $e);
        }

        $this->fireAdminEvent('onAdminAfterSave', ['object' => $object]);

        return $this->respondWithEtag(
            $this->objectBody($directory, $object, $request),
            200,
            ['flex-objects:' . $type . ':list', 'flex-objects:' . $type . ':update:' . $key],
            $this->objectEtag($directory, $object, $request),
        );
    }

    /**
     * PATCH /flex-objects/{type}/{key}?lang=xx: write the values sent for translatable fields into that language's
     * translation. Fields missing from the body keep their translation, `''` removes one, and shared fields sent
     * anyway are left alone and named in `ignored` (the envelope's `meta.ignored` and `__meta.ignored`).
     */
    private function updateTranslation(FlexDirectory $directory, \Grav\Framework\Flex\FlexObject $translation, string $lang, ServerRequestInterface $request): ResponseInterface
    {
        $type = $directory->getFlexType();
        $key = (string) $translation->getKey();
        $this->prepareObjectBlueprint($translation, $request);
        $this->validateEtag($request, $this->objectEtag($directory, $translation, $request));

        $config = $directory->getTranslateConfig();
        $body = $this->withoutObjectKey($directory, $this->withoutStorageFields($this->getRequestBody($request)));
        [$values, $paths, $ignored] = $this->splitTranslationBody($config, $body);

        try {
            $this->writeTranslation($directory, $translation, $values, $paths, $request);
        } catch (\Exception $e) {
            throw $this->saveFailure('Failed to update the translation: ', $e);
        }

        $this->fireAdminEvent('onAdminAfterSave', ['object' => $translation->getTranslationBase()]);

        $data = $this->objectBody($directory, $translation, $request);
        $data['__meta']['ignored'] = $ignored;

        return $this->withContentLanguageHeader($directory, $this->respondWithEtag(
            $data,
            200,
            ['flex-objects:' . $type . ':list', 'flex-objects:' . $type . ':update:' . $key],
            $this->objectEtag($directory, $translation, $request),
            ['ignored' => $ignored, 'language' => $lang],
        ), $lang);
    }

    /**
     * DELETE /flex-objects/{type}/{key} — Delete an object.
     */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'delete');

        $key = $this->getRouteParam($request, 'key');
        $object = $directory->getObject($key);

        if (!$object) {
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }

        // Relations: a blocked, too large or not permitted delete is refused before anything is written.
        $refusal = $this->deleteRefusal($object, $request);
        if ($refusal !== null) {
            return $this->refusalResponse($refusal);
        }
        try {
            // To the trash when the directory has one, unless `?permanent=1`.
            $trashEntry = $this->deleteToTrash($object, $this->isPermanentDelete($request));
        } catch (FlexRestrictException $e) {
            return $this->refusalResponse($this->refusalFromException($e, $object, $request));
        }

        $this->fireAdminEvent('onAdminAfterDelete', ['object' => $object]);

        $headers = $this->invalidationHeaders([
            'flex-objects:' . $type . ':list',
            'flex-objects:' . $type . ':delete:' . $key,
        ]);
        if ($trashEntry !== null) {
            // The trash entry that restores this delete (with everything it cascaded to).
            $headers['X-Flex-Trash-Entry'] = $trashEntry;
        }

        return ApiResponse::noContent($headers);
    }

    /**
     * GET /flex-objects/{type}/export — Export objects as YAML (default), JSON or CSV.
     *
     * Exports the same view the list shows: `keys`, `filters[...]`, `search`, `sort` and `order` apply as they do
     * on GET /flex-objects/{type}, without pagination.
     */
    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);

        // Export returns every field of every object, which is read-grade data.
        // `list` only covers the minimised column view index() serves, and the
        // classic admin export controller gated on `read` for the same reason
        // (GHSA-3v3h-qxj8-43p3).
        $this->requireFlexPermission($request, $directory, 'read');

        // Honour the directory's export switch. A directory that never opted in
        // (user accounts, groups, pages) has no export feature to offer, and must
        // not be dumped wholesale through this endpoint.
        if (!$this->isExportEnabled($directory)) {
            throw new NotFoundException("Export is not enabled for '{$type}'.");
        }

        $query = $request->getQueryParams();
        $format = strtolower(trim((string) ($query['format'] ?? 'yaml')));
        if ($format === 'yml') {
            $format = 'yaml';
        }
        if (!in_array($format, ExportWriter::FORMATS, true)) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', "Unknown export format '{$format}'. Use csv, json or yaml.");
        }

        // Credentials, tokens and the fields `security@` takes away from this user stay out of every format. Without
        // an initialised blueprint nobody can tell which fields those are, so there is no export.
        $info = $this->fieldInfo($directory, $request);
        $access = $info['access'];
        if ($access->hasFailed()) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(500, 'Internal Server Error', "The blueprint of '{$type}' could not be initialised, so the export can not tell which fields to leave out. Run `bin/plugin flex-objects doctor {$type}` to see why.");
        }

        // `lang=xx` exports the values in that language (fallback applied); the stored overlay is never a column.
        $this->contentLanguage($directory, $request);

        $rows = [];
        foreach ($this->viewCollection($directory, $query, $access, true) as $object) {
            $data = $object->jsonSerialize();
            $rows[$object->getKey()] = is_array($data) ? $access->stripRow($data) : [];
        }

        $columns = [];
        if ($format === 'csv') {
            $columns = array_values(array_filter(
                array_map('strval', array_keys($info['flat'])),
                static fn (string $name): bool => !$access->isBlocked($name),
            ));
        }

        $filename = $type . '-' . date('Y-m-d') . '.' . $format;

        return new \Grav\Framework\Psr7\Response(
            200,
            [
                'Content-Type' => ExportWriter::contentType($format),
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ],
            ExportWriter::write($format, $rows, $columns),
        );
    }

    /**
     * POST /flex-objects/{type}/batch — Delete or update several objects at once.
     *
     * Body: `{ action: 'delete'|'update', keys: string[], data?: object }`. The permission for the action is checked
     * once; every key is then handled on its own, so one failure does not stop the rest. Answers 200 with
     * `{ results: [{key, ok, error?}], ok, failed }` even when some keys failed.
     *
     * Deletes are checked as a single delete is, each key planned once, and together may change at most
     * {@see BATCH_DELETE_WRITE_LIMIT} other objects: the key that would go past it, and every key after it, answers
     * `flex_delete_too_large` without running. The objects blocked keys list are loaded in one batch per directory.
     */
    public function batch(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);

        $body = $this->getRequestBody($request);
        $action = $body['action'] ?? null;
        if (!in_array($action, ['delete', 'update'], true)) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', "Batch action must be 'delete' or 'update'.");
        }

        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, $action);

        $keys = $body['keys'] ?? null;
        if (!is_array($keys) || $keys === []) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', 'Batch requests need a non-empty list of keys.');
        }
        // Checked before anything is mapped or de-duplicated, so an oversized list costs nothing.
        if (count($keys) > self::BATCH_LIMIT) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', sprintf('A batch request may name at most %d keys.', self::BATCH_LIMIT));
        }
        $keys = array_values(array_unique(array_map(
            static fn($key): string => is_scalar($key) ? (string) $key : '',
            $keys,
        )));

        $data = [];
        $permanent = $action === 'delete' && ($body['permanent'] ?? false) === true;
        if ($action === 'update') {
            $data = $body['data'] ?? null;
            if (!is_array($data) || $data === []) {
                throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', 'A batch update needs a `data` object.');
            }
            $data = $this->onlyBlueprintFields($directory, $this->withoutStorageFields($data));
            if ($data === []) {
                throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', 'A batch update may only set fields of the blueprint.');
            }
        }

        // `lang=xx` writes the update into that translation: translatable fields only, as PATCH does. A delete always
        // removes the item in every language.
        $lang = $action === 'update' ? $this->contentLanguage($directory, $request) : null;
        $translation = null;
        if ($lang !== null) {
            [$values, $paths, $ignored] = $this->splitTranslationBody($directory->getTranslateConfig(), $data);
            if ($paths === []) {
                throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', "A batch update in a translation may only set translatable fields: shared fields are edited in the source language.");
            }
            $translation = ['values' => $values, 'paths' => $paths, 'ignored' => $ignored];
        }

        $results = [];
        $ok = 0;
        $invalidates = ['flex-objects:' . $type . ':list'];
        // Deletes: the other objects changed so far, whether the batch went past its limit, and the results whose
        // blockers are still plan entries (described together at the end).
        $planned = 0;
        $capped = false;
        $blocked = [];
        $refused = static fn (string $key, array $refusal): array => ['key' => $key, 'ok' => false, 'error' => $refusal['detail']] + array_diff_key($refusal, ['status' => 1, 'detail' => 1]);
        foreach ($keys as $key) {
            $object = $key !== '' ? $directory->getObject($key) : null;
            if (!$object) {
                $results[] = ['key' => $key, 'ok' => false, 'error' => "Object '{$key}' not found in '{$type}'."];
                continue;
            }

            try {
                if ($action === 'delete') {
                    $plan = $capped ? null : $this->planDelete($object);
                    if ($plan === null || (!$plan['blocked'] && !$plan['too_large'] && $planned + $plan['writes'] > self::BATCH_DELETE_WRITE_LIMIT)) {
                        $capped = true;
                        $results[] = $refused($key, [
                            'code' => 'flex_delete_too_large',
                            'detail' => sprintf("%s wasn't deleted: together the deletes of one request may change at most %d other items.", $this->deleteLabel($object, $request), self::BATCH_DELETE_WRITE_LIMIT),
                            'writes' => $plan['writes'] ?? 0,
                        ]);
                        continue;
                    }
                    $refusal = $this->deleteRefusal($object, $request, $plan, false);
                    if ($refusal !== null) {
                        if (isset($refusal['blockers'])) {
                            $blocked[count($results)] = $refusal['blockers'];
                        }
                        $results[] = $refused($key, $refusal);
                        continue;
                    }
                    $trashEntry = $this->deleteToTrash($object, $permanent);
                    $planned += $plan['writes'];
                    $this->fireAdminEvent('onAdminAfterDelete', ['object' => $object]);
                    $invalidates[] = 'flex-objects:' . $type . ':delete:' . $key;
                    if ($trashEntry !== null) {
                        $results[] = ['key' => $key, 'ok' => true, 'trash' => $trashEntry];
                        $ok++;
                        continue;
                    }
                } elseif ($translation !== null && ($object = $this->inLanguage($object, $lang)) instanceof \Grav\Framework\Flex\FlexObject && $object->isTranslation()) {
                    $this->prepareObjectBlueprint($object, $request);
                    $this->writeTranslation($directory, $object, $translation['values'], $translation['paths'], $request);
                    $this->fireAdminEvent('onAdminAfterSave', ['object' => $object->getTranslationBase()]);
                    $invalidates[] = 'flex-objects:' . $type . ':update:' . $key;
                } else {
                    $this->prepareObjectBlueprint($object, $request);
                    $this->assertRelationChangesAllowed($directory, $object, $data, $request);
                    $write = $this->writableBody($directory, $data, $this->storedData($object), $request);
                    $this->updateObject($directory, $object, $write, $this->collectRemovedMediaFiles($object, $write), $request);
                    $object->save();
                    $this->fireAdminEvent('onAdminAfterSave', ['object' => $object]);
                    $invalidates[] = 'flex-objects:' . $type . ':update:' . $key;
                }
                $results[] = ['key' => $key, 'ok' => true];
                $ok++;
            } catch (FlexRestrictException $e) {
                $refusal = $this->refusalFromException($e, $object, $request, false);
                if (isset($refusal['blockers'])) {
                    $blocked[count($results)] = $refusal['blockers'];
                }
                $results[] = $refused($key, $refusal);
            } catch (\Throwable $e) {
                $results[] = ['key' => $key, 'ok' => false, 'error' => self::plainText($e->getMessage())];
            }
        }

        if ($blocked) {
            foreach (array_combine(array_keys($blocked), $this->describeReferrerGroups(array_values($blocked), $request)) as $i => $described) {
                $results[$i]['blockers'] = $described;
            }
        }

        // One tag per key makes the header as long as the batch (about 55 bytes each): past a few keys the list tag
        // and the action tag are enough for a client to refresh, and a proxy's header buffer is not overrun.
        if (count($keys) > self::BATCH_TAG_LIMIT) {
            $invalidates = ['flex-objects:' . $type . ':list', 'flex-objects:' . $type . ':' . $action];
        }

        $answer = ['results' => $results, 'ok' => $ok, 'failed' => count($results) - $ok];
        if ($translation !== null) {
            $answer['ignored'] = $translation['ignored'];
        }

        return ApiResponse::create(
            $answer,
            200,
            $this->invalidationHeaders($invalidates),
            $translation !== null ? ['ignored' => $translation['ignored'], 'language' => $lang] : null,
        );
    }

    /**
     * GET /flex-objects/{type}/{key}/media — List media attached to an object.
     *
     * For folder-stored directories the media lives in the object's own
     * storage folder (e.g. user-data://flex-objects/contacts/{id}), alongside
     * the object's data file.
     */
    public function mediaList(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->requireFlexPermission($request, $directory, 'read');

        $object = $this->resolveObject($directory, $request);
        $folder = $this->resolveMediaFolder($object);

        $serialized = $this->getSerializer()->serializeCollection($this->objectMediaItems($object, $folder));

        return ApiResponse::create($serialized);
    }

    /**
     * POST /flex-objects/{type}/{key}/media — Upload file(s) to an object.
     */
    public function mediaUpload(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->requireFlexPermission($request, $directory, 'update');
        // Media files are part of what `migrate-storage` copies: frozen with the objects while it runs.
        $this->assertNotMigrating($directory);

        $object = $this->resolveObject($directory, $request);
        $key = $object->getKey();
        $folder = $this->resolveMediaFolder($object);

        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new ValidationException('Unable to create media directory for this object.');
        }

        $uploadedFiles = $this->flattenUploadedFiles($request->getUploadedFiles());
        if ($uploadedFiles === []) {
            throw new ValidationException('No files were uploaded.');
        }

        // Honor per-field upload settings (random_name, accept, ...) forwarded
        // by the file field; absent, this is an inert no-op.
        $settings = $this->parseUploadFieldSettings($request);

        // The object's own data file lives in this folder, so an upload under
        // that name would overwrite the object itself.
        foreach ($uploadedFiles as $file) {
            $name = basename((string)$file->getClientFilename());
            if ($this->isObjectDataFile($object, $name)) {
                throw new ValidationException("'{$name}' is reserved for the object's own data.");
            }
        }

        $uploadedNames = [];
        foreach ($uploadedFiles as $file) {
            // Fire before event — plugins can throw to reject specific files
            $this->fireEvent('onApiBeforeMediaUpload', [
                'object' => $object,
                'filename' => $file->getClientFilename(),
                'type' => $file->getClientMediaType(),
                'size' => $file->getSize(),
            ]);

            $uploadedNames[] = $this->processUploadedFile($file, $folder, $settings);
        }

        // Fresh Media object to pick up the newly uploaded files
        $serialized = $this->getSerializer()->serializeCollection($this->objectMediaItems($object, $folder));

        $this->fireAdminEvent('onAdminAfterAddMedia', ['object' => $object]);
        $this->fireEvent('onApiMediaUploaded', [
            'object' => $object,
            'filenames' => $uploadedNames,
        ]);

        return ApiResponse::created(
            data: $serialized,
            location: $this->getApiBaseUrl() . '/flex-objects/' . $type . '/' . $key . '/media',
            // Media-only channel: a media write doesn't change item.json, so it
            // must not fire the object's `:update:` channel (the edit page reads
            // that as an external modification). The list route's `:*` wildcard
            // still catches this for directory badges.
            headers: $this->invalidationHeaders([
                'flex-objects:' . $type . ':media:' . $key,
            ]),
        );
    }

    /**
     * DELETE /flex-objects/{type}/{key}/media/{filename} — Delete a media file.
     */
    public function mediaDelete(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->getRouteParam($request, 'type');
        $directory = $this->resolveDirectory($type);
        $this->requireFlexPermission($request, $directory, 'update');
        // Media files are part of what `migrate-storage` copies: frozen with the objects while it runs.
        $this->assertNotMigrating($directory);

        $object = $this->resolveObject($directory, $request);
        $key = $object->getKey();
        $folder = $this->resolveMediaFolder($object);
        $filename = $this->getSafeFilename($request);

        $filePath = $folder . '/' . $filename;
        // The object's own data file is not media; deleting it would delete the object's data.
        if (!file_exists($filePath) || $this->isObjectDataFile($object, $filename)) {
            throw new NotFoundException("Media file '{$filename}' not found on this object.");
        }

        $this->fireEvent('onApiBeforeMediaDelete', ['object' => $object, 'filename' => $filename]);

        unlink($filePath);

        // Also remove any metadata sidecar (.meta.yaml) if it exists
        $metaPath = $filePath . '.meta.yaml';
        if (file_exists($metaPath)) {
            unlink($metaPath);
        }

        $this->fireAdminEvent('onAdminAfterDelMedia', ['object' => $object, 'filename' => $filename]);
        $this->fireEvent('onApiMediaDeleted', ['object' => $object, 'filename' => $filename]);

        return ApiResponse::noContent(
            // Media-only channel — see mediaUpload(): a media delete doesn't
            // touch item.json, so it must not fire the object's `:update:`.
            $this->invalidationHeaders([
                'flex-objects:' . $type . ':media:' . $key,
            ]),
        );
    }

    /**
     * GET /flex-objects/{type}/drafts/{draft}/media — Media uploaded to a create-screen draft.
     */
    public function draftMediaList(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $draft] = $this->resolveDraft($request);
        $folder = $this->draftMedia()->folder($directory->getFlexType(), $draft);

        $items = is_dir($folder) ? $this->draftMediaItems($folder) : [];

        return ApiResponse::create($this->getSerializer()->serializeCollection($items));
    }

    /**
     * POST /flex-objects/{type}/drafts/{draft}/media — Upload file(s) before the object exists.
     *
     * The same upload checks as object media apply. The draft belongs to the user who uploaded to it first, and
     * drafts older than a day are removed whenever a draft upload happens.
     */
    public function draftMediaUpload(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $draft] = $this->resolveDraft($request);
        $type = $directory->getFlexType();
        $drafts = $this->draftMedia();

        $drafts->prune();

        $uploadedFiles = $this->flattenUploadedFiles($request->getUploadedFiles());
        if ($uploadedFiles === []) {
            throw new ValidationException('No files were uploaded.');
        }

        $settings = $this->parseUploadFieldSettings($request);

        // The object's data file will share the media folder, so its name can't be used for an upload.
        $reserved = $this->reservedMediaName($directory);
        foreach ($uploadedFiles as $file) {
            $name = basename((string) $file->getClientFilename());
            if ($reserved !== null && strcasecmp($name, $reserved) === 0) {
                throw new ValidationException("'{$name}' is reserved for the object's own data.");
            }
        }

        try {
            $folder = $drafts->open($type, $draft, (string) $this->getUser($request)->get('username'));
        } catch (\RuntimeException $e) {
            throw new ValidationException($e->getMessage());
        }

        // The names the files were stored under: random_name and avoid_overwriting can change them.
        $uploadedNames = [];
        foreach ($uploadedFiles as $file) {
            $uploadedNames[] = $this->processUploadedFile($file, $folder, $settings);
        }

        // `data` stays the whole draft's media list; `meta.uploaded` names the files of this request.
        return ApiResponse::create(
            $this->getSerializer()->serializeCollection($this->draftMediaItems($folder)),
            201,
            ['Location' => $this->getApiBaseUrl() . '/flex-objects/' . $type . '/drafts/' . $draft . '/media'],
            ['uploaded' => $uploadedNames],
        );
    }

    /**
     * DELETE /flex-objects/{type}/drafts/{draft}/media/{filename} — Remove a file from a draft.
     */
    public function draftMediaDelete(ServerRequestInterface $request): ResponseInterface
    {
        [$directory, $draft] = $this->resolveDraft($request);
        $filename = $this->getSafeFilename($request);
        $folder = $this->draftMedia()->folder($directory->getFlexType(), $draft);

        $path = $folder . '/' . $filename;
        if (!is_file($path) || is_link($path)) {
            throw new NotFoundException("Media file '{$filename}' not found in this draft.");
        }

        unlink($path);
        if (is_file($path . '.meta.yaml')) {
            unlink($path . '.meta.yaml');
        }

        return ApiResponse::noContent();
    }

    /**
     * Resolve the directory and draft id of a draft media route: `create` permission, a directory whose objects
     * have their own media folder, a UUID v4 draft id, and a draft that is new or the caller's own.
     *
     * @return array{0: FlexDirectory, 1: string}
     */
    private function resolveDraft(ServerRequestInterface $request): array
    {
        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'create');

        if (!$this->supportsObjectMedia($directory)) {
            throw new ValidationException(
                'This directory does not support per-object media. Object media requires folder-based storage.',
            );
        }

        $draft = $this->assertDraftUsable($directory, (string) $this->getRouteParam($request, 'draft'), $request);

        return [$directory, $draft];
    }

    /**
     * @return string The draft id, lower case.
     */
    private function assertDraftUsable(FlexDirectory $directory, string $draft, ServerRequestInterface $request): string
    {
        if (!DraftMedia::isValidId($draft)) {
            throw new \Grav\Plugin\Api\Exceptions\ApiException(400, 'Bad Request', 'The draft id must be a UUID v4.');
        }
        $draft = strtolower($draft);

        $username = (string) $this->getUser($request)->get('username');
        if ($username === '' || !$this->draftMedia()->isUsableBy($directory->getFlexType(), $draft, $username)) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException('This draft belongs to another user.');
        }

        return $draft;
    }

    /**
     * Move a draft's files into the new object's media folder and drop the draft. A failure here leaves the object
     * saved and the draft in place (nothing is deleted), and the names of the files that did not move are
     * returned so the create response can say so.
     *
     * @return list<string> Names of the draft files that could not be moved.
     */
    private function adoptDraftMedia(FlexDirectory $directory, string $draft, FlexObjectInterface $object): array
    {
        try {
            $result = $this->draftMedia()->moveTo(
                $directory->getFlexType(),
                $draft,
                $this->resolveMediaFolder($object),
                fn (string $name): bool => $this->isObjectDataFile($object, $name),
            );
        } catch (\Throwable $e) {
            if (isset($this->grav['log'])) {
                $this->grav['log']->warning(sprintf('Flex: could not move draft media of %s: %s', $directory->getFlexType(), $e->getMessage()));
            }

            // The target folder could not be prepared: every file is still in the draft.
            try {
                return $this->draftMedia()->files($directory->getFlexType(), $draft);
            } catch (\Throwable) {
                return [];
            }
        }

        if ($result['moved'] !== []) {
            $this->fireAdminEvent('onAdminAfterAddMedia', ['object' => $object]);
        }
        if ($result['failed'] !== [] && isset($this->grav['log'])) {
            $this->grav['log']->warning(sprintf('Flex: draft media of %s was not moved: %s', $directory->getFlexType(), implode(', ', $result['failed'])));
        }

        return $result['failed'];
    }

    /**
     * Name of the data file a new object will keep in its media folder (folder storage), or null when the data
     * lives elsewhere.
     */
    private function reservedMediaName(FlexDirectory $directory): ?string
    {
        try {
            $storage = $directory->getStorage();
            $media = $storage->getMediaPath(self::PROBE_KEY);
            if ($media === null || !method_exists($storage, 'getPathFromKey')) {
                return null;
            }
            $path = (string) $storage->getPathFromKey(self::PROBE_KEY);

            return dirname($path) === $media ? basename($path) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The media of a draft folder.
     *
     * @return iterable<mixed>
     */
    protected function draftMediaItems(string $folder): iterable
    {
        return (new Media($folder))->all();
    }

    private function draftMedia(): DraftMedia
    {
        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $root = $locator->findResource('tmp://', true, true);
        if (!is_string($root) || $root === '') {
            throw new ValidationException('The tmp folder is not available for draft media.');
        }

        return new DraftMedia(rtrim($root, '/') . '/flex-objects/drafts');
    }

    /**
     * Check if a user is authorized for an action on a Flex directory.
     *
     * Delegates to {@see DirectoryPermission} so this check stays in sync with
     * the sidebar registration in flex-objects.php.
     */
    private function isDirectoryAuthorized(FlexDirectory $directory, string $action, UserInterface $user, ?ServerRequestInterface $request = null): bool
    {
        // API-key scope cap first, as requireFlexPermission() does. Without it a
        // key scoped to one directory could list every other directory and read
        // related records in a detail panel, because the super-admin
        // short-circuit below reads the account behind the key.
        if ($request !== null && !$this->flexScopeAllows($request, $directory, $action)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return DirectoryPermission::isAuthorized($directory, $action, $user, $this->getPermissionResolver());
    }

    // ─── Helpers ───────────────────────────────────────────────

    /**
     * Resolve the {key} route param to an existing object or throw a 404.
     */
    private function resolveObject(FlexDirectory $directory, ServerRequestInterface $request): FlexObjectInterface
    {
        $key = $this->getRouteParam($request, 'key');
        $object = $key !== null && $key !== '' ? $directory->getObject($key) : null;

        if (!$object) {
            $type = $directory->getFlexType();
            throw new NotFoundException("Object '{$key}' not found in '{$type}'.");
        }

        return $object;
    }

    /**
     * Resolve an object's media folder to an absolute, writable filesystem path.
     *
     * getMediaFolder() returns null for SimpleStorage directories (a single
     * shared file, no per-object folder) and a stream or webroot-relative
     * path for folder-stored ones. Normalize all cases to an absolute path.
     */
    private function resolveMediaFolder(FlexObjectInterface $object): string
    {
        $folder = method_exists($object, 'getMediaFolder') ? $object->getMediaFolder() : null;
        if (!$folder) {
            throw new ValidationException(
                'This directory does not support per-object media. '
                . 'Object media requires folder-based storage.',
            );
        }

        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        if ($locator->isStream($folder)) {
            // Resolve to the absolute writable path, even if it doesn't exist yet
            $resolved = $locator->findResource($folder, true, true);
            if ($resolved) {
                return $resolved;
            }
        }

        // Already absolute? Use as-is. Otherwise it is relative to the locator base, GRAV_WEBROOT, where user/ lives.
        if (str_starts_with($folder, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $folder)) {
            return $folder;
        }

        return rtrim(GRAV_WEBROOT, '/') . '/' . $folder;
    }

    /**
     * Filename of the object's own data file (e.g. `item.json`), or null when the
     * storage has no per-object file. Folder storage keeps it in the same folder
     * as the object's media, so it has to be told apart from the media itself.
     */
    private function objectDataFile(FlexObjectInterface $object): ?string
    {
        $directory = method_exists($object, 'getFlexDirectory') ? $object->getFlexDirectory() : null;
        $storage = $directory?->getStorage();
        if (!is_object($storage) || !method_exists($storage, 'getPathFromKey')) {
            return null;
        }

        $name = basename((string)$storage->getPathFromKey($object->getStorageKey()));

        return $name !== '' ? $name : null;
    }

    private function isObjectDataFile(FlexObjectInterface $object, string $filename): bool
    {
        $dataFile = $this->objectDataFile($object);

        return $dataFile !== null && strcasecmp($filename, $dataFile) === 0;
    }

    /**
     * The media in an object's folder, minus the object's own data file. Core's
     * Media class skips a page's `.md` the same way, but `json` is a media type,
     * so `item.json` would otherwise be listed (and offered for deletion).
     *
     * @return array<string,mixed>
     */
    private function objectMediaItems(FlexObjectInterface $object, string $folder): array
    {
        $items = (new Media($folder))->all();

        foreach (array_keys($items) as $name) {
            if ($this->isObjectDataFile($object, (string)$name)) {
                unset($items[$name]);
            }
        }

        return $items;
    }

    /**
     * Build a core-compatible `$files` delete map for object-local media that an
     * incoming update removes.
     *
     * Admin-next has no FormFlash queue, so a PATCH that drops a file from a
     * `type: file` field only rewrites the field value — the physical file is
     * never unlinked. This reproduces what classic admin's FlexForm::submit()
     * did: diff each media field's stored value against the incoming body and
     * hand core a `[$field => [$filename => null]]` map, which
     * FlexObject::update() feeds to setUpdatedMedia()/saveUpdatedMedia() to
     * delete the file when the object saves.
     *
     * Only self-owned (object folder) media is queued for deletion. A field
     * with a shared destination (e.g. `media://`, `user://`) is dereferenced
     * but left on disk, since the file may be used elsewhere.
     *
     * @param array<string,mixed> $body
     * @return array<string,array<string,null>>
     */
    private function collectRemovedMediaFiles(FlexObjectInterface $object, array $body): array
    {
        if (!method_exists($object, 'getBlueprint') || !method_exists($object, 'getNestedProperty')) {
            return [];
        }

        try {
            $items = $object->getBlueprint()->schema()->getState()['items'] ?? [];
        } catch (\Throwable $e) {
            return [];
        }

        $files = [];
        foreach ($items as $field => $settings) {
            if (!is_array($settings)) {
                continue;
            }

            $type = $settings['type'] ?? '';
            $isMedia = in_array($type, ['avatar', 'file', 'pagemedia'], true)
                || array_key_exists('destination', $settings);
            if (!$isMedia) {
                continue;
            }

            // Only physically delete object-local media. A shared destination
            // is dereferenced but kept on disk (matches getFieldSettings()'s
            // `self` resolution in core's FlexMediaTrait).
            $destination = rtrim((string)($settings['destination'] ?? ''), '/');
            if (!in_array($destination, ['', '@self', 'self@', '@self@'], true)) {
                continue;
            }

            // Skip fields the client didn't send — a partial update must not
            // read an absent field as "every file removed".
            if (!$this->bodyHasField($body, (string)$field)) {
                continue;
            }

            $stored = $this->mediaFileBasenames($object->getNestedProperty((string)$field));
            $incoming = $this->mediaFileBasenames($this->bodyGetField($body, (string)$field));

            foreach (array_keys(array_diff_key($stored, $incoming)) as $filename) {
                $files[(string)$field][$filename] = null;
            }
        }

        return $files;
    }

    /**
     * Normalize a file-field value (Grav's keyed `{ path: {name,...} }` format)
     * to a set of bare filenames, keyed by basename for O(1) diffing. Keying on
     * basename keeps the diff stable whether values are stored by full path or
     * by bare filename.
     *
     * @param mixed $value
     * @return array<string,true>
     */
    private function mediaFileBasenames($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $names = [];
        foreach ($value as $key => $info) {
            if (is_array($info)) {
                $name = $info['name'] ?? $info['path'] ?? (is_string($key) ? $key : '');
            } else {
                $name = is_string($key) ? $key : (string)$info;
            }

            $name = Utils::basename((string)$name);
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * Read a dot-notation field from a nested body array. Returns null if any
     * path segment is missing.
     *
     * @param array<string,mixed> $body
     * @return mixed
     */
    private function bodyGetField(array $body, string $field)
    {
        $current = $body;
        foreach (explode('.', $field) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }

        return $current;
    }

    /**
     * Whether the incoming body explicitly carries a value for a dot-notation
     * field (even if null/empty), so partial updates skip untouched fields.
     *
     * @param array<string,mixed> $body
     */
    private function bodyHasField(array $body, string $field): bool
    {
        $current = $body;
        foreach (explode('.', $field) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return false;
            }
            $current = $current[$part];
        }

        return true;
    }

    private function getFlex(): Flex
    {
        $flex = $this->grav['flex_objects'];
        // Objects load in their source language unless a handler asks for another with `?lang=`.
        $this->pinContentLanguages($flex->getDirectories());

        return $flex;
    }

    private function resolveDirectory(?string $type): FlexDirectory
    {
        if (!$type) {
            throw new NotFoundException('Flex directory type is required.');
        }

        $flex = $this->getFlex();
        $directory = $flex->getDirectory($type);

        if (!$directory || !$directory->isEnabled()) {
            throw new NotFoundException("Flex directory '{$type}' not found or not enabled.");
        }

        return $directory;
    }

    /**
     * Refuse a generic Flex write to a user/group directory. Those types carry
     * privilege-bearing fields (password, access, state, groups) and have
     * dedicated API controllers that gate them; the generic route does not.
     * See DEDICATED_WRITE_ONLY_TYPES / GHSA-pc8m-jxvh-vmrc.
     */
    private function assertGenericWriteAllowed(FlexDirectory $directory): void
    {
        $this->assertNotMigrating($directory);

        if (in_array($directory->getFlexType(), self::DEDICATED_WRITE_ONLY_TYPES, true)) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException(
                "The '{$directory->getFlexType()}' directory must be modified through its dedicated API endpoint.",
            );
        }
    }

    /**
     * `migrate-storage` is moving this directory: 503 until it is done (see MigrationState).
     */
    private function assertNotMigrating(FlexDirectory $directory): void
    {
        $lock = \Grav\Plugin\FlexObjects\Migration\MigrationState::frozen($directory->getFlexType(), $this->grav);
        if ($lock !== null) {
            $e = new \Grav\Plugin\FlexObjects\Migration\StorageMigratingException($directory->getFlexType(), $lock);
            throw new \Grav\Plugin\Api\Exceptions\ApiException(
                503,
                'Service Unavailable',
                $e->getMessage(),
                ['Retry-After' => (string)\Grav\Plugin\FlexObjects\Migration\StorageMigratingException::RETRY_AFTER],
                null,
                \Grav\Plugin\FlexObjects\Migration\StorageMigratingException::CODE,
            );
        }
    }

    /**
     * Refuse every generic Flex object route for a type that is served only by
     * its dedicated API controller. See DEDICATED_ONLY_TYPES.
     */
    private function assertGenericRouteAllowed(FlexDirectory $directory): void
    {
        if (in_array($directory->getFlexType(), self::DEDICATED_ONLY_TYPES, true)) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException(
                "The '{$directory->getFlexType()}' directory is only available through its dedicated API endpoint.",
            );
        }
    }

    /**
     * Check the directory-specific permission derived from the blueprint.
     *
     * Checks both api.* and admin.* prefixed permissions (OR logic) so users
     * with either grant can access the flex directory via the API.
     */
    private function requireFlexPermission(
        ServerRequestInterface $request,
        FlexDirectory $directory,
        string $action,
    ): void {
        // Every object, export and media route comes through here, so this is
        // the one place a dedicated-only type is turned away, super included.
        $this->assertGenericRouteAllowed($directory);

        $user = $this->getUser($request);

        // API-key scope cap (GHSA-x7hm). A key minted with a non-empty `scopes`
        // list is capped to exactly those permissions regardless of the owning
        // account's ACL. AbstractApiController::requirePermission() enforces this
        // before its own super-admin short-circuit, but the Flex CRUD/media/export
        // routes authorize against the directory blueprint instead of calling
        // requirePermission(), so the cap must be applied here too — before the
        // super-admin bypass below — or a narrowly-scoped key on a super account
        // would reach every Flex directory.
        $this->requireFlexScope($request, $directory, $action);

        if ($this->isSuperAdmin($user)) {
            return;
        }

        // Check API access
        if (!$this->hasPermission($user, 'api.access')) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException('API access is not enabled for this user.');
        }

        if ($this->hasDirectoryPermission($directory, $action, $user)) {
            return;
        }

        $permissions = $directory->getConfig('admin.permissions');
        if (!$permissions) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException(
                "Missing required permission for '{$directory->getFlexType()}'.",
            );
        }

        // None matched — report the first prefix for a clear error
        $prefix = array_key_first($permissions);
        throw new \Grav\Plugin\Api\Exceptions\ForbiddenException("Missing required permission: {$prefix}.{$action}");
    }

    /**
     * Non-throwing form of requireFlexPermission() without the dedicated-route guard: the scope cap, super admin,
     * `api.access` and the directory permission, in that order.
     */
    private function hasFlexPermission(ServerRequestInterface $request, FlexDirectory $directory, string $action): bool
    {
        if (!$this->flexScopeAllows($request, $directory, $action)) {
            return false;
        }

        $user = $this->getUser($request);
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return $this->hasPermission($user, 'api.access') && $this->hasDirectoryPermission($directory, $action, $user);
    }

    /**
     * The directory-level permission from the blueprint.
     *
     * Blueprints may define both admin.* and api.* permissions — any registered
     * prefix grants the action (OR logic). A directory whose `flex.<type>` group
     * was generated from a blueprint without `config.admin` also accepts the old
     * generic `admin.flex-object.<action>` grant it was reached with before.
     */
    private function hasDirectoryPermission(FlexDirectory $directory, string $action, UserInterface $user): bool
    {
        $permissions = $directory->getConfig('admin.permissions');
        if (!$permissions) {
            // No blueprint-defined permissions: defer to core's authorization
            // rules (admin.flex-object.<action>) rather than allowing access.
            // Mirrors the gate used by directories() when listing directories.
            return (bool) $directory->isAuthorized($action, 'admin', $user);
        }

        $denied = false;
        foreach ($permissions as $prefix => $config) {
            $state = $this->resolvePermission($user, $prefix . '.' . $action);
            if ($state === true) {
                return true;
            }
            $denied = $denied || $state === false;
        }

        // The old generic grant only stands in while the group's own rule is unset: an explicit deny stays a deny.
        if ($denied) {
            return false;
        }

        $legacy = method_exists($directory, 'getLegacyAuthorizeRule') ? $directory->getLegacyAuthorizeRule('admin', $action) : null;

        return $legacy !== null && $this->hasPermission($user, $legacy);
    }

    /**
     * A permission as the user's access map and groups state it: true, false (explicitly denied) or null (unset).
     */
    protected function resolvePermission(UserInterface $user, string $permission): ?bool
    {
        return $this->getPermissionResolver()->resolve($user, $permission);
    }

    /**
     * Enforce the API-key scope cap for a Flex directory action (GHSA-x7hm).
     *
     * When the request carries a non-empty `api_key_scopes` attribute, the key
     * is restricted to those scopes even on a super-admin account. The action is
     * allowed only if a scope permits at least one of the directory's candidate
     * permissions (`<prefix>.<action>` for each blueprint permission prefix, plus
     * the generic `admin.flex-object.<action>` fallback used when a directory
     * declares no permissions block). An empty or absent scope set (unscoped
     * keys, JWT, and session credentials) means full access, so this is a no-op.
     *
     * The scope-match logic mirrors AbstractApiController::scopesPermit(), which
     * is private in the API plugin; kept in sync deliberately.
     */
    private function requireFlexScope(
        ServerRequestInterface $request,
        FlexDirectory $directory,
        string $action,
    ): void {
        if (!$this->flexScopeAllows($request, $directory, $action)) {
            throw new \Grav\Plugin\Api\Exceptions\ForbiddenException(
                "API key is not authorized for the '{$action}' action on '{$directory->getFlexType()}'.",
            );
        }
    }

    /**
     * Non-throwing form of requireFlexScope(), for checks that skip or hide
     * rather than reject.
     */
    private function flexScopeAllows(ServerRequestInterface $request, FlexDirectory $directory, string $action): bool
    {
        $scopes = $request->getAttribute('api_key_scopes');
        if (!is_array($scopes) || $scopes === []) {
            return true;
        }

        $candidates = [];
        foreach (($directory->getConfig('admin.permissions') ?? []) as $prefix => $config) {
            $candidates[] = $prefix . '.' . $action;
        }
        // The generic grant only for a directory without permissions of its own or with a generated group, the
        // ones it still opens; a directory that declares its permissions is never reached through it.
        if ($candidates === [] || (method_exists($directory, 'getLegacyAuthorizeRule') && $directory->getLegacyAuthorizeRule('admin', $action) !== null)) {
            $candidates[] = 'admin.flex-object.' . $action;
        }

        foreach ($candidates as $permission) {
            if ($this->scopesPermitPermission($scopes, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a non-empty API-key scope list grants a permission. A scope grants
     * its own permission and everything beneath it (`api.contacts` covers
     * `api.contacts.read`); `*` grants everything. Mirrors
     * AbstractApiController::scopesPermit() (see GHSA-x7hm).
     *
     * @param array<int, mixed> $scopes
     */
    private function scopesPermitPermission(array $scopes, string $permission): bool
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || $scope === '') {
                continue;
            }
            if ($scope === '*' || $scope === $permission || str_starts_with($permission, $scope . '.')) {
                return true;
            }
        }

        return false;
    }

    private function serializeObject(FlexObjectInterface $object): array
    {
        $data = $object->jsonSerialize();

        return array_merge(
            ['key' => $object->getKey(), '__meta' => $this->objectMeta($object)],
            is_array($data) ? $data : [],
        );
    }

    /**
     * Read-only metadata for the admin "object info" panel: the identifier used
     * in code snippets plus where the object lives on disk. Returned under the
     * reserved `__meta` key so the admin can show it without it ever becoming
     * part of the saved object data.
     *
     * @return array<string, string>
     */
    private function objectMeta(FlexObjectInterface $object): array
    {
        $meta = [
            'type' => $object->getFlexType(),
            'key' => $object->getKey(),
            'storageKey' => $object->getStorageKey(),
        ];

        // Storage folder comes from the media trait, not the object interface,
        // so guard it — some storages return null until the object is saved.
        if (method_exists($object, 'getStorageFolder')) {
            $folder = $object->getStorageFolder();
            if ($folder) {
                $meta['storagePath'] = $folder;
            }
        }

        return $meta;
    }

    /**
     * @param mixed $user
     * @return array<string, mixed>
     */
    private function serializeDirectoryMetadata(FlexDirectory $directory, $user, ?ServerRequestInterface $request = null): array
    {
        $config = $directory->getConfig('admin') ?? [];
        $menu = $config['menu']['list'] ?? [];

        // Resolve the display type (and, for choice fields, the value→label
        // option map) for each list column so the frontend can render typed
        // cells — datetimes as dates, selects as labels — instead of raw
        // stored values. A list column's own `field.type` wins over the
        // edit-form field type so a list-only `datetime` column isn't
        // mis-reported as `text`.
        $list = $config['list'] ?? [];
        $listFields = $list['fields'] ?? [];
        [$fieldTypes, $fieldOptions] = $this->describeListFields($directory, $listFields, $request);
        $detail = $this->normalizeDetailConfig($directory, $list['detail'] ?? null, $user, $request);
        if ($detail !== null) {
            $list['detail'] = $detail;
        }

        return [
            'type'          => $directory->getFlexType(),
            'title'         => $this->flexDirectoryTitle($directory, $menu['title'] ?? null),
            'description'   => $this->flexDirectoryDescription($directory),
            'icon'          => $menu['icon'] ?? 'fa-file',
            'list'          => $this->translateConfigLabels($this->flexListColumnLabels($directory->getFlexType(), $list)),
            'edit'          => $this->translateConfigLabels($config['edit'] ?? []),
            'search'        => $directory->getConfig('data.search') ?? [],
            'field_types'   => $fieldTypes,
            'field_options' => $fieldOptions,
            'export'        => $this->translateConfigLabels($config['export'] ?? []),
        ];
    }

    /**
     * Resolve field display metadata for Admin Next's Flex list renderer.
     *
     * @param array<string, mixed> $listFields
     * @return array{0: array<string, string>, 1: array<string, array<string, string>>}
     */
    private function describeListFields(FlexDirectory $directory, array $listFields, ?ServerRequestInterface $request = null): array
    {
        $fieldTypes = [];
        $fieldOptions = [];

        try {
            $blueprint = $directory->getBlueprint();
            $formFields = $blueprint->fields();
            // The options of a column the caller can't read stay out, as they do in the metadata's fields.
            $access = FieldAccess::fromFields($formFields, [], [], [], $request !== null ? $this->securityCheck($request) : null);
            $schema = null;
            foreach ($listFields as $fieldName => $listFieldCfg) {
                $listDef = (array) ($listFieldCfg['field'] ?? []);
                $formDef = $formFields[$fieldName] ?? null;
                if ($formDef === null) {
                    // A field inside tabs, a section or columns isn't a
                    // top-level form field: the schema holds every field by
                    // its data name, however deeply the form nests it.
                    $schema ??= $blueprint->schema();
                    $formDef = $schema->get((string) $fieldName);
                }
                $formDef = (array) ($formDef ?? []);

                $fieldTypes[$fieldName] = $listDef['type'] ?? $formDef['type'] ?? 'text';

                $options = $listDef['options'] ?? $formDef['options'] ?? null;
                $normalized = $access->isBlocked((string) $fieldName) ? null : $this->normalizeOptionLabels($options, true, $directory->getFlexType(), (string) $fieldName);
                if ($normalized !== null) {
                    $fieldOptions[$fieldName] = $normalized;
                }
            }
        } catch (\Exception $e) {
            // Non-critical: callers can still render raw values.
        }

        return [$fieldTypes, $fieldOptions];
    }

    /**
     * Normalize config.admin.list.detail into a self-contained Admin Next
     * contract. The accepted YAML shape mirrors the classic-admin PR:
     *
     * detail.fields:
     * - omitted: use the child type list fields as-is
     * - true: include the child list field as-is
     * - false: hide the field
     * - object: merge overrides on top of the child list field definition
     *
     * @param mixed $detail
     * @param mixed $user
     * @return array<string, mixed>|null
     */
    private function normalizeDetailConfig(FlexDirectory $directory, $detail, $user, ?ServerRequestInterface $request = null): ?array
    {
        if (!is_array($detail) || empty($detail['enabled'])) {
            return null;
        }

        $relation = (array) ($detail['relation'] ?? []);
        $relatedType = (string) ($relation['type'] ?? '');
        $localKey = (string) ($relation['local_key'] ?? '');
        $foreignKey = (string) ($relation['foreign_key'] ?? '');
        if ($relatedType === '' || $localKey === '' || $foreignKey === '') {
            return null;
        }

        $relatedDirectory = $this->getFlex()->getDirectory($relatedType);
        if (!$relatedDirectory || !$relatedDirectory->isEnabled()) {
            return null;
        }

        if (!$this->isDirectoryAuthorized($relatedDirectory, 'list', $user, $request)) {
            return null;
        }

        $actionsEnabled = (bool) ($detail['actions'] ?? false);
        $canEdit = $actionsEnabled
            && $this->hasAdminNextFlexEditRoute($relatedDirectory)
            && $this->isDirectoryAuthorized($relatedDirectory, 'update', $user, $request);
        $canDelete = $actionsEnabled
            && $this->isDirectoryAuthorized($relatedDirectory, 'delete', $user, $request);

        $fields = $this->resolveDetailFields($relatedDirectory, $detail['fields'] ?? null);
        [$fieldTypes, $fieldOptions] = $this->describeListFields($relatedDirectory, $fields, $request);
        $relatedOptions = $relatedDirectory->getConfig('admin.list.options') ?? [];
        $sort = $this->normalizeSortConfig($relation['sort'] ?? ($relatedOptions['order'] ?? []));

        return [
            'enabled'       => true,
            'label'         => $detail['label'] ?? $this->flexTitleText($relatedDirectory),
            'title'         => $detail['title'] ?? ($detail['label'] ?? $this->flexTitleText($relatedDirectory)),
            'icon'          => $detail['icon'] ?? 'fa-list',
            'limit'         => max(1, (int) ($detail['limit'] ?? ($relatedOptions['per_page'] ?? 10))),
            'actions'       => $canEdit || $canDelete,
            'can_edit'      => $canEdit,
            'can_delete'    => $canDelete,
            'relation'      => [
                'type'        => $relatedType,
                'local_key'   => $localKey,
                'foreign_key' => $foreignKey,
                'sort'        => $sort,
            ],
            'fields'        => $fields,
            'field_types'   => $fieldTypes,
            'field_options' => $fieldOptions,
        ];
    }

    private function hasAdminNextFlexEditRoute(FlexDirectory $directory): bool
    {
        if (in_array($directory->getFlexType(), self::ADMIN_NEXT_DEDICATED_TYPES, true)) {
            return false;
        }

        $config = $directory->getConfig('admin');

        return is_array($config) && $config !== [] && empty($config['disabled']);
    }

    /**
     * @param mixed $fields
     * @return array<string, mixed>
     */
    private function resolveDetailFields(FlexDirectory $directory, $fields): array
    {
        $defaultFields = $directory->getConfig('admin.list.fields') ?? [];

        if (!is_array($fields) || $fields === []) {
            return $defaultFields;
        }

        $resolved = [];
        foreach ($fields as $key => $options) {
            if (is_int($key)) {
                $key = is_string($options) ? $options : null;
                $options = true;
            }

            if (!$key || $options === false || $options === null) {
                continue;
            }

            $base = (array) ($defaultFields[$key] ?? []);
            if ($options === true) {
                $resolved[$key] = $base;
                continue;
            }

            if (!is_array($options)) {
                continue;
            }

            $resolved[$key] = $base ? array_replace_recursive($base, $options) : $options;
        }

        return $resolved;
    }

    /**
     * @param mixed $sort
     * @return array{by?: string, dir?: string}
     */
    private function normalizeSortConfig($sort): array
    {
        if (!is_array($sort)) {
            return [];
        }

        if (isset($sort['by'])) {
            $field = (string) $sort['by'];
            $dir = strtolower((string) ($sort['dir'] ?? 'asc'));

            return $field !== '' ? ['by' => $field, 'dir' => $dir === 'desc' ? 'desc' : 'asc'] : [];
        }

        foreach ($sort as $field => $dir) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            $dir = strtolower((string) $dir);

            return ['by' => $field, 'dir' => $dir === 'desc' ? 'desc' : 'asc'];
        }

        return [];
    }

    /**
     * @param array<string, array<string, mixed>> $filters Parsed by {@see ListFilters::parse()}.
     * @param array<string, FlexRelation> $relations Relation fields of the directory, read as the index stores them.
     */
    private function applyFilters(FlexCollectionInterface $collection, array $filters, FieldAccess $access, array $relations = []): FlexCollectionInterface
    {
        return $collection->filter(function (FlexObjectInterface $object) use ($filters, $access, $relations): bool {
            foreach ($filters as $field => $conditions) {
                $field = (string) $field;
                // The value as a column would return it: an array without the blocked paths inside it.
                $value = $access->columnValue($field, $this->comparedValue($object, $field, $relations[$field] ?? null));
                if (!ListFilters::matches($value, $conditions, $access->isBoolean($field))) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * An object's value for a field as filters and sorting compare it. A relation field is read the way core's index
     * stores it ({@see FlexRelation::indexValue()}: string keys, a comma-separated string split into a list), so a
     * filter or a sort on it finds the same rows in the same order whether it reads the index or the objects.
     */
    private function comparedValue(FlexObjectInterface $object, string $field, ?FlexRelation $relation): mixed
    {
        $value = $this->getObjectValue($object, $field);

        return $relation !== null ? FlexRelation::indexValue($value, $relation->multiple) : $value;
    }

    /**
     * An object's value for a field name. Credentials and tokens (see {@see FieldAccess::forbiddenNames()}) are never
     * returned, whatever the object class does for them: the form value of an account hides them and the plain
     * property read below would not.
     */
    private function getObjectValue(FlexObjectInterface $object, string $field): mixed
    {
        if ($field === 'key' || $field === 'id') {
            return $object->getKey();
        }

        if (FieldAccess::isForbiddenName($field)) {
            return null;
        }

        if (method_exists($object, 'getFormValue')) {
            $value = $object->getFormValue($field);
            if ($value !== null) {
                return $value;
            }
        }

        if (method_exists($object, 'getNestedProperty')) {
            $value = $object->getNestedProperty($field);
            if ($value !== null) {
                return $value;
            }
        }

        return $object->getProperty($field);
    }

    private function serializeForList(FlexObjectInterface $object, array $listFields, ?array $detail, array $mediaColumns, FieldAccess $access, bool $mayRead = false): array
    {
        $data = ['key' => $object->getKey()];

        if ($listFields) {
            foreach ($listFields as $field) {
                // Never a credential, a token, a password field or one `security@` takes away, even when a blueprint
                // lists it as a column.
                if ($access->isBlocked((string) $field)) {
                    $data[$field] = null;
                    continue;
                }

                // A directory whose storage nests its data (FolderStorage with a
                // MarkdownFormatter keeps everything under `header`) has to declare
                // its list columns as dotted paths, and getProperty() only ever
                // reads the top level. Fall back to the nested lookup, but only
                // when the flat read came back null: the built-in directories then
                // keep resolving exactly what they resolve today, and a column that
                // legitimately holds `false` is never re-read (#237).
                $value = $object->getProperty($field);
                if ($value === null) {
                    $value = $object->getNestedProperty($field);
                }

                // A column that holds other fields (a `list`) loses the blocked ones inside it.
                $value = $access->columnValue((string) $field, $value);
                $data[$field] = $value;

                if (in_array($field, $mediaColumns, true)) {
                    $preview = $this->listMediaPreview($object, (string) $field, $value);
                    if ($preview !== null) {
                        $data['__media'][$field] = $preview;
                    }
                }
            }
        } elseif ($mayRead && !$access->hasFailed()) {
            // No list config: all the data, minus the secret and hidden fields every other endpoint leaves out.
            // Only for callers who may read objects; a list-only caller, or any caller when the blueprint could not
            // be initialised, gets the keys alone.
            $all = $object->jsonSerialize();
            if (is_array($all)) {
                $data = array_merge($data, $access->stripRow($all));
            }
        }

        if ($detail) {
            $localKey = $detail['relation']['local_key'];
            $localValue = $access->columnValue($localKey, $this->getObjectValue($object, $localKey));
            if ($localValue !== null && $localValue !== '') {
                $data['__detail'] = [
                    'type'       => $detail['relation']['type'],
                    'title'      => $this->translateLabel((string) $detail['title']),
                    'label'      => $this->translateLabel((string) $detail['label']),
                    'filter'     => [$detail['relation']['foreign_key'] => $localValue],
                    'limit'      => $detail['limit'],
                    'sort'       => $detail['relation']['sort'],
                    'actions'    => $detail['actions'],
                    'can_edit'   => $detail['can_edit'],
                    'can_delete' => $detail['can_delete'],
                ];
            }
        }

        return $data;
    }

    /**
     * List field types whose stored value names files: a column of one of
     * these types gets a preview of its first image in the list (admin2#235).
     */
    private const LIST_MEDIA_TYPES = ['file', 'avatar', 'pagemedia', 'filepicker', 'pagemediaselect'];

    /**
     * The list columns that point at a media field.
     *
     * @param array<string, mixed> $listFields
     * @return list<string>
     */
    private function listMediaColumns(FlexDirectory $directory, array $listFields): array
    {
        [$fieldTypes] = $this->describeListFields($directory, $listFields);

        $columns = [];
        foreach ($fieldTypes as $field => $type) {
            if (in_array($type, self::LIST_MEDIA_TYPES, true)) {
                $columns[] = (string) $field;
            }
        }

        return $columns;
    }

    /**
     * Preview of a media column for the list: the first image's thumbnail,
     * the first file's name, and how many files the field holds. The files
     * are looked up in the field's own media (the object's folder, or the
     * field's destination), so a stale entry for a deleted file is skipped.
     *
     * @param mixed $value
     * @return array{name: string, url: string, thumbnail_url: string|null, image: bool, count: int}|null
     */
    private function listMediaPreview(FlexObjectInterface $object, string $field, $value): ?array
    {
        $names = $this->listMediaNames($value);
        if ($names === [] || !method_exists($object, 'getMediaField')) {
            return null;
        }

        try {
            $media = $object->getMediaField($field);
        } catch (\Throwable $e) {
            return null;
        }
        if ($media === null) {
            return null;
        }

        $first = null;
        $count = 0;
        foreach ($names as $name) {
            $medium = $media[$name] ?? null;
            if ($medium === null) {
                continue;
            }
            $count++;
            $item = $this->getSerializer()->serialize($medium);
            $isImage = str_starts_with((string) ($item['type'] ?? ''), 'image/');
            if ($first === null || ($isImage && !$first['image'])) {
                $first = [
                    'name'          => (string) $item['filename'],
                    'url'           => (string) $item['url'],
                    'thumbnail_url' => $item['thumbnail_url'] ?? null,
                    'image'         => $isImage,
                ];
            }
        }

        return $first === null ? null : $first + ['count' => $count];
    }

    /**
     * File names stored in a media field's value: a file field keeps a map of
     * `path => {name, path, type, size}`, a picker keeps a bare file name.
     *
     * @param mixed $value
     * @return list<string>
     */
    private function listMediaNames($value): array
    {
        if (is_string($value)) {
            $value = $value === '' ? [] : [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $names = [];
        foreach ($value as $key => $entry) {
            if (is_array($entry)) {
                $name = $entry['name'] ?? (is_string($key) ? basename($key) : null);
            } else {
                $name = is_string($entry) ? $entry : null;
            }
            if (is_string($name) && $name !== '') {
                $names[] = basename($name);
            }
        }

        return array_values(array_unique($names));
    }
}
