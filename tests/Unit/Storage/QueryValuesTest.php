<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Storage;

use Grav\Framework\Flex\FlexTranslateConfig;
use Grav\Plugin\FlexObjects\Api\ListFilters;
use Grav\Plugin\FlexObjects\Storage\QueryValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The values rows of section 1.4: which rows a value gets, the match columns of an item, the sort columns, the natural-order key and the query field set. The last test checks the promise behind it all: a filter on the columns finds exactly what `ListFilters::matches()` finds.
 */
#[CoversClass(QueryValues::class)]
class QueryValuesTest extends TestCase
{
    private const EMPTY = ['val_t' => null, 'val_b' => null, 'val_n' => null, 'val_l' => null, 'sort_rank' => 0, 'sort_n' => null, 'sort_s' => null];

    /**
     * @return list<array<string, mixed>>
     */
    private static function rowsOf(mixed $value, bool $boolean = false): array
    {
        return QueryValues::rows(['f' => $value], ['f'], $boolean ? ['f'] : []);
    }

    // ------------------------------------------------------------ which rows

    #[Test]
    public function a_map_holding_more_than_plain_values_stores_one_empty_row(): void
    {
        self::assertSame([['field' => 'f', 'pos' => -1] + self::EMPTY], self::rowsOf(['a' => ['nested' => 1]]));
    }

    #[Test]
    public function a_list_holding_a_list_stores_one_empty_row(): void
    {
        self::assertSame([['field' => 'f', 'pos' => -1] + self::EMPTY], self::rowsOf(['a', ['b']]));
    }

    #[Test]
    public function an_object_that_is_not_stringable_stores_one_empty_row(): void
    {
        self::assertSame([['field' => 'f', 'pos' => -1] + self::EMPTY], self::rowsOf(new \stdClass()));
    }

