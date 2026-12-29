<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan that pairs quotes ahead of emphasis stays linear.
 */
class SmartQuotePairScanTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function explicitCloseProvider(): array
    {
        // Expected output is djot.js's.
        return [
            'double quote opened inside an explicit double quote' => ['{"a "b"} c"', '<p>“a “b” c“</p>'],
            'double quote opened inside an explicit single quote' => ["{'a \"b'} c\"", '<p>‘a “b’ c“</p>'],
        ];
    }

    #[DataProvider('explicitCloseProvider')]
    public function testExplicitCloseDropsQuotesOpenedInsideIt(string $source, string $html): void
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
