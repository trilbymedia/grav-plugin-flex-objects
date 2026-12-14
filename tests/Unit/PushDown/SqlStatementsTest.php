<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\PushDown;

use Grav\Framework\Flex\FlexStorageQuery;
use Grav\Plugin\FlexObjects\Storage\QueryCompiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Nothing from a request is ever written into SQL: values are bound, and the only text joined into a statement is the validated table names, fixed fragments and integers.
 *
 * The first test reads the source of `classes/Storage` and `classes/Database` and lists every expression that is joined into a SQL statement (interpolated into a string with SQL in it, or concatenated next to one). In `QueryCompiler` every statement counts, since the whole class builds SQL. Each expression must be in the list below, which says why it is safe; a new one fails the test until it is checked and added. The second test hands the compiler hostile names and values in every place a query takes them and checks none of them ends up in the SQL text.
 */
#[CoversClass(QueryCompiler::class)]
class SqlStatementsTest extends TestCase
{
    private const SQL = '/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|FROM|JOIN|ORDER BY|EXISTS|COALESCE|CASE|WHEN|LIKE|COLLATE|CAST|LIMIT|OFFSET|AND|OR|IN|NOT|ASC|DESC)\b|\?/';

    /** Expressions allowed next to SQL, per file, with why. */
    private const ALLOWED = [
        'DatabaseStorage.php' => [
            '$this->objectsTable()' => 'the validated prefix plus a fixed suffix',
            '$this->valuesTable()' => 'the validated prefix plus a fixed suffix',
            'self::placeholders()' => 'a run of `?, ?`',
        ],
        'Reindexer.php' => [
            '$objects' => 'the objects table name',
            '$this->storage->valuesTable()' => 'the validated prefix plus a fixed suffix',
            '$limit' => 'an integer batch size from config',
            '$lock' => '` FOR UPDATE` or nothing, per engine',
            '$this->db->tables()->kv' => 'the validated prefix plus a fixed suffix',
        ],
        'QueryCompiler.php' => [
            '$this->objects' => 'the validated table name',
            '$this->values' => 'the validated table name',
            'self::placeholders()' => 'a run of `?, ?`',
            'implode()' => 'joins fragments built here',
            '$this->text()' => 'a fixed column wrapped in a fixed per-engine fragment',
            '$this->join()' => 'a LEFT JOIN on a fixed alias with the field bound',
            '$base()' => 'the base order: fixed fragments or `CASE ... WHEN ? THEN <int>`',
            '$alias' => 'a fixed alias (`s`, `k`)',
            '$column' => 'a fixed column name',
            '$direction' => '`ASC` or `DESC`',
            '$cases' => '`WHEN ? THEN <int>` fragments',
            '$joins' => 'fragments from join()',
            '$whereSql' => 'fragments built here',
            '$order' => 'fragments built here',
            '$page' => '`LIMIT <int> OFFSET <int>`',
            '$limit' => 'cast to int where it is joined',
            '$test' => 'a fragment built here',
            '$exists' => 'an EXISTS fragment built here, its field, language and values bound',
            '$columns' => 'a fixed column list, with or without the window count',
            '$compare' => '`>=` or `<=`',
            '$like' => 'LIKE tests built here, their patterns bound',
            "\$test['sql']" => 'a fragment built here',
            '$bound' => 'a bound value: the date bound of `to` with its end of day added',
            '$lower' => 'a bound value: the LIKE pattern of a search term',
            'self::escapeLike()' => 'a bound value: a LIKE pattern',
        ],
        'FlexDb.php' => [],
        'IndexEntries.php' => [],
        'QueryValues.php' => [],
        'DirectoryStats.php' => [],
        'Unanswerable.php' => [],
        'FlexDbException.php' => [],
    ];

