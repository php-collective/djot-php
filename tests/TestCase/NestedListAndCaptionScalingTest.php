<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Parser\BlockParser;
use Djot\Parser\Utility\IndentationHelper;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class NestedListAndCaptionScalingTest extends TestCase
{
    // The fixture's line copies need about 20 MB; a separate process keeps them out of the suite's peak.
    #[RunInSeparateProcess]
    public function testNestedListCostDoesNotGrowWithIndentWidth(): void
    {
        // Same depth, lines and bytes; only where the bytes sit differs, so linear work gives a ratio near 1.
        $document = static function (bool $wideIndent): string {
            $source = '';
            for ($i = 0; $i < 80; $i++) {
                $source .= $wideIndent
                    ? str_repeat(' ', $i * 128) . "- item $i\n\n"
                    : str_repeat(' ', $i * 4) . "- item $i " . str_repeat('x', $i * 124) . "\n\n";
            }

            return $source . "lazy\n";
        };
        $converter = new DjotConverter();
        $converter->convert($document(false));

        $text = $this->bestCpuTime(static fn () => $converter->convert($document(false)));
        $indent = $this->bestCpuTime(static fn () => $converter->convert($document(true)));

        // Every nesting level reads each line's indentation; that read must not loop per space.
        $this->assertLessThan(3.5, $indent / max($text, 0.0005));
    }

    #[RunInSeparateProcess]
    public function testStackedMarkersDoNotMultiplyTheCostOfTextLines(): void
    {
        // Same nesting and lines; the blank line only makes the text a body instead of marker-line content.
        $document = static fn (string $separator): string => str_repeat('- ', 80) . "a\n" . $separator
            . str_repeat(str_repeat('  ', 80) . "text\n", 300);
        $converter = new DjotConverter();
        $converter->convert($document("\n"));

        $body = $this->bestCpuTime(static fn () => $converter->convert($document("\n")));
        $text = $this->bestCpuTime(static fn () => $converter->convert($document('')));

        // Every nesting level reads each line once; it must not look at every open item for it.
        $this->assertLessThan(8, $text / max($body, 0.0005));
    }

    public function testNestedListOutputIsUnchanged(): void
    {
        $html = (new DjotConverter())->convert("- a\n\n  - b\n\n\t- c\n\n    - d\nlazy\n");
        $this->assertSame(
            "<ul>\n<li>\na\n<ul>\n<li>\n<p>b</p>\n</li>\n<li>\n<p>c</p>\n<ul>\n<li>\nd\nlazy\n</li>\n</ul>\n</li>\n</ul>\n</li>\n</ul>\n",
            $html,
        );
    }

    public function testUnattachedCaptionsDoNotRescanLaterLines(): void
    {
        $counts = [];
        foreach ([200, 800] as $n) {
            $parser = new class extends BlockParser {
                public int $calls = 0;

                protected function startsNewBlock(string $line, ?array $lines = null, int $index = -1): bool
                {
                    $this->calls++;

                    return parent::startsNewBlock($line, $lines, $index);
                }
            };
            $source = ": t\n\n  paragraph\none\ntwo\nthree\nfour\n\n  ---\n" . str_repeat("  ^ cap\nmore\n", $n);
            (new DjotConverter(parser: $parser))->convert($source);
            $counts[$n] = $parser->calls;
        }

        $this->assertLessThan(8 * $counts[200], $counts[800]);
    }

    public function testCaptionStillAttachesAfterContinuationLines(): void
    {
        $html = (new DjotConverter())->convert("> quote\n^ cap\nmore\n\n---\n^ loose\n");
        $this->assertStringContainsString("<figcaption>cap\nmore</figcaption>", $html);
        $this->assertStringContainsString('<p>^ loose</p>', $html);
    }

    public function testCaptionWrapsALoneImageInAFigure(): void
    {
        $html = (new DjotConverter())->convert("![a](b.png){.c}\n^ cap\n");
        $this->assertSame("<figure class=\"c\">\n<img alt=\"a\" src=\"b.png\"><figcaption>cap</figcaption>\n</figure>\n", $html);
    }

    public function testStripLeadingIndentEdgeAmounts(): void
    {
        $this->assertSame('  x', IndentationHelper::stripLeadingIndent('  x', 0));
        $this->assertSame(' x', IndentationHelper::stripLeadingIndent("\t x", 1));
        $this->assertSame(' x', IndentationHelper::stripLeadingIndent("\t x", 2, 2));
        $this->assertSame('x', IndentationHelper::stripLeadingIndent(' x', 4));
        $this->assertSame(2, IndentationHelper::getLeadingSpaces(" \tx"));
        $this->assertSame(3, IndentationHelper::getLeadingSpaces(" \tx", 2));
    }

    private function bestCpuTime(callable $run): float
    {
        $best = INF;
        for ($round = 0; $round < 3; $round++) {
            $before = getrusage();
            $run();
            $after = getrusage();
            $best = min(
                $best,
                $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']
                + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6,
            );
        }

        return $best;
    }
}
