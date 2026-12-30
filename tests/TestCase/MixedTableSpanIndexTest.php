<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Node\Block\TableCell;
use Djot\Node\Block\TableRow;
use Djot\Parser\BlockParser;
use Djot\Parser\MixedTableSpanIndex;
use Djot\Parser\UnitTableSpanIndex;
use Djot\Renderer\MarkdownRenderer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class MixedTableSpanIndexTest extends TestCase
{
    public function testIndexKeepsOriginsAcrossHeaderReplacementAndExpiration(): void
    {
        $index = new UnitTableSpanIndex();
        $row = new TableRow();
        $first = new TableCell(rowspan: 3);
        $second = new TableCell();
        $row->appendChild($first);
        $row->appendChild($second);
        $index->addRow($row, 0);
        $this->assertSame($first, $index->findOrigin(0, 1));
        $this->assertSame($second, $index->findOrigin(1, 1));

        $header = new TableRow(true);
        $replacement = new TableCell(isHeader: true, rowspan: 3);
        $header->appendChild($replacement);
        $header->appendChild(new TableCell(isHeader: true));
        $index->replaceRow($header, 0);
        $this->assertSame($replacement, $index->findOrigin(0, 2));
        $this->assertNull($index->findOrigin(1, 2));
        $this->assertSame([0 => true], $index->overlappingColumns([$replacement], 2));
        $this->assertSame([0 => true], $index->overlappingColumns([$replacement], 2));
        $this->assertNull($index->findOrigin(0, 4));
    }

    public function testUnitSpansKeepLegacyOccupancyAndSourcePositions(): void
    {
        $sources = [
            "| a | b | c |\n| ^ | y | z |\n| y | ^ | z |\n",
            "| a | b | c |\n| ^ | y | z |\n| --- | --- | --- |\n| ^ | ^ | z |\n",
            "| a | b | c |\n| ^ | y |\n| ^ | ^ | z |\n",
            "| a | b | c |\n| ^ | y | z |\n| x | < | z |\n| ^ | y | ^ |\n",
        ];
        for ($mask = 0; $mask < 512; $mask++) {
            $source = '';
            for ($row = 0; $row < 3; $row++) {
                $cells = [];
                for ($col = 0; $col < 3; $col++) {
                    $cells[] = ($mask & (1 << ($row * 3 + $col))) !== 0 ? '^' : 'x';
                }
                $source .= '| ' . implode(' | ', $cells) . " |\n";
            }
            $sources[] = $source;
        }
        $seed = 19;
        for ($case = 0; $case < 400; $case++) {
            $source = '';
            for ($row = 0; $row < 8; $row++) {
                $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;
                $width = 1 + $seed % 9;
                $cells = [];
                for ($col = 0; $col < $width; $col++) {
                    $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;
                    $alphabet = $case < 200 ? ['x', 'y', '^', '^', '<'] : ['x', 'y', '^', '^', 'x'];
                    $cells[] = $alphabet[$seed % 5];
                }
                $source .= '| ' . implode(' | ', $cells) . " |\n";
                if ($seed % 5 === 0) {
                    $source .= '| ' . implode(' | ', array_fill(0, $width, '---')) . " |\n";
                    if ($seed % 10 === 0) {
                        $source .= '| ' . implode(' | ', array_fill(0, $width, '---')) . " |\n";
                    }
                }
            }
            $sources[] = $source;
        }
        $native = new DjotConverter(
            parser: new BlockParser(collectWarnings: true, trackSourceLines: true),
            warnings: true,
            sourceLines: true,
            roundTripMode: true,
        );
        $legacy = new DjotConverter(
            parser: new class (collectWarnings: true, trackSourceLines: true) extends BlockParser {
            },
            warnings: true,
            sourceLines: true,
            roundTripMode: true,
        );
        $markdown = new MarkdownRenderer();
        foreach ($sources as $source) {
            $expected = $legacy->parse($source);
            $actual = $native->parse($source);
            $this->assertSame(serialize($expected), serialize($actual), $source);
            $this->assertSame($legacy->convert($source), $native->convert($source), $source);
            $this->assertSame($legacy->getWarnings(), $native->getWarnings(), $source);
            $this->assertSame($markdown->render($expected), $markdown->render($actual), $source);
        }
    }

    public function testWideCellRowspanLookupKeepsLegacyOutput(): void
    {
        $sources = [
            "| h |\n|---|\n| a | < | < |\n| ^ |\n| ^ |\n",
            "| a | b | < | c |\n| ^ | ^ | x |\n| y | ^ | < | ^ |\n| ^ |\n",
            "| a | < | b |\n| ^ | < | ^ |\n|---|---|---|\n| ^ | z |\n+ w | v |\n| x | ^ | ^ |\n",
            "| a | < |\n|   |\n| ^ | ^ |\n| b | ^ |\n",
        ];
        $seed = 463;
        for ($case = 0; $case < 300; $case++) {
            $source = '';
            for ($row = 0; $row < 9; $row++) {
                $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;
                $width = 1 + $seed % 6;
                $cells = [];
                for ($col = 0; $col < $width; $col++) {
                    $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;
                    $cells[] = ['x', 'y', '^', '^', '<', '<', ''][$seed % 7];
                }
                $source .= '| ' . implode(' | ', $cells) . " |\n";
                if ($seed % 7 === 0) {
                    $source .= '| ' . implode(' | ', array_fill(0, $width, '---')) . " |\n";
                } elseif ($seed % 11 === 0) {
                    $source .= '+ ' . implode(' | ', array_fill(0, $width, 'c')) . " |\n";
                }
            }
            $sources[] = $source;
        }
        $native = new DjotConverter(parser: new BlockParser(collectWarnings: true, trackSourceLines: true), warnings: true, sourceLines: true);
        $legacy = new DjotConverter(
            parser: new class (collectWarnings: true, trackSourceLines: true) extends BlockParser {
            },
            warnings: true,
            sourceLines: true,
        );
        foreach ($sources as $source) {
            $this->assertSame($legacy->convert($source), $native->convert($source), $source);
            $this->assertSame($legacy->getWarnings(), $native->getWarnings(), $source);
        }
    }

    public function testContinuedColspanKeepsLegacyOutput(): void
    {
        $sources = [
            "| a | < | b |\n| ^ | ^ | x |\n| ^ | ^ | y |\n",
            "| a | < | b |\n| ^ | ^ | x |\n|---|---|---|\n| ^ | ^ | y |\n| z | ^ | ^ |\n",
            "| a | < | < | b |\n| ^ | x | ^ | ^ |\n| ^ | ^ | ^ | y |\n+ c | d |\n| e | < | ^ | ^ |\n",
            "| h | < |\n|---|---|\n| ^ | ^ |\n| a | < | b |\n| ^ | c | ^ |\n",
        ];
        $seed = 471;
        $next = static function () use (&$seed): int {
            $seed = ($seed * 1664525 + 1013904223) & 0x7fffffff;

            return $seed;
        };
        for ($case = 0; $case < 300; $case++) {
            $source = '';
            for ($row = 0; $row < 12; $row++) {
                $width = 2 + $next() % 6;
                $cells = [];
                for ($col = 0; $col < $width; $col++) {
                    $cells[] = ['x', '^', '^', '^', '<', '<', ''][$next() % 7];
                }
                $source .= '| ' . implode(' | ', $cells) . " |\n";
                $kind = $next() % 13;
                if ($kind === 0) {
                    $source .= '|' . implode('|', array_fill(0, $width, '---')) . "|\n";
                } elseif ($kind === 1) {
                    $source .= '+ ' . implode(' | ', array_fill(0, $width, 'c')) . " |\n";
                }
            }
            $sources[] = $source;
        }
        $native = new DjotConverter(parser: new BlockParser(collectWarnings: true, trackSourceLines: true), warnings: true, sourceLines: true);
        $legacy = new DjotConverter(
            parser: new class (collectWarnings: true, trackSourceLines: true) extends BlockParser {
            },
            warnings: true,
            sourceLines: true,
        );
        foreach ($sources as $source) {
            $this->assertSame($legacy->convert($source), $native->convert($source), $source);
            $this->assertSame($legacy->getWarnings(), $native->getWarnings(), $source);
        }
    }

    /**
     * A colspan continued beside a content cell parses in about linear time.
     *
     * Both inputs have the same number of rows, so linear work takes about the same
     * time for each, while a lookup that rescans the rows above makes the single
     * large table many times slower.
     */
    public function testContinuedColspanBesideContentScalesWithTheTable(): void
    {
        $table = static fn (int $rows): string => "| a | < | b |\n" . str_repeat("| ^ | ^ | x |\n", $rows);
        $time = static function (string $source): float {
            $converter = new DjotConverter();
            $best = INF;
            $total = 0.0;
            // The first run warms up; a slow first run is already conclusive.
            for ($run = 0; $run < 8 && $total < 1.0; $run++) {
                $usage = getrusage();
                $converter->parse($source);
                $after = getrusage();
                $elapsed = ($after['ru_utime.tv_sec'] - $usage['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $usage['ru_utime.tv_usec']) / 1e6;
                $total += $elapsed;
                $best = $run === 0 && $elapsed < 1.0 ? INF : min($best, $elapsed);
            }

            return $best;
        };
        $small = $time(str_repeat($table(50) . "\n", 16));
        $large = $time($table(800));

        $this->assertLessThan(3.0, $large / max($small, 0.0001));
    }

    /**
     * Header separators under a wide row and a wide first row of short-lived cells
     * scale linearly: eight times the rows take about eight times as long, while
     * quadratic work takes about 64 times as long.
     */
    public function testSeparatorsAndExpiringWideRowScaleLinearly(): void
    {
        $shapes = [
            'separators' => [1000, static fn (int $n): string => '|a|' . str_repeat('<|', $n) . "\n" . str_repeat("|^|\n|---|\n", $n)],
            'separators right below the wide row' => [1000, static fn (int $n): string => "|a|b|\n|^|x|\n|a|" . str_repeat('<|', $n) . "\n" . str_repeat("|---|\n", $n)],
            'expiring wide row' => [1000, static fn (int $n): string => '|^|<|' . str_repeat(' |', $n) . "\n" . str_repeat("| |\n", $n)],
        ];
        $time = static function (string $source): float {
            $converter = new DjotConverter();
            $best = INF;
            $total = 0.0;
            for ($run = 0; $run < 8 && $total < 1.0; $run++) {
                $usage = getrusage();
                $converter->parse($source);
                $after = getrusage();
                // Node trees hold parent cycles; free each one before the next run.
                gc_collect_cycles();
                $elapsed = ($after['ru_utime.tv_sec'] - $usage['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $usage['ru_utime.tv_usec']) / 1e6;
                $total += $elapsed;
                $best = min($best, $elapsed);
            }

            return $best;
        };
        foreach ($shapes as $name => [$rows, $shape]) {
            $small = $time($shape($rows));
            $large = $time($shape(8 * $rows));

            $this->assertLessThan(20.0, $large / max($small, 0.0001), $name);
        }
    }

    /**
     * Cells that end below a longer span leave the index instead of piling up per column.
     */
    public function testExpiredCellsLeaveTheIndex(): void
    {
        $source = "|a|<|b|\n" . str_repeat("|<|x|^|^|^|\n|<|<|<|^|x|\n", 50);
        $table = (new DjotConverter())->parse($source)->getChildren()[0];
        $rows = $table->getChildren();
        $index = new MixedTableSpanIndex();
        $index->findOrigin($rows, 0, count($rows));

        $buried = (new ReflectionProperty($index, 'buried'))->getValue($index);
        $this->assertLessThan(5, array_sum(array_map(count(...), $buried)));
    }

    public function testHeaderRowKeepsTheIndexedCells(): void
    {
        $source = "| a | < | b |\n| ^ | ^ | c |\n|---|---|---|\n| ^ | ^ | ^ |\n| d | ^ | e |\n";
        $html = (new DjotConverter())->convert($source);

        // The header row recreates c; the marker below extends the new cell.
        $this->assertSame(
            "<table>\n<tr>\n<td rowspan=\"4\" colspan=\"2\">a</td>\n<td>b</td>\n</tr>\n<tr>\n<th rowspan=\"2\">c</th>\n</tr>\n"
            . "<tr>\n</tr>\n<tr>\n<td>e</td>\n</tr>\n</table>\n",
            $html,
        );
    }

    /**
     * A wide cell continued by many rowspan rows parses in about linear time.
     *
     * Both documents have the same number of rows, so linear work takes about the
     * same time for each, while work per marker that grows with the table makes the
     * single large table at least 4x slower.
     */
    public function testWideCellRowspanScalesWithTheTable(): void
    {
        $table = static fn (int $rows): string => "| h |\n|---|\n| a |" . str_repeat(' < |', $rows) . "\n" . str_repeat("| ^ |\n", $rows);
        $time = static function (string $source): float {
            $converter = new DjotConverter();
            $best = INF;
            $total = 0.0;
            // The first run warms up; a slow first run is already conclusive.
            for ($run = 0; $run < 8 && $total < 1.0; $run++) {
                $usage = getrusage();
                $converter->parse($source);
                $after = getrusage();
                $elapsed = ($after['ru_utime.tv_sec'] - $usage['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $usage['ru_utime.tv_usec']) / 1e6;
                $total += $elapsed;
                $best = $run === 0 && $elapsed < 1.0 ? INF : min($best, $elapsed);
            }

            return $best;
        };
        $small = $time(str_repeat($table(100) . "\n", 16));
        $large = $time($table(1600));

        $this->assertLessThan(3.0, $large / max($small, 0.0001));
    }
}
