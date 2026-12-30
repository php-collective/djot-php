<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlToDjotRoundTripFixesTest extends TestCase
{
    use HtmlRoundTripTrait;

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function roundTripCases(): array
    {
        return [
            'line break in a definition term' => ['<dl><dt>a<br>b</dt><dd><p>d</p></dd></dl>', ": a\\\n  b\n\n  d\n"],
            'line break in a term before another term' => [
                '<dl><dt>a<br>b</dt><dd><p>d</p></dd><dt>c</dt><dd><p>e</p></dd></dl>',
                null,
            ],
            'two line breaks in a term' => ['<dl><dt>a<br>b<br>c</dt><dd><p>d</p></dd></dl>', null],
            'line break in a term with an id' => ['<dl><dt id="t">a<br>b</dt><dd><p>d</p></dd></dl>', null],
            'unbalanced parenthesis in a destination (#384)' => [
                '<p><a href="https://example.com/a)b">x</a></p>',
                "[x](https://example.com/a\\)b)\n",
            ],
            'backslash and backtick in a destination' => [
                '<p><a href="/a\\`b(c">x</a></p>',
                "[x](/a\\\\\\`b\\(c)\n",
            ],
            'lone loose item starting with a pipe (#385)' => [
                "<ul>\n<li>\n<p>|x</p>\n</li>\n</ul>",
                "- \\|x\n\n  {}\n",
            ],
            'lone loose item with attributes' => [
                "<ol start=\"2\">\n<li class=\"c\">\n<p>x</p>\n</li>\n</ol>",
                "2. x\n   {.c}\n\n   {}\n",
            ],
            'lone loose item with a nested list' => [
                "<ul>\n<li>\n<p>x</p>\n<ul>\n<li>\ny\n</li>\n</ul>\n</li>\n</ul>",
                "- x\n\n  {}\n\n  - y\n",
            ],
            'brackets in an attribute inside a link' => [
                '<p><a href="/abc"><strong title="[foo]">x</strong></a></p>',
                "[*x*{title=\"\\[foo\\]\"}](/abc)\n",
            ],
            'backslash before a pipe in code in a table cell' => [
                "<table>\n<tr>\n<td><code>a\\|b</code></td>\n</tr>\n</table>",
                "| `a\\\\|b` |\n",
            ],
            'dollar before a code span' => ['<p>5$<code>x</code></p>', "5\${}`x`\n"],
            'lone loose item in a footnote' => [
                "<p>x<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<ul>\n<li>\n<p>y</p>\n</li>\n</ul>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>",
                "x[^1]\n\n[^1]:\n  - y\n\n    {}\n",
            ],
            'blank line in a code span (#393)' => [
                "<p>x <code>a\n\nb</code> y</p>",
                "x `a  b` y\n",
            ],
            'link title (#398)' => [
                '<p><a href="/a" title="t">x</a></p>',
                "[x](/a){title=t}\n",
            ],
            'image title with a bracket inside a link' => [
                '<p><a href="/u"><img alt="i" src="/s" title="a]b"></a></p>',
                "[![i](/s){title=\"a\\]b\"}](/u)\n",
            ],
            'dotted id and class (#399)' => [
                '<p id="a.b" class="p-1.5">x</p>',
                "{id=\"a.b\" class=\"p-1.5\"}\nx\n",
            ],
            'div with a dotted class' => [
                "<div class=\"a.b c\" id=\"d\">\n<p>x</p>\n</div>",
                "{class=\"a.b c\" #d}\n:::\nx\n:::\n",
            ],
            'list attributes before the list' => [
                "<ul id=\"a\">\n<li>\nx\n</li>\n</ul>",
                "{#a}\n- x\n",
            ],
            'table attributes before the table' => [
                "<table class=\"c\">\n<tr>\n<td>x</td>\n</tr>\n</table>",
                "{.c}\n| x |\n",
            ],
            'block marker at the start of a list item' => [
                "<ul>\n<li>\n- x\n</li>\n<li>\n: x\n</li>\n<li>\n+\n</li>\n</ul>",
                "- \\- x\n- \\: x\n- \\+\n",
            ],
            'straight quotes' => [
                "<p>\"q\" and 's'</p>",
                "\\\"q\\\" and \\'s\\'\n",
            ],
            'fence closer after a hard break in a div' => [
                "<div class=\"c\">\n<p>foo<br>\n:::</p>\n</div>",
                "::: c\nfoo\\\n\\:::\n:::\n",
            ],
            'code span with a pipe and spaces in a table cell' => [
                "<table>\n<tr>\n<td><code>a|  b</code></td>\n</tr>\n</table>",
                "| `a|  b` |\n",
            ],
            'brace span after a hard break in a list item' => [
                "<ul>\n<li>\n<p>m</p>\n</li>\n<li id=\"t\">\n<p>foo<br><mark>bar</mark></p>\n</li>\n</ul>",
                "- m\n\n- \n  {#t}\n\n  foo\\\n  {=bar=}\n",
            ],
            'brace line in a multiline attribute value in a list item' => [
                "<ul>\n<li>\n<p><span title=\"a\n{visible}\nb\">x</span></p>\n</li>\n</ul>",
                "- \n\n  [x]{title=\"a\n  {visible}\n  b\"}\n",
            ],
            'item attributes with a definition list' => [
                "<ul>\n<li>\n<p>m</p>\n</li>\n<li id=\"t\">\n<p>x</p>\n<dl>\n<dt>d</dt>\n<dd>\n<p>e</p>\n</dd>\n</dl>\n</li>\n</ul>",
                null,
            ],
            'div with a dotted class inside a div' => [
                "<div class=\"outer\">\n<div class=\"a.b\">\n<p>x</p>\n</div>\n<p>z</p>\n</div>",
                ":::: outer\n{class=\"a.b\"}\n:::\nx\n:::\n\nz\n::::\n",
            ],
            'escaped backslash before a dollar and a code span' => ['<p>\\$<code>x</code></p>', "\\\\\${}`x`\n"],
            'code span with a boundary newline and no attributes' => [
                "<p>before <code>a`\n</code> after</p>",
                "before ``a`\n`` after\n",
            ],
            'loose list whose first item holds a nested list' => [
                "<ul>\n<li>\n<p>one<br>two</p>\n<ul>\n<li>x</li>\n</ul>\n</li>\n<li>\n<p>z</p>\n</li>\n</ul>",
                "- one\\\n  two\n\n  {}\n\n  - x\n\n- z\n",
            ],
            'loose item with a definition list' => [
                "<ul>\n<li>\n<p>foo<br>bar</p>\n<dl>\n<dt>d</dt>\n<dd>\n<p>e</p>\n</dd>\n</dl>\n</li>\n</ul>\n<ol>\n<li>\n<p>a</p>\n<dl>\n<dt>d</dt>\n<dd>\n<p>e</p>\n</dd>\n</dl>\n</li>\n<li>\n<p>b</p>\n</li>\n</ol>",
                null,
            ],
            'two adjacent lists' => [
                "<ul>\n<li>\na\n</li>\n</ul>\n<ul>\n<li>\nb\n</li>\n</ul>\n<ol>\n<li>\nc\n</li>\n</ol>\n<ol>\n<li>\nd\n</li>\n</ol>",
                "- a\n\n* b\n\n1. c\n\n1) d\n",
            ],
            'two adjacent definition lists' => [
                "<dl>\n<dt>a</dt>\n<dd>\n<p>x</p>\n</dd>\n</dl>\n<dl>\n<dt>b</dt>\n<dd>\n<p>y</p>\n</dd>\n</dl>",
                ": a\n\n  x\n\n{}\n: b\n\n  y\n",
            ],
            'span that looks like a task marker' => [
                "<ul>\n<li>\n<span class=\"c\">x</span>\n</li>\n</ul>",
                "-  [x]{.c}\n",
            ],
            'superscript at the start of a link' => [
                '<p><a href="/u"><sup>a</sup></a></p>',
                "[{}^a^](/u)\n",
            ],
            'term starting with a long code span' => [
                "<dl>\n<dt><code>``</code></dt>\n<dd>\n<p>x</p>\n</dd>\n</dl>",
                ": {}``` `` ```\n\n  x\n",
            ],
            'trailing blank line in a code block' => [
                "<pre><code>x\n\n</code></pre>",
                "```\nx\n\n```\n",
            ],
            'adjacent code spans after a backslash' => [
                '<p><code>a\\</code><code>c</code></p>',
                "`a\\`{}`c`\n",
            ],
            'hard break in a list item with attributes' => [
                "<ul>\n<li class=\"c\">\n<p>foo<br>\n+ x</p>\n</li>\n<li>\n<p>y</p>\n</li>\n</ul>",
                "- foo\\\n   \\+ x\n  {.c}\n\n- y\n",
            ],
            'parenthesis list keeps its continuation' => [
                "<ol start=\"2\">\n<li>\n<p>a</p>\n<p>b</p>\n</li>\n</ol>\n<ol start=\"2\">\n<li>\n<p>c</p>\n<p>d</p>\n</li>\n</ol>",
                "2. a\n\n   b\n\n2) c\n\n   d\n",
            ],
        ];
    }

    #[DataProvider('roundTripCases')]
    public function testRoundTrip(string $html, ?string $expectedDjot): void
    {
        $this->assertHtmlRoundTrip($html, $expectedDjot);
    }

    /**
     * Inputs without a Djot form of their own: the Djot reads back as the given HTML.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function djotCases(): array
    {
        return [
            'unbalanced parenthesis in a reference link fallback' => [
                '<p><a href="https://example.com/a)b" data-djot-ref="">- a</a></p>',
                "[\\- a](https://example.com/a\\)b)\n",
                '<p><a href="https://example.com/a)b">- a</a></p>',
            ],
            'title on a reference link' => [
                '<p><a href="/u" title="t" data-djot-ref="r">x</a></p>',
                "[x][r]{title=t}\n\n[r]: /u\n",
                '<p><a href="/u" title="t">x</a></p>',
            ],
            'text between two lists' => [
                '<ul><li>a</li></ul>x<ul><li>b</li></ul>',
                "- a\n\nx\n\n- b\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>x</p>\n<ul>\n<li>\nb\n</li>\n</ul>",
            ],
            'code block in a table cell' => [
                '<table><tr><td><pre><code>abc</code></pre></td><td>def</td></tr></table>',
                "| ``` abc ``` | def |\n",
                "<table>\n<tr>\n<td><code> abc </code></td>\n<td>def</td>\n</tr>\n</table>",
            ],
            'code blocks with a backslash and a pipe in a table cell' => [
                "<table><tr><td><pre><code>a\\</code></pre></td><td><pre><code>b\\|c\nd</code></pre></td></tr></table>",
                "| ``` a\\ ``` | ``` b\\\\|c d ``` |\n",
                "<table>\n<tr>\n<td><code> a\\ </code></td>\n<td><code> b\\|c d </code></td>\n</tr>\n</table>",
            ],
            'boundary newline in a code span with attributes' => [
                "<p><code aria-label=\"snippet\">foo`\n</code></p>",
                "``foo`\n``{aria-label=snippet}\n",
                "<p><code aria-label=\"snippet\">foo`\n</code></p>",
            ],
            'hard breaks in a table cell keep marks and words apart' => [
                "<table>\n<tr>\n<td><mark>foo<br>bar</mark> <strong>first</strong><br><em>second</em></td>\n</tr>\n</table>",
                "| {=foo\\ bar=} *first*\\ _second_ |\n",
                "<table>\n<tr>\n<td><mark>foo&nbsp;bar</mark> <strong>first</strong>&nbsp;<em>second</em></td>\n</tr>\n</table>",
            ],
            'newlines in a raw code fallback attribute' => [
                "<p><code data-x=\"a\n\nb\"> `x</code></p>",
                "``<code data-x=\"a&#10;&#10;b\"> `x</code>``{=html}\n",
                '<p><code data-x="a&#10;&#10;b"> `x</code></p>',
            ],
            'inline content before attributed blocks in a div' => [
                '<div class="o">xyz<ul id="u"><li>h</li></ul>xyz<table id="t"><tr><td>a</td></tr></table>xyz<p id="p">z</p></div>',
                "::: o\nxyz\n\n{#u}\n- h\n\nxyz\n\n{#t}\n| a |\n\nxyz\n\n{#p}\nz\n:::\n",
                "<div class=\"o\">\n<p>xyz</p>\n<ul id=\"u\">\n<li>\nh\n</li>\n</ul>\n<p>xyz</p>\n<table id=\"t\">\n<tr>\n<td>a</td>\n</tr>\n</table>\n<p>xyz</p>\n<p id=\"p\">z</p>\n</div>",
            ],
            'quotes in a multiline block attribute value' => [
                "<p title=\"a\n&quot;b&quot;\nc\">x</p>",
                "{title=\"a\n \\\"b\\\"\n c\"}\nx\n",
                '<p title="a &quot;b&quot; c">x</p>',
            ],
            'brace line in a multiline block attribute value in a block quote' => [
                "<blockquote><p title=\"a\n{x}\nb\">x</p></blockquote>",
                "> {title=\"a\n>  {x}\n>  b\"}\n> x\n",
                "<blockquote>\n<p title=\"a {x} b\">x</p>\n</blockquote>",
            ],
            'multiline block attribute value in a list item' => [
                "<ul><li><p>y</p><p title=\"a\n{x}\nb\">x</p></li></ul>",
                "- y\n\n  {title=\"a\n   {x}\n   b\"}\n  x\n",
                "<ul>\n<li>\n<p>y</p>\n<p title=\"a {x} b\">x</p>\n</li>\n</ul>",
            ],
            'multiline block attribute value in a definition' => [
                "<dl><dt>t</dt><dd><p>y</p><p title=\"a\n&quot;b&quot;\nc\">x</p></dd></dl>",
                ": t\n\n  y\n  \n  {title=\"a\n   \\\"b\\\"\n   c\"}\n  x\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>y</p>\n<p title=\"a &quot;b&quot; c\">x</p>\n</dd>\n</dl>",
            ],
            'multiline item attribute value keeps the item together' => [
                "<ul><li title=\"a\n  b\"><p>x</p><p>y</p></li></ul>",
                "- x\n  {title=\"a\n     b\"}\n\n  y\n",
                "<ul>\n<li>\n<p>x\n</p>\n<p>y</p>\n</li>\n</ul>",
            ],
            'line break in an attribute value in a table cell' => [
                "<table><tr><td><span title=\"a\n  b\">x</span></td></tr></table>",
                "| [x]{title=\"a b\"} |\n",
                "<table>\n<tr>\n<td><span title=\"a b\">x</span></td>\n</tr>\n</table>",
            ],
            'brace line in an inline attribute value in a list item' => [
                "<ul><li><span title=\"a\n  {visible}\nb\">x</span></li></ul>",
                "- \n\n  [x]{title=\"a\n    {visible}\n  b\"}\n",
                "<ul>\n<li>\n<p><span title=\"a\n{visible}\nb\">x</span></p>\n</li>\n</ul>",
            ],
            'line break in an inline attribute value in a caption' => [
                "<table><caption><span title=\"a\nb\">x</span></caption><tr><td>c</td></tr></table>",
                "| c |\n^ [x]{title=\"a\nb\"}\n",
                "<table>\n<caption><span title=\"a\nb\">x</span></caption>\n<tr>\n<td>c</td>\n</tr>\n</table>",
            ],
            'multiline attribute value on a fenced div' => [
                "<div class=\"note\" title=\"a\nb\"><p>x</p></div>",
                "{title=\"a\n b\"}\n::: note\nx\n:::\n",
                "<div class=\"note\" title=\"a b\">\n<p>x</p>\n</div>",
            ],
            'fence in a multiline attribute value inside a div' => [
                "<div class=\"d\"><p title=\"a\n:::\nb\">x</p></div>",
                ":::: d\n{title=\"a\n :::\n b\"}\nx\n::::\n",
                "<div class=\"d\">\n<p title=\"a ::: b\">x</p>\n</div>",
            ],
            'multiline attribute value at the start of a footnote' => [
                "<p>x<a href=\"#fn1\" role=\"doc-noteref\" id=\"fnref1\"><sup>1</sup></a></p><section role=\"doc-endnotes\"><ol><li id=\"fn1\"><p title=\"a\nb\">n</p></li></ol></section>",
                "x[^1]\n\n[^1]:\n  {title=\"a\n   b\"}\n  n\n",
                "<p>x<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p title=\"a b\">n<a href=\"#fnref1\" role=\"doc-backlink\">\u{21A9}\u{FE0E}</a></p>\n</li>\n</ol>\n</section>",
            ],
            'carriage returns in an attribute value' => [
                "<p title=\"abc&#13;&#10;&#13;&#10;def\">x</p>\n<p><span title=\"a&#13;&#13;b\">y</span></p>",
                "{title=\"abc\n def\"}\nx\n\n[y]{title=\"a\nb\"}\n",
                "<p title=\"abc def\">x</p>\n<p><span title=\"a\nb\">y</span></p>",
            ],
            'trailing newline in an attribute value' => [
                '<p><span title="foo&#10;">x</span></p>',
                "[x]{title=\"foo\n\"}\n",
                "<p><span title=\"foo\n\">x</span></p>",
            ],
            'code span ending in a newline before a code block' => [
                '<p><code>a``&#10;</code></p><pre><code>   x&#10;</code></pre>',
                "```a``\n```\n\n```\n   x\n```\n",
                "<p><code>a``\n</code></p>\n<pre><code>   x\n</code></pre>",
            ],
            'definition list item before a loose item with a hard break' => [
                '<ul><li><dl><dt>d</dt><dd><p>e</p></dd></dl></li><li><p>a<br>b</p></li></ul>',
                "- \n\n  : d\n\n    e\n\n- a\\\n  b\n\n  {}\n",
                "<ul>\n<li>\n<dl>\n<dt>d</dt>\n<dd>\n<p>e</p>\n</dd>\n</dl>\n</li>\n<li>\n<p>a<br>\nb</p>\n</li>\n</ul>",
            ],
            'numeric heading keeps its section id' => [
                '<section id="s-3"><h2>2024</h2><p><a href="#s-3">x</a></p></section>',
                "{#s-3}\n## 2024\n\n[x](#s-3)\n",
                "<section id=\"s-3\">\n<h2>2024</h2>\n<p><a href=\"#s-3\">x</a></p>\n</section>",
            ],
            'raw code fallback keeps inert attributes only' => [
                '<p><code data-lang="php" onclick="x" data-x="javascript:y"> `x</code></p>',
                "``<code data-lang=\"php\"> `x</code>``{=html}\n",
                '<p><code data-lang="php"> `x</code></p>',
            ],
            'blank line in a title' => [
                "<p><img alt=\"i\" src=\"/u\" title=\"a\n\nb\"></p>",
                "![i](/u){title=\"a\nb\"}\n",
                "<p><img alt=\"i\" src=\"/u\" title=\"a\nb\"></p>",
            ],
            'quotes inside q' => [
                '<p><q>a "b" c</q></p>',
                "\u{201C}a \\\"b\\\" c\u{201D}\n",
                "<p>\u{201C}a \"b\" c\u{201D}</p>",
            ],
        ];
    }

    #[DataProvider('djotCases')]
    public function testDjot(string $html, string $expectedDjot, string $expectedHtml): void
    {
        $djot = (new HtmlToDjot())->convert($html);

        $this->assertSame($expectedDjot, $djot);
        $this->assertSame($expectedHtml, trim((new DjotConverter())->convert($djot)));
    }

    /**
     * Adjacent lists of one kind get distinct markers, also next to an explicit one,
     * and attributes in between when no marker is left.
     */
    public function testAdjacentListsStaySeparate(): void
    {
        foreach (["- x\n\n- [ ] a\n\n* [ ] b\n", "1. a\n\n{}\n1. b\n\n1) c\n"] as $source) {
            $html = (new DjotConverter(roundTripMode: true))->convert($source);
            $djot = (new HtmlToDjot())->convert($html);

            $this->assertSame(
                $this->normalizeHtml((new DjotConverter())->convert($source)),
                $this->normalizeHtml((new DjotConverter())->convert($djot)),
                'Intermediate Djot: ' . $djot,
            );
        }
    }

    public function testAdjacentListsScaleLinearly(): void
    {
        $time = static function (int $count): float {
            $html = str_repeat("<ul>\n<li>\nx\n</li>\n</ul>\n", $count);
            $start = hrtime(true);
            (new HtmlToDjot())->convert($html);

            return (hrtime(true) - $start) / 1e9;
        };
        $time(200);

        $this->assertLessThan(12, $time(4000) / max($time(1000), 1e-6), 'Adjacent lists scale worse than linearly.');
    }

    public function testLongDestinationMemory(): void
    {
        $src = 'data:image/png;base64,' . str_repeat('QUJD', 500000);
        $html = '<p><img alt="x" src="' . $src . '"></p>';
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $djot = (new HtmlToDjot())->convert($html);
        $used = memory_get_peak_usage() - $before;

        $this->assertStringContainsString($src, $djot);
        $this->assertLessThan(20 * strlen($src), $used, 'A long destination costs memory per character.');

        $src = '/' . str_repeat('(', 2000000);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $djot = (new HtmlToDjot())->convert('<p><a href="' . $src . '">x</a></p>');
        $used = memory_get_peak_usage() - $before;

        $this->assertStringContainsString(str_repeat('\\(', 10), $djot);
        $this->assertLessThan(20 * strlen($src), $used, 'Unbalanced parentheses cost memory per character.');
    }

    public function testPrivateUseCharactersInInputSurvive(): void
    {
        $this->assertSame(
            "```\na\u{E000}\u{E001}b\n```\n\nx\u{E000}\u{E001}\u{E002}y\n",
            (new HtmlToDjot())->convert('<pre><code>a&#xE000;&#xE001;b</code></pre><p>x&#xE000;&#xE001;&#xE002;y</p>'),
        );
        $this->assertSame(
            "a\u{E000}\u{E001}b\n\n```\nx\n```\n",
            (new HtmlToDjot())->convert('<p>a&#xE000;<span>&#xE001;</span>b</p><pre><code>x</code></pre>'),
        );
        // Some libxml versions drop the control characters while parsing.
        $this->assertContains(
            (new HtmlToDjot())->convert('<p>&#1;0&#1;</p><pre><code>x</code></pre>'),
            ["\x010\x01\n\n```\nx\n```\n", "0\n\n```\nx\n```\n"],
        );
    }

    /**
     * @return array<string, array{string, bool, int, list<string>}>
     */
    public static function codeBlockFirstInContainerCases(): array
    {
        $list = "- ```\n  x\n  y\n  ```\n- b\n";
        $footnote = "a[^1]\n\n[^1]:\n  ```\n    x\n    y\n  ```\n\n  more\n";

        return [
            'list item, trusted' => [$list, true, 2, ['<pre><code>x' . "\n" . 'y' . "\n" . '</code></pre>', "<li>\nb\n</li>"]],
            'list item, plain' => [$list, false, 2, ['<pre><code>x' . "\n" . 'y' . "\n" . '</code></pre>', "<li>\nb\n</li>"]],
            'footnote, trusted' => [$footnote, true, 1, ['<pre><code>  x' . "\n" . '  y' . "\n" . '</code></pre>', '<p>more']],
            'footnote, plain' => [$footnote, false, 1, ['<pre><code>  x' . "\n" . '  y' . "\n" . '</code></pre>', '<p>more']],
        ];
    }

    /**
     * @param string $source
     * @param bool $trusted
     * @param int $items
     * @param list<string> $expected
     */
    #[DataProvider('codeBlockFirstInContainerCases')]
    public function testCodeBlockFirstInContainer(string $source, bool $trusted, int $items, array $expected): void
    {
        $html = (new DjotConverter(roundTripMode: true))->convert($source);
        $rendered = (new DjotConverter())->convert((new HtmlToDjot($trusted))->convert($html));

        $this->assertSame($items, substr_count($rendered, '<li'));
        foreach ($expected as $fragment) {
            $this->assertStringContainsString($fragment, $rendered);
        }
    }

    public function testCodeBlockInInlineFootnoteIsRestored(): void
    {
        $html = '<p>x<a href="#" data-djot-inline-footnote-html="&lt;pre&gt;&lt;code&gt;abc&#10;  d&lt;/code&gt;&lt;/pre&gt;">1</a></p>';

        $this->assertSame("x[\n\n```\nabc\n  d\n```\n\n]{.fn}\n", (new HtmlToDjot())->convert($html));
    }

    public function testMultilineAttributeInQuoteStartsFootnoteOnItsOwnLine(): void
    {
        $html = '<p>x<sup><a href="#fn1" id="fnref1">1</a></sup></p><section role="doc-endnotes"><ol><li id="fn1">'
            . "<blockquote><p title=\"a\nb\">x</p></blockquote></li></ol></section>";
        $djot = (new HtmlToDjot())->convert($html);

        $this->assertStringContainsString("[^1]:\n  > {title=\"a\n  >  b\"}\n  > x\n", $djot);
        $rendered = (new DjotConverter())->convert(str_replace('^[1](#fn1){#fnref1}^', '[^1]', $djot));
        $this->assertStringContainsString('<p title="a b">x</p>', $rendered);
    }

    public function testItemAttributesStayOnItemBeforeMultilineParagraphAttribute(): void
    {
        $html = "<ul><li id=\"t\"><p title=\"a\n{x}\nb\">x</p></li></ul>";
        $rendered = (new DjotConverter())->convert((new HtmlToDjot())->convert($html));

        $this->assertSame("<ul>\n<li id=\"t\">\n<p title=\"a {x} b\">x</p>\n</li>\n</ul>\n", $rendered);
    }

    public function testMultilineItemAttributesBeforeBlockStayInsideItem(): void
    {
        $djot = (new HtmlToDjot())->convert('<ul><li class="c" title="p&#10;q"><blockquote><p>x</p></blockquote></li></ul>');

        $this->assertSame("- \n\n  {.c title=\"p\n   q\"}\n  > x\n", $djot);
        $this->assertStringContainsString("<li>\n<blockquote class=\"c\" title=\"p q\">", (new DjotConverter())->convert($djot));
    }

    public function testAttributedParagraphDoesNotLoosenItem(): void
    {
        $html = '<ul><li>a<dl><dt>t</dt><dd><p>d</p></dd></dl><p id="x">abc</p></li></ul>';
        $rendered = (new DjotConverter())->convert((new HtmlToDjot())->convert($html));

        $this->assertStringContainsString("<li>\na\n<dl>", $rendered);
        $this->assertStringContainsString('<p id="x">abc</p>', $rendered);
    }

    public function testLongBacktickRunInTableCell(): void
    {
        $ticks = str_repeat('`', 70000);
        $djot = (new HtmlToDjot())->convert('<table><tr><td>x <code>a|  b ' . $ticks . '</code></td></tr></table>');
        $html = (new DjotConverter())->convert($djot);

        $this->assertStringContainsString('<code>a|  b ' . $ticks . '</code>', $html);
        $this->assertSame(1, substr_count($html, '<td>'));
    }

    public function testNormalizeKeepsPreformattedWhitespaceAndAttributes(): void
    {
        $this->assertNotSame(
            $this->normalizeHtml("<pre><code>a\n\n\nb\n</code></pre>"),
            $this->normalizeHtml("<pre><code>a\n\nb\n</code></pre>"),
        );
        $this->assertNotSame(
            $this->normalizeHtml('<p title="x > a  b">t</p>'),
            $this->normalizeHtml('<p title="x > a b">t</p>'),
        );
        $this->assertSame('<p>a b</p>', $this->normalizeHtml("<p>\n a\n  b </p>\n"));
    }

    public function testInlineTextBetweenBlocksInADivStaysText(): void
    {
        $djot = (new HtmlToDjot())->convert('<div class="outer"><p>intro</p>—<p>more</p>#<p>end</p></div>');
        $html = (new DjotConverter())->convert($djot);

        $this->assertStringNotContainsString('<hr', $html);
        $this->assertStringContainsString('<p>—</p>', $html);
        $this->assertStringContainsString('<p>#</p>', $html);
    }

    public function testCarriageReturnInListItemCodeKeepsTheBlockInTheItem(): void
    {
        $djot = (new HtmlToDjot())->convert('<ul><li><pre><code>abc&#13;def</code></pre></li></ul>');

        $this->assertMatchesRegularExpression('~<li>\s*<pre><code>abc\ndef\n</code></pre>\s*</li>~', (new DjotConverter())->convert($djot));
    }

    public function testThematicBreakFirstInAnAdjacentListItem(): void
    {
        $djot = (new HtmlToDjot())->convert('<ul><li>a</li></ul><ul><li id="t"><hr></li></ul>');

        $this->assertMatchesRegularExpression('~<li id="t">\s*<hr>\s*</li>~', (new DjotConverter())->convert($djot));
    }

    public function testCodeBlockLineEndingsAddNoBlankLine(): void
    {
        foreach (["\n", '&#13;&#10;', '&#13;'] as $end) {
            $djot = (new HtmlToDjot())->convert("<pre><code>x{$end}y{$end}</code></pre>");

            $this->assertSame("```\nx\ny\n```\n", $djot);
        }
    }

    public function testStraightQuoteInAHeadingStaysStraight(): void
    {
        $html = "<section id=\"don-t\">\n<h1>don't</h1>\n<p><a href=\"#don-t\">back</a></p>\n</section>\n";

        $this->assertSame($html, (new DjotConverter())->convert((new HtmlToDjot())->convert($html)));
    }

    public function testCollapsedImageWithMarkupInTheAltKeepsAltAndSource(): void
    {
        foreach (['a*b*', '^cat', 'a--b', "it's"] as $alt) {
            $djot = (new HtmlToDjot())->convert('<p><img alt="' . $alt . '" src="/u" data-djot-ref=""></p>');

            $this->assertStringContainsString('<img alt="' . $alt . '" src="/u">', (new DjotConverter())->convert($djot));
        }
    }

    public function testSameImageLabelWithAnotherSourceIsWrittenInline(): void
    {
        $djot = (new HtmlToDjot())->convert('<p><img alt="a" src="/1" data-djot-ref=""> <img alt="a" src="/2" data-djot-ref=""></p>');

        $this->assertSame("![a][] ![a](/2)\n\n[a]: /1\n", $djot);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function orderAndAttributeCases(): array
    {
        return [
            'text after a nested list' => ['<ul><li>a<ul><li>b</li></ul>c</li></ul>', "- a\n\n  - b\n\n  c\n"],
            'text after a nested list only' => ['<ul><li><ul><li>b</li></ul>c</li></ul>', "- \n\n  - b\n\n  c\n"],
            'text after a list nested in an ordered item' => [
                '<ol><li>a<ul><li>b</li></ul>c</li><li>d</li></ol>',
                "1. a\n\n  - b\n\n  c\n2. d\n",
            ],
            'text between nested lists' => [
                '<ul><li>a<ul><li>b</li></ul>c<ol><li>d</li></ol>e</li></ul>',
                "- a\n\n  - b\n\n  c\n\n  1. d\n\n  e\n",
            ],
            'code after a nested list' => [
                "<ul><li><p>a</p><ul><li>b</li></ul><p>c</p><pre><code>  d\n</code></pre></li></ul>",
                "- a\n\n  - b\n\n  c\n\n  ```\n    d\n  ```\n",
            ],
            'list marker in text after a nested list' => ['<ul><li>a<ul><li>b</li></ul>- c</li></ul>', "- a\n\n  - b\n\n  \\- c\n"],
            'class on a cell' => ['<table><tr><td class="x">a</td><td>b</td></tr></table>', "|{.x} a | b |\n"],
            'pipe in a cell attribute' => ['<table><tr><td title="a|b\\|">a</td></tr></table>', "|{title=\"a\\|b\\\\\\|\"} a |\n"],
            'line break in a cell attribute' => ["<table><tr><td title=\"a\nb\">a</td></tr></table>", "|{title=\"a b\"} a |\n"],
            'brace in a cell attribute' => ['<table><tr><td class="x" data-j="{1}">a</td></tr></table>', "|{.x} a |\n"],
            'row attributes' => ["<table><tr title=\"a\nb|c\"><td>a</td></tr></table>", "| a |{title=\"a b|c\"}\n"],
            'empty code' => ['<p><code></code>x</p>', "x\n"],
            'exclamation mark before a link' => ['<p>a!<a href="/u">b</a></p>', "a!{}[b](/u)\n"],
            'empty code between an exclamation mark and a link' => ['<p>a!<code></code><a href="/u">b</a></p>', "a!{}[b](/u)\n"],
            'loose paragraph after a definition list and a nested list' => [
                '<ul><li><dl><dt>t</dt><dd>d</dd></dl><ul><li>b</li></ul><p>c</p></li></ul>',
                "- \n\n  : t\n\n    d\n\n  - b\n\n  c\n\n  {}\n",
            ],
            'empty code with an id' => ['<p><code id="i"></code>x</p>', "[]{#i}x\n"],
        ];
    }

    #[DataProvider('orderAndAttributeCases')]
    public function testOrderAndAttributesAreKept(string $html, string $djot): void
    {
        $this->assertSame($djot, (new HtmlToDjot())->convert($html));
    }

    public function testNestedListAndCellAttributesRoundTrip(): void
    {
        foreach (
            [
                "<ul>\n<li>\na\n<ul>\n<li>\nb\n</li>\n</ul>\nc\n</li>\n</ul>\n",
                "<ol>\n<li>\n<p>a</p>\n<ul>\n<li>\n<p>b</p>\n</li>\n</ul>\n<p>c</p>\n</li>\n<li>\n<p>d</p>\n</li>\n</ol>\n",
                "<table>\n<tr>\n<td class=\"x\" title=\"a|b\">c</td>\n<td>d</td>\n</tr>\n</table>\n",
            ] as $html
        ) {
            $this->assertSame($html, (new DjotConverter())->convert((new HtmlToDjot())->convert($html)));
        }
    }
}
