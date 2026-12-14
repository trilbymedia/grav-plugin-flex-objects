<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Plugin\Api\Mcp\McpToolCollector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The MCP tool manifest (mcp.yaml) has to satisfy the API plugin's validator,
 * and every tool has to name a route this plugin actually registers. The
 * validator lives in the API plugin, so this runs the manifest through the
 * real McpToolCollector rather than re-implementing its rules.
 */
class McpManifestTest extends TestCase
{
    private const MANIFEST = __DIR__ . '/../../mcp.yaml';

    private const PLUGIN = __DIR__ . '/../../flex-objects.php';

    /** @var array<string, mixed> */
    private array $manifest;

    private McpToolCollector $collector;

    protected function setUp(): void
    {
        $this->manifest = Yaml::parseFile(self::MANIFEST);

        $this->collector = new McpToolCollector();
        $this->collector->registerPlugin('flex-objects', $this->manifest['prefix'] ?? null);
        foreach ($this->manifest['tools'] as $tool) {
            $this->collector->add('flex-objects', $tool, (int) $this->manifest['version']);
        }
    }

    #[Test]
    public function the_manifest_is_version_two(): void
    {
        // `body` only exists in version 2; an older API plugin skips the whole
        // file with a warning instead of serving create/update with a junk body.
        self::assertSame(2, $this->manifest['version']);
    }

    #[Test]
    public function every_tool_passes_the_api_plugins_validation(): void
    {
        self::assertSame([], $this->collector->warnings());
        self::assertCount(count($this->manifest['tools']), $this->collector->tools());
    }

    #[Test]
    public function the_tool_surface_is_the_expected_one(): void
    {
        self::assertSame([
            'flex_list_directories',
            'flex_get_directory',
            'flex_get_blueprint',
            'flex_list_objects',
            'flex_get_object',
            'flex_list_related',
            'flex_get_references',
            'flex_create_object',
            'flex_update_object',
            'flex_delete_object',
            'flex_batch_objects',
            'flex_list_trash',
            'flex_restore_trash',
            'flex_list_media',
            'flex_delete_media',
            'flex_remove_translation',
        ], array_column($this->collector->tools(), 'name'));
    }

    #[Test]
    public function the_object_tools_take_a_language(): void
    {
        $tools = array_column($this->collector->tools(), null, 'name');

        foreach (['flex_list_objects', 'flex_get_object', 'flex_update_object', 'flex_batch_objects'] as $name) {
            $lang = $tools[$name]['input_schema']['properties']['lang'] ?? null;
            self::assertSame('string', $lang['type'] ?? null, $name);
            self::assertNotContains('lang', $tools[$name]['input_schema']['required'] ?? [], "{$name}: lang is optional");
        }
        // A write sends `lang` in the query string, as `?lang=`, never in the body.
        foreach (['flex_update_object', 'flex_batch_objects'] as $name) {
            self::assertSame(['lang'], $tools[$name]['query'] ?? null, $name);
        }
        self::assertSame('string', $tools['flex_list_objects']['input_schema']['properties']['untranslated']['type'] ?? null);

        $remove = $tools['flex_remove_translation'];
        self::assertSame(['DELETE', '/flex-objects/{type}/{key}/translations/{lang}'], [$remove['method'], $remove['path']]);
        self::assertSame(['type', 'key', 'lang'], $remove['path_params']);
        self::assertNull($remove['permission'], 'the route checks the directory\'s update permission');
    }

    #[Test]
    public function create_and_update_send_the_object_argument_as_the_body(): void
    {
        $tools = array_column($this->collector->tools(), null, 'name');

        foreach (['flex_create_object', 'flex_update_object'] as $name) {
            self::assertSame('object', $tools[$name]['body'], $name);
            self::assertTrue($tools[$name]['input_schema']['properties']['object']['additionalProperties'], $name);
            self::assertContains('object', $tools[$name]['input_schema']['required'], $name);
            self::assertArrayNotHasKey('additionalProperties', $tools[$name]['input_schema'], $name);
        }

        self::assertSame(['type'], $tools['flex_create_object']['path_params']);
        self::assertSame(['type', 'key'], $tools['flex_update_object']['path_params']);
    }

    #[Test]
    public function the_trash_tools_read_and_restore_and_nothing_purges_or_builds(): void
    {
        $tools = array_column($this->collector->tools(), null, 'name');

        self::assertSame(['GET', '/flex-objects/{type}/trash'], [$tools['flex_list_trash']['method'], $tools['flex_list_trash']['path']]);
        self::assertSame(['type', 'page', 'per_page', 'search'], array_keys($tools['flex_list_trash']['input_schema']['properties']));

        $restore = $tools['flex_restore_trash'];
        self::assertSame(['POST', '/flex-objects/{type}/trash/{id}/restore'], [$restore['method'], $restore['path']]);
        self::assertSame(['type', 'id', 'scope'], array_keys($restore['input_schema']['properties']));
        self::assertSame(['type', 'id'], $restore['path_params']);
        self::assertSame(['batch', 'entry'], $restore['input_schema']['properties']['scope']['enum']);
        self::assertSame(['type', 'id'], $restore['input_schema']['required']);
        foreach (['restored', 'relinked', 'skipped'] as $word) {
            self::assertStringContainsString($word, $restore['description']);
        }

        // Purging and the collection builder are for a person: no tool takes those routes or offers `permanent`.
        foreach ($tools as $name => $tool) {
            self::assertStringNotContainsString('builder', $tool['path'], $name);
            self::assertFalse($tool['method'] === 'DELETE' && str_contains($tool['path'], '/trash'), "{$name} purges the trash");
            self::assertArrayNotHasKey('permanent', (array) ($tool['input_schema']['properties'] ?? []), $name);
        }
        self::assertStringContainsString('restore_trash', $tools['flex_delete_object']['description']);
        self::assertStringContainsString('trash', $tools['flex_get_directory']['description']);
        foreach (['flex_list_directories', 'flex_get_directory'] as $name) {
            self::assertStringContainsString('`storage`', $tools[$name]['description'], $name);
        }
    }

    #[Test]
    public function every_tool_names_a_registered_route(): void
    {
        // The routes are read from the plugin source rather than by booting
        // Grav; register a route any other way and this regex needs updating.
        preg_match_all(
            '/\$routes->(get|post|patch|put|delete)\(\s*\'([^\']+)\'/',
            (string) file_get_contents(self::PLUGIN),
            $matches,
            PREG_SET_ORDER,
        );
        $routes = array_map(static fn(array $m): string => strtoupper($m[1]) . ' ' . $m[2], $matches);
        self::assertNotSame([], $routes);

        foreach ($this->collector->tools() as $tool) {
            self::assertContains($tool['method'] . ' ' . $tool['path'], $routes, $tool['name']);
        }
    }

    #[Test]
    public function directory_wide_tools_carry_no_permission_and_catalog_tools_need_api_access(): void
    {
        $tools = array_column($this->collector->tools(), 'permission', 'name');

        // The route decides per directory (api.contacts.read, ...); a manifest
        // permission would hide these from keys scoped to one directory.
        foreach (['flex_list_objects', 'flex_get_object', 'flex_list_related', 'flex_get_references', 'flex_create_object', 'flex_update_object', 'flex_delete_object', 'flex_list_trash', 'flex_restore_trash', 'flex_list_media', 'flex_delete_media', 'flex_remove_translation'] as $name) {
            self::assertNull($tools[$name], $name);
        }
        foreach (['flex_list_directories', 'flex_get_directory', 'flex_get_blueprint'] as $name) {
            self::assertSame('api.access', $tools[$name], $name);
        }
    }
}
