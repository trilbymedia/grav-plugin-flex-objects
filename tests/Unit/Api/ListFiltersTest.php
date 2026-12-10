<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\ListFilters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Typed list filters: exact matches, any-of lists, ranges and text matches.
 */
#[CoversClass(ListFilters::class)]
class ListFiltersTest extends TestCase
{
    #[Test]
    public function parse_reads_every_spelling_the_list_accepts(): void
    {
        $parsed = ListFilters::parse([
            'published' => '1',
            'flag' => true,
            'genre' => ['fiction', 'history'],
            'tags' => ['in' => 'a,b'],
            'year' => ['from' => '1990', 'to' => ' 2000 '],
            'author' => ['contains' => 'le g'],
            'empty' => '',
            'cleared' => ['from' => ''],
            'odd' => ['regex' => '.*'],
        ]);

        self::assertSame([
            'published' => ['eq' => '1'],
            'flag' => ['eq' => '1'],
            'genre' => ['in' => ['fiction', 'history']],
            'tags' => ['in' => ['a', 'b']],
            'year' => ['from' => '1990', 'to' => '2000'],
            'author' => ['contains' => 'le g'],
        ], $parsed);
    }

    #[Test]
    public function parse_accepts_a_json_string(): void
    {
        self::assertSame(['year' => ['from' => '1990']], ListFilters::parse('{"year":{"from":1990}}'));
        self::assertSame([], ListFilters::parse('not json'));
        self::assertSame([], ListFilters::parse(null));
    }

    #[Test]
    public function booleans_match_in_any_spelling(): void
    {
        foreach (['1', 'true', 'yes', 'on'] as $word) {
            self::assertTrue(ListFilters::matches(true, ['eq' => $word]), $word);
            self::assertTrue(ListFilters::matches(1, ['eq' => $word]), $word);
            self::assertFalse(ListFilters::matches(false, ['eq' => $word]), $word);
        }
        foreach (['0', 'false', 'no', 'off'] as $word) {
            self::assertTrue(ListFilters::matches(false, ['eq' => $word]), $word);
            self::assertTrue(ListFilters::matches(0, ['eq' => $word]), $word);
            // A toggle that was never set counts as off.
            self::assertTrue(ListFilters::matches(null, ['eq' => $word], true), $word);
            self::assertTrue(ListFilters::matches('', ['eq' => $word], true), $word);
            self::assertFalse(ListFilters::matches(true, ['eq' => $word]), $word);
        }
    }

    #[Test]
    public function boolean_words_do_not_match_an_empty_value_of_another_field(): void
    {
        // A country code `no` (Norway) or a priority `0` is a plain value, not a boolean.
        foreach (['no', 'off', '0', 'false'] as $word) {
            self::assertFalse(ListFilters::matches(null, ['eq' => $word]), $word);
            self::assertFalse(ListFilters::matches('', ['in' => [$word, 'se']]), $word);
        }
        self::assertTrue(ListFilters::matches('no', ['in' => ['no', 'se']]));
        self::assertFalse(ListFilters::matches('se', ['eq' => 'no']));
        self::assertFalse(ListFilters::matches('1', ['eq' => 'yes']));
    }

    #[Test]
    public function a_toggle_stored_as_a_word_matches_boolean_filters(): void
    {
        self::assertTrue(ListFilters::matches('true', ['eq' => '1'], true));
        self::assertTrue(ListFilters::matches('false', ['eq' => 'no'], true));
        self::assertFalse(ListFilters::matches('false', ['eq' => '1'], true));
        self::assertTrue(ListFilters::matches('1', ['eq' => 'yes'], true));
        self::assertTrue(ListFilters::matches('true', ['in' => ['0', 'on']], true));
        self::assertFalse(ListFilters::matches('maybe', ['eq' => '1'], true));
    }

    #[Test]
    public function value_lists_with_sparse_numeric_keys_are_lists(): void
    {
        self::assertSame(['status' => ['in' => ['open', 'closed']]], ListFilters::parse(['status' => [1 => 'open', 3 => 'closed']]));
        self::assertSame(['status' => ['in' => ['open']]], ListFilters::parse(['status' => ['2' => 'open']]));
        self::assertSame(['status' => ['in' => ['a', 'b']]], ListFilters::parse(['status' => ['in' => 'a,b']]));
    }

