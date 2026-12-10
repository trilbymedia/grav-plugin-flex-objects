<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\DraftMedia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Files uploaded on a create screen wait in an owner-scoped draft until the object is saved.
 */
#[CoversClass(DraftMedia::class)]
class DraftMediaTest extends TestCase
{
    private const DRAFT = '567e2cd2-4c44-469e-8f02-9af746a3c6d3';

    private string $root;
    private DraftMedia $drafts;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flex-drafts-' . bin2hex(random_bytes(4));
        $this->drafts = new DraftMedia($this->root);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    #[Test]
    public function only_uuid_v4_ids_are_accepted(): void
    {
        self::assertTrue(DraftMedia::isValidId(self::DRAFT));
        self::assertTrue(DraftMedia::isValidId(strtoupper(self::DRAFT)));
        self::assertFalse(DraftMedia::isValidId('../../etc'));
        self::assertFalse(DraftMedia::isValidId('567e2cd2-4c44-169e-8f02-9af746a3c6d3'));
        self::assertFalse(DraftMedia::isValidId(self::DRAFT . '/x'));
        self::assertFalse(DraftMedia::isValidId(''));
        self::assertFalse(DraftMedia::isValidId(null));
    }

    #[Test]
    public function paths_never_leave_the_root(): void
    {
        self::assertSame($this->root . '/authors/' . self::DRAFT, $this->drafts->folder('authors', strtoupper(self::DRAFT)));

        $this->expectException(\InvalidArgumentException::class);
        $this->drafts->folder('../authors', self::DRAFT);
    }

    #[Test]
    public function a_draft_belongs_to_the_user_who_started_it(): void
    {
        self::assertNull($this->drafts->owner('authors', self::DRAFT));
        self::assertTrue($this->drafts->isUsableBy('authors', self::DRAFT, 'mallory'));

        $this->drafts->open('authors', self::DRAFT, 'alice');
        $this->drafts->open('authors', self::DRAFT, 'mallory');

        self::assertSame('alice', $this->drafts->owner('authors', self::DRAFT));
        self::assertTrue($this->drafts->isUsableBy('authors', self::DRAFT, 'alice'));
        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, 'mallory'));
        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, ''));
    }

    #[Test]
    public function a_draft_without_a_readable_owner_is_nobody_s(): void
    {
        $this->drafts->open('authors', self::DRAFT, 'alice');
        file_put_contents($this->drafts->folder('authors', self::DRAFT) . '.json', 'garbage');

        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, 'alice'));
        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, ''));
    }

    #[Test]
    public function files_move_into_the_object_folder_and_the_draft_is_removed(): void
    {
        $folder = $this->drafts->open('authors', self::DRAFT, 'alice');
        file_put_contents($folder . '/photo.png', 'png');
        file_put_contents($folder . '/item.json', '{}');
        file_put_contents($folder . '/taken.txt', 'draft');
        file_put_contents($folder . '/.hidden', 'x');

        $target = $this->root . '/objects/abc';
        mkdir($target, 0775, true);
        file_put_contents($target . '/taken.txt', 'original');

        self::assertSame(['item.json', 'photo.png', 'taken.txt'], $this->drafts->files('authors', self::DRAFT));

        $moved = $this->drafts->moveTo('authors', self::DRAFT, $target, static fn (string $name): bool => $name === 'item.json');

        self::assertSame(['photo.png'], $moved);
        self::assertSame('png', file_get_contents($target . '/photo.png'));
        self::assertSame('original', file_get_contents($target . '/taken.txt'));
        self::assertFileDoesNotExist($target . '/item.json');
        self::assertDirectoryDoesNotExist($folder);
        self::assertFileDoesNotExist($folder . '.json');
    }

    #[Test]
    public function prune_removes_only_old_drafts(): void
    {
        $old = $this->drafts->open('authors', self::DRAFT, 'alice');
        $fresh = '0b6d8f0e-1c2a-4f3b-9d4e-5f6a7b8c9d0e';
        $this->drafts->open('authors', $fresh, 'alice');

        $past = time() - DraftMedia::MAX_AGE - 60;
        touch($old, $past);
        touch($old . '.json', $past);

        self::assertSame(2, $this->drafts->prune());
        self::assertDirectoryDoesNotExist($old);
        self::assertFileDoesNotExist($old . '.json');
        self::assertDirectoryExists($this->drafts->folder('authors', $fresh));
    }
}