    #[Test]
    public function a_stringable_object_is_stored_as_its_string(): void
    {
        $value = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'Ten';
            }
        };

        $rows = self::rowsOf($value);
        self::assertCount(1, $rows);
        self::assertSame('Ten', $rows[0]['val_t']);
        self::assertSame(2, $rows[0]['sort_rank']);
    }

    #[Test]
    public function a_list_of_scalars_stores_an_empty_own_row_and_one_row_per_item(): void
    {
        $rows = self::rowsOf(['Red', 5, null]);

        self::assertCount(4, $rows);
        self::assertSame(['field' => 'f', 'pos' => -1] + self::EMPTY, $rows[0]);
        self::assertSame([0, 1, 2], array_column(array_slice($rows, 1), 'pos'));
        self::assertSame(['Red', '5', ''], array_column(array_slice($rows, 1), 'val_t'));
        self::assertSame(['red', '5', null], array_column(array_slice($rows, 1), 'val_l'));
        // Items carry no sort columns: a list sorts as null.
        self::assertSame([0, 0, 0], array_column(array_slice($rows, 1), 'sort_rank'));
    }

    #[Test]
    public function a_map_of_plain_values_stores_its_values_as_items_as_the_scan_reads_it(): void
    {
        // Checkboxes keyed by their option: ListFilters matches against the values whatever the keys.
        $rows = self::rowsOf(['red' => 'Red', 'blue' => 'Blue']);

        self::assertSame([-1, 0, 1], array_column($rows, 'pos'));
        self::assertSame([null, 'Red', 'Blue'], array_column($rows, 'val_t'));
    }

    #[Test]
    public function an_empty_list_stores_only_the_empty_own_row(): void
    {
        self::assertSame([['field' => 'f', 'pos' => -1] + self::EMPTY], self::rowsOf([]));
    }

    #[Test]
    public function a_missing_field_stores_its_own_row_like_null(): void
    {
        $rows = QueryValues::rows(['other' => 1], ['f', 'deep.path'], []);

        self::assertSame(['f', 'deep.path'], array_column($rows, 'field'));
        self::assertSame(['', ''], array_column($rows, 'val_t'));
        self::assertSame([0, 0], array_column($rows, 'sort_rank'));
    }

    #[Test]
    public function dotted_fields_read_nested_values(): void
    {
        $rows = QueryValues::rows(['header' => ['title' => 'Hello']], ['header.title'], []);

        self::assertSame('Hello', $rows[0]['val_t']);
    }

    #[Test]
    public function a_scalar_stores_one_own_row_with_item_and_sort_columns(): void
    {
        self::assertSame(
            [['field' => 'f', 'pos' => -1, 'val_t' => '42', 'val_b' => null, 'val_n' => 42.0, 'val_l' => '42', 'sort_rank' => 2, 'sort_n' => null, 'sort_s' => '100242']],
            self::rowsOf('42')
        );
    }

    // ------------------------------------------------------------ item columns

    /**
     * @return iterable<string, array{mixed, bool, ?string}>
     */
    public static function texts(): iterable
    {
        yield 'string' => ['Hello', false, 'Hello'];
        yield 'int' => [7, false, '7'];
        yield 'float' => [1.5, false, '1.5'];
        yield 'float without fraction' => [2.0, false, '2'];
        yield 'true' => [true, false, '1'];
        yield 'false' => [false, false, ''];
        yield 'null' => [null, false, ''];
        yield 'empty string' => ['', false, ''];
        yield '191 bytes' => [str_repeat('a', 191), false, str_repeat('a', 191)];
        yield '192 bytes' => [str_repeat('a', 192), false, null];
        yield 'multibyte over 191 bytes' => [str_repeat('é', 96), false, null];
    }

    #[Test]
    #[DataProvider('texts')]
    public function val_t_is_the_string_the_scan_compares_when_it_fits(mixed $value, bool $boolean, ?string $expected): void
    {
        self::assertSame($expected, QueryValues::item($value, $boolean)['val_t']);
    }

    /**
     * @return iterable<string, array{mixed, bool, ?int}>
     */
    public static function booleans(): iterable
    {
        // A boolean field reads every word.
        yield 'boolean field yes' => ['yes', true, 1];
        yield 'boolean field off' => ['off', true, 0];
        yield 'boolean field 1' => ['1', true, 1];
        yield 'boolean field true' => [true, true, 1];
        yield 'boolean field missing' => [null, true, 0];
        yield 'boolean field empty' => ['', true, 0];
        yield 'boolean field other word' => ['maybe', true, null];
        // Other fields only for stored booleans, 0 and 1.
        yield 'bool true' => [true, false, 1];
        yield 'bool false' => [false, false, 0];
        yield 'int 1' => [1, false, 1];
        yield 'int 0' => [0, false, 0];
        yield 'int 2' => [2, false, null];
        yield 'string 1' => ['1', false, null];
        yield 'string yes' => ['yes', false, null];
        yield 'country no' => ['no', false, null];
        yield 'null' => [null, false, null];
    }

    #[Test]
    #[DataProvider('booleans')]
    public function val_b_is_set_only_where_the_scan_compares_a_boolean(mixed $value, bool $boolean, ?int $expected): void
    {
        self::assertSame($expected, QueryValues::item($value, $boolean)['val_b']);
    }

    /**
     * @return iterable<string, array{mixed, ?float}>
     */
    public static function numbers(): iterable
    {
        yield 'int' => [42, 42.0];
        yield 'numeric string' => ['42', 42.0];
        yield 'decimal string' => ['3.25', 3.25];
        yield 'float' => [-1.5, -1.5];
        yield 'iso date' => ['2024-03-01', (float)strtotime('2024-03-01')];
        yield 'date time' => ['2024-03-01 10:30', (float)strtotime('2024-03-01 10:30')];
        yield 'words date' => ['1 January 2020', (float)strtotime('1 January 2020')];
        yield 'unix seconds' => ['1700000000', 1700000000.0];
        yield 'unparseable' => ['not a date', null];
        yield 'empty string' => ['', null];
        yield 'bool' => [true, null];
        yield 'null' => [null, null];
    }

    #[Test]
    #[DataProvider('numbers')]
    public function val_n_is_the_number_or_time_the_range_filters_compare(mixed $value, ?float $expected): void
    {
        self::assertSame($expected, QueryValues::item($value, false)['val_n']);
    }

    #[Test]
    public function val_l_is_the_lower_case_string_of_a_scalar(): void
    {
        self::assertSame('ärger über', QueryValues::item('ÄRGER Über', false)['val_l']);
        self::assertSame('5', QueryValues::item(5, false)['val_l']);
        self::assertSame('1', QueryValues::item(true, false)['val_l']);
        self::assertSame('', QueryValues::item('', false)['val_l']);
        self::assertNull(QueryValues::item(null, false)['val_l']);
        // Long text keeps its lower case form: contains still works on it.
        self::assertSame(str_repeat('x', 500), QueryValues::item(str_repeat('X', 500), false)['val_l']);
    }

    // ------------------------------------------------------------ sort columns

    /**
     * @return iterable<string, array{mixed, array{sort_rank: int, sort_n: ?float, sort_s: ?string}}>
     */
    public static function sorts(): iterable
    {
        yield 'null' => [null, ['sort_rank' => 0, 'sort_n' => null, 'sort_s' => null]];
        yield 'list' => [['a'], ['sort_rank' => 0, 'sort_n' => null, 'sort_s' => null]];
        yield 'nan' => [NAN, ['sort_rank' => 0, 'sort_n' => null, 'sort_s' => null]];
        yield 'int' => [5, ['sort_rank' => 1, 'sort_n' => 5.0, 'sort_s' => null]];
        yield 'float' => [2.5, ['sort_rank' => 1, 'sort_n' => 2.5, 'sort_s' => null]];
        yield 'true' => [true, ['sort_rank' => 1, 'sort_n' => 1.0, 'sort_s' => null]];
        yield 'false' => [false, ['sort_rank' => 1, 'sort_n' => 0.0, 'sort_s' => null]];
        yield 'empty string' => ['', ['sort_rank' => 2, 'sort_n' => null, 'sort_s' => '']];
        yield 'text' => ['Item 9', ['sort_rank' => 2, 'sort_n' => null, 'sort_s' => 'ITEM10019']];
        // A numeric string is a string to the scan's sort too.
        yield 'numeric string' => ['10', ['sort_rank' => 2, 'sort_n' => null, 'sort_s' => '100210']];
    }

    #[Test]
    #[DataProvider('sorts')]
    public function sort_columns_rank_values_as_the_list_sort_does(mixed $value, array $expected): void
    {
        self::assertSame($expected, QueryValues::sort($value));
    }

    #[Test]
    public function the_natural_key_orders_like_strnatcasecmp_for_plain_text(): void
    {
        $values = ['item 10', 'Item 9', 'item 1', 'apple', 'Banana', 'banana 2', 'item 100', 'z', 'a_b', 'aB', 'x09', 'x1', '007', '7 ', ' 7'];
        $natural = $values;
        usort($natural, static fn (string $a, string $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));
        $byKey = $values;
        usort($byKey, static fn (string $a, string $b): int => strcmp(QueryValues::naturalKey($a), QueryValues::naturalKey($b)) ?: strcmp($a, $b));

        self::assertSame($natural, $byKey);
    }

    /**
     * Every pair of short strings over an alphabet of the characters `strnatcmp()` treats specially (digits, zeros, whitespace, case, characters between `Z` and `a`, non-ASCII) compares the same way by key as with `strnatcasecmp()`.
     */
    #[Test]
    public function the_natural_key_compares_every_pair_as_strnatcasecmp_does(): void
    {
        $alphabet = ['0', '0', '1', '2', '5', '9', 'a', 'A', 'b', 'Z', '_', '-', ' ', "\t", 'é', '/', '.'];
        mt_srand(20261210);
        $wrong = [];
        for ($n = 0; $n < 20000; $n++) {
            $a = '';
            $b = '';
            for ($i = mt_rand(0, 8); $i > 0; $i--) {
                $a .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            for ($i = mt_rand(0, 8); $i > 0; $i--) {
                $b .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            if ((strnatcasecmp($a, $b) <=> 0) !== (strcmp(QueryValues::naturalKey($a), QueryValues::naturalKey($b)) <=> 0)) {
                $wrong[] = [$a, $b];
            }
        }

        self::assertSame([], array_slice($wrong, 0, 5));
    }

    #[Test]
    public function the_natural_key_encodes_digit_runs_and_cuts_at_191_bytes_on_a_character_boundary(): void
    {
        // A run that doesn't start with a zero: `1`, its length, the digits; one that does: the digits and `/`.
        self::assertSame('1025' . str_repeat('7', 25), QueryValues::naturalKey(str_repeat('7', 25)));
        self::assertSame('X09/', QueryValues::naturalKey('x09'));
        // Zeros at the very start are skipped, whitespace too, except right after a run and once at the end.
        self::assertSame('1001' . '7', QueryValues::naturalKey('007'));
        self::assertSame('A' . "\x01", QueryValues::naturalKey(' a  '));
        self::assertSame('10011 X', QueryValues::naturalKey('1  x'));

        $key = QueryValues::naturalKey(str_repeat('é', 100));
        self::assertLessThanOrEqual(191, strlen($key));
        self::assertSame(190, strlen($key));
        self::assertTrue(mb_check_encoding($key, 'UTF-8'));
    }

    // ------------------------------------------------------------ query fields

    #[Test]
    public function query_fields_are_index_search_list_and_filterable_fields_without_credentials(): void
    {
        $fields = QueryValues::queryFields([
            'fields' => [
                'title' => ['type' => 'text', 'multiple' => false],
                'body' => ['type' => 'markdown', 'multiple' => false],
                'notes' => ['type' => 'markdown', 'multiple' => false],
                'published' => ['type' => 'toggle', 'multiple' => false],
                'author' => ['type' => 'relation', 'multiple' => false],
                'year' => ['type' => 'number', 'multiple' => false],
                'avatar' => ['type' => 'file', 'multiple' => false],
                'secret' => ['type' => 'password', 'multiple' => false],
                'otp' => ['type' => '2fa_secret', 'multiple' => false],
                'hashed_password' => ['type' => 'text', 'multiple' => false],
                'profile.reset' => ['type' => 'text', 'multiple' => false],
                'items' => ['type' => 'list', 'multiple' => false],
                'items.title' => ['type' => 'text', 'multiple' => false],
                'meta' => ['type' => 'array', 'multiple' => false],
                'meta.color' => ['type' => 'text', 'multiple' => false],
            ],
            'index_fields' => ['author', 'secret'],
            'search_fields' => ['title', 'body', 'key'],
            'list_fields' => ['title', 'avatar', 'storage_timestamp', 'computed'],
        ]);

        // markdown `notes` is neither searched, listed nor filterable; `computed` is a list column the data may hold.
        self::assertSame(['author', 'avatar', 'body', 'computed', 'published', 'title', 'year'], $fields['fields']);
        self::assertSame(['published'], $fields['boolean']);
    }

    #[Test]
    public function boolean_fields_are_the_toggles_and_checkboxes(): void
    {
        $fields = QueryValues::queryFields(['fields' => [
            'a' => ['type' => 'toggle'], 'b' => ['type' => 'checkbox'], 'c' => ['type' => 'switch'], 'd' => ['type' => 'select'],
        ]]);

        self::assertSame(['a', 'b', 'c'], $fields['boolean']);
        self::assertSame(['a', 'b', 'c', 'd'], $fields['fields']);
    }

    // ------------------------------------------------------- the same answers

    /**
     * @return iterable<string, array{mixed, array<string, mixed>, bool}>
     */
    public static function filterCases(): iterable
    {
        $values = [
            'null' => null, 'empty' => '', 'zero' => 0, 'one' => 1, 'two' => 2, 'true' => true, 'false' => false,
            'string 0' => '0', 'string 1' => '1', 'yes' => 'yes', 'no' => 'no', 'word' => 'Apple pie', 'number' => 12.5,
            'numeric string' => '7', 'date' => '2024-05-06', 'datetime' => '2024-05-06 18:00', 'bad date' => 'whenever',
            'list' => ['Red', 'Green'], 'number list' => [3, 30], 'nested' => [['x']], 'unicode' => 'Crème Brûlée',
        ];
        $conditions = [
            'eq 0' => ['eq' => '0'], 'eq 1' => ['eq' => '1'], 'eq yes' => ['eq' => 'yes'], 'eq off' => ['eq' => 'off'],
            'eq empty word' => ['eq' => 'no'], 'eq Red' => ['eq' => 'Red'], 'eq red' => ['eq' => 'red'], 'eq 12.5' => ['eq' => '12.5'],
            'in' => ['in' => ['Green', '7', 'x']], 'in bools' => ['in' => ['true', 'nope']],
            'contains pie' => ['contains' => 'PIE'], 'contains e' => ['contains' => 'e'], 'contains crème' => ['contains' => 'crème'],
            'from 5' => ['from' => '5'], 'to 5' => ['to' => '5'], 'from 2024-05-06' => ['from' => '2024-05-06'],
            'to 2024-05-06' => ['to' => '2024-05-06'], 'to 2024-05-05' => ['to' => '2024-05-05'], 'from 10 to 31' => ['from' => '10', 'to' => '31'],
        ];
        foreach ($values as $vName => $value) {
            foreach ($conditions as $cName => $condition) {
                foreach ([false, true] as $boolean) {
                    yield "{$vName} / {$cName}" . ($boolean ? ' / boolean field' : '') => [$value, $condition, $boolean];
                }
            }
        }
    }

    /**
     * The SQL tests of the query compiler, run on the rows in PHP: `eq` and `in` on `val_t` or `val_b`, `contains` on `val_l`, `from`/`to` on `val_n`, any value row of the field.
     */
    #[Test]
    #[DataProvider('filterCases')]
    public function the_columns_find_what_the_scan_finds(mixed $value, array $condition, bool $boolean): void
    {
        $rows = array_values(array_filter(self::rowsOf($value, $boolean), static fn (array $row): bool => $row['val_t'] !== null || $row['val_l'] !== null || $row['val_n'] !== null || $row['val_b'] !== null));

        $eq = static function (array $row, string $x): bool {
            $xb = ListFilters::toBool($x);

            return $row['val_t'] === $x || ($xb !== null && $row['val_b'] === (int)$xb);
        };
        $bound = static function (string $b, bool $upper): ?float {
            if (is_numeric($b)) {
                return (float)$b;
            }

            return ListFilters::toTime($upper && preg_match('/^\d{4}-\d{2}-\d{2}$/', $b) ? $b . ' 23:59:59' : $b);
        };

        $matches = true;
        foreach ($condition as $op => $operand) {
            $any = false;
            foreach ($rows as $row) {
                $hit = match ($op) {
                    'eq' => $eq($row, $operand),
                    'in' => array_filter($operand, static fn (string $x): bool => $eq($row, $x)) !== [],
                    'contains' => $row['val_l'] !== null && str_contains($row['val_l'], mb_strtolower($operand)),
                    'from' => $row['val_n'] !== null && $bound($operand, false) !== null && $row['val_n'] >= $bound($operand, false),
                    'to' => $row['val_n'] !== null && $bound($operand, true) !== null && $row['val_n'] <= $bound($operand, true),
                };
                $any = $any || $hit;
            }
            $matches = $matches && $any;
        }

        self::assertSame(ListFilters::matches($value, $condition, $boolean), $matches);
    }

    // ------------------------------------------------------- translations

    private static function translate(array $languages = ['en', 'fr', 'de'], array $chains = []): FlexTranslateConfig
    {
        return FlexTranslateConfig::create(['title', 'meta.summary', 'tags'], 'en', $languages, true, $chains);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<?string>> `lang|field` => the `val_t` of each row
     */
    private static function languageTexts(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['lang'] . '|' . $row['field']][] = $row['val_t'];
        }
        ksort($out);

        return $out;
    }

    #[Test]
    public function translatable_query_fields_get_one_set_of_rows_per_other_language_with_fallback_applied(): void
    {
        $data = [
            'title' => 'Blue Widget',
            'meta' => ['summary' => 'A widget'],
            'price' => 19,
            'tags' => ['blue', 'small'],
            '_translations' => ['fr' => ['title' => 'Widget bleu', 'tags' => ['bleu']]],
        ];

        $rows = QueryValues::languageRows($data, ['meta.summary', 'price', 'tags', 'title'], [], self::translate());

        self::assertSame([
            'de|meta.summary' => ['A widget'],
            'de|tags' => [null, 'blue', 'small'],
            'de|title' => ['Blue Widget'],
            'fr|meta.summary' => ['A widget'],
            'fr|tags' => [null, 'bleu'],
            'fr|title' => ['Widget bleu'],
            '|__complete' => [null],
        ], self::languageTexts($rows), 'Shared fields (price) get no language rows; the source rows stay with rows()');
        foreach ($rows as $row) {
            self::assertSame(QueryValues::COLUMNS, array_keys($row), 'Rows come in table order');
        }
    }

    #[Test]
    public function a_language_falls_back_through_its_chain_before_the_source(): void
    {
        $data = ['title' => 'Colour', '_translations' => ['fr' => ['title' => 'Couleur']]];
        $rows = QueryValues::languageRows($data, ['title'], [], self::translate(['en', 'fr', 'fr-ca'], ['fr-ca' => ['fr']]));

        self::assertSame(['Couleur'], self::languageTexts($rows)['fr-ca|title']);
    }

    #[Test]
    public function the_complete_list_names_the_languages_whose_translation_is_complete(): void
    {
        $data = [
            'title' => 'Blue Widget',
            'meta' => ['summary' => 'A widget'],
            '_translations' => [
                'fr' => ['title' => 'Widget bleu', 'meta' => ['summary' => 'Un widget']],
                'de' => ['title' => 'Blaues Widget'],
            ],
        ];

        $rows = QueryValues::languageRows($data, ['title'], [], self::translate());

        self::assertSame([null, 'fr'], self::languageTexts($rows)['|__complete'], 'fr has every field with a source value; de is partial');
    }

    #[Test]
    public function a_directory_that_is_not_translatable_gets_no_language_rows(): void
    {
        $data = ['title' => 'Blue Widget', '_translations' => ['fr' => ['title' => 'Widget bleu']]];

        self::assertSame([], QueryValues::languageRows($data, ['title'], [], self::translate(['en'])), 'One site language');
        self::assertSame([], QueryValues::languageRows($data, ['title'], [], FlexTranslateConfig::disabled()));
    }

    #[Test]
    public function with_language_puts_a_row_in_table_order(): void
    {
        $row = QueryValues::withLanguage(QueryValues::keyRow('a'), '');

        self::assertSame(QueryValues::COLUMNS, array_keys($row));
        self::assertSame('', $row['lang']);
        self::assertSame('a', $row['val_t']);
    }
}