    #[Test]
    public function exact_and_any_of_matches(): void
    {
        self::assertTrue(ListFilters::matches('fiction', ['eq' => 'fiction']));
        self::assertFalse(ListFilters::matches('fiction', ['eq' => 'Fiction']));
        self::assertTrue(ListFilters::matches('history', ['in' => ['fiction', 'history']]));
        self::assertFalse(ListFilters::matches('science', ['in' => ['fiction', 'history']]));
        // A list value matches when any item does.
        self::assertTrue(ListFilters::matches(['red', 'blue'], ['eq' => 'blue']));
        self::assertTrue(ListFilters::matches(['red', 'blue'], ['in' => ['green', 'red']]));
        self::assertFalse(ListFilters::matches(['red', 'blue'], ['eq' => 'green']));
    }

    #[Test]
    public function contains_is_case_insensitive(): void
    {
        self::assertTrue(ListFilters::matches('Ursula K. Le Guin', ['contains' => 'le g']));
        self::assertTrue(ListFilters::matches('Ärger', ['contains' => 'ärg']));
        self::assertFalse(ListFilters::matches('Tolkien', ['contains' => 'guin']));
        self::assertFalse(ListFilters::matches(null, ['contains' => 'x']));
    }

    #[Test]
    public function number_ranges(): void
    {
        self::assertTrue(ListFilters::matches(1995, ['from' => '1990', 'to' => '2000']));
        self::assertTrue(ListFilters::matches('2000', ['to' => '2000']));
        self::assertFalse(ListFilters::matches(1989, ['from' => '1990']));
        self::assertFalse(ListFilters::matches(null, ['from' => '1990']));
        self::assertFalse(ListFilters::matches('', ['to' => '2000']));
    }

    #[Test]
    public function date_ranges_take_dates_and_timestamps(): void
    {
        $noonMay5 = strtotime('2026-05-05 12:00:00');

        self::assertTrue(ListFilters::matches('2026-05-05', ['from' => '2026-05-01', 'to' => '2026-05-31']));
        // A date-only upper bound includes the whole day.
        self::assertTrue(ListFilters::matches($noonMay5, ['to' => '2026-05-05']));
        self::assertFalse(ListFilters::matches($noonMay5, ['to' => '2026-05-04']));
        self::assertTrue(ListFilters::matches('2026-05-05 12:00', ['from' => '2026-05-05']));
        self::assertFalse(ListFilters::matches('not a date', ['from' => '2026-05-05']));
    }

    #[Test]
    public function every_condition_has_to_pass(): void
    {
        self::assertFalse(ListFilters::matches(2005, ['from' => '1990', 'to' => '2000']));
        self::assertTrue(ListFilters::matches('Le Guin', ['contains' => 'guin', 'eq' => 'Le Guin']));
    }

    #[Test]
    public function an_array_of_plain_values_matches_on_its_values_whatever_its_keys(): void
    {
        // Checkboxes store their choices keyed by option, and a list that lost an item keeps its numeric keys.
        self::assertTrue(ListFilters::matches(['wifi' => 'wifi', 'pool' => 'pool'], ['eq' => 'wifi']));
        self::assertTrue(ListFilters::matches([1 => 'b', 4 => 'c'], ['in' => ['c']]));
        self::assertTrue(ListFilters::matches(['wifi' => 'Wi-Fi'], ['contains' => 'fi']));
        // Only the values count, never the keys, and an array that holds another array never matches.
        self::assertFalse(ListFilters::matches(['wifi' => 'yes'], ['eq' => 'wifi']));
        self::assertFalse(ListFilters::matches(['a' => ['wifi'], 'b' => 'x'], ['eq' => 'x']));
    }

    #[Test]
    public function an_object_that_is_not_a_string_never_matches_and_never_fails(): void
    {
        $date = new \DateTimeImmutable('2026-05-05');
        self::assertFalse(ListFilters::matches($date, ['eq' => '2026-05-05']));
        self::assertFalse(ListFilters::matches($date, ['in' => ['x']]));
        self::assertFalse(ListFilters::matches($date, ['contains' => '2026']));
        self::assertFalse(ListFilters::matches([$date], ['eq' => 'x']));

        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'Dune';
            }
        };
        self::assertTrue(ListFilters::matches($stringable, ['eq' => 'Dune']));
    }
}
