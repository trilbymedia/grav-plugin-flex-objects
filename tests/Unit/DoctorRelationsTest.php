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
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Plugin\FlexObjects\Doctor;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * The doctor's relation rules: targets, fields in lists, reverse names, `on_delete`, index fields, delete cycles,
 * dangling keys and `admin.list.detail` pairs a relation already covers.
 */
#[CoversClass(Doctor::class)]
class DoctorRelationsTest extends TestCase
{
    private string $dir;
    /** @var array<string, array{fields: array<string, mixed>, config?: array<string, mixed>, rows?: array<string, array<string, mixed>>, enabled?: bool, index?: list<string>|null}> */
    private array $site = [];
    /** @var array<string, FlexDirectory> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flex-doctor-rel-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0775, true);
        $this->site = [
            'authors' => ['fields' => ['name' => ['type' => 'text']], 'rows' => ['tolkien' => [], 'herbert' => []]],
            'genres' => ['fields' => ['title' => ['type' => 'text']], 'rows' => ['fantasy' => []]],
            'books' => [
                'fields' => [
                    'title' => ['type' => 'text'],
                    'author' => ['type' => 'relation', 'to' => 'authors', 'validate' => ['required' => true]],
                    'genres' => ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'on_delete' => 'nullify'],
                    'year' => ['type' => 'number', 'index' => true],
                ],
                'rows' => ['hobbit' => ['author' => 'tolkien', 'genres' => ['fantasy']], 'dune' => ['author' => 'herbert']],
            ],
            'reviews' => [
                'fields' => ['book' => ['type' => 'relation', 'to' => 'books', 'on_delete' => 'cascade']],
                'rows' => ['r1' => ['book' => 'hobbit']],
            ],
        ];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        Grav::resetInstance();
    }

    /**
     * @return list<string> The findings of one directory as "level: message".
     */
    private function check(string $type, bool $quick = false): array
    {
        $this->directories = [];
        foreach (array_keys($this->site) as $name) {
            $this->directories[$name] = $this->directory($name);
        }

        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectory')->willReturnCallback(fn (string $name) => $this->directories[$name] ?? null);
        $flex->method('getRelationsTo')->willReturnCallback(function (string $target): array {
            $list = [];
            foreach ($this->directories as $directory) {
                foreach ($directory->getRelations() as $relation) {
                    if ($relation->targetType === $target) {
                        $list[] = $relation;
                    }
                }
            }

            return $list;
        });

        $locator = $this->createMock(UniformResourceLocator::class);
        $locator->method('isStream')->willReturn(false);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => in_array($key, ['locator', 'config', 'flex_objects'], true));
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => match ($key) {
            'locator' => $locator,
            'config' => new Config(['groups' => ['all' => ['access' => ['flex' => true]]]]),
            'flex_objects' => $flex,
            default => null,
        });

        $items = (new Doctor($grav, $quick))->checkDirectory($this->directories[$type]);

        return array_map(static fn (array $item) => "{$item['level']}: {$item['message']}", $items);
    }

    private function directory(string $type): FlexDirectory
    {
        $site = $this->site[$type];
        $file = $this->dir . "/{$type}.yaml";
        file_put_contents($file, "title: {$type}\n");
        $flat = FlexDirectoryConfig::flattenFields($site['fields']);
        $config = ($site['config'] ?? []) + ['relationships' => FlexDirectoryConfig::deriveRelationships($type, $flat)];
        $relations = [];
        foreach ($config['relationships'] as $name => $entry) {
            $relations[$name] = FlexRelation::fromConfig($type, (string) $name, $entry);
        }
        $indexFields = $site['index'] ?? FlexDirectoryConfig::deriveIndexFields($flat);

        $schema = $this->createMock(BlueprintSchema::class);
        $schema->method('get')->willReturnCallback(static fn (string $name) => $flat[$name] ?? null);
        $blueprint = $this->createMock(Blueprint::class);
        $blueprint->method('schema')->willReturn($schema);
        $blueprint->method('fields')->willReturn($site['fields']);

        $directory = $this->createMock(FlexDirectory::class);
        $directory->method('getFlexType')->willReturn($type);
        $directory->method('isEnabled')->willReturn($site['enabled'] ?? true);
        $directory->method('getBlueprintFile')->willReturn($file);
        $directory->method('getBlueprint')->willReturn($blueprint);
        $directory->method('getObjectClass')->willReturn(GenericObject::class);
        $directory->method('getStorageFolder')->willReturn($this->dir . '/data');
        $directory->method('getConfig')->willReturnCallback(static fn (?string $key = null, $default = null) => $key === null ? $config : ($config[$key] ?? $default));
        $directory->method('getRelations')->willReturn($relations);
        $directory->method('getIndexFields')->willReturn($indexFields);
        $directory->method('getIndex')->willReturnCallback(function () use ($type, $site, $indexFields, $directory) {
            $entries = [];
            foreach ($site['rows'] ?? [] as $key => $row) {
                $entries[$key] = ['key' => $key, 'storage_key' => $key, 'storage_timestamp' => 1] + array_intersect_key($row, array_flip($indexFields));
            }

            return new GenericIndex($entries, $directory);
        });

        return $directory;
    }

    #[Test]
    public function a_working_site_has_no_relation_findings(): void
    {
        foreach (['authors', 'genres', 'books', 'reviews'] as $type) {
            self::assertSame([], $this->check($type), $type);
        }
    }

    #[Test]
    public function relations_must_point_at_an_enabled_directory_other_than_pages(): void
    {
        $this->site['books']['fields'] += [
            'publisher' => ['type' => 'relation', 'to' => 'publishers'],
            'page' => ['type' => 'relation', 'to' => 'pages'],
            'series' => ['type' => 'relation', 'to' => 'series'],
        ];
        $this->site['series'] = ['fields' => [], 'enabled' => false];

        self::assertSame([
            'error: Relation field `publisher` points at `publishers`, which is not an enabled directory.',
            "error: Relation field `page` points at pages, which relations don't support.",
            'error: Relation field `series` points at `series`, which is not an enabled directory.',
        ], $this->check('books'));
    }

    #[Test]
    public function a_relation_field_inside_a_list_is_an_error(): void
    {
        $this->site['books']['fields']['credits'] = ['type' => 'list', 'fields' => ['.who' => ['type' => 'relation', 'to' => 'authors']]];

        self::assertSame(['error: Relation field `credits.who` is inside a list or array field.'], $this->check('books'));
    }

    #[Test]
    public function reverse_names_must_not_clash(): void
    {
        // Two fields to the same target without `inverse:` would both be named `books` on authors.
        $this->site['books']['fields']['editor'] = ['type' => 'relation', 'to' => 'authors'];
        self::assertSame(['error: Relation fields `author`, `editor` all point at `authors` and would share the reverse name `books`.'], $this->check('books'));

        // Two directories naming the same reverse relation.
        $this->site['books']['fields']['editor']['inverse'] = 'edited';
        $this->site['essays'] = ['fields' => ['writer' => ['type' => 'relation', 'to' => 'authors', 'inverse' => 'books']]];
        self::assertSame(['error: Reverse name `books` of authors is claimed by `books.author`, `essays.writer`.'], $this->check('authors'));

        // A reverse name that is also one of the target's own relation fields.
        unset($this->site['essays']);
        $this->site['authors']['fields']['edited'] = ['type' => 'relation', 'to' => 'genres', 'multiple' => true, 'on_delete' => 'nullify'];
        self::assertSame(['error: Reverse name `edited` (`books.editor`) is also a relation field of authors.'], $this->check('authors'));
    }

    #[Test]
    public function accounts_may_not_cascade_and_a_required_single_relation_may_not_nullify(): void
    {
        $this->site['user-accounts'] = ['fields' => ['team' => ['type' => 'relation', 'to' => 'genres', 'on_delete' => 'cascade']]];
        self::assertSame(['error: Relation field `team` has `on_delete: cascade`: deleting a `genres` object would delete user accounts.'], $this->check('user-accounts'));

        $this->site['books']['fields']['author']['on_delete'] = 'nullify';
        self::assertSame(["error: Relation field `author` is required, so `on_delete: nullify` would leave objects that don't validate."], $this->check('books'));
    }

    #[Test]
    public function an_account_groups_field_redefined_as_a_select_is_an_info_note(): void
    {
        $this->site['user-accounts'] = ['fields' => ['groups' => ['type' => 'select', 'multiple' => true]]];
        self::assertSame(['info: The account `groups` field is redefined as `select`, so groups have no members panel and deleting a group leaves it on its members.'], $this->check('user-accounts'));

        $this->site['user-groups'] = ['fields' => ['readableName' => ['type' => 'text']]];
        $this->site['user-accounts'] = ['fields' => ['groups' => ['type' => 'relation', 'to' => 'user-groups', 'multiple' => true, 'on_delete' => 'nullify', 'inverse' => 'members']]];
        self::assertSame([], $this->check('user-accounts'));
    }

    #[Test]
    public function index_fields_need_a_free_name_a_simple_type_and_a_storage_that_keeps_them(): void
    {
        $this->site['books']['fields']['flex_key'] = ['type' => 'text', 'index' => true];
        $this->site['books']['fields']['blurb'] = ['type' => 'textarea', 'index' => true];
        self::assertSame([
            'error: Index field `flex_key` has the name of a key every index entry has.',
            "warning: `index: true` on `blurb`, a textarea field, which can't be indexed well.",
        ], $this->check('books'));

        $this->site['books']['fields'] = array_diff_key($this->site['books']['fields'], ['flex_key' => 1, 'blurb' => 1]);
        $this->site['books']['config'] = ['data.storage' => ['class' => FolderStorage::class, 'options' => ['indexed' => false]]];
        self::assertSame(['warning: The storage sets `indexed: false`, so filters, backlinks and delete checks on relation and index fields read every object.'], $this->check('books'));

        $this->site['books']['config'] = [];
        $this->site['books']['index'] = [];
        self::assertSame(["warning: This directory's storage can't keep index fields, so filters, backlinks and delete checks on relation and index fields read every object."], $this->check('books'));
    }

    #[Test]
    public function delete_cycles_across_directories_are_warnings_and_self_relations_are_not(): void
    {
        // books → reviews cascade (from the site), reviews → books via a cascade from books back to reviews.
        $this->site['books']['fields']['featured'] = ['type' => 'relation', 'to' => 'reviews', 'on_delete' => 'cascade', 'inverse' => 'featured_in'];
        self::assertSame(['warning: Deleting a books object cascades back to books: books → reviews → books.'], $this->check('books'));

        unset($this->site['books']['fields']['featured']);
        $this->site['authors']['fields']['best'] = ['type' => 'relation', 'to' => 'books', 'inverse' => 'best_of'];
        self::assertSame(["warning: authors and books restrict each other's deletes (`best` and `books.author`)."], $this->check('authors'));

        unset($this->site['authors']['fields']['best']);
        $this->site['genres']['fields']['parent'] = ['type' => 'relation', 'to' => 'genres', 'on_delete' => 'cascade', 'inverse' => 'children'];
        self::assertSame([], $this->check('genres'));
    }

    #[Test]
    public function dangling_keys_are_counted_from_the_index_with_the_first_five_named(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $i => $ghost) {
            $this->site['books']['rows']["ghost{$i}"] = ['author' => "nobody-{$ghost}", 'genres' => ['fantasy', 'gone']];
        }

        self::assertSame([
            'warning: Relation field `author` holds 6 key(s) missing from authors: nobody-a, nobody-b, nobody-c, nobody-d, nobody-e.',
            'warning: Relation field `genres` holds 1 key(s) missing from genres: gone.',
        ], $this->check('books'));
    }

    #[Test]
    public function a_request_leaves_the_dangling_key_check_of_a_database_directory_to_the_command(): void
    {
        $this->site['books']['rows']['ghost'] = ['author' => 'nobody', 'genres' => ['gone']];
        $this->site['authors']['config'] = ['data.storage' => ['class' => \Grav\Plugin\FlexObjects\Storage\DatabaseStorage::class]];
        $dangling = static fn (array $items): array => array_values(array_filter($items, static fn (string $item): bool => str_contains($item, 'missing from')));

        self::assertSame([
            'warning: Relation field `author` holds 1 key(s) missing from authors: nobody.',
            'warning: Relation field `genres` holds 1 key(s) missing from genres: gone.',
        ], $dangling($this->check('books')));
        // The authors are a database directory: reading every key of it waits for `bin/plugin flex-objects doctor`.
        self::assertSame(['warning: Relation field `genres` holds 1 key(s) missing from genres: gone.'], $dangling($this->check('books', true)));
    }

    #[Test]
    public function sorting_by_a_relation_that_holds_several_keys_is_a_warning(): void
    {
        // The default order: a single relation sorts by key, a multiple one has no order.
        $this->site['books']['config'] = ['admin.list.options.order.by' => 'author'];
        self::assertSame([], $this->check('books'));
        $this->site['books']['config'] = ['admin.list.options.order.by' => 'genres'];
        self::assertSame(['warning: The default order is by `genres`, a relation that holds several keys, so the list keeps its storage order.'], $this->check('books'));

        // A detail panel's sort names a field of the directory it lists, in either form the API reads.
        foreach ([['by' => 'genres', 'dir' => 'desc'], ['genres' => 'asc']] as $sort) {
            $this->site['genres']['config'] = ['admin.list.detail' => ['enabled' => true, 'relation' => ['type' => 'books', 'local_key' => 'title', 'foreign_key' => 'title', 'sort' => $sort]]];
            self::assertSame(['warning: `admin.list.detail` sorts its books rows by `genres`, a relation that holds several keys, so they keep their storage order.'], $this->check('genres'));
        }
        $this->site['genres']['config']['admin.list.detail']['relation']['sort'] = ['by' => 'year'];
        self::assertSame([], $this->check('genres'));
    }

    #[Test]
    public function a_detail_panel_a_relation_already_covers_is_an_uncounted_info_note(): void
    {
        $this->site['authors']['config'] = ['admin.list.detail' => ['enabled' => true, 'relation' => ['type' => 'books', 'local_key' => 'key', 'foreign_key' => 'author']]];

        self::assertSame(["info: `admin.list.detail` lists books by `author`, which is a relation field pointing here."], $this->check('authors'));
    }
}
