<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Builder;

use Grav\Common\Config\Config;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use Grav\Common\Grav;
use Grav\Common\Yaml;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Plugin\FlexObjects\Builder\BlueprintBuilder;
use Grav\Plugin\FlexObjects\Builder\BuilderException;
use Grav\Plugin\FlexObjects\Builder\BuilderModel;
use Grav\Plugin\FlexObjects\Builder\BuilderSite;
use Grav\Plugin\FlexObjects\Builder\CandidateDirectory;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Flex;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * The collection builder against a site made up of temp folders: what it refuses, what it writes, backups,
 * conflicts, warnings and creating collections. The core normaliser and the doctor run for real on every write.
 */
#[CoversClass(BlueprintBuilder::class)]
#[CoversClass(CandidateDirectory::class)]
#[CoversClass(Doctor::class)]
class BlueprintBuilderTest extends TestCase
{
    private const BOOKS = <<<'YAML'
title: Books
type: flex-objects
# Shown in the sidebar.
icon: book
label: '{{ object.title }}'
sync: { channel: books }
form:
  validation: loose
  fields:
    title: { type: text, label: Title, validate: { required: true }, list: link, search: true, size: large }
    year: { type: number, label: Year, list: true }
    lines: { type: list, label: Lines, fields: { .a: { type: text } } }
YAML;

    private string $root;
    private string $folder;
    /** @var object&BuilderSite */
    private object $site;
    private BlueprintBuilder $builder;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flex-builder-' . bin2hex(random_bytes(4));
        $this->folder = $this->root . '/user/blueprints/flex-objects';
        mkdir($this->folder, 0775, true);
        mkdir($this->root . '/plugin', 0775, true);
        mkdir($this->root . '/data', 0775, true);

