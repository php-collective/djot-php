<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\MarkdownBlockScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownBlockScannerTest extends TestCase
{
    /**
     * Kinds per line: T text, I indented code, O fence opener, C code, X closing fence.
     */
    #[DataProvider('kindProvider')]
    public function testKinds(string $markdown, string $kinds): void
    {
        $letters = [
            MarkdownBlockScanner::TEXT => 'T',
            MarkdownBlockScanner::INDENTED => 'I',
            MarkdownBlockScanner::OPEN => 'O',
            MarkdownBlockScanner::CODE => 'C',
            MarkdownBlockScanner::CLOSE => 'X',
        ];
        $scans = (new MarkdownBlockScanner())->scan(explode("\n", $markdown));

        $this->assertSame($kinds, implode('', array_map(fn (string $kind): string => $letters[$kind], $scans['kind'])));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function kindProvider(): array
    {
        return [
            'top-level fence' => ["```\ncode\n```\ntext", 'OCXT'],
            'closer indented three spaces' => ["~~~\ncode\n   ~~~\ntext", 'OCXT'],
            'closer indented four spaces is code' => ["~~~\n    ~~~\ntext\n~~~", 'OCCX'],
            'shorter closer is code' => ["````\n```\n````", 'OCX'],
            'closer with text is code' => ["```\n``` x\n```", 'OCX'],
            'other fence char is code' => ["~~~\n```\n~~~", 'OCX'],
            'backtick in a backtick info string' => ["```a`b\ntext", 'TT'],
            'unclosed fence runs to the end' => ["```\na\n\nb", 'OCCC'],
            'fence in a quote' => ["> ```\n> code\n> ```\ntext", 'OCXT'],
            'quote end closes the fence' => ["> ```\n> code\n\ntext", 'OCTT'],
            'lazy line cannot continue a fence' => ["> ```\n> code\ntext", 'OCT'],
            'fence in an item' => ["- a\n\n  ```\n  code\n\n  more\n  ```", 'TTOCCCX'],
            'item end closes the fence' => ["- a\n\n  ```\n  code\n- b", 'TTOCT'],
            'fence on the marker line' => ["- ```\n  code\n  ```", 'OCX'],
            'fence in a quote in an item' => ["- > ~~~\n  > code\n  > ~~~", 'OCX'],
            'fence indented in a quote' => [">   ~~~\n> code\n> ~~~", 'OCX'],
            'indented fence at top level' => ["  ~~~\ncode\n~~~", 'OCX'],
            'indented code' => [">     code\n>\n>     more\ntext", 'IIIT'],
            'top-level indented code passes through' => ["    code\n\n    more\ntext", 'TTTT'],
            'indented line continues a paragraph' => ["para\n    more", 'TT'],
            'indented tilde line after a paragraph' => ["Example\n    ~~~\n\ntext", 'TTTT'],
            'item content past four columns is code' => ['-      [x] a', 'I'],
            'indented code in an item' => ["- a\n\n      code", 'TTI'],
            'thematic break' => ["> - - -\n>     code", 'TI'],
            'heading ends the paragraph' => ["> # h\n>     code", 'TI'],
            'footnote definition' => ["[^1]: note\n\n    ```\n    code\n    ```", 'TTOCX'],
            'parenthesis item' => ["1) foo\n\n   ~~~\n   code\n   ~~~", 'TTOCX'],
            'tab after a marker' => ["-\t~~~\n    code\n    ~~~", 'OCX'],
            'CRLF' => ["```\r\ncode\r\n```\r\ntext", 'OCXT'],
        ];
    }

    #[DataProvider('taskGapProvider')]
    public function testTaskGap(string $line, string $expected): void
    {
        $scans = (new MarkdownBlockScanner())->scan(explode("\n", $line));

        $this->assertSame($expected, implode("\n", $scans['line']));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function taskGapProvider(): array
    {
        return [
            'one space' => ['- [x] a', '- [x] a'],
            'two spaces' => ['-  [x] a', '- [x] a'],
            'four spaces' => ['+    [X] a', '+ [X] a'],
            'five spaces' => ['-     [x] a', "- ```\n  [x] a\n  ```"],
            'tab' => ["-\t[ ] a", '- [ ] a'],
            'tab past four columns' => ["  * \t[x] a", "* ```\n  [x] a\n  ```"],
            'tab in a quote' => [">\t-  [x] a", '> - [x] a'],
            'box at the end' => ['-  [x]', '- [x]'],
            'CRLF' => ["-  [x]\r", "- [x]\r"],
            'ordered item' => ['1.  [x] a', '1.  [x] a'],
            'no box' => ['-  [-] a', '-  [-] a'],
            'link' => ['-  [x](u)', '-  [x](u)'],
            'nested markers' => ['1. -  [x] a', '1. - [x] a'],
            'quote and footnote' => ['> [^1]: -  [x] a', '> [^1]: - [x] a'],
        ];
    }

    public function testSeparatorBeforeAFenceThatInterruptsAParagraph(): void
    {
        $scans = (new MarkdownBlockScanner())->scan(['> q', '> ```', '> x', '> ```', '- a', '- ```']);

        $this->assertSame('>', $scans['separator'][1]);
        $this->assertArrayNotHasKey(5, $scans['separator']);
        $this->assertArrayHasKey(0, (new MarkdownBlockScanner())->scan(['```'])['top']);
        $this->assertArrayNotHasKey(1, $scans['top']);
    }

    public function testVeryLongFenceSwitchesCharacter(): void
    {
        $fence = str_repeat('`', 70000);
        $scans = (new MarkdownBlockScanner())->scan([$fence, '    ' . $fence, $fence]);

        $this->assertSame('~~~', $scans['line'][0]);
        $this->assertSame('    ' . $fence, $scans['line'][1]);
        $this->assertSame('~~~', $scans['line'][2]);
    }

    #[DataProvider('nestingProvider')]
    public function testNestedPrefixesScaleLinearly(string $opener, string $continuation, string $last, int $depth): void
    {
        $time = function (int $depth) use ($opener, $continuation, $last): float {
            $lines = [str_repeat($opener, $depth) . 'x', str_repeat($continuation, $depth) . $last];
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                (new MarkdownBlockScanner())->scan($lines);
                $best = min($best, hrtime(true) - $start);
            }

            return $best;
        };

        // Four times the depth: linear work takes about four times as long, quadratic sixteen.
        $this->assertLessThan(8, $time($depth * 4) / max(1, $time($depth)));
    }

    /**
     * @return array<string, array{string, string, string, int}>
     */
    public static function nestingProvider(): array
    {
        return [
            'quotes' => ['   > ', '   > ', '    code', 10000],
            'list items' => ['- ', '  ', 'b', 5000],
        ];
    }

    /**
     * Deep containers with many lines: time grows with the input and the output stays near its size.
     */
    #[DataProvider('deepInputProvider')]
    public function testDeepInputScalesLinearly(string $shape): void
    {
        $lines = function (int $n) use ($shape): array {
            return match ($shape) {
                'lazy backticks' => array_merge([str_repeat('>', $n) . ' a'], array_fill(0, $n, '`x')),
                default => array_merge([str_repeat('- ', $n) . 'a'], array_fill(0, $n, '')),
            };
        };
        $measure = function (int $n) use ($lines): array {
            $input = $lines($n);
            $best = INF;
            $size = 0;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                $scan = (new MarkdownBlockScanner())->scan($input);
                $best = min($best, hrtime(true) - $start);
                $size = strlen(implode("\n", $scan['line']));
            }

            return [$best, $size, strlen(implode("\n", $input))];
        };

        [$small] = $measure(500);
        $measure(1000);
        [$large, $size, $inputSize] = $measure(2000);
        // Four times the input: linear work takes about four times as long, quadratic sixteen.
        $this->assertLessThan(8, $large / max(1, $small));
        $this->assertLessThan(3 * $inputSize, $size);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deepInputProvider(): array
    {
        return [
            'lazy backticks' => ['lazy backticks'],
            'blank lines in deep lists' => ['blank lines'],
        ];
    }
}
