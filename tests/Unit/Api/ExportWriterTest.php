<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Plugin\FlexObjects\Api\ExportWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Export of the current list view as CSV, JSON or YAML.
 */
#[CoversClass(ExportWriter::class)]
class ExportWriterTest extends TestCase
{
    private const ROWS = [
        'k1' => ['title' => 'Dune', 'published' => true, 'tags' => ['sf', 'classic'], 'meta' => ['pages' => 412], 'year' => 1965],
        'k2' => ['title' => '=HYPERLINK("http://evil")', 'published' => false, 'tags' => [], 'year' => -3],
    ];

    #[Test]
    public function csv_has_a_bom_a_header_and_one_row_per_object(): void
    {
        $csv = ExportWriter::write('csv', self::ROWS, ['title', 'published', 'tags', 'meta.pages', 'meta', 'year']);

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\n", trim(substr($csv, 3)));
        self::assertSame('key,title,published,tags,meta.pages,meta,year', $lines[0]);
        self::assertSame('k1,Dune,1,"sf, classic",412,"{""pages"":412}",1965', $lines[1]);
        self::assertCount(3, $lines);
    }

    #[Test]
    public function csv_cells_cannot_run_as_formulas(): void
    {
        $csv = ExportWriter::csv(self::ROWS, ['title', 'year']);

        self::assertStringContainsString("k2,\"'=HYPERLINK(\"\"http://evil\"\")\",-3", $csv);
        self::assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    #[Test]
    public function newline_and_whitespace_led_formulas_are_guarded(): void
    {
        $cell = new \ReflectionMethod(ExportWriter::class, 'cell');
        $guard = static fn (string $value): string => $cell->invoke(null, $value);

        foreach (["\n=1+1", "\r\n@SUM(A1)", "\t=cmd", ' =HYPERLINK("http://evil")', "  \t+1+cmd|' /C calc'!A0", " \n-2+3", '=1+1', '@x', '-5+x'] as $payload) {
            self::assertSame("'" . $payload, $guard($payload), json_encode($payload));
        }

        // Plain numbers, ordinary text and a hyphen inside text are left alone.
        foreach (['-5', '3.2', '+7', '-0.5', '1e3', 'Dune', 'a=b', 'x-y', ' padded ', '', "line one\nline two"] as $plain) {
            self::assertSame($plain, $guard($plain), json_encode($plain));
        }
    }

    #[Test]
    public function json_and_yaml_keep_every_field_keyed_by_object(): void
    {
        $json = json_decode(ExportWriter::write('json', self::ROWS, []), true);
        self::assertSame(self::ROWS, $json);

        self::assertSame(self::ROWS, Yaml::parse(ExportWriter::write('yaml', self::ROWS, [])));

        // No objects is still an object in JSON, not a list.
        self::assertSame('{}', ExportWriter::write('json', [], []));
    }

    #[Test]
    public function content_types(): void
    {
        self::assertSame(['csv', 'json', 'yaml'], ExportWriter::FORMATS);
        self::assertStringStartsWith('text/csv', ExportWriter::contentType('csv'));
        self::assertStringStartsWith('application/json', ExportWriter::contentType('json'));
        self::assertSame('application/octet-stream', ExportWriter::contentType('xml'));
    }
}