        $locator = $this->createMock(UniformResourceLocator::class);
        $locator->method('isStream')->willReturn(false);
        // The Flex service the builder lists relation targets from and the doctor checks them against: `authors`
        // is the one enabled directory (see relationTargets() below).
        $authors = $this->createMock(FlexDirectory::class);
        $authors->method('getFlexType')->willReturn('authors');
        $authors->method('getTitle')->willReturn('Authors');
        $authors->method('isEnabled')->willReturn(true);
        $authors->method('getIndex')->willReturnCallback(static fn () => new GenericIndex([], $authors));
        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(static fn (string $type) => $type === 'authors' ? $authors : null);
        $flex->method('getDirectories')->willReturn(['authors' => $authors]);

        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => match ($key) {
            'locator' => $locator,
            'config' => new Config([]),
            'plugins' => (object) ['formFieldTypes' => []],
            'flex_objects' => $flex,
            default => null,
        });
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => $key === 'flex_objects');
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, $grav);

        $this->site = new class ($grav, $this->root) extends BuilderSite {
            /** @var array<string, array{url: string, path: ?string, enabled: bool, managed: bool}> */
            public array $directories = [];
            /** @var array<string, array<string, mixed>> */
            public array $configs = [];
            /** @var array<string, string> */
            public array $configFiles = [];
            /** @var array<string, bool> */
            public array $media = [];
            /** @var array<string, int|null> */
            public array $counts = [];
            /** @var list<string> */
            public array $storageTypes = ['files'];
            /** @var list<array{0: string, 1: ?ServerRequestInterface}> */
            public array $enabled = [];
            public int $cleared = 0;

            public function __construct(Grav $grav, private readonly string $root)
            {
                parent::__construct($grav);
            }

            public function userBlueprintFolder(): string
            {
                return $this->root . '/user/blueprints/flex-objects';
            }

            public function backupFolder(string $type): string
            {
                return $this->root . '/backups/' . $type;
            }

            public function blueprintFor(string $type): ?array
            {
                if (isset($this->directories[$type])) {
                    return $this->directories[$type];
                }
                $file = $this->userBlueprintFolder() . "/{$type}.yaml";

                return is_file($file) ? ['url' => "blueprints://flex-objects/{$type}.yaml", 'path' => $file, 'enabled' => false, 'managed' => true] : null;
            }

            public function typeExists(string $type): bool
            {
                return $this->blueprintFor($type) !== null;
            }

            public function relationTargets(): array
            {
                return [['type' => 'authors', 'title' => 'Authors']];
            }

            public function siteConfig(string $type): array
            {
                // An explicit storage path, so the storage the doctor opens lives in the temp folder.
                return array_replace_recursive(['data' => ['storage' => $this->root . "/data/{$type}.json"]], $this->configs[$type] ?? []);
            }

            public function siteConfigFile(string $type): ?string
            {
                return $this->configFiles[$type] ?? null;
            }

            public function hasObjectMedia(string $type): bool
            {
                return $this->media[$type] ?? false;
            }

            public function objectCount(string $type): ?int
            {
                return $this->counts[$type] ?? null;
            }

            public function storages(): array
            {
                return $this->storageTypes;
            }

            public function clearCache(): void
            {
                $this->cleared++;
            }

            public function enable(string $url, ?ServerRequestInterface $request): void
            {
                $this->enabled[] = [$url, $request];
            }
        };

        $this->builder = new BlueprintBuilder($this->site);
    }

    protected function tearDown(): void
    {
        @chmod($this->folder, 0775);
        exec('rm -rf ' . escapeshellarg($this->root));
        (new ReflectionProperty(Grav::class, 'instance'))->setValue(null, null);
    }

    #[Test]
    public function an_editable_blueprint_loads_with_its_model_yaml_and_hash(): void
    {
        $this->books();

        $data = $this->builder->load('books');

        self::assertTrue($data['editable']);
        self::assertNull($data['reason']);
        self::assertSame(self::BOOKS, $data['yaml']);
        self::assertSame(hash('sha256', self::BOOKS), $data['hash']);
        self::assertSame(['title', 'year', 'lines'], array_column($data['model']['fields'], 'name'));
        self::assertTrue($data['model']['fields'][2]['locked']);
        self::assertSame(['disabled', 'storage'], array_column($data['notes'], 'code'));
        self::assertSame('bin/plugin flex-objects migrate-storage books --to=database --switch', $data['notes'][1]['command']);
        self::assertSame(['editable' => true, 'reason' => null], $this->builder->status('books'));
    }

    #[Test]
    public function every_refusal_reason_opens_read_only_and_refuses_to_save(): void
    {
        $this->blueprint('fullform', "title: Full\nconfig:\n  data:\n    storage: x.json\n");
        $this->blueprint('layout', "title: Tabs\nform:\n  fields:\n    tabs: { type: tabs, fields: {} }\n");
        $this->blueprint('broken', "title: [unclosed\n");
        $this->blueprint('user-accounts', "title: Accounts\n");
        file_put_contents($this->root . '/plugin/contacts.yaml', "title: Contacts\n");
        $this->site->directories['contacts'] = ['url' => 'blueprints://flex-objects/contacts.yaml', 'path' => $this->root . '/plugin/contacts.yaml', 'enabled' => true, 'managed' => true];
        $this->blueprint('registered', "title: Registered\n");
        $this->site->directories['registered'] = ['url' => 'plugin://other/registered.yaml', 'path' => $this->folder . '/registered.yaml', 'enabled' => true, 'managed' => false];
        $this->site->directories['gone'] = ['url' => 'blueprints://flex-objects/gone.yaml', 'path' => null, 'enabled' => true, 'managed' => true];

        $expected = [
            'fullform' => 'full_form',
            'layout' => 'layout',
            'broken' => 'unreadable',
            'gone' => 'unreadable',
            'user-accounts' => 'builtin',
            'contacts' => 'not_user_blueprint',
            'registered' => 'not_user_blueprint',
        ];
        foreach ($expected as $type => $reason) {
            $data = $this->builder->load($type);
            self::assertFalse($data['editable'], $type);
            self::assertSame($reason, $data['reason'], $type);
            self::assertNull($data['model'], $type);
            self::assertSame($reason, $data['notes'][0]['code'], $type);
            self::assertSame(['editable' => false, 'reason' => $reason], $this->builder->status($type));

            foreach (['save' => fn () => $this->builder->save($type, ['fields' => []], (string) $data['hash']), 'preview' => fn () => $this->builder->preview($type, ['fields' => []], false)] as $action => $call) {
                $e = $this->refusal($call);
                self::assertSame(409, $e->getStatus(), "{$action} {$type}");
                self::assertSame('flex_builder_locked', $e->getErrorCode());
                self::assertSame(['reason' => $reason], $e->getExtra());
            }
        }

        // The YAML of a read-only blueprint is still shown when it can be read.
        self::assertSame("title: Contacts\n", $this->builder->load('contacts')['yaml']);
        self::assertSame("title: Full\nconfig:\n  data:\n    storage: x.json\n", file_get_contents($this->folder . '/fullform.yaml'), 'nothing was written');
    }

    #[Test]
    public function unknown_and_unsafe_types_are_not_found(): void
    {
        foreach (['ghost', '../config/system', 'Books', 'a/b', ''] as $type) {
            $e = $this->refusal(fn () => $this->builder->load($type));
            self::assertSame(404, $e->getStatus(), $type);
            self::assertSame('flex_builder_not_found', $e->getErrorCode());
            self::assertSame(['editable' => false, 'reason' => 'unreadable'], $this->builder->status($type));
        }
    }

    #[Test]
    public function saving_writes_short_form_yaml_and_keeps_locked_rows_and_unknown_keys(): void
    {
        $this->books();
        $data = $this->builder->load('books');
        $model = $data['model'];
        $model['title'] = 'Library';
        $model['fields'][] = ['name' => 'author', 'type' => 'relation', 'label' => 'Author', 'relation' => ['to' => 'authors', 'on_delete' => 'nullify'], 'list' => 'column'];
        $model['fields'][2]['label'] = 'Edited';

        $saved = $this->builder->save('books', self::json($model), $data['hash']);

        $written = (string) file_get_contents($this->folder . '/books.yaml');
        self::assertSame(hash('sha256', $written), $saved['hash']);
        self::assertSame($written, $saved['yaml']);
        $blueprint = Yaml::parse($written);
        self::assertSame('Library', $blueprint['title']);
        self::assertSame(['channel' => 'books'], $blueprint['sync']);
        self::assertSame('loose', $blueprint['form']['validation']);
        self::assertSame(['type' => 'list', 'label' => 'Lines', 'fields' => ['.a' => ['type' => 'text']]], $blueprint['form']['fields']['lines']);
        self::assertSame('large', $blueprint['form']['fields']['title']['size']);
        self::assertSame(['type' => 'relation', 'label' => 'Author', 'to' => 'authors', 'on_delete' => 'nullify', 'list' => true], $blueprint['form']['fields']['author']);
        self::assertArrayNotHasKey('config', $blueprint);
        self::assertStringNotContainsString('@', $written);
        self::assertSame(1, $this->site->cleared);

        // Read back, the file gives the model that was saved.
        $again = $this->builder->load('books');
        self::assertEquals($saved['model'], $again['model']);
        self::assertSame('Library', $again['model']['title']);

        // Saving the unchanged model writes the same bytes.
        $this->builder->save('books', self::json($again['model']), $again['hash']);
        self::assertSame($written, file_get_contents($this->folder . '/books.yaml'));
    }

    #[Test]
    public function a_file_that_changed_since_it_was_opened_is_not_overwritten(): void
    {
        $this->books();
        $data = $this->builder->load('books');
        $changed = self::BOOKS . "\n    extra: { type: text }\n";
        file_put_contents($this->folder . '/books.yaml', $changed);

        $e = $this->refusal(fn () => $this->builder->save('books', self::json($data['model']), $data['hash']));

        self::assertSame(409, $e->getStatus());
        self::assertSame('flex_builder_changed', $e->getErrorCode());
        self::assertSame(['hash' => hash('sha256', $changed)], $e->getExtra());
        self::assertSame($changed, file_get_contents($this->folder . '/books.yaml'));
        self::assertDirectoryDoesNotExist($this->root . '/backups/books/x', 'no backup either');
        self::assertSame([], glob($this->root . '/backups/books/*.yaml'));

        $e = $this->refusal(fn () => $this->builder->save('books', self::json($data['model']), null));
        self::assertSame(422, $e->getStatus());
    }

    #[Test]
    public function model_and_doctor_errors_block_the_save(): void
    {
        $this->books();
        $data = $this->builder->load('books');

        $model = $data['model'];
        $model['fields'][] = ['name' => 'storage_key', 'type' => 'text'];
        $e = $this->refusal(fn () => $this->builder->save('books', self::json($model), $data['hash']));
        self::assertSame(422, $e->getStatus());
        self::assertSame('flex_builder_invalid', $e->getErrorCode());
        self::assertSame('name', $e->getExtra()['doctor'][0]['code']);
        self::assertSame('storage_key', $e->getExtra()['doctor'][0]['field']);

        // What the doctor finds on the candidate (a site setting naming a storage class that doesn't exist).
        $this->site->configs['books'] = ['data' => ['storage' => ['class' => 'Nope\\Storage']]];
        $e = $this->refusal(fn () => $this->builder->save('books', self::json($data['model']), $data['hash']));
        self::assertSame(422, $e->getStatus());
        self::assertStringContainsString('Nope\\Storage does not exist', implode("\n", array_column($e->getExtra()['doctor'], 'message')));

        self::assertSame(self::BOOKS, file_get_contents($this->folder . '/books.yaml'));
        self::assertSame([], glob($this->root . '/backups/books/*.yaml') ?: []);
    }

    #[Test]
    public function site_settings_are_merged_into_the_candidate_before_the_doctor_runs(): void
    {
        $this->books();
        $model = $this->builder->load('books')['model'];
        self::assertSame([], array_column($this->builder->preview('books', self::json($model), false)['doctor'], 'message', 'level')['warning'] ?? []);

        // user/config/flex/books.yaml naming a list column the blueprint doesn't have.
        $this->site->configs['books'] = ['admin' => ['list' => ['fields' => ['ghost' => []]]]];
        $preview = $this->builder->preview('books', self::json($model), false);

        self::assertContains('List column `ghost` is not a field of the blueprint.', array_column($preview['doctor'], 'message'));
    }

    #[Test]
    public function preview_shows_old_and_new_yaml_and_warnings_without_writing(): void
    {
        $this->books();
        $this->site->counts['books'] = 12;
        $this->site->configFiles['books'] = $this->root . '/config/flex/books.yaml';
        $data = $this->builder->load('books');
        $model = $data['model'];
        array_pop($model['fields']);                 // lines removed
        unset($model['fields'][1]);                  // year removed
        $model['fields'] = array_values($model['fields']);
        $model['fields'][0]['type'] = 'textarea';     // title changes type
        $model['label'] = '{{ object.title }} ({{ object.nope }})';

        $preview = $this->builder->preview('books', self::json($model), false);

        self::assertSame(self::BOOKS, $preview['yaml_old']);
        self::assertStringContainsString('type: textarea', $preview['yaml_new']);
        self::assertSame($data['hash'], $preview['hash']);
        self::assertSame(
            ['field_removed', 'field_removed', 'type_changed', 'comments', 'config_override', 'label_field'],
            array_column($preview['warnings'], 'code')
        );
        self::assertSame(['year', 'lines', 'title'], array_column(array_slice($preview['warnings'], 0, 3), 'field'));
        self::assertSame([], array_filter($preview['doctor'], static fn (array $i) => $i['level'] === 'error'));
        self::assertSame(self::BOOKS, file_get_contents($this->folder . '/books.yaml'));
        self::assertDirectoryDoesNotExist($this->root . '/backups/books/none');
        self::assertSame([], glob($this->root . '/backups/books/*.yaml') ?: []);

        // An empty collection has no stored values to warn about.
        $this->site->counts['books'] = 0;
        self::assertNotContains('field_removed', array_column($this->builder->preview('books', self::json($model), false)['warnings'], 'code'));
    }

    #[Test]
    public function query_field_changes_on_a_database_collection_are_flagged(): void
    {
        $this->blueprint('notes', "title: Notes\nstorage: database\nform:\n  fields:\n    title: { type: text, list: link }\n");
        $this->site->media['notes'] = true;
        $this->site->storageTypes = ['files', 'database'];
        $model = $this->builder->load('notes')['model'];
        self::assertSame('database', $model['storage']);

        self::assertSame([], array_column($this->builder->preview('notes', self::json($model), false)['warnings'], 'code'));

        $model['fields'][0]['index'] = true;
        self::assertSame(['query_values'], array_column($this->builder->preview('notes', self::json($model), false)['warnings'], 'code'));
    }

    #[Test]
    public function the_first_translatable_field_writes_the_source_language(): void
    {
        $this->books();
        $data = $this->builder->load('books');
        self::assertNull($data['model']['translate']);
        $model = $data['model'];
        $model['fields'][0]['translate'] = true;

        $saved = $this->builder->save('books', self::json($model), $data['hash']);

        $blueprint = Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'));
        self::assertSame(['source' => 'en'], $blueprint['translate'], 'the site default language (en without languages)');
        self::assertTrue($blueprint['form']['fields']['title']['translate']);
        self::assertSame(['source' => 'en'], $saved['model']['translate']);

        // A source the client chose is kept.
        $model = $saved['model'];
        $model['translate'] = ['source' => 'de'];
        $saved = $this->builder->save('books', self::json($model), $saved['hash']);
        self::assertSame(['source' => 'de'], Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'))['translate']);

        // A client that knows nothing about translations (no `translate` keys) keeps what the file has.
        $model = $saved['model'];
        unset($model['translate']);
        foreach ($model['fields'] as $i => $field) {
            unset($model['fields'][$i]['translate']);
        }
        $model['title'] = 'Library';
        $this->builder->save('books', self::json($model), $saved['hash']);
        $blueprint = Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'));
        self::assertSame('Library', $blueprint['title']);
        self::assertSame(['source' => 'de'], $blueprint['translate']);
        self::assertTrue($blueprint['form']['fields']['title']['translate']);
    }

    #[Test]
    public function translation_rules_block_the_save_once_per_field(): void
    {
        $this->books();
        $data = $this->builder->load('books');

        // Translatable and indexed: the model check names the field, the doctor's same finding isn't repeated.
        $model = $data['model'];
        $model['fields'][0]['translate'] = true;
        $model['fields'][0]['index'] = true;
        $e = $this->refusal(fn () => $this->builder->save('books', self::json($model), $data['hash']));
        self::assertSame(422, $e->getStatus());
        $translate = array_values(array_filter($e->getExtra()['doctor'], static fn (array $i): bool => ($i['code'] ?? null) === 'translate'));
        self::assertCount(1, $translate);
        self::assertSame('title', $translate[0]['field']);

        // A relation the file marks translatable (a setting the builder doesn't edit on relations): the doctor refuses it.
        $this->blueprint('reviews', "title: Reviews
form:
  fields:
    title: { type: text }
    author: { type: relation, to: authors, translate: true }
");
        $preview = $this->builder->preview('reviews', self::json($this->builder->load('reviews')['model']), false);
        $translate = array_values(array_filter($preview['doctor'], static fn (array $i): bool => ($i['code'] ?? null) === 'translate'));
        self::assertSame(['author'], array_column($translate, 'field'));
        self::assertSame('error', $translate[0]['level']);
        self::assertStringContainsString('relation fields hold the same value in every language', $translate[0]['message']);
    }

    #[Test]
    public function the_palette_lists_translate_for_the_types_that_allow_it(): void
    {
        $types = array_column($this->builder->palette()['types'], 'props', 'type');

        self::assertContains('translate', $types['text']);
        self::assertContains('translate', $types['select']);
        self::assertNotContains('translate', $types['number']);
        self::assertNotContains('translate', $types['relation']);
        self::assertContains('_translations', $this->builder->palette()['reserved_names']);
        self::assertNull($this->builder->palette()['defaults']['translate']);
    }

    #[Test]
    public function backups_keep_the_newest_twenty(): void
    {
        $this->books();
        $versions = [];
        for ($i = 1; $i <= 23; $i++) {
            $data = $this->builder->load('books');
            $versions[] = $data['yaml'];
            $model = $data['model'];
            $model['title'] = "Books {$i}";
            $this->builder->save('books', self::json($model), $data['hash']);
        }

        $files = glob($this->root . '/backups/books/*.yaml') ?: [];
        self::assertCount(BlueprintBuilder::BACKUPS_KEPT, $files);
        $contents = array_map('file_get_contents', $files);
        sort($contents);
        $kept = array_slice($versions, -20);
        sort($kept);
        self::assertSame($kept, $contents, 'the 20 newest versions are kept, the 3 oldest are gone');
        self::assertNotContains(self::BOOKS, $contents);
    }

    #[Test]
    public function a_failed_write_leaves_the_old_file_in_place(): void
    {
        $this->books();
        $data = $this->builder->load('books');
        $model = $data['model'];
        $model['title'] = 'Never written';
        chmod($this->folder, 0555);

        $e = $this->refusal(fn () => $this->builder->save('books', self::json($model), $data['hash']));

        chmod($this->folder, 0775);
        self::assertSame(500, $e->getStatus());
        self::assertSame('flex_builder_write', $e->getErrorCode());
        self::assertSame(self::BOOKS, file_get_contents($this->folder . '/books.yaml'));
        self::assertSame(['books.yaml'], array_values(array_diff(scandir($this->folder) ?: [], ['.', '..'])), 'no temp file left behind');
    }

    #[Test]
    public function a_new_collection_is_written_with_trash_and_left_disabled(): void
    {
        $data = $this->builder->create(self::json($this->newModel()), false);

        $written = (string) file_get_contents($this->folder . '/books.yaml');
        self::assertSame(<<<'YAML'
title: Books
icon: book
trash: true
type: flex-objects
form:
  fields:
    title:
      type: text
      label: Title
      validate:
        required: true
      list: link
      search: true

YAML, $written);
        self::assertTrue($data['editable']);
        self::assertFalse($data['enabled']);
        self::assertSame(hash('sha256', $written), $data['hash']);
        self::assertSame([], $this->site->enabled);
        self::assertSame(1, $this->site->cleared);

        // Trash can be turned off in the model.
        $this->builder->create(self::json(['type' => 'notes', 'trash' => ['enabled' => false]] + $this->newModel()), false);
        self::assertArrayNotHasKey('trash', Yaml::parse((string) file_get_contents($this->folder . '/notes.yaml')));
    }

    #[Test]
    public function a_new_collection_can_be_enabled_at_once(): void
    {
        $request = $this->createMock(ServerRequestInterface::class);

        $data = $this->builder->create(self::json($this->newModel()), true, $request);

        self::assertTrue($data['enabled']);
        self::assertSame([['blueprints://flex-objects/books.yaml', $request]], $this->site->enabled);
    }

    #[Test]
    public function create_refuses_existing_and_invalid_types(): void
    {
        $this->books();
        $e = $this->refusal(fn () => $this->builder->create(self::json($this->newModel()), true));
        self::assertSame(409, $e->getStatus());
        self::assertSame('flex_builder_exists', $e->getErrorCode());
        self::assertSame(self::BOOKS, file_get_contents($this->folder . '/books.yaml'));

        // Any blueprint location counts, enabled or not.
        $this->site->directories['contacts'] = ['url' => 'blueprints://flex-objects/contacts.yaml', 'path' => $this->root . '/plugin/contacts.yaml', 'enabled' => false, 'managed' => true];
        self::assertSame('flex_builder_exists', $this->refusal(fn () => $this->builder->create(['type' => 'contacts'] + $this->newModel(), false))->getErrorCode());

        foreach (['../evil', 'Books', 'a', str_repeat('a', 49), '9lives', 'with_underscore', 'builder', 'trash', 'config', "builder\n", "notes\n"] as $type) {
            $e = $this->refusal(fn () => $this->builder->create(['type' => $type] + $this->newModel(), false));
            self::assertSame(422, $e->getStatus(), $type);
            self::assertSame('type', $e->getExtra()['doctor'][0]['code']);
        }
        self::assertSame(['books.yaml'], array_values(array_diff(scandir($this->folder) ?: [], ['.', '..'])));
        self::assertDirectoryDoesNotExist($this->root . '/user/blueprints/evil.yaml');
        self::assertSame([], $this->site->enabled);

        // A model with errors writes nothing.
        $e = $this->refusal(fn () => $this->builder->create(['type' => 'notes', 'fields' => []] + $this->newModel(), true));
        self::assertSame(422, $e->getStatus());
        self::assertFileDoesNotExist($this->folder . '/notes.yaml');
        self::assertSame([], $this->site->enabled);
    }

    #[Test]
    public function other_settings_are_only_written_back_as_the_file_has_them(): void
    {
        $this->books();
        $data = $this->builder->load('books');
        $title = 0;

        $attempts = [
            'numbered directive on a field' => static function (array $m) use ($title): array {
                $m['fields'][$title]['extra']['config-default@1'] = 'plugins.flex-objects.database.mysql.password';
                return $m;
            },
            'data-options@1 on a field' => static function (array $m) use ($title): array {
                $m['fields'][$title]['extra']['data-options@1'] = ['Grav\\Common\\Filesystem\\Folder::delete', '/tmp/x'];
                return $m;
            },
            'a plain data map on a field' => static function (array $m) use ($title): array {
                $m['fields'][$title]['extra']['data'] = ['options' => ['action' => 'data', 'params' => ['Foo::bar']]];
                return $m;
            },
            'a changed kept value' => static function (array $m) use ($title): array {
                $m['fields'][$title]['extra']['size'] = 'small';
                return $m;
            },
            'a new kept key on a field' => static function (array $m) use ($title): array {
                $m['fields'][$title]['extra']['autofocus'] = true;
                return $m;
            },
            'import@2 on the blueprint' => static function (array $m): array {
                $m['extra']['import@2'] = 'partials/evil';
                return $m;
            },
            'storage through other settings' => static function (array $m): array {
                $m['storage'] = null;
                $m['extra']['storage'] = 'user/config/plugins/flex-objects.yaml';
                return $m;
            },
            'storage left out with null' => static function (array $m): array {
                $m['storage'] = null;
                return $m;
            },
            'a new field with other settings' => static function (array $m): array {
                $m['fields'][] = ['name' => 'isbn', 'type' => 'text', 'extra' => ['data' => ['x' => 1]]];
                return $m;
            },
            'an option value that reads as a directive' => static function (array $m): array {
                $m['fields'][] = ['name' => 'kind', 'type' => 'select', 'options' => [['value' => 'data-options@1', 'label' => 'X']]];
                return $m;
            },
        ];
        foreach ($attempts as $name => $change) {
            $model = $change(self::json($data['model']));
            $e = $this->refusal(fn () => $this->builder->save('books', $model, $data['hash']));
            self::assertSame(422, $e->getStatus(), $name);
            self::assertSame('flex_builder_invalid', $e->getErrorCode(), $name);
            self::assertSame(self::BOOKS, file_get_contents($this->folder . '/books.yaml'), $name);

            $preview = $this->builder->preview('books', $model, false);
            self::assertNotSame([], array_filter($preview['doctor'], static fn (array $i) => $i['level'] === 'error'), $name);
        }

        // Kept settings the file has may stay, be dropped, or come along with a duplicated field.
        $model = self::json($data['model']);
        $copy = $model['fields'][0];
        $copy['name'] = 'title_copy';
        $model['fields'][] = $copy;
        $model['extra'] = ['sync' => ['channel' => 'books']];
        $this->builder->save('books', $model, $data['hash']);
        $written = Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'));
        self::assertSame('large', $written['form']['fields']['title_copy']['size']);
        self::assertArrayNotHasKey('type', $written);
        self::assertArrayNotHasKey('validation', $written['form'], 'form settings dropped with the rest of `extra`');
    }

    #[Test]
    public function a_new_collection_keeps_no_settings_a_client_makes_up(): void
    {
        foreach ([
            'top' => ['extra' => ['storage' => ['class' => 'Foo', 'options' => ['folder' => '/etc']]]],
            'field' => ['fields' => [['name' => 'title', 'type' => 'text', 'extra' => ['size' => 'large']]]],
        ] as $name => $change) {
            $e = $this->refusal(fn () => $this->builder->create(self::json($change + $this->newModel()), false));
            self::assertSame(422, $e->getStatus(), $name);
            self::assertContains('extra', array_column($e->getExtra()['doctor'], 'code'), $name);
            self::assertFileDoesNotExist($this->folder . '/books.yaml');
        }

        // The marker the builder adds itself is fine to send back.
        $this->builder->create(self::json(['extra' => ['type' => 'flex-objects']] + $this->newModel()), false);
        self::assertSame('flex-objects', Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'))['type']);
    }

    #[Test]
    public function the_palette_patterns_carry_no_delimiters_or_modifiers(): void
    {
        $this->books();
        $palette = $this->builder->palette();

        self::assertSame('^[a-z][a-z0-9-]{1,47}$', $palette['type_pattern']);
        self::assertSame('^[a-z_][a-z0-9_]{0,63}$', $palette['name_pattern']);
    }

    #[Test]
    public function database_storage_and_file_fields_need_the_database(): void
    {
        $model = ['storage' => 'database', 'fields' => [['name' => 'title', 'type' => 'text'], ['name' => 'cover', 'type' => 'file']]] + $this->newModel();

        $e = $this->refusal(fn () => $this->builder->create(self::json($model), false));
        self::assertSame(['storage'], array_column(array_filter($e->getExtra()['doctor'], static fn ($i) => isset($i['code'])), 'code'));

        $this->site->storageTypes = ['files', 'database'];
        // The doctor now says when `storage: database` has no registered storage type behind it.
        FlexDirectoryConfig::registerStorageType('database', DatabaseStorage::class);
        $this->builder->create(self::json($model), false);
        $blueprint = Yaml::parse((string) file_get_contents($this->folder . '/books.yaml'));
        self::assertSame('database', $blueprint['storage']);
        self::assertSame(['type' => 'file'], $blueprint['form']['fields']['cover']);

        // On file storage a file field is refused.
        $e = $this->refusal(fn () => $this->builder->create(self::json(['type' => 'notes', 'storage' => 'files'] + $model), false));
        self::assertSame(['type'], array_column(array_filter($e->getExtra()['doctor'], static fn ($i) => isset($i['code'])), 'code'));
    }

    #[Test]
    public function preview_of_a_new_collection_reports_a_taken_type(): void
    {
        $this->books();

        $preview = $this->builder->preview('books', self::json($this->newModel()), true);

        self::assertSame('', $preview['yaml_old']);
        self::assertSame('exists', $preview['doctor'][0]['code']);
        self::assertStringContainsString('trash: true', $preview['yaml_new']);
        self::assertNull($preview['hash']);

        $preview = $this->builder->preview('../evil', self::json($this->newModel()), true);
        self::assertSame('type', $preview['doctor'][0]['code']);
        self::assertDirectoryDoesNotExist($this->root . '/evil');
    }

    #[Test]
    public function preview_of_a_new_collection_with_a_reserved_type_reports_the_error_create_refuses_with(): void
    {
        foreach (BuilderModel::RESERVED_TYPES as $type) {
            $preview = $this->builder->preview($type, self::json($this->newModel()), true);
            $errors = array_values(array_filter($preview['doctor'], static fn (array $i): bool => ($i['level'] ?? null) === 'error'));
            self::assertSame('type', $errors[0]['code'] ?? null, $type);
            self::assertSame("`{$type}` is a reserved name; choose another type.", $errors[0]['message'], $type);

            $e = $this->refusal(fn () => $this->builder->create(['type' => $type] + $this->newModel(), false));
            self::assertSame('flex_builder_invalid', $e->getErrorCode());
            self::assertSame($errors[0]['message'], $e->getExtra()['doctor'][0]['message']);
        }
    }

    #[Test]
    public function the_palette_lists_types_targets_and_the_new_model(): void
    {
        $palette = $this->builder->palette();

        self::assertSame(array_keys(BuilderModel::PALETTE), array_column($palette['types'], 'type'));
        self::assertTrue($palette['types'][15]['media']);
        self::assertSame([['type' => 'authors', 'title' => 'Authors']], $palette['directories']);
        self::assertSame(['files'], $palette['storages']);
        self::assertSame(['enabled' => true, 'days' => 30], $palette['defaults']['trash']);
        self::assertSame('files', $palette['defaults']['storage']);
    }

    private function books(): void
    {
        $this->blueprint('books', self::BOOKS);
    }

    private function blueprint(string $type, string $yaml): void
    {
        file_put_contents($this->folder . "/{$type}.yaml", $yaml);
    }

    /**
     * @return array<string, mixed>
     */
    #[Test]
    public function a_toggle_is_written_with_bool_validation(): void
    {
        $model = $this->newModel();
        $model['fields'][] = ['name' => 'published', 'type' => 'toggle', 'label' => 'Published', 'list' => 'column'];
        $this->builder->create(self::json($model), false);

        $written = (string) file_get_contents($this->folder . '/books.yaml');
        self::assertStringContainsString("    published:\n      type: toggle\n      label: Published\n      validate:\n        type: bool\n", $written);
    }

    private function newModel(): array
    {
        return [
            'type' => 'books',
            'title' => 'Books',
            'icon' => 'book',
            'fields' => [['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'list' => 'link', 'search' => true]],
        ];
    }

    /**
     * The model as a client sends it back (through JSON).
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    private static function json(array $model): array
    {
        return json_decode((string) json_encode($model), true);
    }

    private function refusal(callable $call): BuilderException
    {
        try {
            $call();
        } catch (BuilderException $e) {
            return $e;
        }
        self::fail('Expected a BuilderException.');
    }
}
