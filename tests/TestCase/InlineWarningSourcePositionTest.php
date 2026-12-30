<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Node\Document;
use Djot\Node\Inline\Emphasis;
use Djot\Node\Inline\Span;
use Djot\Node\Node;
use Djot\Parser\Block\TableParser;
use Djot\Parser\BlockParser;
use Djot\Parser\InlineParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class InlineWarningSourcePositionTest extends TestCase
{
    /**
     * @return array<string, array{string, int, int}>
     */
    public static function undefinedReferenceProvider(): array
    {
        return [
            'list item' => ["- [x][missing]\n", 1, 3],
            'block quote' => ["> [x][missing]\n", 1, 3],
            'footnote body' => ["[^n]: [x][missing]\n\nsee[^n]\n", 1, 7],
            'second paragraph line' => ["first line\nsecond [x][missing]\n", 2, 8],
            'nested inline' => ["- _[x][missing]_\n", 1, 4],
            'inside div' => ["x\n\n::: d\n| [x][missing] |\n:::\n", 4, 3],
        ];
    }

    #[DataProvider('undefinedReferenceProvider')]
    public function testUndefinedReferenceUsesAuthoredCoordinates(string $source, int $line, int $column): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($source);

        $warning = $converter->getWarnings()[0];
        $this->assertSame("Undefined reference 'missing'", $warning->getMessage());
        $this->assertSame($line, $warning->getLine());
        $this->assertSame($column, $warning->getColumn());
    }

    public function testUndefinedFootnoteUsesAuthoredCoordinates(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("> before [^missing]\n");

        $warning = $converter->getWarnings()[0];
        $this->assertSame("Undefined footnote 'missing'", $warning->getMessage());
        $this->assertSame(1, $warning->getLine());
        $this->assertSame(10, $warning->getColumn());
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function brokenAnchorProvider(): array
    {
        return [
            'rejected attribute opener' => ["{title=\"[x](#bad)\nno\n", 1, 9],
            'second link after a rejected opener' => ["{title=\"[x](url) [y](#bad)\nno\n", 1, 18],
            'second paragraph line' => ["{.a\n[x](#bad)\n", 2, 1],
            'block quote' => ["> {.a\n> [x](#bad)\n", 2, 3],
            'reference link' => ["text\n[x][r]\n\n[r]: #bad\n", 2, 1],
            'reference defined first' => ["[r]: #bad\n\ntext [x][r]\n", 3, 6],
        ];
    }

    #[DataProvider('brokenAnchorProvider')]
    public function testBrokenAnchorUsesAuthoredCoordinates(string $source, int $line, int $column): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($source);

        $warning = $converter->getWarnings()[0];
        $this->assertSame("Broken anchor link '#bad' — no element with this ID exists", $warning->getMessage());
        $this->assertSame($line, $warning->getLine());
        $this->assertSame($column, $warning->getColumn());
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function nestedBlockFootnoteProvider(): array
    {
        return [
            'heading in definition' => [": t\n\n  # Header [^missing]\n", 3, 12],
            'heading continuation in definition' => ["x\n\n: t\n\n  # Header\n  more [^missing]\n", 6, 8],
            'heading in list item' => ["x\n\n- a\n\n  # Header [^missing]\n", 5, 12],
            'heading in block quote' => ["x\n\n> # Header [^missing]\n", 3, 12],
            'table in definition' => [": t\n\n  | a [^missing] |\n", 3, 7],
            'caption in definition' => [": t\n\n  | a |\n  ^ cap [^missing]\n", 4, 9],
            'line block in definition' => [": t\n\n  | x\n  | y [^missing]\n", 4, 7],
            'term continuation in div' => ["x\n\n::: d\n: a\n  b [^missing]\n:::\n", 5, 5],
            'empty term continuation in div' => ["x\n\n::: d\n:\n  b [^missing]\n:::\n", 5, 5],
            'second term in div' => ["x\n\n::: d\n: a\n\n  def\n\n: b [^missing]\n:::\n", 8, 5],
            'second term in list item' => ["x\n\n- y\n\n  : a\n\n    def\n\n  : b [^missing]\n", 9, 7],
        ];
    }

    #[DataProvider('nestedBlockFootnoteProvider')]
    public function testNestedBlockFootnoteUsesAuthoredCoordinates(string $source, int $line, int $column): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($source);

        $warning = $converter->getWarnings()[0];
        $this->assertSame("Undefined footnote 'missing'", $warning->getMessage());
        $this->assertSame([$line, $column], [$warning->getLine(), $warning->getColumn()]);
    }

    /**
     * @return array<string, array{string, list<array{int, int}>}>
     */
    public static function tableContinuationRowProvider(): array
    {
        return [
            'second line of a cell' => ["| a |\n+ [^missing] |\n", [[2, 3]]],
            'second column of a continuation row' => ["| a | b |\n+ c | dd [^missing] |\n", [[2, 10]]],
            'third line after a filled continuation' => ["| a |\n+ b |\n+   [^missing] |\n", [[3, 5]]],
            'third line after an empty continuation' => ["| a |\n+ |\n+ [^missing] |\n", [[3, 3]]],
            'continuation of an empty cell' => ["| |\n+ [^missing] |\n", [[2, 3]]],
            'first and second line' => ["p\n\n| a [^missing] |\n+ b [^missing] |\n", [[3, 5], [4, 5]]],
            'first line before a continuation' => ["| [^missing] |\n+ x |\n", [[1, 3]]],
            'continuation in a block quote' => ["> | a |\n> + [^missing] |\n", [[2, 5]]],
            'continuation in a list item' => ["- | a |\n  + [^missing] |\n", [[2, 5]]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{int, int}> $positions
     */
    #[DataProvider('tableContinuationRowProvider')]
    public function testTableContinuationRowUsesItsOwnLine(string $source, array $positions): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($source);

        $actual = array_map(
            static fn ($warning): array => [$warning->getLine(), $warning->getColumn()],
            $converter->getWarnings(),
        );
        $this->assertSame($positions, $actual);
    }

    /**
     * @return array<string, array{string, list<array{int, int}>}>
     */
    public static function tableCellColumnProvider(): array
    {
        return [
            'marker text in an earlier code span' => ["| `q [^m]` | q [^m] |\n", [[1, 16]]],
            'marker text in an earlier cell of the issue' => ["| a | `[^x]` | [^x] |\n", [[1, 16]]],
            'cell attribute' => ["| `[^m]` |{.c} [^m] |\n", [[1, 16]]],
            'escaped pipe in an earlier cell' => ["| a \\| b | [^m] |\n", [[1, 12]]],
            'indented table' => ["  | `[^m]` | [^m] |\n", [[1, 14]]],
            'table in a block quote' => ["> | `[^m]` | [^m] |\n", [[1, 14]]],
            'continuation row' => ["| a | b |\n+ `[^m]` | [^m] |\n", [[2, 12]]],
            'continuation of an empty cell' => ["| a | |\n+ `[^m]` | [^m] |\n", [[2, 12]]],
            'escaped pipe in a cell attribute' => ["| `[^m]` |{title=\"a\\|b\"} hello [^m] |\n", [[1, 32]]],
            'escaped pipe earlier in the same cell' => ["| `[^m]` | a \\| b [^m] |\n", [[1, 19]]],
            'code span pipe in a cell attribute' => ["|{title=\"`a|b`\"} [^m] |\n", [[1, 18]]],
            'many code span pipes in a cell attribute' => ["|{title=\"`a|b|c|d|e|f|g|h|i`\"} [^m] |\n", [[1, 32]]],
            'vertical tab before a base cell with an empty continuation' => ["| \x0B `[^m]` [^m] | x |\n+ | b |\n", [[1, 12]]],
            'escaped pipe in a reference before a later cell' => [
                "| `[a|b][r]` | [a\\|b][r] | [^m] | `[a|b][r] [^m]` |\n\n[r]: /url\n",
                [[1, 28]],
            ],
            'reference split across continuation segments' => [
                "| [a | [a | [a b][r] |\n+ b][r] | b][r] |\n",
                [[1, 3], [1, 8], [1, 13]],
            ],
            'vertical tab before continuation content' => ["| a | b |\n+ `[^m]` |\x0Bhello [^m] |\n", [[2, 18]]],
            'vertical tab before merged base content' => ["| a |\x0Bb [^m] |\n+ `[^m]` | c |\n", [[1, 9]]],
            'escaped pipe and marker text earlier in the same cell' => ["| `[^m]` a \\| b [^m] |\n", [[1, 17]]],
            'escaped pipe and marker text earlier in a continuation row' => ["| a | x |\n+ \\| `[^m]` [^m] | z |\n", [[2, 13]]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{int, int}> $positions
     */
    #[DataProvider('tableCellColumnProvider')]
    public function testTableCellWarningUsesItsOwnCellColumn(string $source, array $positions): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($source);

        $actual = array_map(
            static fn ($warning): array => [$warning->getLine(), $warning->getColumn()],
            $converter->getWarnings(),
        );
        $this->assertSame($positions, $actual);
    }

    public function testWideTableRowDoesNotSearchTheRowPerCell(): void
    {
        $parser = new class (collectWarnings: true) extends BlockParser {
            public int $rowSearches = 0;

            public function sourceColumn(int $sourceLine, string $inlineLine, int $inlineColumn): int
            {
                $this->rowSearches++;

                return parent::sourceColumn($sourceLine, $inlineLine, $inlineColumn);
            }
        };
        $cells = '';
        for ($k = 0; $k < 2000; $k++) {
            $cells .= " _c{$k}_ |";
        }
        $parser->parse('|' . $cells . " [^m] |\n");

        $this->assertSame(0, $parser->rowSearches);
        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame([1, strlen($cells) + 3], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testGeneratedTablesPlaceEachWarningInItsOwnCell(): void
    {
        mt_srand(403);
        for ($round = 0; $round < 200; $round++) {
            $label = 0;
            $expected = [];
            $lines = [];
            $rows = mt_rand(1, 4);
            $columns = mt_rand(1, 5);
            for ($row = 0; $row < $rows; $row++) {
                $continuations = mt_rand(0, 2);
                for ($segment = 0; $segment <= $continuations; $segment++) {
                    $line = str_repeat(' ', mt_rand(0, 2)) . ($segment === 0 ? '|' : '+');
                    for ($column = 0; $column < $columns; $column++) {
                        $line .= str_repeat(' ', mt_rand(0, 2));
                        $pieces = mt_rand(0, 3);
                        for ($piece = 0; $piece < $pieces; $piece++) {
                            switch (mt_rand(0, 5)) {
                                case 0:
                                    $line .= 'same ';

                                    break;
                                case 1:
                                    $line .= 'a \\| b ';

                                    break;
                                case 2:
                                    // Decoys: the text of references that come later on this line.
                                    $line .= '`[^l' . ($label + 1) . '] [^l' . ($label + 2) . ']` ';

                                    break;
                                case 3:
                                    $line .= '`a|b` ';

                                    break;
                                default:
                                    $label++;
                                    $expected["Undefined footnote 'l{$label}'"] = [count($lines) + 1, strlen($line) + 1];
                                    $line .= "[^l{$label}] ";
                            }
                        }
                        $line .= '|';
                    }
                    $lines[] = $line;
                }
            }
            $source = implode("\n", $lines) . "\n";

            $converter = new DjotConverter(warnings: true);
            $converter->convert($source);
            $actual = [];
            foreach ($converter->getWarnings() as $warning) {
                $actual[$warning->getMessage()] = [$warning->getLine(), $warning->getColumn()];
            }
            ksort($expected);
            ksort($actual);
            $this->assertSame($expected, $actual, $source);
        }
    }

    public function testWideTableRowWithAWarningPerCellStaysInEachCell(): void
    {
        $parser = new class (collectWarnings: true) extends BlockParser {
            public int $rowSearches = 0;

            public function sourceColumn(int $sourceLine, string $inlineLine, int $inlineColumn): int
            {
                $this->rowSearches++;

                return parent::sourceColumn($sourceLine, $inlineLine, $inlineColumn);
            }
        };
        $row = '|';
        $expected = [];
        for ($k = 0; $k < 2000; $k++) {
            $row .= ' `[^m]` same [^m] |';
            $expected[] = strlen($row) - 5;
        }
        $parser->parse($row . "\n");

        $this->assertSame(0, $parser->rowSearches);
        $this->assertSame($expected, array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testOverriddenCellSplittingIsKept(): void
    {
        $tables = new class extends TableParser {
            public function parseTableCells(string $line): array
            {
                return array_map(static fn (string $cell): string => str_replace(' a ', ' A ', $cell), parent::parseTableCells($line));
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $converter = new DjotConverter(warnings: true, parser: $parser);

        $html = $converter->convert("| a | `[^x]` | [^x] |\n");

        $this->assertStringContainsString('<td>A</td>', $html);
        $warnings = $converter->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(1, $warnings[0]->getLine());
    }

    public function testTableRowOutsideTheSourceKeepsTheFallbackColumn(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $document = $parser->parse('plain');
        $parser->parseBlockContent($document, ['| `[^m]` | [^m] |']);

        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame([1, 1], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testTrimmingCellOverrideKeepsTheRowSearch(): void
    {
        $tables = new class extends TableParser {
            public function parseTableCells(string $line): array
            {
                return array_map(trim(...), parent::parseTableCells($line));
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $parser->parse("| a |  [^m] |\n| b | c |\n+  [^n] | |\n");

        $this->assertSame(
            [[1, 8], [3, 4]],
            array_map(static fn ($warning): array => [$warning->getLine(), $warning->getColumn()], $parser->getWarnings()),
        );
    }

    public function testCellsWithoutOffsetsKeepTheRowSearch(): void
    {
        $tables = new class extends TableParser {
            public function parseTableCellsWithAttributes(string $line): array
            {
                return array_map(
                    static fn (string $content): array => ['content' => $content, 'attributes' => []],
                    $this->parseTableCells($line),
                );
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $parser->parse("| a | [^m] |\n");

        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame([1, 7], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testInlineParserSubclassWithTheEarlierParseSignatureStillWorks(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            public int $calls = 0;

            public function parse(
                Node $parent,
                string $text,
                int $sourceLine = 0,
                ?array $sourceLineMap = null,
                ?int $sourceColumn = null,
                bool $endsLine = true,
                ?array $segmentBreaks = null,
            ): void {
                $this->calls++;
                parent::parse($parent, $text, $sourceLine, $sourceLineMap, $sourceColumn, $endsLine, $segmentBreaks);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| `[^m]` | [^m] |\n");

        $this->assertGreaterThan(0, $inline->calls);
        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        // A subclass keeps the marker search, which finds the code span text first.
        $this->assertSame([1, 4], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testCellColumnDoesNotOutliveItsCell(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $document = $parser->parse("| _a\\|b_ |\n");
        $parser->parseBlockContent($document, ['| something [^x] |']);

        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame([1, 11], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testManyEscapedPipesDoNotGrowWarningMemory(): void
    {
        $source = '| ' . str_repeat('\|', 200000) . " [^m] |\n";
        $peaks = [];
        foreach ([false, true] as $warnings) {
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $converter = new DjotConverter(warnings: $warnings);
            $converter->convert($source);
            $peaks[] = memory_get_peak_usage() - $base;
            if ($warnings) {
                $this->assertSame([400004], array_map(static fn ($warning): int => $warning->getColumn(), $converter->getWarnings()));
            }
            unset($converter);
        }

        $this->assertLessThan(2, $peaks[1] / $peaks[0]);
    }

    public function testCellOffsetsMapThroughEscapedPipesInAnyOrder(): void
    {
        $parser = new class (collectWarnings: true) extends BlockParser {
            public function mapInCell(int $start, int $column): int
            {
                $this->tableCellFrame = ['id' => 1, 'text' => '', 'starts' => [0 => [$start, 2, 15]], 'walk' => $this->tableCellFrame['walk'] ?? [], 'claimed' => true, 'searched' => [], 'columns' => []];
                $this->warningColumnCursors = [];

                return $this->tableCellWarningColumn(1, 0, '', $column);
            }
        };
        $parser->parse("| a \\| b \\| c |\n");

        // The columns count each escaped pipe as one byte, as the cell text does; the second call goes back.
        $this->assertSame(13, $parser->mapInCell(2, 11));
        $this->assertSame(8, $parser->mapInCell(2, 7));
        $this->assertSame(3, $parser->mapInCell(2, 3));
    }

    public function testTrimmingOverrideKeepsEachWarningOnItsOwnMarker(): void
    {
        $tables = new class extends TableParser {
            public function parseTableCells(string $line): array
            {
                return array_map(trim(...), parent::parseTableCells($line));
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $parser->parse("|[^m]|  [^m] |\n");

        $this->assertSame([2, 9], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testTrimCellContentOverrideKeepsTheRowSearch(): void
    {
        $tables = new class extends TableParser {
            public function trimCellContent(string $content): string
            {
                return trim($content);
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $parser->parse("| \x0B [^m] |\n");

        $this->assertSame([5], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testWideRowWithAWarningPerCellStaysLinear(): void
    {
        $times = [];
        foreach ([1000, 8000] as $cells) {
            $source = '|' . str_repeat(' a [^m] |', $cells) . "\n";
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                $converter = new DjotConverter(warnings: true);
                $start = hrtime(true);
                $converter->convert($source);
                $best = min($best, hrtime(true) - $start);
                $this->assertCount($cells, $converter->getWarnings());
            }
            $times[] = $best;
        }

        // 8 times the cells; a quadratic walk would take about 64 times as long.
        $this->assertLessThan(24, $times[1] / $times[0]);
    }

    public function testRowAttributeStrippingOverrideKeepsTheRowSearch(): void
    {
        $tables = new class extends TableParser {
            public function stripRowAttributes(string $line): string
            {
                return (string)preg_replace('/^\|\{[^}]*\}/', '|', parent::stripRowAttributes($line));
            }
        };
        $parser = new BlockParser(collectWarnings: true);
        (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
        $parser->parse("|{row} a | [^m] |\n");

        $this->assertSame([12], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testThrowingInlineCallbackDoesNotLeaveTheCellColumn(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->getInlineParser()->addInlinePattern('/@boom/', static function (): never {
            throw new RuntimeException('boom');
        });
        try {
            $parser->parse("| foo | @boom |\n");
            $this->fail('The inline callback should throw.');
        } catch (RuntimeException) {
        }
        $parser->parseBlockContent(new Document(), ['| [^x] |']);

        $warnings = $parser->getWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame([1, 1], [$warnings[0]->getLine(), $warnings[0]->getColumn()]);
    }

    public function testSplittingCellsWithoutPositionsAllocatesOnlyTheCells(): void
    {
        $row = '|' . str_repeat(' a |', 100000);
        $tables = new TableParser();

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $cells = explode('|', substr($row, 1, -1));
        $explode = memory_get_peak_usage() - $base;
        unset($cells);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $cells = $tables->parseTableCells($row);
        $split = memory_get_peak_usage() - $base;

        $this->assertCount(100000, $cells);
        $this->assertLessThan(1.5, $split / $explode);
    }

    public function testNestedInlineParseInACellKeepsItsExplicitColumn(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->getInlineParser()->addInlinePattern('/@(\S+)/', static function (string $match, array $groups) use ($parser): Span {
            $span = new Span();
            (new InlineParser($parser))->parse($span, $groups[1], 0, [0], 11);

            return $span;
        });
        $parser->parse("| prefix @[^m] |\n");

        $this->assertSame([11], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testContinuationRowIsSplitOnceForWarnings(): void
    {
        $splits = [];
        foreach ([false, true] as $warnings) {
            $tables = new class extends TableParser {
                public int $splits = 0;

                public function splitTableCells(string $line, bool $positions = true): array
                {
                    $this->splits++;

                    return parent::splitTableCells($line, $positions);
                }
            };
            $parser = new BlockParser(collectWarnings: $warnings);
            (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
            $parser->parse("| a | b |\n+ c \\| d | [^m] |\n");
            $splits[] = $tables->splits;
        }

        $this->assertSame($splits[0], $splits[1]);
    }

    public function testNestedParseAfterACellWarningSearchesPastIt(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->getInlineParser()->addInlinePattern('/@(\S+)/', static function (string $match, array $groups) use ($parser): Span {
            $span = new Span();
            (new InlineParser($parser))->parse($span, $groups[1]);

            return $span;
        });
        $parser->parse("| [^m] | @[^m] |\n");

        $this->assertSame([3, 11], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testNestedBlockContentInACellGetsItsOwnCell(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->getInlineParser()->addInlinePattern('/@inner/', static function () use ($parser): Span {
            $span = new Span();
            $parser->parseBlockContent($span, ['| [^nested] |']);

            return $span;
        });
        $parser->parse("| a | @inner [^m] |\n");

        $this->assertSame(
            ["Undefined footnote 'nested'" => 1, "Undefined footnote 'm'" => 14],
            array_column(array_map(static fn ($warning): array => [$warning->getMessage(), $warning->getColumn()], $parser->getWarnings()), 1, 0),
        );
    }

    public function testRewrittenCellTextKeepsTheMarkerSearch(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            public function parse(
                Node $parent,
                string $text,
                int $sourceLine = 0,
                ?array $sourceLineMap = null,
                ?int $sourceColumn = null,
                bool $endsLine = true,
                ?array $segmentBreaks = null,
            ): void {
                parent::parse($parent, str_replace(':custom: ', '', $text), $sourceLine, $sourceLineMap, $sourceColumn, $endsLine, $segmentBreaks);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| a | :custom: [^m] |\n");

        $this->assertSame([16], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testSourceWarningColumnOverrideAppliesToTableCells(): void
    {
        $parser = new class (collectWarnings: true) extends BlockParser {
            public function sourceWarningColumn(int $sourceLine, string $marker, int $fallback): int
            {
                $column = parent::sourceWarningColumn($sourceLine, $marker, $fallback);

                return mb_strlen(substr($this->sourceLines[$sourceLine] ?? '', 0, $column - 1)) + 1;
            }
        };
        $parser->parse("| ä | [^m] |\n");

        $this->assertSame([7], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testTextRewrittenWhileParsingInlinesKeepsTheMarkerSearch(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            protected function parseInlines(Node $parent, string $text, int $origin = 0): void
            {
                parent::parseInlines($parent, str_replace(':custom: ', '', $text), $origin);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| a | :custom: [^m] |\n");

        $this->assertSame([16], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testShortenedTextNeverMovesTheSearchBack(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            protected function parseInlines(Node $parent, string $text, int $origin = 0): void
            {
                parent::parseInlines($parent, str_replace(':xx: ', '', $text), $origin);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| a | :xx: [^m] [^m] |\n");

        $this->assertSame([12, 17], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testMarkerAcrossContinuationKeepsTheFullMarkerForTheSearch(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("| ![a [^m | [^q] | `[^m] [^q]` |\n+ n]]{.foo} | | |\n");

        $columns = [];
        foreach ($converter->getWarnings() as $warning) {
            $columns[$warning->getMessage()] = [$warning->getLine(), $warning->getColumn()];
        }
        $this->assertSame([1, 13], $columns["Undefined footnote 'q'"] ?? null);
    }

    public function testExpandedTextWhileParsingInlinesKeepsTheMarkerSearch(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            protected function parseInlines(Node $parent, string $text, int $origin = 0): void
            {
                parent::parseInlines($parent, str_replace(':x:', 'expanded', $text), $origin);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| a \\| :x: [^m] [^m] |\n");

        $this->assertSame([12, 17], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testNestedCellParseRestoresTheOuterCellsPositions(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->getInlineParser()->addInlinePattern('/@inner/', static function () use ($parser): Span {
            $span = new Span();
            $parser->parseBlockContent($span, ['| `a \|b [^m]` |']);

            return $span;
        });
        $parser->parse("| @inner [^m] | `a \\|b [^m]` |\n");

        $this->assertSame([10], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testRevisitedMarkerKeepsItsColumnAndTheSearchInItsCell(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("| `[^m]` | ![x \\| [^m]]{.foo} | [^q] | `[^m] [^q]` |\n");

        $columns = [];
        foreach ($converter->getWarnings() as $warning) {
            $columns[$warning->getMessage()] = [$warning->getLine(), $warning->getColumn()];
        }
        $this->assertSame([1, 33], $columns["Undefined footnote 'q'"] ?? null);
    }

    public function testRewrittenTextUsesTheRowSearchColumns(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            protected function parseInlines(Node $parent, string $text, int $origin = 0): void
            {
                parent::parseInlines($parent, str_replace(':x:', 'expanded!', $text), $origin);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| a \\| :x: [^m] [^m] |\n");

        $this->assertSame([12, 17], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testSubclassExpandingTextInsideEmphasisKeepsTheMarkerSearch(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $inline = new class ($parser) extends InlineParser {
            protected function parseInlinesImpl(Node $parent, string $text): void
            {
                parent::parseInlinesImpl($parent, $parent instanceof Emphasis ? str_replace(':x:', 'expanded!', $text) : $text);
            }
        };
        (new ReflectionProperty(BlockParser::class, 'inlineParser'))->setValue($parser, $inline);
        $parser->parse("| _:x: [^m]_ [^n] |\n");

        $this->assertSame([8, 14], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testSourceWarningColumnOverrideAppliesToReparsedCells(): void
    {
        $parser = new class (collectWarnings: true) extends BlockParser {
            public function sourceWarningColumn(int $sourceLine, string $marker, int $fallback): int
            {
                $column = parent::sourceWarningColumn($sourceLine, $marker, $fallback);

                return mb_strlen(substr($this->sourceLines[$sourceLine] ?? '', 0, $column - 1)) + 1;
            }
        };
        $document = $parser->parse("| ä | [^m] |\n");
        $parser->parseBlockContent($document, ['| ä | [^m] |']);

        $this->assertSame([7, 7], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testReparsedRowWithAnEscapedPipeKeepsItsColumn(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $document = $parser->parse("| \\| [^m] |\n");
        $parser->parseBlockContent($document, ['| \| [^m] |']);

        $this->assertSame([6, 6], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nestedReferenceProvider(): array
    {
        return [
            'plain text' => [str_repeat('x', 20000)],
            'escaped pipe before the text' => ['\\| ' . str_repeat('x', 20000)],
            'dense escaped pipes' => [str_repeat('a\\|', 7000)],
        ];
    }

    #[DataProvider('nestedReferenceProvider')]
    public function testNestedReferencesInACellCostAboutTheSameWithWarnings(string $text): void
    {
        $group = str_repeat('[', 50) . $text . str_repeat('][r]', 50);
        $source = '| ' . implode(' ', array_fill(0, 10, $group)) . " |\n";
        (new DjotConverter(warnings: true))->convert("| [a][r] |\n");
        $times = [];
        $peaks = [];
        foreach ([false, true] as $warnings) {
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                memory_reset_peak_usage();
                $base = memory_get_usage();
                $converter = new DjotConverter(warnings: $warnings);
                $start = hrtime(true);
                $converter->convert($source);
                $best = min($best, hrtime(true) - $start);
                $peak = memory_get_peak_usage() - $base;
                if ($warnings) {
                    $this->assertCount(500, $converter->getWarnings());
                }
                unset($converter);
            }
            $times[] = $best;
            $peaks[] = $peak;
        }

        $this->assertLessThan(2, $peaks[1] / $peaks[0]);
        $this->assertLessThan(3, $times[1] / $times[0]);
    }

    public function testCellAfterALargeParagraphDoesNotKeepTheParagraph(): void
    {
        $source = str_repeat(str_repeat('word ', 20) . "\n", 20000) . "\n| [^w] |\n";
        $retained = [];
        foreach ([false, true] as $warnings) {
            gc_collect_cycles();
            $base = memory_get_usage();
            $converter = new DjotConverter(warnings: $warnings);
            $converter->convert($source);
            gc_collect_cycles();
            $retained[] = memory_get_usage() - $base;
            unset($converter);
        }

        $this->assertLessThan(2, $retained[1] / max(1, $retained[0]));
    }

    public function testUnmappedBlockContentRowsKeepTheMarkerSearch(): void
    {
        $parser = new BlockParser(collectWarnings: true);
        $parser->addBlockPattern('/^@pair /', static function (array $lines, int $start, Node $parent, BlockParser $parser): int {
            foreach (explode(' :: ', substr($lines[$start], 6)) as $row) {
                $parser->parseBlockContent($parent, [$row]);
            }

            return 1;
        });
        $parser->parse("@pair | [^m] | :: | [^m] |\n");

        $this->assertSame([9, 21], array_map(static fn ($warning): int => $warning->getColumn(), $parser->getWarnings()));
    }

    public function testRepeatedTableCellTextUsesEachCellsColumn(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("| [x][missing] | [x][missing] |\n");

        $warnings = $converter->getWarnings();
        $this->assertCount(2, $warnings);
        $this->assertSame(3, $warnings[0]->getColumn());
        $this->assertSame(18, $warnings[1]->getColumn());
    }

    public function testEscapedPipeAndContainerPrefixStayInTableColumns(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("> | a\\|b [x][missing] | [x][missing] |\n");

        $warnings = $converter->getWarnings();
        $this->assertCount(2, $warnings);
        $this->assertSame(10, $warnings[0]->getColumn());
        $this->assertSame(25, $warnings[1]->getColumn());
    }

    public function testLiteralEarlierMarkerDoesNotClaimWarningColumn(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert('`[x][missing]` and [x][missing]');

        $warning = $converter->getWarnings()[0];
        $this->assertSame(20, $warning->getColumn());
    }
}
