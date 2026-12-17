<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\QueryValues;
use Grav\Plugin\FlexObjects\Storage\Reindexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/StorageTestCase.php';

/**
 * Spec 5B, B4: a translatable directory on database storage keeps one set of values per language for its translatable query fields, with fallback applied, plus the list of complete translations; queries read the rows of the query language; and a change of languages rebuilds what depends on them.
 */
#[CoversClass(DatabaseStorage::class)]
#[CoversClass(Reindexer::class)]
class TranslatedValuesTest extends StorageTestCase
{
    private const OPTIONS = [
        'fields' => ['title' => ['type' => 'text'], 'price' => ['type' => 'number']],
        'search_fields' => ['title'],
        'list_fields' => ['title', 'price'],
    ];

    private function db(?FlexTranslateConfig $translate, array $extra = []): DatabaseStorage
    {
        $storage = $this->storage('database', self::OPTIONS + $extra);
        self::assertInstanceOf(DatabaseStorage::class, $storage);
        $storage->setTranslateConfig($translate ?? FlexTranslateConfig::disabled());

        return $storage;
    }

    private static function languages(array $languages = ['en', 'fr', 'de']): FlexTranslateConfig
    {
        return FlexTranslateConfig::create(['title'], 'en', $languages);
    }

    private function seed(DatabaseStorage $storage): void
    {
        $storage->replaceRows([
            'a' => ['title' => 'Apple', 'price' => 3, '_translations' => ['fr' => ['title' => 'Pomme'], 'de' => ['title' => 'Apfel']]],
            'b' => ['title' => 'Banana', 'price' => 1, '_translations' => ['fr' => ['title' => 'Banane']]],
            'c' => ['title' => 'Cherry', 'price' => 2],
        ]);
    }

