<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Builder;

use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Plugin\Api\Services\ConfigStore;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Flex;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Throwable;
use function in_array;
use function is_array;
use function is_string;

/**
 * What the collection builder needs to know about the site, and the few things it changes outside the blueprint
 * file (the directory list, the cache). Kept apart from {@see BlueprintBuilder} so the builder's rules can be
 * tested against a site made up in the test.
 */
class BuilderSite
{
    /** A storage key used only to ask a storage where an object's files would go. */
    private const PROBE_KEY = '0123456789abcdef0123456789abcdef';

    /**
     * @param string[]|null $labelLanguages The admin language chain labels are shown in (null: the active site
     *                                      language).
     */
    public function __construct(protected readonly Grav $grav, protected readonly ?array $labelLanguages = null)
    {
    }

    /**
     * Absolute path of `user/blueprints/flex-objects`, the only folder the builder writes blueprints to. It may not
     * exist yet.
     */
    public function userBlueprintFolder(): string
    {
        return rtrim((string) $this->locator()->findResource('user://blueprints/flex-objects', true, true), '/');
    }

    /**
     * Absolute folder that holds the backups of one type's blueprint (it may not exist yet). `$type` has passed
     * {@see BuilderModel::TYPE_PATTERN}.
     */
    public function backupFolder(string $type): string
    {
        $data = rtrim((string) $this->locator()->findResource('user-data://', true, true), '/');

        return "{$data}/flex-objects/.blueprint-backups/{$type}";
    }

    /**
     * The blueprint behind a type, enabled or only available: `url` as registered, `path` the file it resolves to
     * (null when there is none), `enabled`, `managed` (enabled through `plugins.flex-objects.directories`, rather
     * than registered by core, another plugin or a theme) and the `directory`.
     *
     * @return array{url: string, path: ?string, enabled: bool, managed: bool, directory: FlexDirectory}|null
     */
    public function blueprintFor(string $type): ?array
    {
        $flex = $this->flex();
        $directory = $flex?->getDirectory($type);
        if ($directory instanceof FlexDirectory) {
            $url = $directory->getBlueprintFile();

            return [
                'url' => $url,
                'path' => $this->resolve($url),
                'enabled' => $directory->isEnabled(),
                'managed' => $flex->isManaged($type),
                'directory' => $directory,
            ];
        }

        foreach ($flex ? $flex->getBlueprints() : [] as $available) {
            if ($available instanceof FlexDirectory && $available->getFlexType() === $type) {
                $url = $available->getBlueprintFile();

                return ['url' => $url, 'path' => $this->resolve($url), 'enabled' => false, 'managed' => true, 'directory' => $available];
            }
        }

        return null;
    }

    /**
     * Whether any blueprint, enabled or available, in any location, already uses the type.
     */
    public function typeExists(string $type): bool
    {
        if ($this->blueprintFor($type) !== null) {
            return true;
        }
        $core = $this->grav['flex'] ?? null;
        if (is_object($core) && method_exists($core, 'getDirectory') && $core->getDirectory($type) !== null) {
            return true;
        }

        return $this->locator()->findResource("blueprints://flex-objects/{$type}.yaml") !== false;
    }

