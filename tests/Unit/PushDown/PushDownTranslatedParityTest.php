<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;
use Grav\Plugin\FlexObjects\Storage\QueryCompiler;
use Grav\Plugin\FlexObjects\Storage\QueryValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/PushDownParityTest.php';

/**
 * The parity suite again in a second language (spec 5B, B4): the same objects with `title`, `notes`, `code` and `tags` translatable, half of them translated to French (some fields only, some values empty, a few the same as the source), a site with en, fr and de, and every list request of {@see PushDownParityTest} run with the directories loading French. The database answers from its French rows (fallback applied when they were written), the in-memory path filters, searches and sorts the translated objects, and the two, and the folder directory, must agree.
 *
 * Also: `not_in` on the list of complete translations, which the API sends for `untranslated=`, keeps the objects whose status in that language is not complete, as the status of each object says.
 */
#[CoversClass(QueryCompiler::class)]
#[CoversClass(DatabaseStorage::class)]
#[CoversClass(QueryValues::class)]
class PushDownTranslatedParityTest extends PushDownParityTest
{
    private const LANG = 'fr';

    public static function setUpBeforeClass(): void
    {
        // Every directory keeps the translated instance of each object it loads for the rest of the request (core's FlexDirectory::translateObject()), next to the base object: with eleven pairs of 300 objects in one process that is about a third more memory than the source-language suite.
        if (self::bytes((string)ini_get('memory_limit')) < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
        self::bootSite();
        self::useLanguages(['en', 'fr', 'de']);

        $fields = str_replace(
            ['title: { type: text, search: true }', 'code: { type: text }', 'notes: { type: textarea }', 'tags: { type: selectize, multiple: true }'],
            ['title: { type: text, search: true, translate: true }', 'code: { type: text, translate: true }', 'notes: { type: textarea, translate: true }', 'tags: { type: selectize, multiple: true, translate: true }'],
            self::FIELDS
        );
        self::buildItems($fields, self::translatedRows(parent::rows()));

        $translate = self::$directories['items_d']->getTranslateConfig();
        self::assertTrue($translate->isEnabled(), 'The directory is translatable');
        self::assertSame(['title', 'code', 'tags', 'notes'], $translate->getFields());
    }

    private static function bytes(string $limit): int
    {
        if ($limit === '-1') {
            return PHP_INT_MAX;
        }
        $number = (int)$limit;

        return match (strtolower(substr($limit, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Half the rows get a French overlay: a title most of the time (some equal to the source, some empty, which means not translated), sometimes notes, a code or tags. A few get a German title.
     *
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function translatedRows(array $rows): array
    {
        mt_srand(20261214);
        $pick = static fn (array $list) => $list[mt_rand(0, count($list) - 1)];
        $titles = ['Alpha', 'alpha', 'Élan', 'élan', 'Œuvre', 'Zèbre', 'zèbre 2', 'Item 9', 'item 10', '007', '7', 'Straße', '', 'Crème brûlée', 'Pomme', 'pomme', 'Banane', 'a_b', '100% sûr', 'Smith', str_repeat('Long titre ', 25) . 'fin'];
        $notes = ['Des notes ici', 'NOTES en MAJUSCULES', 'contient 100% de ça', 'needle française', '', 'ligne un' . "\n" . 'ligne deux'];
        $codes = ['007', '7', 'oui', 'non', '', '1', '0', 'abc', 'vrai'];
        $tags = [['php'], ['grav', 'cms'], ['français'], [], ['1', 'true']];

        $i = 0;
        foreach ($rows as $key => $row) {
            if ($i++ % 2) {
                continue;
            }
            $fr = [];
            if (mt_rand(0, 4) > 0) {
                $fr['title'] = $pick($titles);
            }
            if (mt_rand(0, 2) === 0) {
                $fr['notes'] = $pick($notes);
            }
            if (mt_rand(0, 2) === 0) {
                $fr['code'] = $pick($codes);
            }
            if (mt_rand(0, 3) === 0) {
                $fr['tags'] = $pick($tags);
            }
            $overlay = $fr ? ['fr' => $fr] : [];
            if (mt_rand(0, 3) === 0) {
                $overlay['de'] = ['title' => $pick(['Apfel', 'Zebra', 'Straße'])];
            }
            if ($overlay) {
                $row[FlexTranslateConfig::KEY] = $overlay;
            }
            $rows[$key] = $row;
        }

        // Two objects translated completely, so the list of complete translations has something in it.
        foreach (['a1', 'zeta'] as $key) {
            $rows[$key][FlexTranslateConfig::KEY]['fr'] = ['title' => 'Complet', 'notes' => 'Notes complètes', 'code' => 'c', 'tags' => ['complet']];
        }

        return $rows;
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::$directories as $directory) {
            $directory->setContentLanguage(self::LANG);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::$directories as $directory) {
            $directory->setContentLanguage(null);
        }
    }

    /**
     * The list in French: the content language is set on the directories, and `lang=` asks the API for it too.
     */
    protected function list(string $type, array $query): array
    {
        return parent::list($type, $query + ['lang' => self::LANG]);
    }

    protected function scoped(string $type, array $query, array $scope): array
    {
        return parent::scoped($type, $query + ['lang' => self::LANG], $scope);
    }

    #[Test]
    public function the_database_reads_french_rows(): void
    {
        $storage = self::$directories['items_d']->getStorage();
        self::assertInstanceOf(DatabaseStorage::class, $storage);
        self::assertSame(self::LANG, $storage->getQueryLanguage());
        self::assertEqualsCanonicalizing(['code', 'notes', 'tags', 'title'], $storage->getTranslatedQueryFields());
        self::assertContains(QueryValues::COMPLETE_FIELD, $storage->getQueryFields());

        // A French title the source doesn't have is found, and only in French.
        $pomme = new FlexStorageQuery(conditions: [['field' => 'title', 'op' => 'in', 'value' => ['Pomme', 'Œuvre', 'Zèbre']]]);
        $french = self::$directories['items_d']->queryIndex($pomme);
        self::assertNotNull($french);
        self::assertNotSame([], $french->getKeys());
        self::$directories['items_d']->setContentLanguage(null);
        self::assertSame([], self::$directories['items_d']->queryIndex($pomme)?->getKeys());
    }

    #[Test]
    public function untranslated_is_the_same_through_the_storage_and_in_memory(): void
    {
        foreach (['fr', 'de'] as $lang) {
            $query = new FlexStorageQuery(conditions: [['field' => QueryValues::COMPLETE_FIELD, 'op' => 'not_in', 'value' => [$lang]]]);
            $pushed = self::$directories['items_d']->queryIndex($query);
            self::assertNotNull($pushed, (string)self::$directories['items_d']->getStorage()->getQueryRefusal());

            foreach (['items_d', 'items_f'] as $type) {
                $scanned = [];
                foreach (self::$directories[$type]->getCollection() as $object) {
                    if (($object->getTranslationStatus()[$lang] ?? null) !== FlexTranslateConfig::COMPLETE) {
                        $scanned[] = (string)$object->getKey();
                    }
                }
                self::assertSame($scanned, array_map('strval', $pushed->getKeys()), "untranslated in {$lang}, {$type}");
            }
        }
        self::assertNotContains('a1', self::$directories['items_d']->queryIndex(new FlexStorageQuery(conditions: [['field' => QueryValues::COMPLETE_FIELD, 'op' => 'not_in', 'value' => ['fr']]]))->getKeys());
    }
}
