<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Builder;

use Grav\Common\Yaml;
use Grav\Plugin\FlexObjects\Builder\BuilderModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The builder's model: which blueprints it edits, how a blueprint reads into the model and back, and the checks on
 * a model sent by a client.
 */
#[CoversClass(BuilderModel::class)]
class BuilderModelTest extends TestCase
{
    private const BOOKS = <<<'YAML'
title: Books
description: Every book we own.
type: flex-objects
icon: book
label: '{{ object.title }}'
export: true
trash: { days: 90 }
sync: { channel: books }
form:
  validation: loose
  fields:
    published: { type: toggle, label: Published, default: 1, options: { 1: 'Yes', 0: 'No' }, validate: { type: bool, required: true }, list: { width: 8, label: Publ } }
    title: { type: text, label: Title, validate: { required: true }, list: link, search: true, size: large }
    kind: { type: select, label: Kind, options: { 'yes': 'Yes', 'no': 'No', '1': One }, default: 'yes', filter: false }
    tags: { type: selectize, label: Tags, validate: { type: commalist }, index: true }
    author: { type: relation, label: Author, to: authors, on_delete: nullify, inverse: false, multiple: true }
    year: { type: number, label: Year, index: true, list: true, validate: { min: 0 } }
    lines: { type: list, label: Lines, fields: { .a: { type: text } } }
    pic: { type: file, label: Picture }
    note: { type: textarea, search: 1, placeholder: ~ }
YAML;

