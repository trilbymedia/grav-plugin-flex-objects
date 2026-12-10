<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Migration;

use Grav\Plugin\FlexObjects\Migration\StorageSwitch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `--switch` writes one key, `data.storage`, to `user/config/flex/{type}.yaml`, and takes it out again on the way back.
 */
#[CoversClass(StorageSwitch::class)]
class StorageSwitchTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-switch-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function a_missing_file_is_created_and_deleted_again_when_nothing_else_is_in_it(): void
    {
        $file = "{$this->dir}/flex/contacts.yaml";
        $switch = new StorageSwitch($file);

        self::assertNull($switch->current());
        self::assertNull($switch->set('database'), 'There was nothing to back up');
        self::assertFileExists($file);
        self::assertSame(['data' => ['storage' => 'database']], $switch->read());
        self::assertSame('database', $switch->current());

        $backup = $switch->remove();

        self::assertFileDoesNotExist($file, 'The site is back to having no file for this type');
        self::assertSame("{$file}.bak", $backup);
        self::assertStringContainsString('storage: database', (string)file_get_contents($backup), 'The backup is the file as it was before the change');
    }

    #[Test]
    public function other_keys_are_kept_and_the_old_file_is_backed_up(): void
    {
        $file = "{$this->dir}/contacts.yaml";
        mkdir($this->dir);
        file_put_contents($file, "# my settings\nsite:\n  shortcode: false\ndata:\n  search:\n    options:\n      contains: 1\n  storage: 'user-data://flex-objects/old.json'\n");
        $switch = new StorageSwitch($file);

        self::assertSame('user-data://flex-objects/old.json', $switch->current());
        $backup = $switch->set('database');

        self::assertSame("{$file}.bak", $backup);
        self::assertStringContainsString('# my settings', (string)file_get_contents($backup));
        self::assertSame([
            'site' => ['shortcode' => false],
            'data' => ['search' => ['options' => ['contains' => 1]], 'storage' => 'database'],
        ], $switch->read());

        $switch->set(['class' => 'Grav\\Framework\\Flex\\Storage\\FolderStorage', 'options' => ['folder' => 'user-data://flex-objects/contacts']]);
        self::assertSame('user-data://flex-objects/contacts', $switch->current()['options']['folder']);

        $switch->remove();
        self::assertSame([
            'site' => ['shortcode' => false],
            'data' => ['search' => ['options' => ['contains' => 1]]],
        ], $switch->read(), 'Only data.storage is taken out');
    }

    #[Test]
    public function a_file_that_is_not_a_map_is_left_alone(): void
    {
        mkdir($this->dir);
        $file = "{$this->dir}/contacts.yaml";
        file_put_contents($file, "just text\n");

        $this->expectException(\RuntimeException::class);
        try {
            (new StorageSwitch($file))->set('database');
        } finally {
            self::assertSame("just text\n", file_get_contents($file));
            self::assertFileDoesNotExist("{$file}.bak");
        }
    }
}
