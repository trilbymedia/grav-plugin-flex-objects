<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Flex\FlexObject;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\Api\Serializers\MediaSerializer;
use Grav\Plugin\FlexObjects\Api\DraftMedia;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use ReflectionMethod;

/**
 * The draft media routes of the create screen: what an upload answers with, and what happens to the files when
 * the object is created.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerDraftMediaTest extends TestCase
{
    use RestoresErrorHandlers;

    private const DRAFT = '567e2cd2-4c44-469e-8f02-9af746a3c6d3';

    private string $tempDir;
    private FlexApiController&MockObject $controller;
    private FlexDirectory&MockObject $directory;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/grav_flex_draft_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/tmp', 0775, true);

        $this->directory = $this->createMock(FlexDirectory::class);
        $this->directory->method('getFlexType')->willReturn('books');
        $this->directory->method('isEnabled')->willReturn(true);
        $this->directory->method('getMediaFolder')->willReturn('user-data://flex-objects/books/x');

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturn($this->directory);

        $locator = new class ($this->tempDir) {
            public function __construct(private readonly string $base)
            {
            }

            public function isStream(string $path): bool
            {
                return str_contains($path, '://');
            }

            public function findResource(string $uri, bool $absolute = true, bool $first = false): string|false
            {
                return str_starts_with($uri, 'tmp://') ? $this->base . '/tmp' : false;
            }
        };

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => in_array($key, ['flex_objects', 'locator'], true));
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => match ($key) {
            'flex_objects' => $flex,
            'locator' => $locator,
            default => null,
        });

        $this->controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config(['security' => ['uploads_dangerous_extensions' => ['php']]])])
            ->onlyMethods(['isSuperAdmin', 'getSerializer', 'getApiBaseUrl', 'draftMediaItems'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturn(true);
        $this->controller->method('getApiBaseUrl')->willReturn('/api/v1');
        // The draft folder's files by name stand in for the Media objects.
        $this->controller->method('draftMediaItems')->willReturnCallback(
            static fn (string $folder): array => array_map('basename', glob($folder . '/*') ?: []),
        );
        $serializer = $this->createMock(MediaSerializer::class);
        $serializer->method('serializeCollection')->willReturnCallback(static fn (iterable $media): array => array_values([...$media]));
        $this->controller->method('getSerializer')->willReturn($serializer);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tempDir));
        Grav::resetInstance();
    }

    #[Test]
    public function an_upload_names_the_files_it_stored_under_their_server_assigned_names(): void
    {
        $response = $this->controller->draftMediaUpload($this->uploadRequest([
            new DraftTestFile('photo.png', 'png'),
            new DraftTestFile('notes.txt', 'text'),
        ], ['random_name' => '1']));

        $body = json_decode((string) $response->getBody(), true);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('/api/v1/flex-objects/books/drafts/' . self::DRAFT . '/media', $response->getHeaderLine('Location'));
        self::assertCount(2, $body['meta']['uploaded']);
        foreach ($body['meta']['uploaded'] as $name) {
            // random_name renamed both, keeping the extension; the draft folder holds exactly those files.
            self::assertMatchesRegularExpression('/^(?!photo|notes).+\.(png|txt)$/', $name);
            self::assertFileExists($this->tempDir . '/tmp/flex-objects/drafts/books/' . self::DRAFT . '/' . $name);
        }
        self::assertSame(
            2,
            count(glob($this->tempDir . '/tmp/flex-objects/drafts/books/' . self::DRAFT . '/*') ?: []),
        );
        // The existing body stays: `data` is the draft's media list.
        $stored = $body['meta']['uploaded'];
        sort($stored);
        self::assertSame($stored, $body['data']);
    }

    #[Test]
    public function an_upload_without_renaming_reports_the_plain_names(): void
    {
        $response = $this->controller->draftMediaUpload($this->uploadRequest([new DraftTestFile('photo.png', 'png')]));

        self::assertSame(['photo.png'], json_decode((string) $response->getBody(), true)['meta']['uploaded']);
    }

    #[Test]
    public function files_that_did_not_move_are_reported_and_stay_in_the_draft(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('A read-only folder does not stop root.');
        }

        $drafts = new DraftMedia($this->tempDir . '/tmp/flex-objects/drafts');
        $folder = $drafts->open('books', self::DRAFT, 'alice');
        file_put_contents($folder . '/a.png', 'a');

        $target = $this->tempDir . '/object';
        mkdir($target, 0775, true);
        chmod($target, 0555);
        $object = $this->createMock(FlexObject::class);
        $object->method('getMediaFolder')->willReturn($target);

        $adopt = new ReflectionMethod($this->controller, 'adoptDraftMedia');
        try {
            $failed = $adopt->invoke($this->controller, $this->directory, self::DRAFT, $object);
        } finally {
            chmod($target, 0775);
        }

        self::assertSame(['a.png'], $failed);
        self::assertFileExists($folder . '/a.png');
        self::assertFileExists($folder . '.json');
    }

    #[Test]
    public function a_clean_move_reports_nothing_and_removes_the_draft(): void
    {
        $drafts = new DraftMedia($this->tempDir . '/tmp/flex-objects/drafts');
        $folder = $drafts->open('books', self::DRAFT, 'alice');
        file_put_contents($folder . '/a.png', 'a');

        $target = $this->tempDir . '/object';
        $object = $this->createMock(FlexObject::class);
        $object->method('getMediaFolder')->willReturn($target);

        $adopt = new ReflectionMethod($this->controller, 'adoptDraftMedia');
        $failed = $adopt->invoke($this->controller, $this->directory, self::DRAFT, $object);

        self::assertSame([], $failed);
        self::assertFileExists($target . '/a.png');
        self::assertDirectoryDoesNotExist($folder);
    }

    /**
     * @param list<UploadedFileInterface> $files
     * @param array<string, string> $body
     */
    private function uploadRequest(array $files, array $body = []): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('get')->willReturnCallback(static fn (string $name, $default = null) => $name === 'username' ? 'alice' : $default);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => 'books', 'draft' => self::DRAFT],
            'api_user' => $user,
            default => $default,
        });
        $request->method('getUploadedFiles')->willReturn(['file' => $files]);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }
}

final class DraftTestFile implements UploadedFileInterface
{
    private string $source;

    public function __construct(private readonly string $filename, string $contents)
    {
        $this->source = (string) tempnam(sys_get_temp_dir(), 'grav_flex_upload_');
        file_put_contents($this->source, $contents);
    }

    public function getStream(): StreamInterface
    {
        throw new \RuntimeException('Not needed in tests.');
    }

    public function moveTo(string $targetPath): void
    {
        rename($this->source, $targetPath);
    }

    public function getSize(): ?int
    {
        return file_exists($this->source) ? filesize($this->source) : null;
    }

    public function getError(): int
    {
        return UPLOAD_ERR_OK;
    }

    public function getClientFilename(): ?string
    {
        return $this->filename;
    }

    public function getClientMediaType(): ?string
    {
        return 'application/octet-stream';
    }
}