    #[Test]
    public function a_flat_short_form_blueprint_is_editable(): void
    {
        self::assertNull(BuilderModel::refusal(Yaml::parse(self::BOOKS)));
        self::assertNull(BuilderModel::refusal(['title' => 'Empty']));
        self::assertNull(BuilderModel::refusal(['title' => 'No fields', 'form' => ['fields' => null]]));
        // An `@` inside an option value is a value, not a directive.
        self::assertNull(BuilderModel::refusal(['form' => ['fields' => ['to' => ['type' => 'select', 'options' => ['a@b.org' => 'A']]]]]));
        // So is `data` as an option value.
        self::assertNull(BuilderModel::refusal(['form' => ['fields' => ['to' => ['type' => 'select', 'options' => ['data' => 'Data']]]]]));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedBlueprints(): array
    {
        return [
            'config block' => [['title' => 'X', 'config' => ['data' => ['storage' => 'x.json']]], 'full_form'],
            'extends@ on top' => [['extends@' => 'parent', 'title' => 'X'], 'full_form'],
            'data-options@ on a field' => [['form' => ['fields' => ['a' => ['type' => 'select', 'data-options@' => 'Foo::bar']]]], 'full_form'],
            '@security deep inside' => [['form' => ['fields' => ['a' => ['type' => 'text', 'x' => ['y' => ['@security' => 'admin.super']]]]]], 'full_form'],
            'numbered import@2 on top' => [['import@2' => 'partials/x', 'title' => 'X'], 'full_form'],
            'numbered data-options@1 on a field' => [['form' => ['fields' => ['a' => ['type' => 'select', 'data-options@1' => 'Foo::bar']]]], 'full_form'],
            'numbered config-default@1 on a field' => [['form' => ['fields' => ['a' => ['type' => 'text', 'config-default@1' => 'security.salt']]]], 'full_form'],
            'data-options@x on a field' => [['form' => ['fields' => ['a' => ['type' => 'select', 'data-options@x' => 'Foo::bar']]]], 'full_form'],
            'a data map on a field' => [['form' => ['fields' => ['a' => ['type' => 'select', 'data' => ['options' => ['action' => 'data']]]]]], 'full_form'],
            'a data map on a nested field' => [['form' => ['fields' => ['l' => ['type' => 'list', 'fields' => ['.a' => ['type' => 'select', 'data' => ['x' => 1]]]]]]], 'full_form'],
            'tabs' => [['form' => ['fields' => ['tabs' => ['type' => 'tabs', 'fields' => []]]]], 'layout'],
            'section' => [['form' => ['fields' => ['s' => ['type' => 'section', 'fields' => []]]]], 'layout'],
            'columns' => [['form' => ['fields' => ['c' => ['type' => 'columns']]]], 'layout'],
            'dotted name' => [['form' => ['fields' => ['header.title' => ['type' => 'text']]]], 'layout'],
            'fields as a list' => [['form' => ['fields' => [['type' => 'text']]]], 'layout'],
            'a field that is not a map' => [['form' => ['fields' => ['a' => 'text']]], 'layout'],
            'form that is not a map' => [['form' => 'text'], 'layout'],
        ];
    }

    /**
     * @param array<string, mixed> $blueprint
     */
    #[Test]
    #[DataProvider('refusedBlueprints')]
    public function full_form_and_layout_blueprints_are_refused(array $blueprint, string $reason): void
    {
        self::assertSame($reason, BuilderModel::refusal($blueprint));
    }

    #[Test]
    public function yaml_round_trips_to_the_same_model(): void
    {
        $model = BuilderModel::fromBlueprint('books', Yaml::parse(self::BOOKS));
        $yaml = Yaml::dump(BuilderModel::toBlueprint($model), 10, 2);
        $again = BuilderModel::fromBlueprint('books', Yaml::parse($yaml));

        self::assertEquals($model, $again);
        self::assertSame($yaml, Yaml::dump(BuilderModel::toBlueprint($again), 10, 2), 'A builder file is written the same way every time');

        // The model a client sends back (through JSON) writes the same file.
        $errors = [];
        $client = BuilderModel::normalize(json_decode((string) json_encode($model), true), $errors);
        self::assertSame([], $errors);
        self::assertSame($yaml, Yaml::dump(BuilderModel::toBlueprint($client), 10, 2));
    }

    #[Test]
    public function locked_rows_and_unknown_keys_are_written_back_as_read(): void
    {
        $model = BuilderModel::fromBlueprint('books', Yaml::parse(self::BOOKS));
        $fields = array_column($model['fields'], null, 'name');

        // Outside the palette, or a file field without per-object media: locked, kept whole.
        self::assertTrue($fields['lines']['locked']);
        self::assertSame(['type' => 'list', 'label' => 'Lines', 'fields' => ['.a' => ['type' => 'text']]], $fields['lines']['extra']);
        self::assertTrue($fields['pic']['locked']);
        self::assertFalse(BuilderModel::fromBlueprint('books', Yaml::parse(self::BOOKS), true)['fields'][7]['locked'], 'file is in the palette with per-object media');

        // Unknown keys on fields and on the blueprint, and known keys the model can't hold, are kept.
        self::assertSame(['size' => 'large'], $fields['title']['extra']);
        self::assertNull($fields['published']['list']);
        self::assertSame(['validate' => ['type' => 'bool'], 'options' => [1 => 'Yes', 0 => 'No'], 'list' => ['width' => 8, 'label' => 'Publ']], $fields['published']['extra']);
        self::assertSame(['validate' => ['min' => 0]], $fields['year']['extra']);
        self::assertSame(['type' => 'flex-objects', 'sync' => ['channel' => 'books'], 'form' => ['validation' => 'loose']], $model['extra']);

        $blueprint = BuilderModel::toBlueprint($model);
        self::assertSame(['type' => 'list', 'label' => 'Lines', 'fields' => ['.a' => ['type' => 'text']]], $blueprint['form']['fields']['lines']);
        self::assertSame(['type' => 'text', 'label' => 'Title', 'validate' => ['required' => true], 'list' => 'link', 'search' => true, 'size' => 'large'], $blueprint['form']['fields']['title']);
        self::assertSame(['width' => 8, 'label' => 'Publ'], $blueprint['form']['fields']['published']['list']);
        self::assertSame(['type' => 'bool', 'required' => true], $blueprint['form']['fields']['published']['validate']);
        self::assertSame(['channel' => 'books'], $blueprint['sync']);
        self::assertSame(['validation', 'fields'], array_keys($blueprint['form']));
        self::assertSame('loose', $blueprint['form']['validation']);

        // Locked rows ignore every setting the client changes on them.
        $model['fields'][6]['label'] = 'Changed';
        $model['fields'][6]['search'] = true;
        self::assertSame(['type' => 'list', 'label' => 'Lines', 'fields' => ['.a' => ['type' => 'text']]], BuilderModel::toBlueprint($model)['form']['fields']['lines']);
    }

    #[Test]
    public function a_setting_the_builder_owns_wins_over_a_kept_one(): void
    {
        $model = BuilderModel::fromBlueprint('books', Yaml::parse(self::BOOKS));
        $model['fields'][0]['list'] = 'column';

        self::assertTrue(BuilderModel::toBlueprint($model)['form']['fields']['published']['list']);
    }

    #[Test]
    public function keys_are_written_in_order_and_defaults_are_left_out(): void
    {
        $field = ['name' => 'author', 'type' => 'relation', 'label' => 'Author', 'required' => false, 'default' => null, 'help' => '', 'placeholder' => '',
            'relation' => ['to' => 'authors', 'multiple' => false, 'on_delete' => 'restrict', 'inverse' => null],
            'list' => 'column', 'search' => false, 'filter' => true, 'index' => false, 'extra' => ['zzz' => 1]];
        $errors = [];
        $model = BuilderModel::normalize([
            'type' => 'books', 'title' => 'Books', 'description' => '', 'icon' => '', 'label' => '', 'export' => false,
            'trash' => ['enabled' => true, 'days' => 30], 'storage' => 'files',
            'fields' => [
                $field,
                ['name' => 'year', 'type' => 'number', 'label' => 'Year', 'help' => 'When', 'default' => 2000, 'placeholder' => 'yyyy', 'required' => true, 'index' => true, 'filter' => false],
                ['name' => 'tags', 'type' => 'selectize'],
            ],
        ], $errors);
        self::assertSame([], $errors);

        $blueprint = BuilderModel::toBlueprint($model);

        self::assertSame(['title', 'trash', 'form'], array_keys($blueprint));
        self::assertTrue($blueprint['trash'], 'trash for 30 days is `trash: true`');
        self::assertSame(['type' => 'relation', 'label' => 'Author', 'to' => 'authors', 'list' => true, 'zzz' => 1], $blueprint['form']['fields']['author']);
        self::assertSame(['type', 'label', 'validate', 'default', 'placeholder', 'help', 'filter', 'index'], array_keys($blueprint['form']['fields']['year']));
        self::assertSame(['type' => 'selectize', 'validate' => ['type' => 'commalist']], $blueprint['form']['fields']['tags']);

        $model['trash'] = ['enabled' => true, 'days' => 7];
        self::assertSame(['days' => 7], BuilderModel::toBlueprint($model)['trash']);
        $model['trash']['enabled'] = false;
        self::assertArrayNotHasKey('trash', BuilderModel::toBlueprint($model));
        $model['storage'] = 'database';
        self::assertSame('database', BuilderModel::toBlueprint($model)['storage']);
    }

    #[Test]
    public function a_valid_model_has_no_errors(): void
    {
        self::assertSame([], BuilderModel::validate(BuilderModel::normalize($this->model()), ['new' => true, 'targets' => ['authors'], 'storages' => ['files']]));
    }

    /**
     * @return array<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string, 2?: array<string, mixed>}>
     */
    public static function invalidModels(): array
    {
        return [
            'bad type' => [static fn (array $m) => ['type' => 'Books!'] + $m, 'type'],
            'no fields' => [static fn (array $m) => ['fields' => []] + $m, 'fields'],
            'bad field name' => [static fn (array $m) => self::withField($m, ['name' => 'First Name']), 'name'],
            'reserved name' => [static fn (array $m) => self::withField($m, ['name' => 'storage_key']), 'name'],
            'duplicate name' => [static fn (array $m) => self::withField($m, ['name' => 'title']), 'name'],
            'type outside the palette' => [static fn (array $m) => self::withField($m, ['type' => 'editor']), 'type'],
            'file without media' => [static fn (array $m) => self::withField($m, ['type' => 'file']), 'type'],
            'select without options' => [static fn (array $m) => self::withField($m, ['type' => 'select', 'options' => []]), 'options'],
            'duplicate option' => [static fn (array $m) => self::withField($m, ['type' => 'radio', 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'a', 'label' => 'B']]]), 'options'],
            'default not an option' => [static fn (array $m) => self::withField($m, ['type' => 'select', 'default' => 'c', 'options' => [['value' => 'a', 'label' => 'A']]]), 'default'],
            'relation without a target' => [static fn (array $m) => self::withField($m, ['type' => 'relation', 'relation' => ['to' => '']]), 'relation'],
            'relation to an unknown collection' => [static fn (array $m) => self::withField($m, ['type' => 'relation', 'relation' => ['to' => 'ghosts']]), 'relation'],
            'relation on_delete' => [static fn (array $m) => self::withField($m, ['type' => 'relation', 'relation' => ['to' => 'authors', 'on_delete' => 'explode']]), 'relation'],
            'relation inverse' => [static fn (array $m) => self::withField($m, ['type' => 'relation', 'relation' => ['to' => 'authors', 'inverse' => 'Bad Name']]), 'relation'],
            'storage not available' => [static fn (array $m) => ['storage' => 'database'] + $m, 'storage'],
            'storage change on an existing collection' => [static fn (array $m) => ['storage' => 'database'] + $m, 'storage', ['new' => false, 'storage' => 'files']],
            'directive in kept settings' => [static fn (array $m) => ['extra' => ['x' => ['data-options@' => 'Foo::bar']]] + $m, 'extra'],
            'config in kept settings' => [static fn (array $m) => ['extra' => ['config' => []]] + $m, 'extra'],
            'fields in kept form settings' => [static fn (array $m) => ['extra' => ['form' => ['fields' => []]]] + $m, 'extra'],
            'fields in a field\'s kept settings' => [static fn (array $m) => self::withField($m, ['extra' => ['fields' => []]]), 'extra'],
            'a locked row the file does not have' => [static fn (array $m) => self::withField($m, ['locked' => true]), 'locked'],
            'editing a locked row' => [static fn (array $m) => self::withField($m, ['name' => 'lines']), 'locked', ['new' => false, 'locked' => ['lines'], 'existing' => ['lines']]],
            'trash days' => [static fn (array $m) => ['trash' => ['enabled' => true, 'days' => 99999]] + $m, 'trash_days'],
            'icon' => [static fn (array $m) => ['icon' => '<svg>'] + $m, 'icon'],
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('invalidModels')]
    public function invalid_models_are_refused_with_a_code(callable $change, string $code, array $context = []): void
    {
        $model = BuilderModel::normalize($change($this->model()));
        $errors = BuilderModel::validate($model, $context + ['new' => true, 'targets' => ['authors'], 'storages' => ['files']]);

        self::assertContains($code, array_column($errors, 'code'), json_encode($errors) ?: '');
    }