    #[Test]
    public function only_table_names_fixed_fragments_and_integers_are_joined_into_sql(): void
    {
        $root = dirname(__DIR__, 3) . '/classes';
        $files = [...glob("{$root}/Storage/*.php"), ...glob("{$root}/Database/*.php")];
        self::assertNotEmpty($files);

        $unknown = [];
        foreach ($files as $file) {
            $name = basename($file);
            $allowed = self::ALLOWED[$name] ?? null;
            if ($allowed === null) {
                $unknown[] = "{$name}: a new file, add it to ALLOWED";
                continue;
            }
            foreach (self::fragments($file, $name === 'QueryCompiler.php') as [$line, $expression]) {
                if (!array_key_exists($expression, $allowed)) {
                    $unknown[] = "{$name}:{$line} {$expression}";
                }
            }
        }

        self::assertSame([], $unknown, 'Text joined into SQL that is not known to be safe');
    }

    #[Test]
    public function hostile_names_and_values_are_bound_and_never_written_into_the_sql(): void
    {
        $evil = "x' OR 1=1; DROP TABLE flex_objects; -- \" ` ) /*";
        $fields = ['title', $evil];
        $compiler = new QueryCompiler('sqlite', 'flex_objects', 'flex_values', $evil, $fields, true, [$evil => false]);

        $queries = [
            new FlexStorageQuery(conditions: [['field' => $evil, 'op' => 'eq', 'value' => $evil]]),
            new FlexStorageQuery(conditions: [['field' => $evil, 'op' => 'in', 'value' => [$evil, $evil . '2']]]),
            new FlexStorageQuery(conditions: [['field' => $evil, 'op' => 'contains', 'value' => $evil]]),
            new FlexStorageQuery(conditions: [['field' => $evil, 'op' => 'not_in', 'value' => [$evil]]]),
            new FlexStorageQuery(conditions: [['field' => 'key', 'op' => 'eq', 'value' => $evil], ['field' => 'key', 'op' => 'contains', 'value' => $evil]]),
            new FlexStorageQuery(search: $evil, searchFields: ['title', 'key'], searchOptions: ['contains' => 1, 'starts_with' => 1, 'ends_with' => 1, 'same_as' => 1]),
            new FlexStorageQuery(orderBy: [$evil => 'asc'], keys: [$evil, 'a']),
            new FlexStorageQuery(orderBy: ['title' => 'desc'], keys: [$evil], offset: 3, limit: 7, withTotal: true),
        ];
        foreach ($queries as $i => $query) {
            $compiled = $compiler->compile($query);
            self::assertNotNull($compiled, "query {$i}: " . $compiler->reason());
            foreach ([$compiled['sql'], (string)$compiled['count']] as $sql) {
                self::assertStringNotContainsString('DROP', $sql, "query {$i}");
                // The one quoted literal the compiler writes is the LIKE escape character.
                self::assertStringNotContainsString("'", str_replace("ESCAPE '!'", '', $sql), "query {$i}: a quote in the SQL");
                self::assertStringNotContainsString('--', $sql, "query {$i}");
            }
            self::assertSame(substr_count($compiled['sql'], '?'), count($compiled['params']), "query {$i}: one value per placeholder");
            $bound = implode("\n", array_map('strval', $compiled['params']));
            self::assertStringContainsString('DROP TABLE', $bound, "query {$i}: the hostile text is a bound value");
        }

        // A sort direction outside the whitelist and a field name used as a direction are refused, not written.
        self::assertNull($compiler->compile(new FlexStorageQuery(orderBy: ['title' => 'asc; DROP TABLE x'])));
    }

