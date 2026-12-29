<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Closure;
use Djot\DjotConverter;
use Djot\Extension\LineBlockDivExtension;
use Djot\Node\Document;
use Djot\Node\Inline\Image;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a list item or definition body ends: a line it does not hold continues it only as
 * lazy paragraph text (matches djot.js).
 */
class LazyLineContainerEndTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testContainerEnd(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'thematic break ends a nested list item and its lazy line' => [
                "- x\n\n  - a\n  ---\noutside\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'lazy line continues the nested item paragraph' => [
                "- x\n\n  - a\nlazy\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\nlazy\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'closed fence in an item leaves no lazy paragraph' => [
                "- x\n\n  ~~~\n  a\n  ~~~\noutside\n",
                "<ul>\n<li>\n<p>x</p>\n<pre><code>a\n</code></pre>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'lazy line continues a quote in an item' => [
                "- x\n\n  > a\nlazy\n",
                "<ul>\n<li>\n<p>x</p>\n<blockquote>\n<p>a\nlazy</p>\n</blockquote>\n</li>\n</ul>\n",
            ],
            'definition: thematic break after a nested list' => [
                ": t\n\n  - a\n  ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: star break after a nested list' => [
                ": t\n\n  - a\n  -*-\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: backtick fence after a nested list' => [
                ": t\n\n  - a\n  ```\n  x\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code>x\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: tilde fence with info after a nested list' => [
                ": t\n\n  - a\n  ~~~ json\n  {\"a\":1}\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: lazy line continues a nested list item' => [
                ": t\n\n  - a\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: lazy cut before a continuation description' => [
                ": t\n\n  - a\n  ---\noutside\n: +\n\n  x\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside\n: +</p>\n<p>x</p>\n",
            ],
            'lazy line continues a heading in an item' => [
                "- x\n\n  # h\nlazy\n",
                "<ul>\n<li>\n<p>x</p>\n<h1 id=\"h-lazy\">h\nlazy</h1>\n</li>\n</ul>\n",
            ],
            'definition: inline markup after a list marker is no nested list' => [
                ": t\n\n  - *bold*\n  ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<strong>bold</strong>\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'later attribute line leaves an earlier lazy run decided' => [
                "- x\n\n  paragraph\none\ntwo\nthree\nfour\n\n  - item\n  ---\noutside\n\n  {#x}\n  p\ntail\n",
                "<ul>\n<li>\n<p>x</p>\n<p>paragraph\none\ntwo\nthree\nfour</p>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n<p id=\"x\">p\ntail</p>\n",
            ],
            'definition: fence in a closed list item leaves the next item open' => [
                ": t\n\n  - first\n\n    ~~~\n    body\n  - next\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: fence after a heading in a closed list item' => [
                ": t\n\n  # h\n  - first\n\n    ~~~\n    body\n  - next\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"h\">h</h1>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: fence line in a reference URL' => [
                ": t\n\n  [r]: url\n    ~~~\n  [r][]\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p><a href=\"url~~~\">r</a>\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'item body before nested lines keeps its definition' => [
                "- : t\n\n    - a\n    ~~~\n  # h\nlazy\n",
                "<ul>\n<li>\n<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code></code></pre>\n</dd>\n</dl>\n<h1 id=\"h-lazy\">h\nlazy</h1>\n</li>\n</ul>\n",
            ],
            'item fence then sibling then lazy line' => [
                "- a\n  - ~~~\n    body\n  - b\nlazy\n",
                "<ul>\n<li>\na\n- ~~~\nbody\n- b\nlazy\n</li>\n</ul>\n",
            ],
            'quoted list item then a break then a lazy line' => [
                "  > - a\n\n     text\n  ---\nlazy\n",
                "<blockquote>\n<ul>\n<li>\na\n</li>\n</ul>\n</blockquote>\n<p>text\n—\nlazy</p>\n",
            ],
            'empty term in an item does not take the lazy line' => [
                "- x\n\n :\nafter\n",
                "<ul>\n<li>\nx\n<dl>\n<dt></dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>after</p>\n",
            ],
            'comment in an empty term does not take the lazy line' => [
                "- x\n\n  :\n    {% hi %}\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt></dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'comment on the term marker line does not take the lazy line' => [
                "- x\n\n  : {% hi %}\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt></dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'braced inline markup in an empty term takes the lazy line' => [
                "- x\n\n  :\n    {*hello*}\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt><strong>hello</strong>\nlazy</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n",
            ],
            'fence in an empty term does not take the lazy line' => [
                "- x\n\n  :\n    ~~~\n    code\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>~~~\ncode</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'text after a closed fence in an empty term takes the lazy line' => [
                "- x\n\n  :\n    ~~~\n    code\n    ~~~\n    text\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>~~~\ncode\n~~~\ntext\nlazy</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n",
            ],
            'div opener in an empty term does not take the lazy line' => [
                "- x\n\n  :\n    ::: note\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>::: note</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'empty quote marker in an empty term does not take the lazy line' => [
                "- x\n\n  :\n    >\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>&gt;</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'empty list marker in an empty term does not take the lazy line' => [
                "- x\n\n  :\n    -\nlazy\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>-</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n<p>lazy</p>\n",
            ],
            'definition: caption on a quote stays in the body' => [
                ": t\n\n  > quote\n^ attribution\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<figure>\n<blockquote>\n<p>quote</p>\n</blockquote>\n<figcaption>attribution</figcaption>\n</figure>\n</dd>\n</dl>\n",
            ],
            'definition: caption on an image stays in the body' => [
                ": t\n\n  ![p](a)\n^ caption\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<figure>\n<img alt=\"p\" src=\"a\"><figcaption>caption</figcaption>\n</figure>\n</dd>\n</dl>\n",
            ],
            'definition: caption on an image does not open a paragraph for a lazy line' => [
                ": t\n\n  - ~~~\n  ![p](a)\n  ^ caption\n  | a |\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<figure>\n<img alt=\"p\" src=\"a\"><figcaption>caption</figcaption>\n</figure>\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: caption on an image after a comment stays in the body' => [
                ": t\n\n  {% hi %}![p](a)\n^ caption\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<figure>\n<img alt=\"p\" src=\"a\"><figcaption>caption</figcaption>\n</figure>\n</dd>\n</dl>\n",
            ],
            'definition: caption line inside a lazy run ends the body' => [
                ": t\n\n  - ~~~\n  - next\nlazy\n^ cap\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\nnext\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n<p>^ cap</p>\n",
            ],
            'definition: caption across an attribute line leaves the body attributes' => [
                ": t\n\n  | a |\n  {#d}\n^ caption\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n<p>^ caption</p>\n",
            ],
            'definition: caption that attaches to nothing holds no lazy line' => [
                ": t\n\n  - ~~~\n  ^ first\n^ second\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<p>^ first</p>\n</dd>\n</dl>\n<p>^ second</p>\n",
            ],
            'lazy line after a term that starts with a reference definition' => [
                "- x\n\n  : [r]: url\n    first\ntail\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>[r]: url\nfirst\ntail</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ul>\n",
            ],
            'definition: lazy line continues a caption after an attribute line' => [
                ": t\n\n  | a |\n  {#d}\n  ^ caption\nmore\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<table>\n<caption>caption\nmore</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n",
            ],
            'definition: lazy caption after a reference definition ends the body' => [
                ": t\n\n  | a |\n  ^ first\n\n  [r]: url\n^ second\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<table>\n<caption>first</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n<p>^ second</p>\n",
            ],
            'definition: unfinished attribute opener holds no lazy line' => [
                ": t\n\n  - ~~~\n  {#a\ntext\n  }\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<p>{#a</p>\n</dd>\n</dl>\n<p>text\n}</p>\n",
            ],
            'definition: quote-like prose after a mixed-indent fence leaves the body' => [
                ": t\n\n  - x\n ~~~\n>5 text\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nx\n</li>\n</ul>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>&gt;5 text</p>\n",
            ],
            'quote-like prose after a comment-only term starts a paragraph' => [
                ": {% hi %}\n>5 text\n",
                "<dl>\n<dt></dt>\n<dd>\n</dd>\n</dl>\n<p>&gt;5 text</p>\n",
            ],
            'definition: break interrupts a lazy run' => [
                ": t\n\n  - first\n\n    ~~~\n  - next\nlazy\n-*-\nend\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>first</p>\n<pre><code></code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n<hr>\n<p>end</p>\n",
            ],
            'definition: break interrupts the body paragraph' => [
                ": t\n\n  x\n-*-\nend\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n</dd>\n</dl>\n<hr>\n<p>end</p>\n",
            ],
            'definition: continuation description indent is its own' => [
                ": t\n\n text\n: +\n\n  - a\n  ~~~\n  code\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>text</p>\n</dd>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code>code\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
        ];
    }

    public function testCustomBlockPatternKeepsTrackerAnswer(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new LineBlockDivExtension());

        $this->assertSame(
            "<ul>\n<li>\n<p>x</p>\n<div class=\"line-block\">\n<p>verse</p>\n<p>- item<br>\n—<br>\nlazy</p>\n</div>\n</li>\n</ul>\n",
            $converter->convert("- x\n\n  ::: |\n  verse\n\n  - item\n  ---\nlazy\n  :::\n"),
        );
    }

    /**
     * Containers past the probe budget, where the lazy-line tracker decides as without probes.
     *
     * @return array<string, array{string}>
     */
    public static function pastProbeLimitProvider(): array
    {
        $rows = '';
        for ($width = 3; $width < 65; $width++) {
            $rows .= str_repeat(' ', $width) . "| a |\n" . str_repeat(' ', $width) . "---\n";
        }

        return [
            'nested list padding in a definition' => [": t\n\n  - next\n>5 text\n  ---\n  1." . str_repeat(' ', 130) . "# h\n" . str_repeat("  c\n", 600) . "\n   ---\n"],
            'over-indented first nested line' => [": t\n\n  - next\n>5 text\n" . str_repeat(' ', 66) . "| a |\n" . $rows . '    ' . str_repeat('w', 33000) . "\n"],
            'continuation descriptions' => [": t\n\n  - next\n>5 text\n  ---\n" . $rows . "\n: +\n\n  x\n    " . str_repeat('w', 33000) . "\n"],
            'several terms' => [": a\n: b\n\n  - next\n>5 text\n" . str_repeat("  c\n", 600)],
            'tab-indented lines in an item' => ["- x\n\n" . str_repeat("\tc\n", 600) . "\n  - a\n  ---\noutside\n"],
            'large item body after a kept lazy line' => ["- x\n\n  : t\n\n    > quote\n    ^ first\n    x }\n    x }\n    }\n    {% c %}\nmore\n" . str_repeat("  c\n", 600)],
            'bytes past the limit' => ["- x\n\n  " . str_repeat('w', 33000) . "\n\n  - a\n  ---\noutside\n"],
        ];
    }

    /**
     * A container's lazy lines end where its own lines say, whatever follows it.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function followingLinesProvider(): array
    {
        return [
            'definition before a large one' => [
                ": - a\n  ---\noutside\n",
                ": other\n\n" . str_repeat("  x\n", 130),
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside\n: other</p>\n",
            ],
            'item before a sibling' => [
                "- x\n\n" . str_repeat("  c\n", 122) . "\n  - a\n  ---\noutside\n",
                "- b\n",
                "<hr>\n</li>\n</ul>\n<p>outside\n- b</p>\n",
            ],
        ];
    }

    /**
     * Probe budgets start over with each document, so a reused converter keeps its answer.
     */
    public function testReusedConverterKeepsProbeAnswer(): void
    {
        $converter = new DjotConverter();
        $djot = ": t\n\n  - item\n  ---\noutside\n";
        $expected = "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n";
        for ($run = 0; $run < 200; $run++) {
            $this->assertSame($expected, $converter->convert($djot), "conversion $run");
        }
    }

    /**
     * Best of three process CPU times per run, each sampled over at least 20 ms.
     *
     * @param \Closure(): mixed $run
     */
    private static function cpuSeconds(Closure $run): float
    {
        $cpu = static function (): float {
            $usage = getrusage();

            return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6;
        };
        $best = INF;
        for ($sample = 0; $sample < 3; $sample++) {
            $runs = 0;
            $start = $cpu();
            do {
                $run();
                $runs++;
                $spent = $cpu() - $start;
            } while ($spent < 0.02);
            $best = min($best, $spent / $runs);
        }

        return $best;
    }

    /**
     * A lazy run the tracker cuts and no probe can take back is not buffered: it costs about
     * what the same lines cost after a blank line.
     *
     * @return array<string, array{string}>
     */
    public static function unprobedRunProvider(): array
    {
        return [
            'list item' => ["- x\n\n  ---\n"],
            'definition' => [": t\n\n  ---\n"],
        ];
    }

    #[DataProvider('unprobedRunProvider')]
    public function testUnprobedLazyRunIsNotBuffered(string $container): void
    {
        $memory = function (string $input): int {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter())->convert($input);

            return memory_get_peak_usage() - $before;
        };
        $run = '`' . str_repeat("a\n", 100000) . "`\n";
        $memory($container . $run);
        $separate = $memory($container . "\n" . $run);
        $lazy = $memory($container . $run);

        $this->assertLessThan(1.5, $lazy / $separate, "after a blank line: {$separate} bytes, lazy: {$lazy}");
    }

    #[DataProvider('followingLinesProvider')]
    public function testLazyLineEndIgnoresFollowingLines(string $container, string $following, string $expected): void
    {
        $this->assertStringContainsString($expected, (new DjotConverter())->convert($container . $following));
    }

    #[DataProvider('pastProbeLimitProvider')]
    public function testContainerPastProbeLimitKeepsTrackerAnswer(string $djot): void
    {
        // A subclass skips the probe, so the tracker alone decides.
        $tracker = new class extends BlockParser {
        };

        $this->assertSame((new DjotConverter(parser: $tracker))->convert($djot), (new DjotConverter())->convert($djot));
    }

    /**
     * A padded probe view past the budget is never built, so the parse stays a few MB.
     */
    public function testContainerAtProbeLimitStaysSmall(): void
    {
        $djot = ": t\n\n  - next\n>5 text\n  1." . str_repeat(' ', 7700) . "# h\n" . str_repeat("c\n", 120) . "\n   ---\nlate\n";
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $html = (new DjotConverter())->convert($djot);
        $peak = memory_get_peak_usage() - $before;

        $this->assertStringContainsString('late', $html);
        $this->assertLessThan(6_000_000, $peak, "peak {$peak} bytes");
    }

    /**
     * An open fence under an empty term must not make each later line re-parse the term.
     */
    public function testTermWithOpenFenceParsesInLinearTime(): void
    {
        $time = function (int $lines): float {
            $djot = "- a\n\n  :\n    ~~~\n" . str_repeat("  x\n", $lines) . "tail\n";

            return self::cpuSeconds(static fn () => (new DjotConverter())->convert($djot));
        };
        $small = $time(2000);
        $medium = $time(8000);
        $large = $time(32000);

        // Linear work grows about 4x per step, quadratic work 16x.
        $this->assertLessThan(8, $medium / $small, "2k: {$small}s, 8k: {$medium}s");
        $this->assertLessThan(8, $large / $medium, "8k: {$medium}s, 32k: {$large}s");
    }

    /**
     * The probe's image check keeps the inline parser's linear attribute scans.
     */
    public function testImageParagraphWithOpenAttributesParsesInLinearTime(): void
    {
        $time = function (int $fragments): float {
            $djot = ": t\n\n  ![p](a) " . str_repeat('[x]{a ', $fragments) . str_repeat('}', $fragments) . "\nlazy\n";

            return self::cpuSeconds(static fn () => (new DjotConverter())->convert($djot));
        };
        $small = $time(1024);
        $large = $time(4096);

        // Linear work grows about 4x, quadratic work 16x.
        $this->assertLessThan(8, $large / $small, "1k: {$small}s, 4k: {$large}s");
    }

    /**
     * A wide ordered marker must not make the probe pad every lazy line to its content column.
     */
    public function testWideListMarkerProbeUsesLinearMemory(): void
    {
        $memory = function (int $lines): int {
            $djot = '1.' . str_repeat(' ', $lines) . "x\n\n  ---\n" . str_repeat("y\n", $lines);
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter())->convert($djot);

            return memory_get_peak_usage() - $before;
        };
        $memory(100);
        $small = $memory(1000);
        $large = $memory(4000);

        // Linear memory grows about 4x, quadratic memory 16x.
        $this->assertLessThan(8, $large / $small, "1k: {$small} bytes, 4k: {$large} bytes");
    }

    /**
     * Probing an empty term over many indent widths must not copy the input once per width.
     */
    public function testEmptyTermProbeOverManyIndentWidthsUsesBoundedMemory(): void
    {
        $memory = function (int $rows, bool $lazy): int {
            $djot = "- x\n\n  :\n";
            for ($row = 0; $row < $rows; $row++) {
                $indent = str_repeat(' ', 4 + $row);
                $djot .= $indent . "| a |\n" . $indent . "---\n";
            }
            $djot .= '    ' . str_repeat('w', $rows * 400) . "\n" . ($lazy ? "lazy\n" : '');
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter())->convert($djot);

            return memory_get_peak_usage() - $before;
        };
        $memory(10, true);
        foreach ([100, 200, 400] as $rows) {
            $without = $memory($rows, false);
            $with = $memory($rows, true);
            $this->assertLessThan(2, $with / $without, "$rows rows: {$without} bytes without the lazy line, {$with} with it");
        }
    }

    /**
     * Lines a probe keeps in an item whose marker puts its content far right are padded to that
     * column; past the byte budget the item ends where the tracker ends it.
     */
    public function testWideMarkerItemKeptByProbeUsesBoundedMemory(): void
    {
        $memory = function (int $lines, BlockParser $parser): int {
            $djot = '1.' . str_repeat(' ', $lines) . "x\n\n  [r]: url\n    - z\noutside\n  foo\n" . str_repeat("y\n", $lines);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter(parser: $parser))->convert($djot);

            return memory_get_peak_usage() - $before;
        };
        // A subclass skips the probe, so the tracker alone decides.
        $trackerOnly = fn (): BlockParser => new class extends BlockParser {
        };
        $memory(10, new BlockParser());
        foreach ([1000, 2000, 4000] as $lines) {
            $tracker = $memory($lines, $trackerOnly());
            $probed = $memory($lines, new BlockParser());
            $this->assertLessThan(2, $probed / $tracker, "$lines lines: {$tracker} bytes with the tracker only, {$probed} with the probe");
        }
    }

    /**
     * Unattached captions make each probe rescan the lines after them; the document's speculative
     * work budget keeps the probes within a constant factor of the tracker alone.
     */
    public function testUnattachedCaptionsKeepProbeWorkBounded(): void
    {
        $djot = ": t\n\n  paragraph\none\ntwo\nthree\nfour\n\n  ---\n" . str_repeat("  ^ cap\nmore\n", 400);
        $cpu = function (BlockParser $parser) use ($djot): float {
            $best = INF;
            for ($run = 0; $run < 2; $run++) {
                $before = getrusage();
                (new DjotConverter(parser: $parser))->convert($djot);
                $after = getrusage();
                $best = min($best, $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'] + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6);
            }

            return $best;
        };
        // A subclass skips the probe, so the tracker alone decides.
        $tracker = $cpu(new class extends BlockParser {
        });
        $probed = $cpu(new BlockParser());

        $this->assertLessThan(1.6, $probed / $tracker, "tracker only: {$tracker}s, with probes: {$probed}s");
    }

    /**
     * @return array<string, array{\Closure(int): string, int, int}>
     */
    public static function probeMemoryProvider(): array
    {
        return [
            // A line kept past the tracker's cut lowers the body's least indent, so every
            // heading line is padded to the wide marker's column again.
            'item body padded again' => [
                fn (int $n): string => '1.' . str_repeat(' ', $n) . "# h\n" . str_repeat("c\n", $n) . "\n"
                    . str_repeat(' ', $n + 3) . "[r]: url\n" . str_repeat(' ', $n + 5) . "- z\noutside\n  final\n",
                1000,
                4000,
            ],
            // Few heading lines under a very wide marker: the final padding dwarfs the lines.
            'item body padded again under a very wide marker' => [
                fn (int $n): string => '1.' . str_repeat(' ', 75 * $n) . "# h\n" . str_repeat("c\n", $n) . "\n"
                    . str_repeat(' ', 75 * $n + 3) . "[r]: url\n" . str_repeat(' ', 75 * $n + 5) . "- z\noutside\n  final\n",
                100,
                200,
            ],
            // `:x` is no definition marker, so the definition runs on into the padded item.
            'text that looks like a definition marker' => [
                fn (int $n): string => ": t\n\n  paragraph\n:x\n\n  1." . str_repeat(' ', $n) . "x\n\n   ---\n" . str_repeat("c\n", $n) . "lazy\n",
                2000,
                4000,
            ],
            // The attribute line belongs to the term, so the definition runs on into the padded item.
            'term attribute before a padded item' => [
                fn (int $n): string => ": t\n{#t}\n\n  1." . str_repeat(' ', $n) . "x\n\n     ---\n" . str_repeat("c\n", $n),
                2000,
                4000,
            ],
            // Each table row width copies a probe view made mostly of blank lines.
            'blank lines copied per indent width' => [
                function (int $n): string {
                    $rows = '';
                    for ($width = 3; $width < 43; $width++) {
                        $rows .= str_repeat(' ', $width) . "| a |\n" . str_repeat(' ', $width) . "---\n";
                    }

                    return "- x\n\n  ~~~\n" . str_repeat("\n", $n) . "  ~~~\n  para\nlazy\n\n  ~~~\nrejected\n  ~~~\n" . $rows . "late\n";
                },
                16000,
                64000,
            ],
            // A probe of the definition parses the nested item, padding every heading line to the
            // wide marker's column once the less indented break lowers the item's least indent.
            'nested item padded inside a probe' => [
                fn (int $n): string => ": t\n\n" . str_repeat("  p\n", $n + 10) . "lazy\n\n  ~~~\nrej\n  ~~~\n\n  1." . str_repeat(' ', $n)
                    . "# h\n" . str_repeat("c\n", $n) . "\n   ---\nlate\n",
                2000,
                4000,
            ],
            // An accepted lazy line keeps table rows at many widths in the definition, and each
            // width copies the long line below them.
            'definition body copied per indent width' => [
                function (int $n): string {
                    $rows = '';
                    for ($width = 3; $width < $n + 3; $width++) {
                        $rows .= str_repeat(' ', $width) . "| a |\n" . str_repeat(' ', $width) . "---\n";
                    }

                    return ": t\n\n  - next\n>5 text\n  ---\n" . $rows . '    ' . str_repeat('w', 160000) . "\n";
                },
                100,
                400,
            ],
        ];
    }

    /**
     * @param \Closure(int): string $djot
     * @param int $small
     * @param int $large
     */
    #[DataProvider('probeMemoryProvider')]
    public function testProbeMemoryStaysWithinTrackerMemory(Closure $djot, int $small, int $large): void
    {
        $memory = function (string $input, BlockParser $parser): int {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter(parser: $parser))->convert($input);

            return memory_get_peak_usage() - $before;
        };
        $memory($djot(10), new BlockParser());
        foreach ([$small, $large] as $size) {
            // A subclass skips the probe, so the tracker alone decides.
            $tracker = $memory($djot($size), new class extends BlockParser {
            });
            $probed = $memory($djot($size), new BlockParser());
            $this->assertLessThan(2, $probed / $tracker, "size $size: {$tracker} bytes with the tracker only, {$probed} with the probe");
        }
    }

    /**
     * Each nested probe of distinct quotes must not copy every continuation line recorded so far.
     */
    public function testManyQuotesInDefinitionStayWithinTrackerTime(): void
    {
        $djot = ": t\n\n";
        for ($quote = 0; $quote < 16000; $quote++) {
            $djot .= ($quote > 0 ? "\n" : '') . "  > q$quote\n  > r$quote\n";
        }
        // The lazy line continues the last quote's paragraph.
        $djot .= "lazy\n";
        $cpu = function (BlockParser $parser) use ($djot): float {
            $best = INF;
            for ($run = 0; $run < 2; $run++) {
                $before = getrusage();
                (new DjotConverter(parser: $parser))->convert($djot);
                $after = getrusage();
                $best = min($best, $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'] + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6);
            }

            return $best;
        };
        // A subclass skips the probe, so the tracker alone decides.
        $tracker = $cpu(new class extends BlockParser {
        });
        $probed = $cpu(new BlockParser());

        $this->assertLessThan(2.5, $probed / $tracker, "tracker only: {$tracker}s, with probes: {$probed}s");
    }

    public function testParserSubclassKeepsTrackerAnswer(): void
    {
        // The probe parses with a plain BlockParser, which would not run a subclass's overrides.
        $parser = new class extends BlockParser {
            protected function tryParseTable(Node $parent, array $lines, int $start): ?int
            {
                return null;
            }
        };

        $this->assertSame(
            "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<p>| text |\nlazy</p>\n</dd>\n</dl>\n",
            (new DjotConverter(parser: $parser))->convert(": t\n\n  - item\n  | text |\nlazy\n"),
        );
    }

    public function testCustomInlinePatternKeepsTrackerAnswer(): void
    {
        $converter = new DjotConverter();
        $converter->getParser()->getInlineParser()->addInlinePattern('/@photo/', fn () => new Image('p.png', 'p'));

        $this->assertSame(
            "<dl>\n<dt>t</dt>\n<dd>\n<figure>\n<img alt=\"p\" src=\"p.png\"><figcaption>Caption</figcaption>\n</figure>\n</dd>\n</dl>\n",
            $converter->convert(": t\n\n  @photo\n^ Caption\n"),
        );
    }

    public function testBlockContentParseUsesCurrentOptions(): void
    {
        $lines = [': t', '', '  text', '  - a', '  ---', 'out'];
        $render = function (BlockParser $parser) use ($lines): string {
            $document = new Document();
            $parser->parseBlockContent($document, $lines);

            return (new HtmlRenderer())->render($document);
        };
        $reused = new BlockParser();
        $render($reused);
        $reused->setBlocksInterruptParagraphs(true);

        $this->assertSame($render((new BlockParser())->setBlocksInterruptParagraphs(true)), $render($reused));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function trackerDecidesProvider(): array
    {
        return [
            'nested items end at the break their lazy line follows' => [
                "- x\n\n  - y\n\n    - a\n    ---\n  out\nafter\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\ny\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\nout\nafter\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'definition: nested definition ends before an outer paragraph' => [
                ": t\n\n  : u\n\n    - a\n    ---\n  outside\nafter\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<dl>\n<dt>u</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n<p>outside\nafter</p>\n</dd>\n</dl>\n</dd>\n</dl>\n",
            ],
            'quote-like prose continues a nested definition paragraph' => [
                "- x\n\n  : t\n\n    definition\n>5 units\n- y\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>t</dt>\n<dd>\n<p>definition</p>\n</dd>\n</dl>\n&gt;5 units\n</li>\n<li>\ny\n</li>\n</ul>\n",
            ],
            'lazy line after a term in an item' => [
                "- x\n\n  :\n    {% hi %}\n    foo\n>x\n- y\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>\nfoo</dt>\n<dd>\n</dd>\n</dl>\n&gt;x\n</li>\n<li>\ny\n</li>\n</ul>\n",
            ],
            'lazy line padded to the column of a term in an item' => [
                "1. a\n\n  : term\nmore\n",
                "<ol>\n<li>\na\n<dl>\n<dt>term\nmore</dt>\n<dd>\n</dd>\n</dl>\n</li>\n</ol>\n",
            ],
            'fence left open by a marker-line sublist' => [
                "- x\n\n  - - ~~~\n    - b\nlazy\n- y\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\nlazy\n</li>\n<li>\ny\n</li>\n</ul>\n",
            ],
            'nested definition the tracker decides' => [
                "- x\n\n  : t\n\n    description\n   continued\n>5 text\n- y\n",
                "<ul>\n<li>\nx\n<dl>\n<dt>t</dt>\n<dd>\n<p>description\ncontinued</p>\n</dd>\n</dl>\n&gt;5 text\n</li>\n<li>\ny\n</li>\n</ul>\n",
            ],
            'long comment after the list' => [
                "- x\n\n  - item\n  ---\noutside\n%%%\n" . str_repeat("c\n", 130) . "%%%\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\nitem\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'lazy line after a nested item attribute' => [
                "- x\n\n  - a\n    {#id}\ntail\n- y\n",
                "<ul>\n<li>\nx\n<ul>\n<li id=\"id\">\na\n</li>\n</ul>\ntail\n</li>\n<li>\ny\n</li>\n</ul>\n",
            ],
        ];
    }

    /**
     * Lazy lines after a term or an item attribute line are left to the tracker, which keeps the next item.
     */
    #[DataProvider('trackerDecidesProvider')]
    public function testTrackerDecidesWhereProbeDoesNot(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * Quote lines under an empty term must not make the probe re-parse the term per line.
     */
    public function testEmptyTermWithQuotedCaptionsParsesInLinearTime(): void
    {
        $time = function (int $lines): float {
            $djot = "- x\n\n  :\n" . str_repeat("    > ^ cap ^\n", $lines) . "lazy\n";

            return self::cpuSeconds(static fn () => (new DjotConverter())->convert($djot));
        };
        $time(100);
        $small = $time(500);
        $large = $time(2000);

        // Linear work grows about 4x, quadratic work 16x.
        $this->assertLessThan(8, $large / $small, "500: {$small}s, 2000: {$large}s");
    }
}