    #[Test]
    public function existing_field_names_keep_working_and_the_storage_change_names_the_command(): void
    {
        $model = BuilderModel::normalize(self::withField($this->model(), ['name' => 'firstName']));
        self::assertSame([], BuilderModel::validate($model, ['new' => false, 'existing' => ['title', 'firstName'], 'targets' => ['authors']]));

        $model['storage'] = 'database';
        $errors = BuilderModel::validate($model, ['new' => false, 'existing' => ['title', 'firstName'], 'targets' => ['authors'], 'storage' => 'files']);
        self::assertStringContainsString('bin/plugin flex-objects migrate-storage books --to=database --switch', $errors[0]['message']);
    }

    #[Test]
    public function a_relation_may_point_at_its_own_collection(): void
    {
        $model = BuilderModel::normalize(self::withField($this->model(), ['name' => 'parent', 'type' => 'relation', 'relation' => ['to' => 'books']]));

        self::assertSame([], BuilderModel::validate($model, ['new' => true, 'targets' => ['authors'], 'storages' => ['files']]));
    }

    #[Test]
    public function client_values_of_the_wrong_kind_are_reported(): void
    {
        $errors = [];
        $model = BuilderModel::normalize(['type' => 'books', 'fields' => 'title', 'extra' => ['a', 'b'], 'trash' => ['enabled' => true, 'days' => 'soon']], $errors);

        self::assertSame(['trash_days', 'extra', 'fields'], array_column($errors, 'code'));
        self::assertSame([], $model['fields']);

        $errors = [];
        BuilderModel::normalize(['type' => 'books', 'fields' => [['name' => 'a', 'type' => 'select', 'default' => ['x' => 1], 'options' => 'a,b'], 'oops']], $errors);
        self::assertSame(['default', 'options', 'field'], array_column($errors, 'code'));
    }

