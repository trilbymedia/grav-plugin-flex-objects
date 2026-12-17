<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects;

use Grav\Common\Config\Config;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\Utils;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexCommonInterface;
use Grav\Framework\Flex\Interfaces\FlexDirectoryInterface;
use Grav\Framework\Flex\Interfaces\FlexInterface;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;

/**
 * Class Flex
 * @package Grav\Plugin\FlexObjects
 */
class Flex implements FlexInterface
{
    /** @var FlexInterface */
    protected $flex;
    /** @var array */
    protected $adminRoutes;
    /** @var array */
    protected $adminMenu;
    /** @var array */
    protected $managed;
    /** @var array<string, string> Alternate URLs of the page being rendered, by `hreflang`. */
    protected $alternates = [];

    /**
     * @param bool $newToOld
     * @return array
     * @internal
     */
    public static function getLegacyBlueprintMap(bool $newToOld = true): array
    {
        $map = [
            'blueprints://flex-objects/pages.yaml' => 'blueprints://flex-objects/grav-pages.yaml',
            'blueprints://flex-objects/user-accounts.yaml' => 'blueprints://flex-objects/grav-accounts.yaml',
            'blueprints://flex-objects/user-groups.yaml' => 'blueprints://flex-objects/grav-user-groups.yaml'
        ];

        return $newToOld ? $map : array_flip($map);
    }

    /**
     * Flex constructor.
     * @param FlexInterface $flex
     * @param array $types
     */
    public function __construct(FlexInterface $flex, array $types)
    {
        $this->flex = $flex;
        $this->managed = [];

        $legacy = static::getLegacyBlueprintMap(false);
        foreach ($types as $blueprint) {
            // Backwards compatibility to v1.0.0-rc.3
            $blueprint = $legacy[$blueprint] ?? $blueprint;

            $type = Utils::basename((string)$blueprint, '.yaml');
            if ($type) {
                $this->managed[] = $type;
            }
        }
    }

    /**
     * @param string $type
     * @param string $blueprint
     * @param array  $config
     * @return $this
     */
    public function addDirectoryType(string $type, string $blueprint, array $config = [])
    {
        $this->flex->addDirectoryType($type, $blueprint, $config);

        return $this;
    }

    /**
     * @param FlexDirectory $directory
     * @return $this
     */
    public function addDirectory(FlexDirectory $directory)
    {
        $this->flex->addDirectory($directory);

        return $this;
    }

    /**
     * @param string $type
     * @return bool
     */
    public function hasDirectory(string $type): bool
    {
        return $this->flex->hasDirectory($type);
    }

    /**
     * @param string[]|null $types
     * @param bool $keepMissing
     * @return array<FlexDirectoryInterface|null>
     */
    public function getDirectories(?array $types = null, bool $keepMissing = false): array
    {
        return $this->flex->getDirectories($types, $keepMissing);
    }

    /**
     * Get directories which are not hidden in the site.
     *
     * @return array
     */
    public function getDefaultDirectories(): array
    {
        $list = $this->getDirectories();
        foreach ($list as $type => $directory) {
            try {
                $hidden = $directory->getConfig('site.hidden', false);
            } catch (\Throwable $e) {
                // A blueprint that fails to load is not shown; the doctor reports it.
                $hidden = true;
            }
            if ($hidden) {
                unset($list[$type]);
            }
        }

        return $list;
    }

