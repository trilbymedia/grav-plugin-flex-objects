<?php
namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Pages;
use Grav\Common\Page\Types;
use Grav\Common\Plugin;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Events\FlexRegisterEvent;
use Grav\Events\PermissionsRegisterEvent;
use Grav\Events\PluginsLoadedEvent;
use Grav\Framework\Acl\PermissionsReader;
use Grav\Framework\Flex\FlexDeletePlan;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexForm;
use Grav\Framework\Flex\Interfaces\FlexAuthorizeInterface;
use Grav\Framework\Flex\Interfaces\FlexInterface;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Form\Interfaces\FormInterface;
use Grav\Framework\Route\Route;
use Grav\Plugin\Api\PermissionResolver;
use Grav\Plugin\FlexObjects\Api\DirectoryPermission;
use Grav\Plugin\FlexObjects\Controllers\ObjectController;
use Grav\Plugin\FlexObjects\Database\FlexDb;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use Grav\Plugin\FlexObjects\FlexFormAuthorizer;
use Grav\Plugin\FlexObjects\FlexFormFactory;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Migration\StorageMigratingException;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Trash\TrashManager;
use Grav\Plugin\Form\Forms;
use Grav\Plugin\FlexObjects\Flex;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;
use function is_array;

/**
 * Class FlexObjectsPlugin
 * @package Grav\Plugin
 */
class FlexObjectsPlugin extends Plugin
{
    /** @var string */
    protected const MIN_GRAV_VERSION = '2.2.47';

    /** @var string The first Admin2 with the relation picker; blueprints.yaml asks for it with `if_installed`. */
    protected const MIN_ADMIN2_VERSION = '2.2.32';

    /** @var int[] */
    public $features = [
        'blueprints' => 1000,
    ];

    /**
     * True once Flex has been booted and FlexRegisterEvent has been handled.
     *
     * @var bool
     */
    protected $flexInitialized = false;

    /**
     * @return bool
     */
    public static function checkRequirements(): bool
    {
        return version_compare(GRAV_VERSION, static::MIN_GRAV_VERSION, '>=');
    }

    /**
     * @return array
     *
     * The getSubscribedEvents() gives the core a list of events
     *     that the plugin wants to listen to. The key of each
     *     array section is the event that the plugin listens to
     *     and the value (in the form of an array) contains the
     *     callable (or function) as well as the priority. The
     *     higher the number the higher the priority.
     */
    public static function getSubscribedEvents(): array
    {
        if (!static::checkRequirements()) {
            return [];
        }

        return [
            PluginsLoadedEvent::class => [
                ['initializeFlex', 10]
            ],
            PermissionsRegisterEvent::class => [
                ['onRegisterPermissions', 100]
            ],
            FlexRegisterEvent::class => [
                ['onRegisterFlex', 100]
            ],
            'onCliInitialize' => [
                ['autoload', 100000],
                ['initializeFlex', 10]
            ],
            'onPluginsInitialized' => [
                ['onPluginsInitialized', 0],
            ],
            'onFormRegisterTypes' => [
                ['onFormRegisterTypes', 0]
            ],
            'onApiRegisterRoutes' => [
                ['onApiRegisterRoutes', 0]
            ],
            // Saves and deletes are refused while `migrate-storage` moves the directory.
            'onFlexObjectBeforeSave' => [
                ['onFlexObjectBeforeWrite', 1000]
            ],
            'onFlexObjectBeforeDelete' => [
                ['onFlexObjectBeforeWrite', 1000],
                // Last, so the trash copy is only written once nothing else refuses the delete.
                ['onTrashBeforeDelete', -1000]
            ],
            // Trash: a delete and everything it cascades to go to the trash as one batch.
            'onFlexDeletePlan' => [
                ['onTrashDeletePlan', 0]
            ],
            'onFlexObjectAfterDelete' => [
                ['onTrashAfterDelete', 1000]
            ],
            'onSchedulerInitialized' => [
                ['onSchedulerInitialized', 0]
            ],
            'onApiSidebarItems' => [
                ['onApiSidebarItems', 0]
            ],
            'onApiBlueprintResolved' => [
                ['onApiBlueprintResolved', 0]
            ],
            'onApiTranslationSources' => [
                ['onApiTranslationSources', 0]
            ],
            'onShortcodeHandlers' => [
                ['onShortcodeHandlers', 0]
            ]
        ];
    }

    /**
     * Get list of form field types specified in this plugin. Only special types needs to be listed.
     *
     * @return array
     */
    public function getFormFieldTypes()
    {
        return [
            'list' => [
                'array' => true
            ],
            'pagemedia' => [
                'array' => true,
                'media_field' => true,
                'validate' => [
                    'type' => 'ignore'
                ]
            ],
            'filepicker' => [
                'media_picker_field' => true
            ],
        ];
    }

    /**
     * @return ClassLoader
     */
    public function autoload(): ClassLoader
    {
        return require __DIR__ . '/vendor/autoload.php';
    }

    /**
     * [PluginsLoadedEvent:10]: Initialize Flex
     *
     * @return void
     */
    public function initializeFlex(): void
    {
        $config = $this->config->get('plugins.flex-objects.directories') ?? [];

        // Add to DI container
        $this->grav['flex_objects'] = static function (Grav $grav) use ($config) {
            /** @var FlexInterface $flex */
            $flex = $grav['flex'];

            $flexObjects = new Flex($flex, $config);

            // This event is for backwards compatibility only, do not use it!
            $grav->fireEvent('onFlexInit', new Event(['flex' => $flexObjects]));

            return $flexObjects;
        };

        // The database for database storage directories. A lazy service: the connection only
        // opens when a database directory is first used, so other sites never touch it.
        $this->grav['flex_db'] = static fn (Grav $grav): FlexDb => FlexDb::fromGrav($grav);

        // The trash of directories with `trash` on (null when the site has no user data stream).
        $this->grav['flex_trash'] = static fn (Grav $grav): ?TrashManager => TrashManager::fromGrav($grav);

        // `storage: database` in a blueprint or `data.storage: database` in site config. Registered before any
        // directory is read, here rather than in onPluginsInitialized, which CLI commands never fire.
        if (method_exists(FlexDirectoryConfig::class, 'registerStorageType')) {
            FlexDirectoryConfig::registerStorageType('database', DatabaseStorage::class);
        }

        // `onPluginsInitialized` is never fired in CLI, so subscribe here instead. CLI
        // commands that initialize themes need the same late re-registration as web
        // requests do.
        if ($this->isCli()) {
            $this->enable([
                'onThemeInitialized' => [
                    ['onThemeInitialized', 0]
                ],
            ]);
        }
    }