    #[Test]
    public function translate_is_offered_on_text_like_and_choice_types_only(): void
    {
        $offered = array_keys(array_filter(BuilderModel::PALETTE, static fn (array $props): bool => in_array('translate', $props, true)));

        self::assertSame(['text', 'textarea', 'markdown', 'email', 'url', 'tel', 'select', 'radio', 'date', 'datetime', 'selectize'], $offered);
        self::assertContains('_translations', BuilderModel::RESERVED_NAMES);
    }

    #[Test]
    public function translatable_fields_and_the_source_language_round_trip(): void
    {
        $yaml = <<<'YAML'
title: Products
translate:
  source: fr
form:
  fields:
    title: { type: text, translate: true, list: link }
    body: { type: markdown, translate: true }
    price: { type: number, translate: true }
    sku: { type: text, translate: 'yes' }
YAML;
        $model = BuilderModel::fromBlueprint('products', Yaml::parse($yaml));
        $fields = array_column($model['fields'], null, 'name');

        self::assertSame(['source' => 'fr'], $model['translate']);
        self::assertTrue($fields['title']['translate']);
        self::assertTrue($fields['body']['translate']);
        // `number` doesn't offer translate: the hint is kept as the file has it, like any setting the type doesn't edit.
        self::assertSame(['translate' => true], $fields['price']['extra']);
        // A value the model can't hold is kept too.
        self::assertNull($fields['sku']['translate']);
        self::assertSame(['translate' => 'yes'], $fields['sku']['extra']);

        $blueprint = BuilderModel::toBlueprint($model);
        self::assertSame(['source' => 'fr'], $blueprint['translate']);
        self::assertSame(['type' => 'text', 'list' => 'link', 'translate' => true], $blueprint['form']['fields']['title']);
        self::assertSame(['type' => 'number', 'translate' => true], $blueprint['form']['fields']['price']);
        self::assertSame(['type' => 'text', 'translate' => 'yes'], $blueprint['form']['fields']['sku']);
        self::assertSame(['title', 'translate', 'form'], array_keys($blueprint));

        // Through the client and back: the same file.
        $errors = [];
        $client = BuilderModel::normalize(json_decode((string) json_encode($model), true), $errors);
        self::assertSame([], $errors);
        self::assertSame(Yaml::dump($blueprint, 10, 2), Yaml::dump(BuilderModel::toBlueprint($client), 10, 2));

        // Switching it off leaves the hint out; an empty source leaves the block out.
        $client['fields'][0]['translate'] = false;
        $client['translate'] = ['source' => null];
        $blueprint = BuilderModel::toBlueprint($client);
        self::assertArrayNotHasKey('translate', $blueprint['form']['fields']['title']);
        self::assertArrayNotHasKey('translate', $blueprint);

        // A `translate` block the model can't hold stays in the other settings.
        $model = BuilderModel::fromBlueprint('products', ['title' => 'P', 'translate' => ['source' => 'en', 'mode' => 'x']]);
        self::assertNull($model['translate']);
        self::assertSame(['translate' => ['source' => 'en', 'mode' => 'x']], $model['extra']);
    }

