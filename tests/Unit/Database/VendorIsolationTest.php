<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * grav-db-kit ships Strauss-prefixed inside this plugin, so another plugin's copy (or a newer one) can never be loaded in its place. Same checks as the kit's packaging guide.
 */
class VendorIsolationTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    #[Test]
    public function no_plugin_code_names_the_unprefixed_kit(): void
    {
        $files = array_merge(
            glob(self::ROOT . '/flex-objects.php') ?: [],
            $this->phpFiles(self::ROOT . '/classes'),
            $this->phpFiles(self::ROOT . '/cli'),
            $this->phpFiles(self::ROOT . '/migrations'),
        );
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $code = (string)file_get_contents($file);
            // Strip the prefixed spelling, then nothing may be left.
            $bare = str_replace('Grav\\Plugin\\FlexObjects\\Vendor\\TrilbyMedia\\GravDbKit\\', '', $code);
            self::assertStringNotContainsString('TrilbyMedia\\GravDbKit\\', $bare, basename($file) . ' must use the prefixed kit names');
        }
    }

    #[Test]
    public function the_committed_autoloader_maps_only_the_plugin_and_the_prefixed_copy(): void
    {
        $psr4 = (string)file_get_contents(self::ROOT . '/vendor/composer/autoload_psr4.php');
        $static = (string)file_get_contents(self::ROOT . '/vendor/composer/autoload_static.php');

        foreach ([$psr4, $static] as $map) {
            self::assertStringNotContainsString('TrilbyMedia', $map);
            self::assertStringNotContainsString('phpunit', strtolower($map));
            self::assertStringNotContainsString('autoload_aliases', $map);
        }
        self::assertFileExists(self::ROOT . '/vendor-prefixed/autoload.php');
    }

    #[Test]
    public function the_prefixed_kit_loads_and_the_unprefixed_one_does_not(): void
    {
        self::assertTrue(class_exists('Grav\\Plugin\\FlexObjects\\Vendor\\TrilbyMedia\\GravDbKit\\Database\\Connection'));
        self::assertTrue(class_exists('Grav\\Plugin\\FlexObjects\\Vendor\\TrilbyMedia\\GravDbKit\\Database\\SchemaGuard'));
        self::assertFalse(class_exists('TrilbyMedia\\GravDbKit\\Database\\Connection', false));
    }

    #[Test]
    public function the_prefixed_copy_has_no_unprefixed_name_left(): void
    {
        foreach ($this->phpFiles(self::ROOT . '/vendor-prefixed/getgrav') as $file) {
            // Class names in strings spell the separator twice.
            $code = str_replace('\\\\', '\\', (string)file_get_contents($file));
            $bare = str_replace('Grav\\Plugin\\FlexObjects\\Vendor\\TrilbyMedia\\GravDbKit', '', $code);
            self::assertStringNotContainsString('TrilbyMedia\\GravDbKit', $bare, $file);
        }
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $out[] = $file->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
