<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The plugin installs on the Grav versions blueprints.yaml allows: that version is at least the `@since` of every
 * core class the plugin imports, and the plugin's own requirement check asks for the same version.
 */
class GravDependencyTest extends TestCase
{
    #[Test]
    public function the_grav_dependency_covers_every_core_class_the_plugin_uses(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge([$root . '/flex-objects.php'], $this->phpFiles($root . '/classes'), $this->phpFiles($root . '/cli'));

        $needed = '0.0.0';
        $by = [];
        foreach ($files as $file) {
            preg_match_all('/^use (Grav\\\\(?:Common|Framework)\\\\[A-Za-z0-9_\\\\]+);/m', (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $class) {
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                    continue;
                }
                $doc = (string) (new \ReflectionClass($class))->getDocComment();
                if (preg_match('/@since\s+(\d+\.\d+\.\d+)/', $doc, $since) === 1 && version_compare($since[1], $needed, '>')) {
                    $needed = $since[1];
                    $by = [$class, basename($file)];
                }
            }
        }

        $min = (new \ReflectionClassConstant(FlexObjectsPlugin::class, 'MIN_GRAV_VERSION'))->getValue();
        self::assertTrue(version_compare((string) $min, $needed, '>='), sprintf('MIN_GRAV_VERSION %s, but %s (%s) is @since %s', $min, $by[0] ?? '', $by[1] ?? '', $needed));

        $blueprint = Yaml::parse((string) file_get_contents($root . '/blueprints.yaml'));
        $grav = array_values(array_filter($blueprint['dependencies'], static fn (array $d): bool => $d['name'] === 'grav'))[0]['version'] ?? '';
        self::assertSame('>=' . $min, $grav, 'blueprints.yaml asks for the version the plugin checks');
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $dir): array
    {
        $list = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $list[] = $file->getPathname();
            }
        }

        return $list;
    }
}
