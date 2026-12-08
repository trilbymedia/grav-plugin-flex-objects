<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\FlexObject;
use Grav\Common\Grav;
use Grav\Common\Media\Interfaces\MediaCollectionInterface;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\Api\Serializers\MediaSerializer;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The list endpoint adds a preview for media columns (admin2#235): the first
 * image of a file/avatar/pagemedia/picker field, plus how many files the field
 * holds, so Admin2 can show a thumbnail per row.
 */
#[CoversClass(FlexApiController::class)]
class FlexApiControllerListMediaTest extends TestCase
{
    private FlexApiController $controller;

    protected function setUp(): void
    {
        $grav = $this->createMock(Grav::class);
        $this->controller = new FlexApiController($grav, new Config([]));

        // No thumbnail service: previews fall back to the file's own URL.
        (new ReflectionProperty($this->controller, 'mediaSerializer'))
            ->setValue($this->controller, new MediaSerializer());
    }

    #[Test]
    public function file_field_values_give_their_file_names(): void
    {
        $value = [
            'user/data/flex-objects/photos/a/sunset.jpg' => ['name' => 'sunset.jpg', 'type' => 'image/jpeg'],
            'user/data/flex-objects/photos/a/g1.jpg' => ['type' => 'image/jpeg'],
        ];

        self::assertSame(['sunset.jpg', 'g1.jpg'], $this->invoke('listMediaNames', $value));
    }

    #[Test]
    public function picker_values_give_their_file_name(): void
    {
        self::assertSame(['photo.png'], $this->invoke('listMediaNames', 'images/photo.png'));
        self::assertSame(['a.png', 'b.png'], $this->invoke('listMediaNames', ['a.png', 'b.png', 'a.png']));
    }

    #[Test]
    public function empty_values_give_no_names(): void
    {
        self::assertSame([], $this->invoke('listMediaNames', null));
        self::assertSame([], $this->invoke('listMediaNames', ''));
        self::assertSame([], $this->invoke('listMediaNames', []));
        self::assertSame([], $this->invoke('listMediaNames', true));
    }

    #[Test]
    public function preview_prefers_the_first_image_and_counts_every_file(): void
    {
        $object = $this->objectWithMedia([
            'notes.pdf' => new ListMediaTestMedium('notes.pdf', 'application/pdf'),
            'one.jpg' => new ListMediaTestMedium('one.jpg', 'image/jpeg'),
            'two.png' => new ListMediaTestMedium('two.png', 'image/png'),
        ]);

        $value = [
            'notes.pdf' => ['name' => 'notes.pdf'],
            'one.jpg' => ['name' => 'one.jpg'],
            'two.png' => ['name' => 'two.png'],
        ];

        self::assertSame(
            [
                'name' => 'one.jpg',
                'url' => '/media/one.jpg',
                'thumbnail_url' => null,
                'image' => true,
                'count' => 3,
            ],
            $this->invoke('listMediaPreview', $object, 'gallery', $value),
        );
    }

    #[Test]
    public function a_field_without_images_previews_its_first_file(): void
    {
        $object = $this->objectWithMedia([
            'notes.pdf' => new ListMediaTestMedium('notes.pdf', 'application/pdf'),
        ]);

        $preview = $this->invoke('listMediaPreview', $object, 'attachment', ['notes.pdf' => ['name' => 'notes.pdf']]);

        self::assertSame('notes.pdf', $preview['name']);
        self::assertFalse($preview['image']);
        self::assertSame(1, $preview['count']);
    }

    #[Test]
    public function files_missing_from_the_media_are_skipped(): void
    {
        $object = $this->objectWithMedia([
            'kept.jpg' => new ListMediaTestMedium('kept.jpg', 'image/jpeg'),
        ]);

        $value = [
            'deleted.jpg' => ['name' => 'deleted.jpg'],
            'kept.jpg' => ['name' => 'kept.jpg'],
        ];

        $preview = $this->invoke('listMediaPreview', $object, 'gallery', $value);
        self::assertSame('kept.jpg', $preview['name']);
        self::assertSame(1, $preview['count']);

        self::assertNull($this->invoke('listMediaPreview', $object, 'gallery', ['gone.jpg' => ['name' => 'gone.jpg']]));
    }

    #[Test]
    public function a_field_that_is_not_media_has_no_preview(): void
    {
        $object = $this->createMock(FlexObject::class);
        $object->method('getMediaField')->willReturn(null);

        self::assertNull($this->invoke('listMediaPreview', $object, 'title', 'photo.jpg'));
    }

    #[Test]
    public function a_media_field_nested_in_tabs_is_a_media_column(): void
    {
        // Real-world blueprints put their fields in tabs or sections, so
        // the image field is not a top-level form field.
        $form = [
            'fields' => [
                'tabs' => [
                    'type' => 'tabs',
                    'fields' => [
                        'photo' => [
                            'type' => 'tab',
                            'fields' => [
                                'title' => ['type' => 'text'],
                                'image' => ['type' => 'file', 'destination' => 'self@'],
                            ],
                        ],
                        'place' => [
                            'type' => 'tab',
                            'fields' => [
                                'captured' => ['type' => 'datetime'],
                            ],
                        ],
                    ],
                ],
                'cover' => ['type' => 'filepicker'],
            ],
        ];

        $directory = $this->directoryWithForm($form);
        $listFields = ['image' => [], 'title' => ['link' => 'edit'], 'captured' => [], 'cover' => []];

        self::assertSame(['image', 'cover'], $this->invoke('listMediaColumns', $directory, $listFields));

        // The same lookup gives nested date and choice columns their real type.
        [$types] = $this->invoke('describeListFields', $directory, $listFields);
        self::assertSame(['image' => 'file', 'title' => 'text', 'captured' => 'datetime', 'cover' => 'filepicker'], $types);
    }

    /**
     * @param array<string, mixed> $form
     */
    private function directoryWithForm(array $form): FlexDirectory
    {
        $schema = new BlueprintSchema();
        $schema->embed('', ['form' => $form]);
        $schema->init();

        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('fields')->willReturn($form['fields']);
        $blueprint->method('schema')->willReturn($schema);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getBlueprint')->willReturn($blueprint);

        return $directory;
    }

    /**
     * @param array<string, ListMediaTestMedium> $files
     */
    private function objectWithMedia(array $files): FlexObject
    {
        $media = $this->createMock(MediaCollectionInterface::class);
        $media->method('offsetExists')->willReturnCallback(static fn($name) => isset($files[$name]));
        $media->method('offsetGet')->willReturnCallback(static fn($name) => $files[$name] ?? null);

        $object = $this->createMock(FlexObject::class);
        $object->method('getMediaField')->willReturn($media);

        return $object;
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($this->controller, $method))->invoke($this->controller, ...$args);
    }
}

/**
 * Just enough of a Medium for MediaSerializer::serialize().
 */
final class ListMediaTestMedium
{
    public function __construct(
        public readonly string $filename,
        private readonly string $mime,
    ) {}

    public function get(string $key): mixed
    {
        return match ($key) {
            'mime' => $this->mime,
            'size' => 100,
            default => null,
        };
    }

    public function url(): string
    {
        return '/media/' . $this->filename;
    }

    public function modified(): int
    {
        return 1_700_000_000;
    }
}
