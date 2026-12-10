<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Plugin\FlexObjects\Storage\QueryCompiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/PushDownTestCase.php';

/**
 * The few places where a list answered by database storage differs from the same list worked out in memory, pinned so a change to either side shows up. The README lists them under "Database storage: known differences".
 *
 * Each test lists the same request three ways: pushed down to the database, in memory over the same database directory, and from a folder directory with the same rows.
 */
#[CoversClass(QueryCompiler::class)]
class PushDownKnownDifferencesTest extends PushDownTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::bootSite();
        self::addPair('odd', "    title: { type: text }\n    big: { type: number }\n", [
            'admin' => ['list' => ['fields' => ['title' => null, 'big' => null]]],
            'data' => ['search' => ['fields' => ['title']]],
        ]);
        self::seed('odd', [
            'k1' => ['title' => 'ſtraße', 'big' => 9007199254740993],
            'k2' => ['title' => 'İstanbul', 'big' => 9007199254740992],
            'k3' => ['title' => str_repeat('a', 200) . 'z', 'big' => 1],
            'k4' => ['title' => str_repeat('a', 200) . 'b', 'big' => 2],
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::shutdownSite();
    }

    #[Test]
    public function contains_and_search_lower_case_where_the_scan_folds_case(): void
    {
        // The scan uses mb_stripos(), which folds `ſ` (long s) to `s`; the stored lower-case text keeps `ſ`.
        self::assertSame(['pushed' => [], 'scan' => ['k1'], 'folder' => ['k1']], $this->three(['filters' => ['title' => ['contains' => 'stra']]]));
        self::assertSame(['pushed' => [], 'scan' => ['k1'], 'folder' => ['k1']], $this->three(['search' => 'straße']));

        // mb_strtolower('İ') is `i` plus a combining dot, which the scan's folding never produces.
        self::assertSame(['pushed' => ['k2'], 'scan' => [], 'folder' => []], $this->three(['filters' => ['title' => ['contains' => "i\u{0307}"]]]));

        // Plain letters, accented ones and other scripts match the same way.
        self::assertSame(['pushed' => ['k2'], 'scan' => ['k2'], 'folder' => ['k2']], $this->three(['filters' => ['title' => ['contains' => 'STANBUL']]]));
    }

    #[Test]
    public function text_that_agrees_for_its_first_191_bytes_sorts_by_key(): void
    {
        // The sort key keeps 191 bytes; past that, the two values tie and the key decides.
        self::assertSame(['pushed' => ['k3', 'k4'], 'scan' => ['k4', 'k3'], 'folder' => ['k4', 'k3']], $this->three(['sort' => 'title', 'filters' => ['big' => ['to' => '2']]]));
    }

    #[Test]
    public function integers_past_2_to_the_53_sort_as_floats(): void
    {
        // 9007199254740992 and ...993 are the same double: they tie and the key decides.
        self::assertSame(
            ['pushed' => ['k3', 'k4', 'k1', 'k2'], 'scan' => ['k3', 'k4', 'k2', 'k1'], 'folder' => ['k3', 'k4', 'k2', 'k1']],
            $this->three(['sort' => 'big'])
        );
        // Ranges compare as floats on both sides already.
        self::assertSame(['pushed' => ['k1', 'k2'], 'scan' => ['k1', 'k2'], 'folder' => ['k1', 'k2']], $this->three(['filters' => ['big' => ['from' => '9007199254740993']]]));
    }

    /**
     * @param array<string, mixed> $query
     * @return array{pushed: list<string>, scan: list<string>, folder: list<string>}
     */
    private function three(array $query): array
    {
        $pushed = $this->list('odd_d', $query)['keys'];
        SwitchableDatabaseStorage::$answer = false;
        $scan = $this->list('odd_d', $query)['keys'];
        SwitchableDatabaseStorage::$answer = true;

        return ['pushed' => $pushed, 'scan' => $scan, 'folder' => $this->list('odd_f', $query)['keys']];
    }
}
