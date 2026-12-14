<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Common\Flex\Types\Generic\GenericObject;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Doctor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * `bin/plugin flex-objects doctor` and the doctor findings Admin2 shows to super admins.
 */
#[CoversClass(Doctor::class)]
class DoctorTest extends TestCase
{
    private string $dir;
    /** @var array<string, mixed> */
    private array $groups = [];
    private Doctor $doctor;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-doctor-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0775, true);

        $locator = $this->createMock(UniformResourceLocator::class);
        $locator->method('isStream')->willReturn(false);

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(fn ($key) => match ($key) {
            'locator' => $locator,
            'config' => new Config(['groups' => $this->groups]),
            default => null,
        });

        $this->doctor = new Doctor($grav);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        Grav::resetInstance();
    }

    #[Test]
    public function blueprint_files_must_exist_and_parse(): void
    {
        file_put_contents($this->dir . '/broken.yaml', "title: [unclosed\n");
        file_put_contents($this->dir . '/scalar.yaml', "just text\n");
        file_put_contents($this->dir . '/empty.yaml', '');
        file_put_contents($this->dir . '/ok.yaml', "title: Ok\n");

        self::assertStringContainsString('is missing', $this->doctor->checkBlueprintFile($this->dir . '/ghost.yaml')[0]['message']);
        self::assertStringContainsString('YAML error', $this->doctor->checkBlueprintFile($this->dir . '/broken.yaml')[0]['message']);
        self::assertStringContainsString('not a YAML map', $this->doctor->checkBlueprintFile($this->dir . '/scalar.yaml')[0]['message']);
        self::assertStringContainsString('is empty', $this->doctor->checkBlueprintFile($this->dir . '/empty.yaml')[0]['message']);
        self::assertSame([], $this->doctor->checkBlueprintFile($this->dir . '/ok.yaml'));
    }

    #[Test]
    public function a_storage_class_that_does_not_exist_is_an_error(): void
    {
        $items = $this->doctor->checkDirectory($this->directory(['data.storage' => ['class' => 'Nope\\Storage']]));

        self::assertSame('error', $items[0]['level']);
        self::assertStringContainsString('Nope\\Storage does not exist', $items[0]['message']);
        self::assertSame(['errors' => 1, 'warnings' => 0], Doctor::counts($items));
    }

    #[Test]
    public function list_and_search_fields_must_be_blueprint_fields(): void
    {
        $items = $this->doctor->checkDirectory($this->directory([
            'admin.list.fields' => ['title' => null, 'updated_timestamp' => null, 'ghost' => null],
            'data.search.fields' => ['title', 'phantom'],
        ]));

        self::assertSame([
            'List column `ghost` is not a field of the blueprint.',
            'Search field `phantom` is not a field of the blueprint.',
        ], array_column($items, 'message'));
        self::assertSame(['errors' => 0, 'warnings' => 2], Doctor::counts($items));
    }

    #[Test]
    public function a_directory_no_group_may_use_gets_one_uncounted_info_note(): void
    {
        $directory = $this->directory(['admin.permissions' => ['admin.books' => [], 'api.books' => []]]);

        $items = $this->doctor->checkDirectory($directory);
        self::assertCount(1, $items);
        self::assertSame('info', $items[0]['level']);
        self::assertStringContainsString('`admin.books`, `api.books`', $items[0]['message']);
        self::assertSame(['errors' => 0, 'warnings' => 0], Doctor::counts($items));

        $this->groups = ['editors' => ['access' => ['api' => ['books' => ['list' => true]]]]];
        self::assertSame([], $this->doctor->checkDirectory($directory));
    }

    #[Test]
    public function built_in_directories_skip_the_permission_warning(): void
    {
        self::assertSame([], $this->doctor->checkDirectory($this->directory(['admin.permissions' => ['admin.users' => []]], 'user-accounts')));
    }

    #[Test]
    public function a_type_named_like_a_reserved_route_word_is_a_warning(): void
    {
        foreach (['trash', 'builder', 'config', 'blueprints', 'drafts', 'new'] as $type) {
            $items = $this->doctor->checkDirectory($this->directory([], $type));
            self::assertSame('warning', $items[0]['level'] ?? null, $type);
            self::assertStringContainsString("Type `{$type}` is a reserved name", $items[0]['message']);
            self::assertSame(['errors' => 0, 'warnings' => 1], Doctor::counts($items), $type);
        }

        self::assertSame([], $this->doctor->checkDirectory($this->directory([], 'trash-cans')));
    }

    #[Test]
    public function a_blueprint_array_is_checked_without_a_file(): void
    {
        // Loading a blueprint reads the plugin container's form field types: a bare Grav answers, rather than booting one.
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'plugins' ? (object) ['formFieldTypes' => []] : null);
        (new \ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);
        $file = $this->dir . '/books.yaml';

        self::assertStringContainsString('is empty or not a YAML map', $this->doctor->checkBlueprintArray('books', [], $file)[0]['message']);

        // The core normaliser runs first: a relation without `to` is an error naming the type and the file.
        $items = $this->doctor->checkBlueprintArray('books', ['title' => 'Books', 'form' => ['fields' => ['author' => ['type' => 'relation']]]], $file);
        self::assertSame('error', $items[0]['level']);
        self::assertStringContainsString('fails to load', $items[0]['message']);
        self::assertStringContainsString('needs `to`', $items[0]['message']);
        self::assertFileDoesNotExist($file);

        // A sound blueprint, with the site's own settings merged in as Grav merges them.
        $blueprint = ['title' => 'Books', 'form' => ['fields' => ['title' => ['type' => 'text', 'list' => 'link']]]];
        $site = ['data' => ['storage' => $this->dir . '/data/books.json']];

        self::assertSame([], array_filter($this->doctor->checkBlueprintArray('books', $blueprint, $file, $site), static fn (array $i) => $i['level'] !== 'info'));
        $items = $this->doctor->checkBlueprintArray('books', $blueprint, $file, $site + ['admin' => ['list' => ['fields' => ['ghost' => []]]]]);
        self::assertContains('List column `ghost` is not a field of the blueprint.', array_column($items, 'message'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function directory(array $config, string $type = 'books', int $objects = 0): FlexDirectory
    {
        $file = $this->dir . "/{$type}.yaml";
        file_put_contents($file, "title: Books\n");

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('get')->willReturnCallback(static fn (string $name) => $name === 'title' ? ['type' => 'text'] : null);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('getBlueprintFile')->willReturn($file);
        $directory->method('getBlueprint')->willReturn($blueprint);
        $directory->method('getObjectClass')->willReturn(GenericObject::class);
        $directory->method('getStorageFolder')->willReturn($this->dir . '/data');
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === null ? $config : ($config[$key] ?? $default));
        $entries = [];
        for ($i = 1; $i <= $objects; $i++) {
            $entries["o{$i}"] = ['key' => "o{$i}", 'storage_key' => "o{$i}", 'storage_timestamp' => 1];
        }
        $directory->method('getIndex')->willReturn(new GenericIndex($entries, $directory));

        return $directory;
    }
}
