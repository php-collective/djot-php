<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan that pairs quotes ahead of emphasis: what it skips, and that it stays linear.
 */
class SmartQuotePairScanTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function opaqueQuoteProvider(): array
    {
        // Expected output is djot.js's.
        return [
            'attribute payload' => [
                'foo{title="t"} _12"_ x',
                '<p><span title="t">foo</span> <em>12“</em> x</p>',
            ],
            'attribute payload before strong' => [
                'foo{#i title="t"} *12"* x',
                '<p><span id="i" title="t">foo</span> <strong>12“</strong> x</p>',
            ],
            'autolink' => [
                '<http://a.b/"x> _12"_ x',
                '<p><a href="http://a.b/&quot;x">http://a.b/"x</a> <em>12“</em> x</p>',
            ],
            'link destination' => [
                '[a](u"v) _12"_ x',
                '<p><a href="u&quot;v">a</a> <em>12“</em> x</p>',
            ],
            'reference label' => [
                "[a][b\"c] _12\"_ x\n\n[b\"c]: /u",
                '<p><a href="/u">a</a> <em>12“</em> x</p>',
            ],
            'quote opener inside link text' => [
                '{_"}[b "c](u)12{_""}_}',
                '<p>{_”<a href="u">b “c</a>12<em>“”</em></p>',
            ],
            'quote opener inside span text' => [
                '{_"}[b "c]{.k}12{_""}_}',
                '<p>{_”<span class="k">b “c</span>12<em>“”</em></p>',
            ],
            'braces the attribute parser rejects' => [
                'x{ foo title="t"} _12"_ x',
                '<p>x{ foo title=“t” _12”_ x</p>',
            ],
            'destination after a bracket nothing opened' => [
                'x](u"v) _a"_ b',
                '<p>x](u“v) _a”_ b</p>',
            ],
            'reference label after a bracket nothing opened' => [
                'x][b"c] _a"_ b',
                '<p>x][b“c] _a”_ b</p>',
            ],
        ];
    }

    #[DataProvider('opaqueQuoteProvider')]
    public function testQuotesInOpaqueSyntaxDoNotPairWithTextQuotes(string $source, string $html): void
    {
        self::assertSame($html, trim((new DjotConverter())->convert($source)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function quoteRunProvider(): array
    {
        return [
            'single quotes in links, then closers' => ["'a [b 'c](url) ", "x:' "],
            'double quotes in links, then closers' => ['"a [b "c](url) ', 'x:" '],
        ];
    }

    #[DataProvider('quoteRunProvider')]
    public function testOpenQuoteRunsThenClosersScaleLinearly(string $opener, string $closer): void
    {
        $time = static function (int $count, int $runs) use ($opener, $closer): float {
            $source = str_repeat($opener, $count) . str_repeat($closer, $count);
            $best = INF;
            for ($attempt = 0; $attempt < $runs; $attempt++) {
                gc_collect_cycles();
                $start = hrtime(true);
                (new DjotConverter())->convert($source);
                $best = min($best, hrtime(true) - $start);
            }

            return (float)$best;
        };
        $time(250, 1);
        $small = $time(1000, 3);
        $large = $time(8000, 3);

        // Eight times the input: linear work grows about 8x; reshaping the opener stack on every closer grows 40x and more.
        self::assertLessThan(20, $large / $small);
    }
}