    /**
     * Collections a relation field may point at: every enabled directory except pages.
     *
     * @return list<array{type: string, title: string}>
     */
    public function relationTargets(): array
    {
        $list = [];
        foreach ($this->flex()?->getDirectories() ?? [] as $directory) {
            if (!$directory instanceof FlexDirectory || !$directory->isEnabled() || $directory->getFlexType() === 'pages') {
                continue;
            }
            try {
                $title = method_exists($directory, 'getTranslatedTitle') ? (string) $directory->getTranslatedTitle($this->labelLanguages) : (string) $directory->getTitle();
            } catch (Throwable) {
                $title = $directory->getFlexType();
            }
            $list[] = ['type' => $directory->getFlexType(), 'title' => $title];
        }
        usort($list, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return $list;
    }

    /**
     * The site's own settings for a type (`user/config/flex/<type>.yaml`).
     *
     * @return array<string, mixed>
     */
    public function siteConfig(string $type): array
    {
        $config = $this->grav['config']->get("flex.{$type}", []);

        return is_array($config) ? $config : [];
    }

    /**
     * Path of `user/config/flex/<type>.yaml` (or an environment's copy) when it exists.
     */
    public function siteConfigFile(string $type): ?string
    {
        $file = $this->locator()->findResource("config://flex/{$type}.yaml");

        return is_string($file) && $file !== '' ? $file : null;
    }

    /**
     * Whether the type's objects each keep a media folder (folder or database storage).
     */
    public function hasObjectMedia(string $type): bool
    {
        $directory = $this->blueprintFor($type)['directory'] ?? null;
        try {
            return $directory instanceof FlexDirectory && $directory->getMediaFolder(self::PROBE_KEY) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * How many objects an enabled directory holds, from its index; null when that can't be told.
     */
    public function objectCount(string $type): ?int
    {
        $found = $this->blueprintFor($type);
        if ($found === null || !$found['enabled']) {
            return null;
        }
        try {
            return \Grav\Plugin\FlexObjects\Storage\DirectoryStats::count($found['directory']);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Storages a new collection may use: files always, the database when its storage type is registered.
     *
     * @return list<string>
     */
    public function storages(): array
    {
        $list = ['files'];
        if (method_exists(FlexDirectoryConfig::class, 'getStorageType') && FlexDirectoryConfig::getStorageType('database') !== null) {
            $list[] = 'database';
        }

        return $list;
    }

    /**
     * The site's default language: the source language the builder writes when the first field becomes
     * translatable. `en` on a site without languages.
     */
    public function defaultLanguage(): string
    {
        try {
            $default = $this->grav['language']->getDefault();
        } catch (Throwable) {
            $default = null;
        }

        return is_string($default) && $default !== '' ? $default : 'en';
    }

    public function doctor(): Doctor
    {
        return new Doctor($this->grav);
    }

    /**
     * Clear the cache the way the API plugin's config save does.
     */
    public function clearCache(): void
    {
        $cache = $this->grav['cache'] ?? null;
        if (is_object($cache) && method_exists($cache, 'clearCache')) {
            $cache->clearCache('standard');
        }
    }

    /**
     * Add a blueprint to `plugins.flex-objects.directories`, keeping the ones enabled so far, through the API
     * plugin's config store: the layer Admin2's Enable writes through the plugin-config save route, including the
     * environment the request targets.
     */
    public function enable(string $url, ?ServerRequestInterface $request): void
    {
        $add = static function (array $directories) use ($url): array {
            $directories = array_values(array_filter($directories, 'is_string'));
            if (!in_array($url, $directories, true)) {
                $directories[] = $url;
            }

            return $directories;
        };

        if ($request !== null && class_exists(ConfigStore::class)) {
            $store = new ConfigStore($this->grav);
            $target = $store->targetFor($request);
            $data = $store->effective('plugins/flex-objects', $target);
            $data['directories'] = $add((array) ($data['directories'] ?? []));
            $store->save('plugins/flex-objects', $data, $target);
            $this->grav->fireEvent('onApiConfigUpdated', new Event(['scope' => 'plugins/flex-objects', 'data' => $data]));

            return;
        }

        // Without the API plugin's store (CLI, older API plugin): the base user/config file, as `bin/plugin
        // flex-objects new --enable` writes it.
        $config = $this->grav['config'];
        $directories = $add((array) $config->get('plugins.flex-objects.directories', []));
        $folder = $this->locator()->findResource('user://config', true);
        $file = YamlFile::instance($folder . '/plugins/flex-objects.yaml');
        $content = (array) $file->content();
        $content['directories'] = $directories;
        $file->save($content);
        $file->free();
        $config->set('plugins.flex-objects.directories', $directories);
    }

    private function resolve(string $url): ?string
    {
        $locator = $this->locator();
        if ($locator->isStream($url)) {
            // The locator remembers lookups, including misses, and the builder may have just written this file.
            $locator->clearCache($url);
            $path = $locator->findResource($url, true);
        } else {
            $path = $url;
        }

        return is_string($path) && $path !== '' && is_file($path) ? $path : null;
    }

    private function flex(): ?Flex
    {
        $flex = $this->grav['flex_objects'] ?? null;

        return $flex instanceof Flex ? $flex : null;
    }

    private function locator(): UniformResourceLocator
    {
        return $this->grav['locator'];
    }
}
