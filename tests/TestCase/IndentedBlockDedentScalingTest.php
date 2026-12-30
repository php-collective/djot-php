<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Closure;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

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
            . "   [^n]: note\n\n     more\n lazy\n\n  {.c\n  #d}\n  > q\n lazy\n";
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
