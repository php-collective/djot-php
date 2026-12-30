<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Closure;
use Djot\DjotConverter;
use Djot\Parser\Block\TableParser;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class IndentedBlockDedentScalingTest extends TestCase
{
    // Before the fix the larger fixtures held one copy of the lines per indent width; a separate process keeps that out of the suite's peak.
    #[RunInSeparateProcess]
    public function testIndentedTablesAtManyWidthsKeepMemoryLinear(): void
    {
        $document = static function (int $widths): string {
            $source = '';
            for ($k = 1; $k <= $widths; $k++) {
                $source .= str_repeat(' ', $k) . '| ' . str_repeat('a', 1000) . " |\n\n";
            }

            return $source;
        };

        // Four times the widths is about four times the input.
        $this->assertLessThan(5.0, $this->peakRatio($document, 50, 200));
    }

    #[RunInSeparateProcess]
    public function testListItemBodyIsNotCopiedPerIndentWidth(): void
    {
        $document = static function (int $scale): string {
            $source = "- x\n\n  ~~~\n" . str_repeat("\n", 800 * $scale) . "  ~~~\n";
            for ($w = 2; $w < 2 + $scale; $w++) {
                $pad = str_repeat(' ', $w);
                $source .= "\n{$pad}| a |\n{$pad}---\n";
            }

            return $source;
        };

        // Four times the blank lines and four times the widths.
        $this->assertLessThan(5.0, $this->peakRatio($document, 10, 40));
    }

    public function testIndentedBlocksAtDifferentWidthsParseAsBefore(): void
    {
        $source = "   | a |\n | b |\n\n  ^ cap\n\n    : term\n\n      def\n  : next\n\n      body\n\n"
            . "   [^n]: note\n\n     more\n lazy\n\n  {.c\n   #d}\n  > q\n lazy\n";
        $html = (new DjotConverter())->convert($source . "\n[^n]\n");

        $this->assertSame(
            "<table>\n<caption>cap</caption>\n<tr>\n<td>a</td>\n</tr>\n<tr>\n<td>b</td>\n</tr>\n</table>\n"
            . "<dl>\n<dt>term</dt>\n<dd>\n<p>def</p>\n</dd>\n<dt>next</dt>\n<dd>\n<p>body</p>\n</dd>\n</dl>\n"
            . "<blockquote class=\"c\" id=\"d\">\n<p>q\nlazy</p>\n</blockquote>\n"
            . "<p><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
            . "<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>note</p>\n<p>more\nlazy<a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            $html,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function repeatedOpenerProvider(): array
    {
        return [
            'definition before a thematic break' => [" : foo\n---\n"],
            'definition before a reference' => [" : foo\n[a]: q\n"],
            'definition block before text' => [" : # x\nbar\n"],
            'footnote block before text' => [" [^n]: # x\nbar\n"],
            'table before a line that is no row' => [" | x |\n| prose\n| prose\n"],
            'separator with attributes before a continuation' => [" |a|\n |-|{.a}\n + a |\n"],
            'table with a caption' => [" | a |\n ^ cap\n"],
            'rejected attribute line' => [" {\n\n"],
            'attributes before an outdented line' => [" { #a\" x=\"\n test\n  \n"],
        ];
    }

    /**
     * Each opener may only cost the lines its block takes, not the rest of the document.
     */
    #[DataProvider('repeatedOpenerProvider')]
    public function testRepeatedIndentedOpenersScaleLinearly(string $unit): void
    {
        $time = static function (int $times) use ($unit): float {
            $source = str_repeat($unit, $times) . str_repeat("\n", 40 * $times);
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                $start = hrtime(true);
                (new DjotConverter())->convert($source);
                $best = min($best, hrtime(true) - $start);
            }

            return $best;
        };
        $time(50);

        // Four times the input: about 4 when linear, 16 when quadratic.
        $this->assertLessThan(9.0, $time(1200) / $time(300));
    }

    public function testTablesThatEndAtAnOpenCodeSpanAreClassifiedOnce(): void
    {
        $calls = static function (int $times): int {
            $tables = new class extends TableParser {
                public int $calls = 0;

                public function stripRowAttributes(string $line): string
                {
                    $this->calls++;

                    return parent::stripRowAttributes($line);
                }
            };
            $parser = new BlockParser(blocksInterruptParagraphs: true);
            (new ReflectionProperty(BlockParser::class, 'tableParser'))->setValue($parser, $tables);
            $html = (new DjotConverter(parser: $parser))->convert("a ^ b\n\n" . str_repeat("|a|\n| `abc |\n + b |\n|x\\|\n", $times));
            self::assertSame($times, substr_count($html, '<table>'));

            return $tables->calls;
        };

        $this->assertLessThan(5.0, $calls(200) / $calls(50));
    }

    public function testDefinitionAndFootnoteEndWhereTheirBlockEnds(): void
    {
        $this->assertSame(
            (new DjotConverter())->convert(": - x\n| `a\n: t\n\ntext[^n]\n\n[^n]: # h\nbar\n"),
            (new DjotConverter())->convert(" : - x\n| `a\n : t\n\ntext[^n]\n\n [^n]: # h\nbar\n"),
        );
    }

    /**
     * Peak memory of converting the larger document over that of the smaller one.
     *
     * @param \Closure(int): string $document
     * @param int $small
     * @param int $large
     */
    private function peakRatio(Closure $document, int $small, int $large): float
    {
        // Warm up first, so class loading does not count toward the smaller run.
        (new DjotConverter())->convert($document($small));
        $peaks = [];
        foreach ([$small, $large] as $size) {
            $source = $document($size);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter())->convert($source);
            $peaks[$size] = memory_get_peak_usage() - $before;
        }

        return $peaks[$large] / max($peaks[$small], 1);
    }
}