    /**
     * @return array<string, string> `obj_key|field|lang` => val_t, for the scalar rows
     */
    private function rows(): array
    {
        $db = $this->flexDb();
        $out = [];
        foreach ($db->connection()->fetchAll("SELECT obj_key, field, lang, pos, val_t FROM {$db->table('values')} WHERE type = ? AND field <> 'key' ORDER BY obj_key, field, lang, pos", ['things']) as $row) {
            $out["{$row['obj_key']}|{$row['field']}|{$row['lang']}|{$row['pos']}"] = $row['val_t'];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function keys(DatabaseStorage $storage, FlexStorageQuery $query): array
    {
        $result = $storage->query($query);
        self::assertNotNull($result, (string)$storage->getQueryRefusal());

        return array_map('strval', $result->keys);
    }

    #[Test]
    public function a_translatable_field_has_rows_per_language_with_fallback_and_shared_fields_have_one_set(): void
    {
        $this->seed($this->db(self::languages()));

        $rows = $this->rows();
        self::assertSame('Apple', $rows['a|title||-1']);
        self::assertSame('Pomme', $rows['a|title|fr|-1']);
        self::assertSame('Apfel', $rows['a|title|de|-1']);
        self::assertSame('Banane', $rows['b|title|fr|-1']);
        self::assertSame('Banana', $rows['b|title|de|-1'], 'German falls back to the source');
        self::assertSame('Cherry', $rows['c|title|fr|-1']);
        self::assertArrayHasKey('a|price||-1', $rows);
        self::assertArrayNotHasKey('a|price|fr|-1', $rows, 'A shared field has no language rows');

        // The complete list: a is complete in fr and de, b in fr, c in nothing.
        self::assertSame('fr', $rows['a|__complete||0']);
        self::assertSame('de', $rows['a|__complete||1']);
        self::assertSame('fr', $rows['b|__complete||0']);
        self::assertArrayNotHasKey('c|__complete||0', $rows);
    }

    #[Test]
    public function a_directory_that_is_not_translatable_writes_exactly_the_rows_it_did(): void
    {
        $this->seed($this->db(null));
        $plain = $this->rows();

        self::assertArrayNotHasKey('a|__complete||-1', $plain);
        foreach (array_keys($plain) as $key) {
            self::assertStringContainsString('||', $key, "{$key}: every row is shared");
        }

        // A site with one language: the same rows, the same signatures.
        $this->db = null;
        $one = $this->db(self::languages(['en']));
        $this->seed($one);
        self::assertSame($plain, $this->rows());
        self::assertSame(['key' => 'v3k', 'price' => 'v3q', 'title' => 'v3q'], $one->getFieldSignatures());
    }

    #[Test]
    public function queries_read_the_rows_of_the_query_language(): void
    {
        $storage = $this->db(self::languages());
        $this->seed($storage);

        self::assertSame(['a'], self::keys($storage, new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'eq', 'value' => 'Apple']])));
        self::assertSame([], self::keys($storage, new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'eq', 'value' => 'Pomme']])));

        $storage->setQueryLanguage('fr');
        self::assertSame('fr', $storage->getQueryLanguage());
        self::assertSame(['a'], self::keys($storage, new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'eq', 'value' => 'Pomme']])));
        self::assertSame(['c'], self::keys($storage, new FlexStorageQuery(search: 'cherr', searchFields: ['title'])), 'A field without a French value is searched in its fallback');
        self::assertSame(['b', 'c', 'a'], self::keys($storage, new FlexStorageQuery(orderBy: ['title' => 'asc'])), 'Banane, Cherry, Pomme');
        self::assertSame(['a'], self::keys($storage, new FlexStorageQuery(conditions: [['field' => 'price', 'op' => 'from', 'value' => '3']])), 'Shared fields read the shared rows');

        $storage->setQueryLanguage('de');
        self::assertSame(['a', 'b', 'c'], self::keys($storage, new FlexStorageQuery(orderBy: ['title' => 'asc'])), 'Apfel, Banana, Cherry');

        // The source language, and a language the site doesn't have, read the shared rows.
        foreach (['en', 'es'] as $lang) {
            $storage->setQueryLanguage($lang);
            self::assertSame('', $storage->getQueryLanguage());
            self::assertSame(['a'], self::keys($storage, new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'eq', 'value' => 'Apple']])));
        }
    }

    #[Test]
    public function not_in_on_the_complete_list_keeps_objects_whose_translation_is_not_complete(): void
    {
        $storage = $this->db(self::languages());
        $this->seed($storage);
        $untranslated = static fn (string $lang): FlexStorageQuery => new FlexStorageQuery(conditions: [['field' => QueryValues::COMPLETE_FIELD, 'op' => 'not_in', 'value' => [$lang]]]);

        self::assertSame(['c'], self::keys($storage, $untranslated('fr')));
        self::assertSame(['b', 'c'], self::keys($storage, $untranslated('de')));

        // Saving a translation updates the list.
        $storage->replaceRows(['c' => ['title' => 'Cherry', 'price' => 2, '_translations' => ['fr' => ['title' => 'Cerise']]]]);
        self::assertSame([], self::keys($storage, $untranslated('fr')));
        self::assertContains(QueryValues::COMPLETE_FIELD, $storage->getQueryFields());
    }

    #[Test]
    public function a_change_of_languages_rebuilds_the_translated_rows_and_nothing_else(): void
    {
        $storage = $this->db(self::languages(['en', 'fr']));
        $this->seed($storage);
        self::assertArrayNotHasKey('a|title|de|-1', $this->rows());
        $before = $storage->getFieldSignatures();
        self::assertMatchesRegularExpression('/^v3qt[0-9a-f]{12}$/', $before['title']);
        self::assertMatchesRegularExpression('/^v3qc[0-9a-f]{12}$/', $before[QueryValues::COMPLETE_FIELD]);

        // German is added to the site: the translatable field and the complete list are backfilled, the price stays ready.
        $next = $this->db(self::languages(), ['reindex_seconds' => 0]);
        self::assertNotSame($before['title'], $next->getFieldSignatures()['title']);
        self::assertSame($before['price'], $next->getFieldSignatures()['price']);
        self::assertNotSame((new Reindexer($storage, $this->flexDb()))->fingerprint(), $next->reindexer()->fingerprint());
        self::assertSame(['price'], $next->getQueryFields(), 'The rebuilt fields are not queried until they are back');
        self::assertEqualsCanonicalizing(['title', QueryValues::COMPLETE_FIELD], $next->reindexer()->pendingFields());

        self::assertTrue($next->reindex());
        self::assertSame('Apfel', $this->rows()['a|title|de|-1']);
        self::assertSame(['price', 'title', QueryValues::COMPLETE_FIELD], $next->getQueryFields());
    }

    #[Test]
    public function the_translation_settings_and_language_come_from_the_options_core_passes(): void
    {
        $lang = 'fr';
        $storage = $this->storage('database', self::OPTIONS + [
            'translate_config' => static fn (): FlexTranslateConfig => self::languages(),
            'content_language' => static function () use (&$lang): string {
                return $lang;
            },
        ], 'nobody');
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        self::assertTrue($storage->getTranslateConfig()->isEnabled(), 'no directory of this type is registered: the option is used');
        self::assertSame(['title'], $storage->getTranslatedQueryFields());
        self::assertSame('fr', $storage->getQueryLanguage());
        $lang = 'de';
        self::assertSame('de', $storage->getQueryLanguage(), 'the language is read when a query needs it');
        $lang = 'en';
        self::assertSame('', $storage->getQueryLanguage(), 'the source language reads the base rows');

        $storage->setQueryLanguage('fr');
        self::assertSame('fr', $storage->getQueryLanguage(), 'an explicit language still wins');
        $storage->setTranslateConfig(FlexTranslateConfig::disabled());
        self::assertFalse($storage->getTranslateConfig()->isEnabled(), 'so do explicit settings');
    }

    #[Test]
    public function a_storage_without_a_registered_directory_is_not_translatable(): void
    {
        $storage = $this->storage('database', self::OPTIONS, 'nobody');
        self::assertInstanceOf(DatabaseStorage::class, $storage);

        self::assertFalse($storage->getTranslateConfig()->isEnabled());
        self::assertSame('', $storage->getQueryLanguage());
        self::assertSame(['price', 'title'], $storage->getDeclaredQueryFields());
    }
}
