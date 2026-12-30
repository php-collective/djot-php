<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownBlockStructureTest extends TestCase
{
    #[DataProvider('blockProvider')]
    public function testRendersAsInMarkdown(string $markdown, string $html): void
    {
        $rendered = (new DjotConverter())->convert((new MarkdownToDjot())->convert($markdown));

        $this->assertSame($html, str_replace("\n", '', $rendered));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockProvider(): array
    {
        $table = '<table><tr><th>a</th><th>b</th></tr><tr><td>1</td><td>2</td></tr></table>';
        $code = '<pre><code>x</code></pre>';

        return [
            'sublist after a wrapped item' => ["- A\n  text\n  - B\n  - C", '<ul><li>Atext<ul><li>B</li><li>C</li></ul></li></ul>'],
            'hard break in an item' => ["- Hello  \n  world", '<ul><li>Hello<br>world</li></ul>'],
            'hard break before a lazy line in an item' => ["- a  \nb", '<ul><li>a<br>b</li></ul>'],
            'hard break before a lazy line in a quote' => ["> a  \nb", '<blockquote><p>a<br>b</p></blockquote>'],
            'no hard break in a code span' => ["- `a  \n  b`", '<ul><li><code>a  b</code></li></ul>'],
            'parenthesis list after prose' => ["Intro\n1) One\n2) Two", '<p>Intro</p><ol><li>One</li><li>Two</li></ol>'],
            'indented code in an item' => ["- Demo\n\n      [ref]: /url", '<ul><li><p>Demo</p><pre><code>[ref]: /url</code></pre></li></ul>'],
            'indented code in a quote' => ["> a\n>\n>     **code**", '<blockquote><p>a</p><pre><code>**code**</code></pre></blockquote>'],
            'indented code after a marker' => ['-     x', "<ul><li>$code</li></ul>"],
            'indented code in a footnote' => [
                "a[^n]\n\n[^n]: b\n\n        *x*",
                '<p>a<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p><section role="doc-endnotes"><hr><ol>'
                    . '<li id="fn1"><p>b</p><pre><code>*x*</code></pre><p><a href="#fnref1" role="doc-backlink">↩︎</a></p></li></ol></section>',
            ],
            'backticks in indented code' => ["- a\n\n      ```", '<ul><li><p>a</p><pre><code>```</code></pre></li></ul>'],
            'list in a fence in a quote in an item' => ["- > ~~~\n  > - *b*\n  > ~~~", '<ul><li><blockquote><pre><code>- *b*</code></pre></blockquote></li></ul>'],
            'quote goes on after the first line of an item' => ["- > a\n  > - b", '<ul><li><blockquote><p>a</p><ul><li>b</li></ul></blockquote></li></ul>'],
            'lazy line in a quote' => ["> a\nb\n> c", '<blockquote><p>abc</p></blockquote>'],
            'indented continuation is text' => ["a\n    # b", '<p>a# b</p>'],
            'parentheses in the address and a title' => ['[x](doc_(1) "Title")', '<p><a href="doc_(1)" title="Title">x</a></p>'],
            'address of a definition on the next line' => ["[go][x]\n\n[x]:\n  /url \"Title\"", '<p><a href="/url" title="Title">go</a></p>'],
            'label without an address' => ["[x]:\n***", '<p>[x]:</p><hr>'],
            'first definition is in a quote' => ["[go][x]\n\n> [x]: /a\n\n[x]: /b", '<p><a href="/a">go</a></p><blockquote></blockquote>'],
            'first definition is in an item, with a title' => ["[x]\n\n- [x]: /a \"t\"\n\n[x]: /b", '<p><a href="/a" title="t">x</a></p><ul><li></li></ul>'],
            'table without outer pipes' => ["a | b\n--|--\n1 | 2", $table],
            'table with spaces in the separator' => ["| a | b |\n| --- | --- |\n| 1 | 2 |", $table],
            'table right below text' => ["text\n| a | b |\n|---|---|\n| 1 | 2 |", "<p>text</p>$table"],
            'table in an item' => ["- text\n  a | b\n  --|--\n  1 | 2", "<ul><li><p>text</p>$table</li></ul>"],
            'pipe in a cell' => ["a \\| b | c\n--|--\n", '<table><tr><th>a | b</th><th>c</th></tr></table>'],
            'pipe in text is no table' => ["a | b\n1 | 2", '<p>a | b1 | 2</p>'],
            'cell counts that differ are no table' => ["a | b\n---|---|---", '<p>a | b—|—|—</p>'],
            'quote without a space' => [">quote\n>>q2", '<blockquote><p>quote</p><blockquote><p>q2</p></blockquote></blockquote>'],
            'underscore break' => ["a\n\n___\n\nb", '<p>a</p><hr><p>b</p>'],
            'break right below text' => ["a\n***\nb", '<p>a</p><hr><p>b</p>'],
            'info string with more words' => ["```js {1,2}\nx\n```", '<pre><code class="language-js">x</code></pre>'],
            'raw format in the info string' => ["- > ```=html\n  > <b>\n  > ```", '<ul><li><blockquote><pre><code class="language-html">&lt;b&gt;</code></pre></blockquote></li></ul>'],
            'closing number signs' => ["# T #\n\n## C# ##", '<section id="T"><h1>T</h1><section id="C"><h2>C#</h2></section></section>'],
            'number sign in the last word' => ['# C#', '<section id="C"><h1>C#</h1></section>'],
            'text after a heading in an item' => ["- # a\n\n  b\n- # c\nd", '<ul><li><h1 id="a">a</h1><p>b</p></li><li><h1 id="c">c</h1></li></ul><p>d</p>'],
        ];
    }

    public function testKeepsWindowsLineEnds(): void
    {
        $djot = (new MarkdownToDjot())->convert("- a  \r\n  b\r\n\r\n      c\r\n      d\r\n");

        $this->assertSame("- a\\\r\n  b\r\n\r\n  ```\r\n  c\r\n  d\r\n  ```\r\n", $djot);
    }

    #[DataProvider('longProvider')]
    public function testLongInputStaysFast(string $line): void
    {
        $seconds = static function (int $length) use ($line): float {
            $markdown = str_repeat($line, intdiv($length, strlen($line)));
            $start = hrtime(true);
            (new MarkdownToDjot())->convert($markdown);

            return (hrtime(true) - $start) / 1e9;
        };

        // Eight times the input: linear work takes about eight times as long, quadratic 64.
        $this->assertLessThan(32, $seconds(80000) / max(0.005, $seconds(10000)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function longProvider(): array
    {
        return [
            'quote markers' => ['> '],
            'list markers' => ['- '],
            'pipes' => ['a|b'],
            'labels' => ["[x]:\n"],
            'code in items' => ["- a\n\n      b\n"],
            'open addresses' => ['[x](a('],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function codeBeforeHeadingProvider(): array
    {
        $code = '<pre><code>code' . "\n" . '</code></pre>';

        return [
            'thematic break after code in a quote' => [">     code\n> ---", "<blockquote>\n$code\n<hr>\n</blockquote>\n"],
            'heading after code in a quote' => [">     code\n> Title\n> ===", "<blockquote>\n$code\n<h1 id=\"Title\">Title</h1>\n</blockquote>\n"],
            'heading after code in an item' => ["-     code\n  Title\n  ---", "<ul>\n<li>\n$code\n<h2 id=\"Title\">Title</h2>\n</li>\n</ul>\n"],
            'heading after a fence in a quote' => ["> ```\n> code\n> ```\n> Title\n> ===", "<blockquote>\n$code\n<h1 id=\"Title\">Title</h1>\n</blockquote>\n"],
            'text after code in a quote' => [">     code\n> *a*", "<blockquote>\n$code\n<p><em>a</em></p>\n</blockquote>\n"],
            'code in the quote of an item' => [
                "- > # a\n  >     code",
                "<ul>\n<li>\n<blockquote>\n<h1 id=\"a\">a</h1>\n$code\n</blockquote>\n</li>\n</ul>\n",
            ],
        ];
    }

    #[DataProvider('codeBeforeHeadingProvider')]
    public function testCodeInAContainerIsNoHeadingText(string $markdown, string $html): void
    {
        $this->assertSame($html, (new DjotConverter())->convert((new MarkdownToDjot())->convert($markdown)));
    }

    public function testBlankLinesInIndentedCodeKeepTheirSpaces(): void
    {
        $this->assertSame("```\na\n  \nb\n```", (new MarkdownToDjot())->convert("    a\n      \n    b"));
        $this->assertSame("> ```\n> a\n>   \n> b\n> ```", (new MarkdownToDjot())->convert(">     a\n>       \n>     b"));
    }

    public function testUnderlineMakesAHeadingBeforeATable(): void
    {
        $this->assertSame("## A |\n\ntext", (new MarkdownToDjot())->convert("A |\n---\ntext"));
        $this->assertSame("| A |\n|:---|\n| text |", (new MarkdownToDjot())->convert("A\n:---\ntext"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tableRowProvider(): array
    {
        return [
            'missing cells are added' => ['a|b', '| a|b | |'],
            'missing cells after an outer pipe' => ['|1|', '|1| | |'],
            'extra cells are kept' => ['1|2|3|4', '| 1|2|3|4 |'],
            'escaped pipe' => ['q\\|r|s', '| q\\|r|s | |'],
            'escaped pipe after a backslash' => ['| a\\\\|b | c | d |', '| a\\\\|b | c | d |'],
            'row that ends in an escaped pipe' => ['a\\|', '| a\\| | | |'],
            'code' => ['QaQ | QQb Q cQQ', '| QaQ | QQb Q cQQ | |'],
            'pipe in code' => ['| Qa|bQ |', '| Qa|bQ |'],
            'pipe in code between two backticks' => ['| QQa|bQQ | c | d |', '| QQa|bQQ | c | d |'],
            'code that may stay open' => ['| QQa Q |', '| QQa Q |'],
        ];
    }

    #[DataProvider('tableRowProvider')]
    public function testTableRowsHaveAtLeastTheCellsOfTheHeader(string $row, string $expected): void
    {
        $row = str_replace('Q', '`', $row);
        $djot = (new MarkdownToDjot())->convert("x | y | z\n--|--|--\n" . $row);

        $this->assertStringStartsWith("| x | y | z |\n|--|--|--|\n", $djot);
        $this->assertSame(str_replace('Q', '`', $expected), str_replace('\\`', '`', explode("\n", $djot)[2]));
    }

    public function testRowsWithPipesInTheirTextKeepTheLastCell(): void
    {
        $rows = "| a\\\\|b | c |\n| ``a|b`` | c |";
        $djot = (new MarkdownToDjot())->convert("x | y\n--|--\n" . $rows);

        $this->assertSame("| x | y |\n|--|--|\n" . $rows, $djot);
        $this->assertSame(2, substr_count((new DjotConverter())->convert($djot), '<td>c</td>'));
    }

    public function testEscapedBackticksDoNotStopThePadding(): void
    {
        $rows = ['a\\`b | c', 'a\\``b` | c', '`a\\` | c', 'a\\\\`b` | c'];
        $djot = (new MarkdownToDjot())->convert("x|y|z\n-|-|-\n" . implode("\n", $rows));

        $this->assertSame("| x|y|z |\n|-|-|-|\n| " . implode(" | |\n| ", $rows) . ' | |', $djot);
        $this->assertSame(12, substr_count((new DjotConverter())->convert($djot), '<td>'));
        // The code may take in the pipe.
        $this->assertStringEndsWith("\n| a\\``b | c` |", (new MarkdownToDjot())->convert("x|y|z\n-|-|-\na\\``b | c`"));
    }

    public function testPipeAloneIsNoTableHeader(): void
    {
        $this->assertSame(
            "<table>\n<tr>\n<th>A</th>\n<th>B</th>\n</tr>\n<tr>\n<td>a</td>\n<td>b</td>\n</tr>\n</table>\n<p>|\n|—|\nmore</p>\n",
            (new DjotConverter())->convert((new MarkdownToDjot())->convert("A|B\n-|-\na|b\n|\n|---|\nmore")),
        );
        $this->assertSame("<p>|\n|—|\nmore</p>\n", (new DjotConverter())->convert((new MarkdownToDjot())->convert("|\n|---|\nmore")));
    }

    public function testPipeAloneEndsATable(): void
    {
        $this->assertSame(
            "| A|B |\n|-|-|\n\n|\nnext | two | three",
            (new MarkdownToDjot())->convert("A|B\n-|-\n|\nnext | two | three"),
        );
    }

    public function testPaddingOfTableRowsIsLimited(): void
    {
        $markdown = str_repeat('a|', 2000) . "\n" . str_repeat('-|', 2000) . "\n" . str_repeat("|x|\n", 2000);

        $this->assertLessThan(200000, strlen((new MarkdownToDjot())->convert($markdown)));
    }
}