    /**
     * Every expression joined into SQL in a file: `[line, expression]`.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function fragments(string $file, bool $everyStatement): array
    {
        $tokens = array_values(array_filter(
            token_get_all((string)file_get_contents($file)),
            static fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $found = [];
        $start = 0;
        $count = count($tokens);
        for ($i = 0; $i <= $count; $i++) {
            if ($i < $count && $tokens[$i] !== ';') {
                continue;
            }
            $statement = array_slice($tokens, $start, $i - $start);
            $start = $i + 1;
            // Exception messages are not SQL.
            foreach ($statement as $at => $token) {
                if (is_array($token) && $token[0] === T_THROW) {
                    $statement = array_slice($statement, 0, $at);
                    break;
                }
            }
            if ($statement === [] || (!$everyStatement && !self::hasSql($statement))) {
                continue;
            }
            $line = 0;
            foreach ($statement as $token) {
                if (is_array($token)) {
                    $line = $token[2];
                    break;
                }
            }
            foreach (self::joined($statement) as $expression) {
                $found[] = [$line, $expression];
            }
        }

        return $found;
    }

    /**
     * @param list<mixed> $statement
     */
    private static function hasSql(array $statement): bool
    {
        foreach ($statement as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match(self::SQL, $token[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Expressions interpolated into a string or concatenated in a statement; literals and integer casts left out.
     *
     * @param list<mixed> $s
     * @return list<string>
     */
    private static function joined(array $s): array
    {
        $found = [];
        $m = count($s);
        $inString = false;
        for ($k = 0; $k < $m; $k++) {
            $t = $s[$k];
            if ($t === '"') {
                $inString = !$inString;
                continue;
            }
            if ($inString) {
                if (is_array($t) && $t[0] === T_CURLY_OPEN) {
                    $depth = 1;
                    $expression = '';
                    for ($k++; $k < $m; $k++) {
                        $x = $s[$k];
                        if ($x === '{' || (is_array($x) && $x[0] === T_CURLY_OPEN)) {
                            $depth++;
                        }
                        if ($x === '}' && --$depth === 0) {
                            break;
                        }
                        $expression .= is_array($x) ? $x[1] : $x;
                    }
                    $found[] = self::normalise($expression);
                } elseif (is_array($t) && $t[0] === T_VARIABLE) {
                    $expression = $t[1];
                    if (isset($s[$k + 2]) && is_array($s[$k + 1]) && $s[$k + 1][0] === T_OBJECT_OPERATOR) {
                        $expression .= '->' . $s[$k + 2][1];
                        $k += 2;
                    }
                    $found[] = $expression;
                }
                continue;
            }
            if ($t === '.') {
                $found[] = self::operand($s, $k - 1, -1);
            }
            if ($t === '.' || (is_array($t) && $t[0] === T_CONCAT_EQUAL)) {
                $found[] = self::operand($s, $k + 1, 1);
            }
        }

        return array_values(array_filter($found, static fn (?string $e): bool => $e !== null));
    }

    /**
     * The operand next to a `.`, null for a literal, an integer cast or an interpolated string (scanned on its own).
     *
     * @param list<mixed> $s
     */
    private static function operand(array $s, int $k, int $dir): ?string
    {
        $t = $s[$k] ?? null;
        if ($t === null || $t === '"' || (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_INT_CAST], true))) {
            return null;
        }
        $chain = [T_VARIABLE, T_STRING, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
        $parts = [];
        $depth = 0;
        for ($j = $k; isset($s[$j]); $j += $dir) {
            $x = $s[$j];
            $v = is_array($x) ? $x[1] : $x;
            $opens = $dir > 0 ? ['(', '['] : [')', ']'];
            $closes = $dir > 0 ? [')', ']'] : ['(', '['];
            if (in_array($v, $opens, true)) {
                $depth++;
            } elseif (in_array($v, $closes, true)) {
                $depth--;
            } elseif ($depth === 0 && !(is_array($x) && in_array($x[0], $chain, true))) {
                break;
            }
            if ($depth < 0) {
                break;
            }
            $parts[] = $v;
            if ($depth === 0 && $dir > 0 && in_array($v, $closes, true)) {
                $next = $s[$j + 1] ?? null;
                if (!(is_array($next) && $next[0] === T_OBJECT_OPERATOR) && !in_array($next, ['(', '['], true)) {
                    break;
                }
            }
        }
        if ($dir < 0) {
            $parts = array_reverse($parts);
        }

        return self::normalise(implode('', $parts));
    }

    private static function normalise(string $expression): string
    {
        // A call is named without its arguments.
        return (string)preg_replace('/\((?:[^()]|(?R))*\)/', '()', $expression);
    }
}