    /**
     * Whether a page may show the directory's objects on the site.
     *
     * The type can come from page content, so it has to name a directory that exists. A directory marked
     * `config.site.hidden` holds admin data (accounts, groups, pages): it shows only to a viewer who may list it.
     *
     * @param mixed $type
     * @return bool
     */
    public function isDirectoryViewable($type): bool
    {
        if (!is_string($type) || $type === '') {
            return false;
        }

        $directory = $this->getDirectory($type);
        if (!$directory || !$directory->isEnabled()) {
            return false;
        }

        if (true !== $directory->getConfig('site.hidden', false)) {
            return true;
        }

        try {
            return true === $directory->isAuthorized('list');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Add an alternate language version of the page being rendered: written into its `<head>` as
     * `<link rel="alternate" hreflang="..." href="...">` once the page is rendered. The object view adds one per
     * language a translated object is complete in (Grav 2.2.47).
     *
     * @param string $hreflang A language code, or `x-default`.
     * @param string $url An absolute URL.
     * @return void
     */
    public function addAlternateLink(string $hreflang, string $url): void
    {
        if (preg_match('/^(x-default|[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})?)$/D', $hreflang) && preg_match('#^https?://#i', $url)) {
            $this->alternates[$hreflang] = $url;
        }
    }

    /**
     * @return array<string, string> Alternate URLs by `hreflang`, see {@see addAlternateLink()}.
     */
    public function getAlternateLinks(): array
    {
        return $this->alternates;
    }

    /**
     * @param string $type
     * @return FlexDirectory|null
     */
    public function getDirectory(string $type): ?FlexDirectory
    {
        return $this->flex->getDirectory($type);
    }

    /**
     * @param string $type
     * @param array|null $keys
     * @param string|null $keyField
     * @return FlexCollectionInterface|null
     */
    public function getCollection(string $type, ?array $keys = null, ?string $keyField = null): ?FlexCollectionInterface
    {
        return $this->flex->getCollection($type, $keys, $keyField);
    }

    /**
     * @param array $keys
     * @param array $options            In addition to the options in getObjects(), following options can be passed:
     *                                  collection_class:   Class to be used to create the collection. Defaults to ObjectCollection.
     * @return FlexCollectionInterface
     * @throws \RuntimeException
     */
    public function getMixedCollection(array $keys, array $options = []): FlexCollectionInterface
    {
        return $this->flex->getMixedCollection($keys, $options);
    }

    /**
     * @param array $keys
     * @param array $options    Following optional options can be passed:
     *                          types:          List of allowed types.
     *                          type:           Allowed type if types isn't defined, otherwise acts as default_type.
     *                          default_type:   Set default type for objects given without type (only used if key_field isn't set).
     *                          keep_missing:   Set to true if you want to return missing objects as null.
     *                          key_field:      Key field which is used to match the objects.
     * @return array
     */
    public function getObjects(array $keys, array $options = []): array
    {
        return $this->flex->getObjects($keys, $options);
    }

    /**
     * @param string $key
     * @param string|null $type
     * @param string|null $keyField
     * @return FlexObjectInterface|null
     */
    public function getObject(string $key, ?string $type = null, ?string $keyField = null): ?FlexObjectInterface
    {
        return $this->flex->getObject($key, $type, $keyField);
    }

    /**
     * Every relation pointing at a type, hidden ones (`inverse: false`) included. Empty on Grav before 2.2.43.
     *
     * @param string $targetType
     * @return array<int, \Grav\Framework\Flex\FlexRelation>
     */
    public function getRelationsTo(string $targetType): array
    {
        return method_exists($this->flex, 'getRelationsTo') ? $this->flex->getRelationsTo($targetType) : [];
    }

    /**
     * Reverse relations of a type, keyed by their inverse name. Empty on Grav before 2.2.43.
     *
     * @param string $targetType
     * @return array<string, \Grav\Framework\Flex\FlexRelation>
     */
    public function getInverseRelations(string $targetType): array
    {
        return method_exists($this->flex, 'getInverseRelations') ? $this->flex->getInverseRelations($targetType) : [];
    }

    /**
     * @return int
     */
    public function count(): int
    {
        return $this->flex->count();
    }

    public function isManaged(string $type): bool
    {
        return \in_array($type, $this->managed, true);
    }

    /**
     * @return array
     */
    public function getAll(): array
    {
        $directories = $this->getDirectories($this->managed);
        $all = $this->getBlueprints();

        /** @var FlexDirectory $directory */
        foreach ($all as $type => $directory) {
            if (!isset($directories[$type])) {
                $directories[$type] = $directory;
            }
        }

        ksort($directories);

        return $directories;
    }

    /**
     * @return array
     */
    public function getBlueprints(): array
    {
        $params = [
            'pattern' => '|\.yaml|',
            'value' => 'Url',
            'recursive' => false,
            'folders' => false
        ];

        $directories = [];
        $all = Folder::all('blueprints://flex-objects', $params);
        foreach ($all as $url) {
            $type = Utils::basename($url, '.yaml');
            $directory = new FlexDirectory($type, $url);
            try {
                $hidden = $directory->getConfig('hidden') === true;
            } catch (\Throwable $e) {
                // A blueprint that fails to load stays in the list, so it can be found and fixed (see the doctor).
                $hidden = false;
            }
            if (!$hidden) {
                $directories[$type] = $directory;
            }
        }

        // Order blueprints by title (a title that can't be read falls back to the type), as a plain list like before.
        $titles = [];
        foreach ($directories as $type => $directory) {
            try {
                $titles[$type] = (string)$directory->getTitle();
            } catch (\Throwable $e) {
                $titles[$type] = (string)$type;
            }
        }
        $order = array_keys($directories);
        usort($order, static fn ($a, $b) => $titles[$a] <=> $titles[$b]);
        $directories = array_map(static fn ($type) => $directories[$type], $order);

        return $directories;
    }

    /**
     * @param string|object|null $type
     * @param array $params
     * @param string $extension
     * @return string
     */
    public function adminRoute($type = null, array $params = [], string $extension = ''): string
    {
        if (\is_object($type)) {
            $object = $type;
            if ($object instanceof FlexCommonInterface || $object instanceof FlexDirectory) {
                $type = $type->getFlexType();
            } else {
                return '';
            }
        } else {
            $object = null;
        }

        $routes = $this->getAdminRoutes();

        $grav = Grav::instance();

        /** @var Config $config */
        $config = $grav['config'];
        if (!Utils::isAdminPlugin()) {
            $parts = [
                trim($grav['base_url'], '/'),
                trim($config->get('plugins.admin.route'), '/')
            ];
        }

        if ($type && isset($routes[$type])) {
            if (!$routes[$type]) {
                // Directory has empty route.
                return '';
            }

            // Directory has it's own menu item.
            $parts[] = trim($routes[$type], '/');
        } else {
            if (empty($routes[''])) {
                // Default route has been disabled.
                return '';
            }

            // Use default route.
            $parts[] = trim($routes[''], '/');
            if ($type) {
                $parts[] = $type;
            }
        }

        // Append object key if available.
        if ($object instanceof FlexObject) {
            if ($object->exists()) {
                $parts[] = trim($object->getKey(), '/');
            } else {
                if ($object->hasKey()) {
                    $parts[] = trim($object->getKey(), '/');
                }
                $params = ['' => 'add'] + $params;
            }
        }

        $p = [];
        $separator = $config->get('system.param_sep');
        foreach ($params as $key => $val) {
            $p[] = $key . $separator . $val;
        }

        $parts = array_filter($parts, static function ($val) { return $val !== ''; });
        $route = '/' . implode('/', $parts);
        $extension = $extension ? '.' . $extension : '';

        return $route . $extension . ($p ? '/' . implode('/', $p) : '');
    }

    /**
     * @return array
     */
    public function getAdminRoutes(): array
    {
        if (null === $this->adminRoutes) {
            $routes = [];
            /** @var FlexDirectory $directory */
            foreach ($this->getDirectories() as $directory) {
                try {
                    $config = $directory->getConfig('admin');
                } catch (\Throwable $e) {
                    // A blueprint that fails to load has no route; the doctor reports it.
                    continue;
                }
                if (!$directory->isEnabled() || !empty($config['disabled'])) {
                    continue;
                }

                // Resolve route.
                $route = $config['router']['path']
                    ?? $config['menu']['list']['route']
                    ?? "/flex-objects/{$directory->getFlexType()}";

                $routes[$directory->getFlexType()] = $route;
            }

            $this->adminRoutes = $routes;
        }

        return $this->adminRoutes;
    }

    /**
     * @return array
     */
    public function getAdminMenuItems(): array
    {
        if (null === $this->adminMenu) {
            $routes = [];
            $count = 0;

            $directories = $this->getDirectories();
            /** @var FlexDirectory $directory */
            foreach ($directories as $directory) {
                // One blueprint that fails to load must not take the sidebar and boot data down with it; the
                // doctor reports it.
                try {
                    $config = $directory->getConfig('admin');
                    if (!$directory->isEnabled() || !empty($config['disabled'])) {
                        continue;
                    }
                    $type = $directory->getFlexType();
                    $items = $directory->getConfig('admin.menu') ?? [];
                    if ($items) {
                        foreach ($items as $view => $item) {
                            $item += [
                                'route' => '/' . $type,
                                'title' => $directory->getTitle(),
                                'icon' => 'fa fa-file',
                                'directory' => $type
                            ];
                            $routes[$type] = $item;
                        }
                    } else {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    continue;
                }
            }

            if ($count && !isset($routes[''])) {
                $routes[''] = ['route' => '/flex-objects'];
            }

            $this->adminMenu = $routes;
        }

        return $this->adminMenu;
    }
}
