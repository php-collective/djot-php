<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tab before a block start is indentation like a space (matches djot.js).
 */
class TabIndentedBlockStartTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function blockStartProvider(): array
    {
        return [
            'definition after a block attribute line' => [
                "{.foo}\n\t: term\n",
                "<dl class=\"foo\">\n<dt>term</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'definition with a tab-indented body' => [
                "\t: term\n\n\t  def\n",
                "<dl>\n<dt>term</dt>\n<dd>\n<p>def</p>\n</dd>\n</dl>\n",
            ],
            'block quote after a block attribute line' => [
                "{.foo}\n\t> q\n",
                "<blockquote class=\"foo\">\n<p>q</p>\n</blockquote>\n",
            ],
            'table' => [
                "\t| a |\n",
                "<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'block attribute line' => [
                "\t{.x}\npara\n",
                "<p class=\"x\">para</p>\n",
            ],
            'space and tab' => [
                " \t: a\n\n   b\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<p>b</p>\n</dd>\n</dl>\n",
            ],
            'multi-line block attribute' => [
                "\t{.a\n\t .b}\npara\n",
                "<p class=\"a b\">para</p>\n",
            ],
            'caption with a lazy line' => [
                "| a |\n\n\t^ cap\n\tmore\n",
                "<table>\n<caption>cap\nmore</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'caption with a quote marker line' => [
                "| a |\n\n\t^ cap\n> q\n",
                "<table>\n<caption>cap\n&gt; q</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'definition ends at a heading' => [
                "\t: a\n\t# h\n",
                "<dl>\n<dt>a</dt>\n<dd>\n</dd>\n</dl>\n<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'definition in a list item' => [
                "- x\n\n  \t: a\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>a</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n",
            ],
        ];
    }

    #[DataProvider('blockStartProvider')]
    public function testTabIndentedBlockStart(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function headingContinuationProvider(): array
    {
        return [
            'space-indented continuation' => [
                "# H\n  cont\n",
                "<section id=\"H-cont\">\n<h1>H\ncont</h1>\n</section>\n",
            ],
            'tab-indented continuation' => [
                "# H\n\tcont\n",
                "<section id=\"H-cont\">\n<h1>H\ncont</h1>\n</section>\n",
            ],
            'continuation of an empty heading' => [
                "#\n  cont\n",
                "<section id=\"cont\">\n<h1>cont</h1>\n</section>\n",
            ],
        ];
    }

    #[DataProvider('headingContinuationProvider')]
    public function testLazyHeadingContinuationDropsItsIndent(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function indentedHeadingMarkerProvider(): array
    {
        return [
            'tab-indented sub-heading' => [
                "\t# H\n\t\t## Sub\n",
                "<section id=\"H\">\n<h1>H</h1>\n<section id=\"Sub\">\n<h2>Sub</h2>\n</section>\n</section>\n",
            ],
            'deeply space-indented sub-heading' => [
                "# H\n    ## Sub\n",
                "<section id=\"H\">\n<h1>H</h1>\n<section id=\"Sub\">\n<h2>Sub</h2>\n</section>\n</section>\n",
            ],
            'tab-indented same-level marker continues the heading' => [
                "# H\n\t# more\n",
                "<section id=\"H-more\">\n<h1>H\nmore</h1>\n</section>\n",
            ],
        ];
    }

    #[DataProvider('indentedHeadingMarkerProvider')]
    public function testIndentedHeadingMarkerAfterHeading(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    public function testLazyHeadingContinuationWarningKeepsItsColumn(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("# H\n   [^m]\n");

        $warning = $converter->getWarnings()[0];
        $this->assertSame([2, 4], [$warning->getLine(), $warning->getColumn()]);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function sourceLineWarningProvider(): array
    {
        return [
            'tab-indented bare marker' => ["# H\n\t#\n   [^m]\n", 3, 4],
            'space-indented bare marker' => ["# H\n #\n   [^m]\n", 3, 4],
            'after a bare marker and a paragraph' => ["x\n\n# H\n#\n  [^m]\n", 5, 3],
            'later definition term' => [": a\n\n  x\n: b [^m]\n", 4, 5],
            'later tab-indented definition term' => ["\t: a\n\n\t  x\n\t: b [^m]\n", 4, 6],
            'tab-indented caption' => ["| a |\n\n\t^ cap [^m]\n", 3, 8],
            'space-indented caption' => ["| a |\n\n ^ cap [^m]\n", 3, 8],
        ];
    }

    #[DataProvider('sourceLineWarningProvider')]
    public function testWarningKeepsItsSourceLine(string $djot, int $line, int $column): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($djot);

        $warning = $converter->getWarnings()[0];
        $this->assertSame([$line, $column], [$warning->getLine(), $warning->getColumn()]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lazyLineAfterIndentedQuoteProvider(): array
    {
        return [
            'tab-indented comment fence' => [
                " > hi\n\t%%%\ntail\n",
                "<blockquote>\n<p>hi\n%%%\ntail</p>\n</blockquote>\n",
            ],
            'space-indented comment fence' => [
                " > hi\n %%%\ntail\n",
                "<blockquote>\n<p>hi\n%%%\ntail</p>\n</blockquote>\n",
            ],
            'tab before the quote marker' => [
                "\t> q\n\t> r\n",
                "<blockquote>\n<p>q\nr</p>\n</blockquote>\n",
            ],
        ];
    }

    /**
     * A lazy line after an indented quote keeps its own indentation, so it does not open a block.
     */
    #[DataProvider('lazyLineAfterIndentedQuoteProvider')]
    public function testLazyLineAfterIndentedQuote(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function indentedRunProvider(): array
    {
        return [
            'tables cycling through five widths' => ["| a |\n\n"],
            'reference definitions' => ["[r]: /u\n"],
        ];
    }

    /**
     * A run of indented blocks costs time in proportion to its length.
     */
    #[DataProvider('indentedRunProvider')]
    public function testIndentedBlocksScaleLinearly(string $block): void
    {
        $seconds = static function (int $tables) use ($block): float {
            $djot = '';
            for ($k = 0; $k < $tables; $k++) {
                $djot .= str_repeat(' ', 1 + $k % 5) . $block;
            }
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                $start = hrtime(true);
                (new DjotConverter())->convert($djot);
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };
        $seconds(200);

        // Four times the tables: about four times the time when linear, sixteen when quadratic.
        $this->assertLessThan(9 * $seconds(1000), $seconds(4000));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function indentedDefinitionAndFootnoteProvider(): array
    {
        return [
            'tables cycling through widths' => [
                " | a |\n\n  | b |\n\n | c |\n",
                "<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n<table>\n<tr>\n<td>b</td>\n</tr>\n</table>\n<table>\n<tr>\n<td>c</td>\n</tr>\n</table>\n",
            ],
            'outdented definition sibling after a blank line' => [
                "  : a\n\n    body\n\n : b\n\n x\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<p>body</p>\n</dd>\n<dt>b</dt>\n<dd>\n</dd>\n</dl>\n<p>x</p>\n",
            ],
            'blank line inside an indented definition fence' => [
                "  : term\n\n    ~~~\n    x\n    \n    y\n    ~~~\n",
                "<dl>\n<dt>term</dt>\n<dd>\n<pre><code>x\n\ny\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'indented definition with a sibling and an outdented paragraph' => [
                "  : a\n\n    x\n\n  : b\n\np\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<p>x</p>\n</dd>\n<dt>b</dt>\n<dd>\n</dd>\n</dl>\n<p>p</p>\n",
            ],
        ];
    }

    #[DataProvider('indentedDefinitionAndFootnoteProvider')]
    public function testIndentedBlocksAfterOneAnother(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * Indented lines that open none of the shifted blocks take no shifted copy of the lines.
     */
    public function testIndentedReferenceDefinitionsTakeNoCopyPerWidth(): void
    {
        $indented = '';
        $flat = '';
        for ($width = 1; $width <= 400; $width++) {
            $indented .= str_repeat("\t", $width) . "[r$width]: /u\n";
            $flat .= "[r$width]: /u\n";
        }
        $converter = new DjotConverter();
        $converter->convert("[w]: /u\n");

        $peak = static function (string $djot) use ($converter): int {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $converter->convert($djot);

            return memory_get_peak_usage() - $before;
        };
        $flatPeak = $peak($flat);

        $this->assertLessThan(5 * max($flatPeak, 1 << 16), $peak($indented));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tabIndentedOpenerProvider(): array
    {
        return [
            'definition list then table' => ["\t: a\n\t| a |\n"],
            'table then definition list' => ["\t| a |\n\t: a\n"],
            'attribute line then table' => ["\t{.c}\n\t| a |\n"],
            'caption then table' => ["\t^ cap\n\t| a |\n"],
            'div fences' => ["\t::: foo\n\t:::\n"],
            'definition list then div' => ["\t: a\n\t::: foo\n\t:::\n"],
        ];
    }

    /**
     * A tab-indented opener copies only the lines its block can take, so a run of them stays linear.
     */
    #[DataProvider('tabIndentedOpenerProvider')]
    public function testTabIndentedOpenersScaleLinearly(string $block): void
    {
        $seconds = static function (int $blocks) use ($block): float {
            $djot = str_repeat($block, $blocks);
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                $start = hrtime(true);
                (new DjotConverter())->convert($djot);
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };
        $seconds(200);

        $this->assertLessThan(9 * $seconds(500), $seconds(2000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tabWidthBlockProvider(): array
    {
        return [
            'tables' => ["| a |\n\n"],
            'definition lists' => [": a\n\n"],
            'attribute lines' => ["{.c}\npara\n\n"],
        ];
    }

    /**
     * Blocks at many distinct tab widths take no copy of the document per width.
     */
    #[DataProvider('tabWidthBlockProvider')]
    public function testTabIndentedBlocksTakeNoCopyPerWidth(string $block): void
    {
        // Widths fall, so no block nests in the one before it; paragraphs at the same widths are the baseline.
        $indented = '';
        $paragraphs = '';
        for ($width = 400; $width >= 1; $width--) {
            $indented .= str_repeat("\t", $width) . $block;
            $paragraphs .= str_repeat("\t", $width) . "x\n\n";
        }
        $converter = new DjotConverter();
        $converter->convert($block);

        $peak = static function (string $djot) use ($converter): int {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $converter->convert($djot);

            return memory_get_peak_usage() - $before;
        };
        $paragraphPeak = $peak($paragraphs);

        $this->assertLessThan(3 * max($paragraphPeak, 1 << 16), $peak($indented));
    }
}