    /**
     * Initialize the plugin
     *
     * @return void
     */
    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            /** @var UserInterface|null $user */
            $user = $this->grav['user'] ?? null;

            if (null === $user || !$user->authorize('login', 'admin')) {
                return;
            }

            $this->enable([
                'onThemeInitialized' => [
                    ['onThemeInitialized', 0]
                ],
                'onGetPageTemplates' => [
                    ['onGetPageTemplates', 0]
                ],
            ]);

        } else {
            $this->enable([
                'onThemeInitialized' => [
                    ['onThemeInitialized', 0]
                ],
                'onTwigTemplatePaths' => [
                    ['onTwigTemplatePaths', 0]
                ],
                'onTwigInitialized' => [
                    ['onTwigInitialized', 0]
                ],
                'onFlexObjectMedia' => [
                    ['onFlexObjectMedia', 0]
                ],
                'onPagesInitialized' => [
                    // Serve Flex Object media through the permission-aware proxy
                    // before the default flex router / 404 handler runs.
                    ['serveMediaProxy', 100000],
                    ['onPagesInitialized', -10000]
                ],
                'onPageInitialized' => [
                    ['authorizePage', 10000]
                ],
                'onBeforeFlexFormInitialize' => [
                    ['onBeforeFlexFormInitialize', -10]
                ],
                'onPageTask' => [
                    ['onPageTask', -10]
                ],
                'onOutputGenerated' => [
                    ['onOutputGenerated', 0]
                ],
            ]);
        }
    }

    /**
     * [onOutputGenerated] Write the alternate language links the object view collected into the page's `<head>`:
     * Assets would turn this site's absolute URLs into relative ones, and search engines want them absolute.
     */
    public function onOutputGenerated(Event $event): void
    {
        $flex = $this->grav['flex_objects'] ?? null;
        $output = $event['output'] ?? null;
        if (!$flex instanceof Flex || !is_string($output) || !method_exists($flex, 'getAlternateLinks')) {
            return;
        }
        $links = $flex->getAlternateLinks();
        $pos = $links ? stripos($output, '</head>') : false;
        if ($pos === false) {
            return;
        }

        $html = '';
        foreach ($links as $hreflang => $url) {
            $html .= '<link rel="alternate" hreflang="' . htmlspecialchars((string) $hreflang, ENT_QUOTES) . '" href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . "\n";
        }
        $event['output'] = substr($output, 0, $pos) . $html . substr($output, $pos);
    }

    /**
     * @param FlexRegisterEvent $event
     * @return void
     */
    public function onRegisterFlex(FlexRegisterEvent $event): void
    {
        $this->flexInitialized = true;

        /** @var \Grav\Framework\Flex\Flex $flex */
        $flex = $event->flex;
        $types = (array)$this->config->get('plugins.flex-objects.directories', []);
        $this->registerDirectories($flex, $types);
    }

    /**
     * @return void
     */
    public function onThemeInitialized(): void
    {
        // Themes only join the `blueprints://` stream when they initialize, so any Flex
        // directory whose blueprint is shipped by the theme is silently skipped if Flex
        // was booted earlier in the request. That happens on plenty of ordinary requests:
        // starting a session unserializes the stored user, which reloads the account
        // blueprint and resolves its `groups` field through Flex, and sites using Flex
        // user accounts boot Flex during initialization on every single request.
        //
        // Re-run the registration now that the theme stream resolves. Blueprints that are
        // already registered and enabled are left alone, so this is a no-op when nothing
        // was missed.
        if (!$this->flexInitialized && !$this->isAdmin()) {
            // Flex has not been booted yet, so nothing was missed. Leave it that way
            // rather than booting Flex (and hitting the filesystem) on requests that
            // would never have used it; registration happens on first use, by which time
            // the theme stream is already in place.
            return;
        }

        // Register directories defined in the theme.
        /** @var \Grav\Framework\Flex\Flex $flex */
        $flex = $this->grav['flex'];
        $types = (array)$this->config->get('plugins.flex-objects.directories', []);
        $this->registerDirectories($flex, $types, true);

        /** @var Debugger $debugger */
        $debugger = Grav::instance()['debugger'];
        $names = implode(', ', array_keys($flex->getDirectories()));
        $debugger->addMessage(sprintf('Registered flex types: %s', $names), 'debug');
    }

    /**
     * @param Event $event
     */
    public function onBeforeFlexFormInitialize(Event $event): void
    {
        /** @var array $form */
        $form = $event['form'];
        $edit = $form['actions']['edit'] ?? false;
        if (!isset($form['flex']['key']) && $edit === true) {
            /** @var Route $route */
            $route = $this->grav['route'];
            $id = rawurldecode((string) $route->getGravParam('id'));
            // A key never contains a NUL byte (PHP 8.6 filesystem calls throw on one), so treat it as no id.
            if (str_contains($id, "\0")) {
                $id = '';
            }
            $form['flex']['key'] = $id;
            $event['form'] = $form;
        }
    }

    /**
     * [onPagesInitialized:-10000] Default router for flex pages.
     *
     * @param Event $event
     */
    public function onPagesInitialized(Event $event): void
    {
        /** @var Route|null $route */
        $route = $event['route'] ?? null;
        if (null === $route) {
            // Stop if in CLI.
            return;
        }

        /** @var PageInterface|null $page */
        $page = $this->grav['page'] ?? null;

        $base = '';
        $path = [];
        if (!$page->routable() || $page->template() === 'notfound') {
            /** @var Pages $pages */
            $pages = $this->grav['pages'];

            // Find first existing and routable parent page.
            $parts = explode('/', $route->getRoute());
            array_shift($parts);
            $page = null;
            while (!$page && $parts) {
                $path[] = array_pop($parts);
                $base = '/' . implode('/', $parts);
                $page = $pages->find($base);
                if ($page && !$page->routable()) {
                    $page = null;
                }
            }
        }

        // If page is found, check if it contains flex directory router.
        if ($page) {
            $flex = $this->grav['flex'];
            $options = $page->header()->flex ?? null;
            $router = $options['router'] ?? null;
            $type = $options['directory'] ?? null;
            $directory = $type ? $flex->getDirectory($type) : null;
            if (\is_string($router)) {
                $path = implode('/', array_reverse($path));
                $response = null;
                $flexEvent = new Event([
                    'flex' => $flex,
                    'directory' => $directory,
                    'parent' => $page,
                    'page' => $page,
                    'base' => $base,
                    'path' => $path,
                    'route' => $route,
                    'options' => $options,
                    'request' => $event['request'],
                    'response' => &$response,
                ]);
                $flexEvent = $this->grav->fireEvent("flex.router.{$router}", $flexEvent);
                if ($response) {
                    $this->grav->close($response);
                }

                /** @var PageInterface|null $routedPage */
                $routedPage = $flexEvent['page'];
                if ($routedPage) {
                    /** @var Debugger $debugger */
                    $debugger = Grav::instance()['debugger'];
                    $debugger->addMessage(sprintf('Flex uses page %s', $routedPage->route()));

                    unset($this->grav['page']);
                    $this->grav['page'] = $routedPage;
                    $event->stopPropagation();
                }
            }
        }
    }

    /**
     * [onPagesInitialized:100000] Serve Flex Object media through the
     * permission-aware proxy (prototype — see docs/specs/media-proxy.md).
     *
     * Matches `<base>/<type>/<key>/<filename>` (base configurable, default
     * `/flex-media`) and streams the file via MediaProxyController, so media can
     * stay under a locked-down `user/data` instead of being linked directly.
     *
     * @param Event $event
     */
    public function serveMediaProxy(Event $event): void
    {
        if (!$this->config->get('plugins.flex-objects.media_proxy.enabled', false)) {
            return;
        }

        /** @var Route|null $route */
        $route = $event['route'] ?? null;
        if (null === $route) {
            return;
        }

        $base = '/' . trim((string) $this->config->get('plugins.flex-objects.media_proxy.base', '/flex-media'), '/');
        $path = $route->getRoute();
        if ($path !== $base && !str_starts_with($path, $base . '/')) {
            return;
        }

        // <type>/<key>/<filename...> — filename may contain sub-paths.
        $rest = trim(substr($path, strlen($base)), '/');
        $parts = explode('/', $rest);
        if (count($parts) < 3) {
            return;
        }
        $type = array_shift($parts);
        $key = array_shift($parts);
        $filename = rawurldecode(implode('/', $parts));
        $field = $route->getQueryParam('field');

        $controller = new \Grav\Plugin\FlexObjects\Controllers\MediaProxyController($this->grav);
        $response = $controller->serve($type, $key, $filename, is_string($field) ? $field : null, $event['request']);

        $this->grav->close($response);
    }

    /**
     * [onFlexObjectBeforeSave, onFlexObjectBeforeDelete] Refuse the write while `bin/plugin flex-objects migrate-storage` is moving the directory.
     *
     * @param Event $event
     * @return void
     * @throws StorageMigratingException
     */
    public function onFlexObjectBeforeWrite(Event $event): void
    {
        $directory = $event['directory'] ?? null;
        if ($directory instanceof FlexDirectory) {
            MigrationState::assertWritable($directory->getFlexType(), $this->grav);
        }
    }

    /**
     * [onFlexDeletePlan] Trash: open the batch of a delete.
     *
     * @param Event $event
     */
    public function onTrashDeletePlan(Event $event): void
    {
        $trash = $this->grav['flex_trash'];
        if ($trash instanceof TrashManager && $event['plan'] instanceof FlexDeletePlan && $event['object'] instanceof FlexObjectInterface) {
            $trash->onDeletePlan($event['plan'], $event['object']);
        }
    }

    /**
     * [onFlexObjectBeforeDelete:-1000] Trash: write the object's trash copy. Throws when it can't, so the object stays.
     *
     * @param Event $event
     */
    public function onTrashBeforeDelete(Event $event): void
    {
        $trash = $this->grav['flex_trash'];
        if ($trash instanceof TrashManager && $event['object'] instanceof FlexObjectInterface) {
            $trash->onBeforeDelete($event['object']);
        }
    }

    /**
     * [onFlexObjectAfterDelete] Trash: the object is gone, its copy becomes a trash entry.
     *
     * @param Event $event
     */
    public function onTrashAfterDelete(Event $event): void
    {
        $trash = $this->grav['flex_trash'];
        if ($trash instanceof TrashManager && $event['object'] instanceof FlexObjectInterface) {
            $trash->onAfterDelete($event['object']);
        }
    }

    /**
     * [onSchedulerInitialized] Trash retention: the daily `flex-objects-trash` job purges expired batches.
     *
     * @param Event $event
     */
    public function onSchedulerInitialized(Event $event): void
    {
        $scheduler = $event['scheduler'] ?? null;
        if (!is_object($scheduler) || !method_exists($scheduler, 'addFunction')) {
            return;
        }
        $job = $scheduler->addFunction('Grav\\Plugin\\FlexObjects\\Trash\\TrashManager::scheduledSweep', [], 'flex-objects-trash');
        $job->at('20 3 * * *');
        $job->backlink('flex-objects');
    }

    /**
     * [onFlexObjectMedia] Stamp a proxy `url` override on each of an object's
     * media items so `medium.url` routes the original through the proxy
     * (prototype — see docs/specs/media-proxy.md). Core's ImageMedium honours the
     * override only for unmodified originals, so resized/cropped derivatives keep
     * serving straight from `images/`. No-op unless the proxy is enabled.
     *
     * @param Event $event
     */
    public function onFlexObjectMedia(Event $event): void
    {
        if (!$this->config->get('plugins.flex-objects.media_proxy.enabled', false)) {
            return;
        }

        $object = $event['object'] ?? null;
        $media = $event['media'] ?? null;
        if (!$object instanceof \Grav\Framework\Flex\Interfaces\FlexObjectInterface
            || !$media instanceof \Grav\Common\Media\Interfaces\MediaCollectionInterface) {
            return;
        }

        foreach ($media as $filename => $medium) {
            $medium->set('url', \Grav\Plugin\FlexObjects\Controllers\MediaProxyController::url($object, (string) $filename));
        }
    }

    /**
     * [onTwigInitialized] Register the `flex_media_url()` Twig helper so templates
     * can link object media through the proxy while it is opt-in.
     */
    public function onTwigInitialized(): void
    {
        $twig = $this->grav['twig']->twig();
        $twig->addFunction(new \Twig\TwigFunction(
            'flex_media_url',
            static function ($object, string $filename, ?string $field = null): string {
                if (!$object instanceof \Grav\Framework\Flex\Interfaces\FlexObjectInterface) {
                    return '';
                }

                return \Grav\Plugin\FlexObjects\Controllers\MediaProxyController::url($object, $filename, $field);
            }
        ));
    }

    /**
     * [onPageInitialized:10000] Authorize Flex Objects Page
     *
     * @param Event $event
     */
    public function authorizePage(Event $event): void
    {
        /** @var PageInterface|null $page */
        $page = $event['page'];
        if (!$page instanceof PageInterface) {
            return;
        }

        $header = $page->header();
        $forms = $page->getForms();

        // Update dynamic flex forms from the page.
        $flexForms = [];
        foreach ($forms as $name => $test) {
            $type = $test['type'] ?? null;
            if ($type === 'flex') {
                $form = $test;

                // Update the form and add it back to the page.
                $this->grav->fireEvent('onBeforeFlexFormInitialize', new Event(['page' => $page, 'name' => $name, 'form' => &$form]));
                $page->addForms([$form], true);

                $flexForms[] = $form;
                unset($form);
            }
        }

        // Make sure the page contains flex.
        $config = $header->flex ?? null;
        if (!is_array($config) && !$flexForms) {
            return;
        }

        // Every flex form on the page has to pass, not only the last one.
        $hasAccess = true;
        foreach ($flexForms ?: [null] as $form) {
            if (!$this->isFlexFormAuthorized($form, $config)) {
                $hasAccess = false;
                break;
            }
        }

        if (!$hasAccess) {
            // Hide the page (404).
            $page->routable(false);
            $page->visible(false);

            // If page is not a module, replace the current page with unauthorized page.
            if (!$page->isModule()) {
                $login = $this->grav['login'] ?? null;
                $unauthorized = $login ? $login->addPage('unauthorized') : null;
                if ($unauthorized) {
                    unset($this->grav['page']);
                    $this->grav['page'] = $unauthorized;
                }
            }
        } elseif ($config['access']['override'] ?? false) {
            // Override page access settings (allow).
            $page->modifyHeader('access', []);
        }
    }

    /**
     * Check the access the current user has to the flex directory (and object) a page, or one of its flex forms, is for.
     *
     * A flex form which does not name a directory that exists is denied: there is nothing to check its access against.
     *
     * @param array|null $form The flex form, or null when the page only has the flex header.
     * @param mixed $config The page's `flex` header.
     * @return bool
     */
    protected function isFlexFormAuthorized(?array $form, $config): bool
    {
        return FlexFormAuthorizer::isAuthorized($form, $config);
    }

    /**
     * @param Event $event
     */
    public function onPageTask(Event $event): void
    {
        /** @var FormInterface|null $form */
        $form = $event['form'] ?? null;
        if (!$form instanceof FlexForm) {
            return;
        }

        $object = $form->getObject();

        /** @var ServerRequestInterface $request */
        $request = $event['request'];
        $request = $request
            ->withAttribute('type', $object->getFlexType())
            ->withAttribute('key', $object->getKey())
            ->withAttribute('object', $object)
            ->withAttribute('form', $form);

        $controller = new ObjectController();

        $response = $controller->handle($request);
        if ($response->getStatusCode() !== 418) {
            $this->grav->close($response);
        }
    }

    /**
     * @param \Grav\Framework\Flex\Flex $flex
     * @param array $types
     * @param bool $report
     */
    protected function registerDirectories(\Grav\Framework\Flex\Flex $flex, array $types, bool $report = false): void
    {
        $map = Flex::getLegacyBlueprintMap(false);
        foreach ($types as $blueprint) {
            // Backwards compatibility to v1.0.0-rc.3
            $blueprint = $map[$blueprint] ?? $blueprint;
            $type = Utils::basename((string)$blueprint, '.yaml');
            if (!$type) {
                continue;
            }

            if (!file_exists($blueprint)) {
                if ($report) {
                    /** @var Debugger $debugger */
                    $debugger = Grav::instance()['debugger'];
                    $debugger->addMessage(sprintf('Flex: blueprint for flex type %s is missing', $type), 'error');
                }

                continue;
            }

            $directory = $flex->getDirectory($type);
            if (!$directory || !$directory->isEnabled()) {
                $flex->addDirectoryType($type, $blueprint);
            }
        }
    }

    /**
     * Initial stab at registering permissions (WIP)
     *
     * @param PermissionsRegisterEvent $event
     * @return void
     */
    public function onRegisterPermissions(PermissionsRegisterEvent $event): void
    {
        /** @var Flex $flex */
        $flex = $this->grav['flex_objects'];
        $directories = $flex->getDirectories();

        $permissions = $event->permissions;

        $actions = [];
        foreach ($directories as $directory) {
            // One broken blueprint must not take every permission (and so every request) down with it;
            // `bin/plugin flex-objects doctor` reports it.
            try {
                $data = $directory->getConfig('admin.permissions', []);
            } catch (\Throwable $e) {
                $this->grav['log']->error($e->getMessage());
                continue;
            }
            $actions[] = PermissionsReader::fromArray($data, $permissions->getTypes());
        }
        $actions[] = PermissionsReader::fromYaml("plugin://{$this->name}/permissions.yaml");

        $permissions->addActions(array_replace(...$actions));
    }

    /**
     * @param Event $event
     * @return void
     */
    public function onFormRegisterTypes(Event $event): void
    {
        /** @var Forms $forms */
        $forms = $event['forms'];
        $forms->registerType('flex', new FlexFormFactory());
    }

    /**
     * [onShortcodeHandlers]: register the [flex-objects] / [flex] shortcode.
     *
     * Only fires when the Shortcode Core plugin is installed and active, so it
     * adds no hard dependency — without it the event simply never runs.
     *
     * @return void
     */
    public function onShortcodeHandlers(): void
    {
        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/classes/shortcodes');
    }

    /**
     * @param Event $event
     * @return void
     */
    public function onGetPageTemplates(Event $event): void
    {
        /** @var Types $types */
        $types = $event->types;
        $types->register('flex-objects', 'plugins://flex-objects/blueprints/pages/flex-objects.yaml');
    }

    /**
     * Form select options listing all enabled directories.
     *
     * @return array
     */
    public static function directoryOptions(): array
    {
        /** @var Flex $flex */
        $flex = Grav::instance()['flex_objects'];
        $directories = $flex->getDirectories();

        $list = [];
        /**
         * @var string $type
         * @var FlexDirectory $directory
         */
        foreach ($directories as $type => $directory) {
            try {
                if (!$directory->getConfig('site.hidden')) {
                    $list[$type] = $directory->getTitle();
                }
            } catch (\Throwable $e) {
                // A blueprint that fails to load is left out of the choices; the doctor reports it.
            }
        }

        return $list;
    }

    /**
     * Register API routes for admin-next.
     */
    public function onApiRegisterRoutes(Event $event): void
    {
        if (!$this->config->get('plugins.flex-objects.enabled', true)) {
            return;
        }

        $routes = $event['routes'];
        $controller = \Grav\Plugin\FlexObjects\Api\FlexApiController::class;
        $blueprintController = \Grav\Plugin\FlexObjects\Api\FlexBlueprintController::class;

        // Config endpoint — static routes first (FastRoute constraint)
        $routes->get('/flex-objects/config', [$controller, 'config']);
        // Available blueprints (powers the plugin-settings `directories` field)
        $routes->get('/flex-objects/blueprints', [$controller, 'blueprints']);
        // Directory listing
        $routes->get('/flex-objects', [$controller, 'directories']);
        // Collection builder (super admins), before the parameterized routes below.
        \Grav\Plugin\FlexObjects\Api\BuilderController::registerRoutes($routes);

        // CRUD routes — static paths before parameterized (FastRoute constraint)
        $routes->get('/flex-objects/{type}/metadata', [$controller, 'metadata']);
        // Trash, before the {key} routes it would otherwise be taken for.
        $routes->get('/flex-objects/{type}/trash', [$controller, 'trashList']);
        $routes->delete('/flex-objects/{type}/trash', [$controller, 'trashEmpty']);
        $routes->get('/flex-objects/{type}/trash/{id}', [$controller, 'trashShow']);
        $routes->delete('/flex-objects/{type}/trash/{id}', [$controller, 'trashPurge']);
        $routes->post('/flex-objects/{type}/trash/{id}/restore', [$controller, 'trashRestore']);
        $routes->get('/flex-objects/{type}/export', [$controller, 'export']);
        $routes->get('/flex-objects/{type}/count', [$controller, 'count']);
        $routes->post('/flex-objects/{type}/batch', [$controller, 'batch']);
        // Create-screen uploads, held in a draft until the object exists.
        $routes->get('/flex-objects/{type}/drafts/{draft}/media', [$controller, 'draftMediaList']);
        $routes->post('/flex-objects/{type}/drafts/{draft}/media', [$controller, 'draftMediaUpload']);
        $routes->delete('/flex-objects/{type}/drafts/{draft}/media/{filename}', [$controller, 'draftMediaDelete']);
        $routes->get('/flex-objects/{type}', [$controller, 'index']);
        $routes->post('/flex-objects/{type}', [$controller, 'create']);
        $routes->get('/flex-objects/{type}/{key}', [$controller, 'show']);
        $routes->patch('/flex-objects/{type}/{key}', [$controller, 'update']);
        $routes->delete('/flex-objects/{type}/{key}', [$controller, 'delete']);

        // Relations: the objects one relation of an object leads to, either direction.
        $routes->get('/flex-objects/{type}/{key}/related/{name}', [$controller, 'related']);
        // What deleting an object would change (blocked, cleared, also deleted), for the delete confirmation.
        $routes->get('/flex-objects/{type}/{key}/references', [$controller, 'references']);
        // Remove one translation of an object (a route of its own, so a lost query string never deletes the object).
        $routes->delete('/flex-objects/{type}/{key}/translations/{lang}', [$controller, 'deleteTranslation']);

        // Object media — stored alongside the object file in folder-based
        // directories (e.g. user-data://flex-objects/contacts/{id}).
        $routes->get('/flex-objects/{type}/{key}/media', [$controller, 'mediaList']);
        $routes->post('/flex-objects/{type}/{key}/media', [$controller, 'mediaUpload']);
        $routes->delete('/flex-objects/{type}/{key}/media/{filename}', [$controller, 'mediaDelete']);

        // Blueprint endpoint
        $routes->get('/blueprints/flex-objects/{type}', [$blueprintController, 'flexBlueprint']);
    }

    /**
     * Add every enabled collection's plain-text labels to the Translations section, under this plugin, with one
     * namespace (`FLEX_<TYPE>`) per collection. The strings are built only when the API's cached index is stale.
     */
    public function onApiTranslationSources(Event $event): void
    {
        if (!DirectoryLabels::available() || !isset($this->grav['flex_objects'])) {
            return;
        }

        /** @var Flex $flex */
        $flex = $this->grav['flex_objects'];
        $directories = $flex->getDirectories();
        $language = DirectoryLabels::sourceLanguage($this->grav['language'] ?? null);

        $list = $event['contributions'] ?? [];
        $list[] = [
            'provider' => 'plugin:' . $this->name,
            'fingerprint' => DirectoryLabels::fingerprint($directories, $language, $this->grav['locator']),
            // Each collection under the language its labels are written in (`translate.source`, else the default).
            'strings' => static fn (): array => DirectoryLabels::stringsByLanguage($directories, $language),
        ];
        $event['contributions'] = $list;
    }

    /**
     * Inject the shared Flex configure tabs (Caching) into admin-next plugin
     * page blueprints owned by a plugin that registers a Flex directory.
     *
     * In admin-classic, FlexDirectory::getDirectoryBlueprint() automatically
     * merges system/blueprints/flex/shared/configure.yaml on top of each
     * directory's configure view, which is how the "Caching" tab appears in
     * the configure form. Admin-next plugin pages don't go through the Flex
     * configure pipeline — they're served by the API plugin's
     * BlueprintController::pluginPageBlueprint, which fires
     * onApiBlueprintResolved with context='plugin-page'. We hook that event
     * here and append the same Caching tab so the two UIs match.
     */
    public function onApiBlueprintResolved(Event $event): void
    {
        if (($event['context'] ?? null) === 'account') {
            if (static::admin2HasRelationPicker()) {
                $event['fields'] = static::groupsAsRelation((array) $event['fields']);
            }

            return;
        }
        if (($event['context'] ?? null) !== 'plugin-page') {
            return;
        }

        $plugin = (string) ($event['plugin'] ?? '');
        if ($plugin === '' || !$this->pluginOwnsFlexDirectory($plugin)) {
            return;
        }

        $cacheTab = $this->buildSharedCacheTab();
        if ($cacheTab === null) {
            return;
        }

        $fields = $event['fields'];
        $fields = $this->appendTab($fields, $cacheTab);
        $event['fields'] = $fields;
    }

    /**
     * Whether the installed Admin2 has the relation picker. blueprints.yaml asks for it only `if_installed`, and a
     * plugin copied in by hand skips GPM, so an older Admin2 keeps the plain groups select.
     */
    protected static function admin2HasRelationPicker(): bool
    {
        $version = static::admin2Version();

        return $version !== null && $version !== '' && version_compare($version, static::MIN_ADMIN2_VERSION, '>=');
    }

    /**
     * The version of Admin2 when it is installed and enabled, otherwise null.
     */
    protected static function admin2Version(): ?string
    {
        try {
            if (!Grav::instance()['config']->get('plugins.admin2.enabled')) {
                return null;
            }
            $plugin = \Grav\Common\Plugins::getPlugin('admin2');

            return $plugin ? (string) $plugin->getBlueprint()->get('version') : null;
        } catch (\Throwable) {
            // A broken Admin2 install keeps the plain select rather than failing the blueprint request.
            return null;
        }
    }

    /**
     * The account form's `groups` select becomes the relation picker in Admin2. Core's account.yaml keeps the select
     * so Admin2 releases without the picker still edit groups; this plugin requires an Admin2 that has it. The
     * options and stored values are unchanged: the picker chooses from the same group names.
     *
     * @param array $fields Serialized blueprint fields
     * @return array
     */
    public static function groupsAsRelation(array $fields): array
    {
        foreach ($fields as $i => $field) {
            if (!is_array($field)) {
                continue;
            }
            if (($field['name'] ?? null) === 'groups' && ($field['type'] ?? null) === 'select') {
                $field['type'] = 'relation';
                $field['to'] = 'user-groups';
            } elseif (is_array($field['fields'] ?? null)) {
                $field['fields'] = static::groupsAsRelation($field['fields']);
            }
            $fields[$i] = $field;
        }

        return $fields;
    }

    /**
     * Walk every registered Flex directory's blueprint path and check if it
     * lives under plugin://{$slug}/. If so, the plugin owns at least one
     * Flex directory and is a candidate for caching-tab injection.
     */
    private function pluginOwnsFlexDirectory(string $slug): bool
    {
        $flex = $this->grav['flex_objects'] ?? null;
        if (!$flex) {
            return false;
        }

        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $pluginPath = $locator->findResource("plugin://{$slug}", true);
        if (!$pluginPath) {
            return false;
        }
        $pluginPath = rtrim($pluginPath, '/') . '/';

        foreach ($flex->getDirectories() as $directory) {
            if (!$directory instanceof FlexDirectory) {
                continue;
            }

            try {
                $blueprintFile = $directory->getBlueprint()->getFilename();
            } catch (\Throwable $e) {
                continue;
            }
            if (!$blueprintFile) {
                continue;
            }

            $resolved = $locator->isStream($blueprintFile)
                ? $locator->findResource($blueprintFile, true)
                : $blueprintFile;
            if ($resolved && str_starts_with((string) $resolved, $pluginPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Load system/blueprints/flex/shared/configure.yaml, isolate the
     * `cache` tab, and serialize it into the same shape the API plugin's
     * BlueprintController emits — so the result can be appended to a
     * resolved field list directly.
     */
    private function buildSharedCacheTab(): ?array
    {
        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $path = $locator->findResource('blueprints://flex/shared/configure.yaml');
        if (!$path) {
            return null;
        }

        $blueprint = new \Grav\Common\Data\Blueprint($path);
        $blueprint->load();

        $form = $blueprint->form();
        $cacheTab = $form['fields']['tabs']['fields']['cache'] ?? null;
        if (!is_array($cacheTab)) {
            return null;
        }

        // Translate language keys (best-effort — admin-next will also try).
        $language = $this->grav['language'] ?? null;
        $translate = static function ($value) use ($language) {
            if (!is_string($value) || $language === null) {
                return $value;
            }
            $translated = $language->translate($value);
            return is_string($translated) ? $translated : $value;
        };

        return $this->serializeCacheTab($cacheTab, $translate);
    }

    /**
     * Minimal field serializer mirroring BlueprintController::serializeFields
     * for the property set the shared cache tab actually uses (toggle / text
     * with toggleable, options, validate, config-default@). We don't need
     * the full serializer here — the input is fixed and well-known.
     */
    private function serializeCacheTab(array $cacheTab, callable $translate): array
    {
        $serialized = [
            'name'  => 'cache',
            'type'  => 'tab',
            'title' => $translate($cacheTab['title'] ?? 'Caching'),
            'fields' => [],
        ];

        foreach ($cacheTab['fields'] ?? [] as $name => $field) {
            if (!is_array($field)) {
                continue;
            }

            $entry = [
                'name' => (string) $name,
                'type' => (string) ($field['type'] ?? 'text'),
            ];

            foreach (['label', 'help', 'highlight', 'toggleable', 'default', 'size'] as $prop) {
                if (isset($field[$prop])) {
                    $entry[$prop] = $field[$prop];
                }
            }

            if (isset($entry['label'])) {
                $entry['label'] = $translate($entry['label']);
            }

            if (isset($field['options']) && is_array($field['options'])) {
                $ordered = [];
                foreach ($field['options'] as $optKey => $optLabel) {
                    $ordered[] = ['value' => (string) $optKey, 'label' => $translate($optLabel)];
                }
                $entry['options'] = $ordered;
            }

            if (isset($field['validate']) && is_array($field['validate'])) {
                $entry['validate'] = $field['validate'];
            }

            // Resolve config-default@ — read the system config value so the
            // form falls back to the system-wide cache defaults when the
            // plugin hasn't overridden them.
            if (isset($field['config-default@'])) {
                $key = (string) $field['config-default@'];
                $entry['default'] = $this->grav['config']->get($key);
            }

            $serialized['fields'][] = $entry;
        }

        return $serialized;
    }

    /**
     * Append a tab into the first `tabs` container we find in the serialized
     * fields list. If no tabs container exists, wrap the existing top-level
     * fields under a synthesized tabs container so the Caching tab still
     * has somewhere to live.
     */
    private function appendTab(array $fields, array $tab): array
    {
        foreach ($fields as $i => $field) {
            if (($field['type'] ?? null) === 'tabs' && isset($field['fields']) && is_array($field['fields'])) {
                $fields[$i]['fields'][] = $tab;
                return $fields;
            }
        }

        return [
            [
                'name'   => 'tabs',
                'type'   => 'tabs',
                'fields' => array_merge($fields, [$tab]),
            ],
        ];
    }

    /**
     * A directory's sidebar label: a language key stays as it is (SidebarController translates it), plain text is
     * looked up under `FLEX_<TYPE>.TITLE` in the admin language first.
     *
     * @param mixed $menuTitle
     * @param string[]|null $languages
     */
    private function sidebarTitle(FlexDirectory $directory, $menuTitle, ?array $languages): string
    {
        if (!is_string($menuTitle) || $menuTitle === '') {
            return method_exists($directory, 'getTranslatedTitle') ? $directory->getTranslatedTitle($languages) : $directory->getTitle();
        }

        $key = DirectoryLabels::isKey($menuTitle) ? null : DirectoryLabels::titleKey($directory->getFlexType());

        return $key !== null ? \Grav\Framework\Flex\FlexLabels::resolve($key, $menuTitle, $languages) : $menuTitle;
    }

    /**
     * Register sidebar items for admin-next.
     */
    public function onApiSidebarItems(Event $event): void
    {
        if (!$this->config->get('plugins.flex-objects.enabled', true)) {
            return;
        }

        /** @var Flex $flex */
        $flex = $this->grav['flex_objects'];
        $user = $event['user'] ?? null;
        $items = $event['items'] ?? [];
        // The signed-in user's admin language chain (api 1.1.42+); null means the active site language.
        $languages = is_array($event['languages'] ?? null) ? $event['languages'] : null;

        // Skip built-in types that already have dedicated admin-next UI
        $builtIn = ['pages', 'user-accounts', 'user-groups'];
        // Super admin the way the API decides it (AbstractApiController::isSuperAdmin()): `api.super` granted by
        // name. The old `admin.super` does not count, so a directory explicitly denied to such an account stays out.
        $resolver = $user ? new PermissionResolver($this->grav['permissions']) : null;
        $isSuperAdmin = $resolver && $resolver->resolveExact($user, 'api.super') === true;

        // We iterate every enabled directory, not just those returned by
        // getAdminMenuItems(). Directories whose blueprint omits `admin.menu`
        // get collapsed into a single empty-key entry by getAdminMenuItems()
        // and would otherwise never appear in the admin-next sidebar (admin
        // classic shows them via the Flex Objects index page instead). Pull
        // the menu config per-directory so we can synthesize a fallback when
        // it's absent.
        // A blueprint that fails to load is skipped there, so one broken file never takes the sidebar down.
        $menuItems = $flex->getAdminMenuItems();

        // Track the sidebar ids we've already emitted so a directory can never
        // appear twice in the nav (issue #4122). A collection registered under
        // two type keys — e.g. a migrated site where it sits in both the
        // flex-objects `directories` config and a theme/plugin registration —
        // would otherwise yield two identical entries. Seed from any items
        // already on the event so a duplicate is dropped even if this handler
        // somehow runs more than once.
        $seen = [];
        foreach ($items as $existing) {
            if (isset($existing['id'])) {
                $seen[$existing['id']] = true;
            }
        }

        // One resolver for the whole sweep; it caches the user's flattened access, so a fresh instance per
        // directory would rebuild that map every iteration. Super admins skip the per-directory check.
        $resolver = $isSuperAdmin ? null : $resolver;

        /** @var list<list<string>> $listRules The `authorize` rules of every directory shown. */
        $listRules = [];
        /** @var int|null $topPriority The highest priority among the directory items. */
        $topPriority = null;

        foreach ($flex->getDirectories() as $directory) {
            $type = $directory->getFlexType();
            if (empty($type) || in_array($type, $builtIn, true) || !$directory->isEnabled()) {
                continue;
            }
            try {
                if (!empty($directory->getConfig('admin.disabled'))) {
                    continue;
                }
            } catch (\Throwable $e) {
                // Broken blueprint: left out of the sidebar, reported by the doctor.
                continue;
            }

            $id = 'flex-objects-' . $type;
            if (isset($seen[$id])) {
                continue;
            }

            $menuItem = $menuItems[$type] ?? null;

            // Plugins that ship their own admin-next sidebar entry can opt out
            // of the generic flex auto-registration via the menu blueprint.
            if ($menuItem && !empty($menuItem['hidden_in_admin_next'])) {
                continue;
            }

            // Check list permission for this directory. FlexDirectory::isAuthorized()
            // applies a 'test' scope prefix when a user is passed explicitly, so use
            // the shared PermissionResolver-based check (see DirectoryPermission).
            if ($resolver && !DirectoryPermission::isAuthorized($directory, 'list', $user, $resolver)) {
                continue;
            }

            // Object count from the index, like the overview and the badge endpoint: no object is loaded and the
            // site's publish filter does not apply.
            $count = null;
            try {
                $count = \Grav\Plugin\FlexObjects\Storage\DirectoryStats::count($directory);
            } catch (\Exception $e) {
                // Non-critical
            }

            // The permissions that open the directory: `<prefix>.list` of every declared group, and the old generic
            // grant of a directory with a generated `flex.<type>` group. SidebarController tests them any-of and
            // applies the API-key scope cap to each, so a scoped key cannot list directories it has no scope for.
            try {
                $authorize = $this->listAuthorizeRules($directory);

                // Fall back to the directory's own title/icon when the blueprint
                // doesn't define an admin.menu block (issue #209). This mirrors
                // admin-classic, which lists every enabled directory regardless.
                $rawLabel = $this->sidebarTitle($directory, $menuItem['title'] ?? null, $languages);
                $rawIcon = $menuItem['icon'] ?? $directory->getConfig('icon') ?? 'fa-database';
            } catch (\Throwable $e) {
                // Broken blueprint: left out of the sidebar, reported by the doctor.
                continue;
            }

            $seen[$id] = true;
            $listRules[] = $authorize;
            $priority = (int) ($menuItem['priority'] ?? 0);
            $topPriority = max($topPriority ?? $priority, $priority);
            $items[] = [
                'id'        => $id,
                'plugin'    => 'flex-objects',
                // Keep translation keys intact. SidebarController resolves
                // them against the signed-in user's Admin Next language.
                'label'     => $rawLabel,
                'icon'      => $this->normalizeFaIcon(is_string($rawIcon) ? $rawIcon : 'fa-database'),
                'route'     => '/flex-objects/' . $type,
                'priority'  => $menuItem['priority'] ?? 0,
                'badge'     => $count,
                // Refreshed on its own when objects are created or deleted.
                'badgeEndpoint' => '/flex-objects/' . $type . '/count',
                'authorize' => $authorize,
            ];
        }

        // One entry for the collections overview, just before the directories: whoever may list a directory, or may
        // save the plugin config (which is how a directory gets enabled), can open it.
        if (!isset($seen['flex-objects'])) {
            $overview = [
                'id'        => 'flex-objects',
                'plugin'    => 'flex-objects',
                'label'     => 'PLUGIN_FLEX_OBJECTS.COLLECTIONS',
                'icon'      => 'fa-layer-group',
                'route'     => '/flex-objects',
                // The directories below it live under /flex-objects/<type>; only the overview itself lights it up.
                'exact'     => true,
                'priority'  => ($topPriority ?? 0) + 1,
                'authorize' => array_values(array_unique(array_merge(['api.config.write'], ...$listRules))),
            ];
            array_unshift($items, $overview);
        }

        $event['items'] = $items;
    }

    /**
     * Permissions that open a directory's list: `<prefix>.list` for every group its blueprint declares, plus the
     * old generic `admin.flex-object.list` when the directory uses a generated `flex.<type>` group. A directory
     * without declared groups uses the rule core derives for it.
     *
     * @return list<string>
     */
    private function listAuthorizeRules(FlexDirectory $directory): array
    {
        $rules = [];
        foreach (array_keys((array) ($directory->getConfig('admin.permissions') ?? [])) as $prefix) {
            $rules[] = $prefix . '.list';
        }
        if ($rules === []) {
            $rules[] = $directory->getAuthorizeRule('admin', 'list');
        }
        $legacy = method_exists($directory, 'getLegacyAuthorizeRule') ? $directory->getLegacyAuthorizeRule('admin', 'list') : null;
        if ($legacy !== null) {
            $rules[] = $legacy;
        }

        return array_values(array_unique($rules));
    }

    /**
     * Normalize legacy FontAwesome 4 icon names (e.g. `fa-clock-o`) to the
     * FA5+ equivalents that admin-next renders. Falls back to the input.
     */
    private function normalizeFaIcon(string $icon): string
    {
        // Strip any leading style prefix so we can normalize the bare name.
        $stripped = preg_replace('/^(fas|far|fab|fa-solid|fa-regular|fa-brands)\s+/', '', $icon) ?? $icon;
        if (str_ends_with($stripped, '-o')) {
            return substr($stripped, 0, -2);
        }
        return $stripped;
    }

    /**
     * Add current directory to twig lookup paths.
     *
     * `extra_site_twig_path` lets a site keep its Flex site templates somewhere a
     * plugin update cannot reach. This matters because updating a plugin deletes and
     * replaces the whole plugin directory, so anything hand-added under
     * `user/plugins/flex-objects/templates/` is gone after the next update.
     *
     * The value is a stream URI (or a list of them) pointing at a *templates root*,
     * not at an individual file: `user://templates` means Flex site templates live at
     * `user/templates/flex/<type>/collection/default.html.twig` and so on. Each
     * resolved root is registered before the plugin's own `templates/` directory, so
     * files there override the shipped ones, while the theme still wins over both
     * (Grav adds `theme://templates` before firing this event).
     *
     * @return void
     */
    public function onTwigTemplatePaths(): void
    {
        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $this->grav['locator'];

        $extra = $this->config->get('plugins.flex-objects.extra_site_twig_path');
        foreach ((array)$extra as $uri) {
            if (!is_string($uri) || $uri === '') {
                continue;
            }

            // findResources(), not findResource(): a stream can map to several
            // roots (`config://` spans environment/user/system, an inherited theme
            // spans child and parent), and all of them should be searchable.
            foreach ($locator->findResources($uri) as $path) {
                $this->grav['twig']->twig_paths[] = $path;
            }
        }

        $this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
    }
}