    #[Test]
    public function translatable_fields_that_cannot_hold_one_value_per_language_are_refused(): void
    {
        $context = ['new' => true, 'targets' => ['authors'], 'storages' => ['files']];

        $model = BuilderModel::normalize(self::withField($this->model(), ['name' => 'isbn', 'translate' => true, 'index' => true]));
        $errors = BuilderModel::validate($model, $context);
        self::assertSame([['code' => 'translate', 'field' => 'isbn']], array_map(static fn (array $e): array => ['code' => $e['code'], 'field' => $e['field'] ?? null], $errors));

        $model = BuilderModel::normalize(self::withField($this->model(), ['name' => 'password', 'translate' => true]));
        self::assertContains('translate', array_column(BuilderModel::validate($model, $context), 'code'));

        $model = BuilderModel::normalize(self::withField($this->model(), ['name' => '_translations']));
        self::assertContains('name', array_column(BuilderModel::validate($model, $context), 'code'));

        $errors = [];
        BuilderModel::normalize(['type' => 'books', 'translate' => ['source' => 'not a language'], 'fields' => []], $errors);
        self::assertSame(['translate'], array_column($errors, 'code'));
        $errors = [];
        BuilderModel::normalize(['type' => 'books', 'translate' => 'en', 'fields' => []], $errors);
        self::assertSame(['translate'], array_column($errors, 'code'));
    }

    /**
     * @return array<string, mixed>
     */
    private function model(): array
    {
        return [
            'type' => 'books',
            'title' => 'Books',
            'trash' => ['enabled' => true, 'days' => 30],
            'storage' => 'files',
            'fields' => [
                ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'list' => 'link', 'search' => true],
                ['name' => 'author', 'type' => 'relation', 'relation' => ['to' => 'authors', 'on_delete' => 'nullify']],
                ['name' => 'kind', 'type' => 'select', 'default' => 'a', 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]],
            ],
            'extra' => [],
        ];
    }

    /**
     * @param array<string, mixed> $model
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function withField(array $model, array $field): array
    {
        $model['fields'][] = $field + ['name' => 'extra_field', 'type' => 'text'];

        return $model;
    }
}
