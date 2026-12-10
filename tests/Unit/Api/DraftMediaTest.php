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

        $result = $this->drafts->moveTo('authors', self::DRAFT, $target, static fn (string $name): bool => $name === 'item.json');

        self::assertSame(['moved' => ['photo.png'], 'failed' => []], $result);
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

        self::assertSame(1, $this->drafts->prune());
        self::assertDirectoryDoesNotExist($old);
        self::assertFileDoesNotExist($old . '.json');
        self::assertDirectoryExists($this->drafts->folder('authors', $fresh));
    }

    #[Test]
    public function a_draft_folder_without_its_owner_record_is_nobody_s(): void
    {
        $folder = $this->drafts->open('authors', self::DRAFT, 'alice');
        unlink($folder . '.json');

        self::assertSame('', $this->drafts->owner('authors', self::DRAFT));
        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, 'alice'));
        self::assertFalse($this->drafts->isUsableBy('authors', self::DRAFT, 'mallory'));

        // It is not adopted by whoever opens it next.
        $this->expectException(\RuntimeException::class);
        $this->drafts->open('authors', self::DRAFT, 'mallory');
    }

    #[Test]
    public function the_owner_record_exists_as_soon_as_the_folder_does(): void
    {
        $folder = $this->drafts->open('authors', self::DRAFT, 'alice');

        self::assertFileExists($folder . '.json');
        self::assertSame('alice', $this->drafts->owner('authors', self::DRAFT));
    }

    #[Test]
    public function prune_keeps_a_draft_that_is_still_in_use_with_its_owner_record(): void
    {
        // Uploads touch the folder, never the owner record: at 24 hours and a minute the record alone looks old.
        $folder = $this->drafts->open('authors', self::DRAFT, 'alice');
        $past = time() - DraftMedia::MAX_AGE - 60;
        touch($folder . '.json', $past);
        touch($folder, time() - 3600);

        self::assertSame(0, $this->drafts->prune());
        self::assertDirectoryExists($folder);
        self::assertSame('alice', $this->drafts->owner('authors', self::DRAFT));

        // Old on both counts: the folder and the record go together.
        touch($folder, $past);
        self::assertSame(1, $this->drafts->prune());
        self::assertDirectoryDoesNotExist($folder);
        self::assertFileDoesNotExist($folder . '.json');

        // A lone owner record, or a lone folder, of an old draft is cleaned up too.
        $lone = '0b6d8f0e-1c2a-4f3b-9d4e-5f6a7b8c9d0e';
        file_put_contents($this->root . '/authors/' . $lone . '.json', '{"user":"alice"}');
        touch($this->root . '/authors/' . $lone . '.json', $past);
        self::assertSame(1, $this->drafts->prune());
        self::assertFileDoesNotExist($this->root . '/authors/' . $lone . '.json');
    }

    #[Test]
    public function files_are_copied_when_the_target_is_on_another_filesystem(): void
    {
        $drafts = new DraftMedia($this->root, static fn (string $from, string $dir): bool => false);
        $folder = $drafts->open('authors', self::DRAFT, 'alice');
        file_put_contents($folder . '/photo.png', 'png');
        chmod($folder . '/photo.png', 0600);

        $target = $this->root . '/objects/abc';
        $result = $drafts->moveTo('authors', self::DRAFT, $target);

        self::assertSame(['moved' => ['photo.png'], 'failed' => []], $result);
        self::assertSame('png', file_get_contents($target . '/photo.png'));
        self::assertSame(0666 & ~umask(), fileperms($target . '/photo.png') & 0777);
        self::assertDirectoryDoesNotExist($folder);
    }

    #[Test]
    public function a_draft_with_a_file_that_did_not_move_is_kept(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('A read-only folder does not stop root.');
        }

        $folder = $this->drafts->open('authors', self::DRAFT, 'alice');
        file_put_contents($folder . '/a.png', 'a');
        file_put_contents($folder . '/b.png', 'b');

        $target = $this->root . '/objects/locked';
        mkdir($target, 0775, true);
        chmod($target, 0555);
        try {
            $result = $this->drafts->moveTo('authors', self::DRAFT, $target);
        } finally {
            chmod($target, 0775);
        }

        self::assertSame([], $result['moved']);
        self::assertSame(['a.png', 'b.png'], $result['failed']);
        // Nothing is thrown away: the files and the owner record are still there.
        self::assertSame(['a.png', 'b.png'], $this->drafts->files('authors', self::DRAFT));
        self::assertSame('alice', $this->drafts->owner('authors', self::DRAFT));
        self::assertFileDoesNotExist($target . '/a.png');
    }
}
