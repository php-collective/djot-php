<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lines without the indentation of a list item, definition body or note continue it only while
 * its text is open.
 */
class ContainerLazyLineTest extends TestCase
{
    #[DataProvider('provideLazyLines')]
    public function testLazyLine(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideLazyLines(): array
    {
        return [
            'thematic break after a nested list' => [
                "- x\n\n  - a\n  ---\noutside",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'fence after a nested list' => [
                "- x\n\n  - a\n  ~~~\n  code\n  ~~~\noutside",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code>code\n</code></pre>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'thematic break after a list two levels deep' => [
                "- x\n\n  - y\n\n    - a\n    ---\n  out\nafter",
                "<ul>\n<li>\nx\n<ul>\n<li>\ny\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\nout\nafter\n</li>\n</ul>\n",
            ],
            'fence in a closed list item of a definition' => [
                ": t\n\n  - first\n\n    ~~~\n    body\n  - next\nlazy",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'heading before a list with a fence in a definition' => [
                ": t\n\n  # h\n\n  - first\n\n    ~~~\n    body\n  - next\nlazy",
                "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"h\">h</h1>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'fence line in a reference URL of a definition' => [
                ": t\n\n  [r]: url\n    ~~~\n  [r][]\nlazy",
                "<dl>\n<dt>t</dt>\n<dd>\n<p><a href=\"url~~~\">r</a>\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'list and break in a nested definition' => [
                ": t\n\n  : u\n\n    - a\n    ---\n  outside\nafter",
                "<dl>\n<dt>t</dt>\n<dd>\n<dl>\n<dt>u</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside\nafter</p>\n</dd>\n</dl>\n",
            ],
            'quote marker without a space in a definition' => [
                ": t\n\n  definition\n>5 units",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>definition\n&gt;5 units</p>\n</dd>\n</dl>\n",
            ],
            'braced inline line in a definition' => [
                ": t\n\n  a\n{+b+}",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>a\n<ins>b</ins></p>\n</dd>\n</dl>\n",
            ],
            'unclosed attribute line after a definition' => [
                ": t\n\n  a\n{%b",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>a</p>\n</dd>\n</dl>\n<p>{%b</p>\n",
            ],
            'abbreviation definition below a definition paragraph' => [
                ": t\n\n  a\n*[AB]: x",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>a\n*[<abbr title=\"x\">AB</abbr>]: x</p>\n</dd>\n</dl>\n",
            ],
            'fence of a marker-line sublist' => [
                "- - ~~~\n a\nlazy",
                "<ul>\n<li>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\na\nlazy\n</li>\n</ul>\n",
            ],
            'fence in a list indented less than the item content' => [
                "- a\n\n 1. ~~~\n  #h\nb",
                "<ul>\n<li>\na\n<ol>\n<li>\n<pre><code>#h\n</code></pre>\n</li>\n</ol>\n</li>\n</ul>\n<p>b</p>\n",
            ],
            'indented comment marker below a less indented paragraph' => [
                "1. a\n\n b\n  %%%\nlazy",
                "<ol>\n<li>\n<p>a</p>\n<p>b\n%%%\nlazy</p>\n</li>\n</ol>\n",
            ],
            'heading in a footnote' => [
                "[^n]: # h\nlazy\n\nref[^n]",
                "<p>ref<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<h1 id=\"h-lazy\">h\nlazy</h1>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'list after a fence in a footnote' => [
                "[^n]: a\n\n  - ~~~\n    b\n  - c\nlazy\n\nref[^n]",
                "<p>ref<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>a</p>\n<ul>\n<li>\n<pre><code>b\n</code></pre>\n</li>\n<li>\nc\nlazy\n</li>\n</ul>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'unclosed attribute line after a footnote' => [
                "[^n]: a\n{.c\n\nref[^n]",
                "<p>{.c</p>\n<p>ref<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>a<a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'braced inline line in an item' => [
                "- a\n  {+b+}\n  c",
                "<ul>\n<li>\na\n<ins>b</ins>\nc\n</li>\n</ul>\n",
            ],
            'braced inline line at the end of an item' => [
                "- a\n  {=b=}",
                "<ul>\n<li>\na\n<mark>b</mark>\n</li>\n</ul>\n",
            ],
            'less indented line below a marker-line sublist' => [
                "- - a\n\n   b\n |t|u|",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n<p>b</p>\n</li>\n</ul>\n<table>\n<tr>\n<td>t</td>\n<td>u</td>\n</tr>\n</table>\n</li>\n</ul>\n",
            ],
            'less indented text after a fence in a marker-line sublist' => [
                "1. - a\n\n    ~~~\n x",
                "<ol>\n<li>\n<ul>\n<li>\n<p>a</p>\n<pre><code></code></pre>\n</li>\n</ul>\nx\n</li>\n</ol>\n",
            ],
            'indented abbreviation definition below a marker-line sublist' => [
                "1. - a\n\n    b\n *[AB]: x",
                "<ol>\n<li>\n<ul>\n<li>\n<p>a</p>\n<p>b</p>\n</li>\n</ul>\n</li>\n</ol>\n<p>*[AB]: x</p>\n",
            ],
            'fence of a marker-line sublist before a less indented line' => [
                "- - a\n\n  - ~~~\n    code\n x",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<pre><code>code\n</code></pre>\n</li>\n</ul>\nx\n</li>\n</ul>\n",
            ],
            'heading indented by a tab in a definition' => [
                ": t\n\n  \t# h\n  ~~~\nlazy",
                "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"h\">h</h1>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'attribute line in a code span of a marker-line sublist' => [
                "- - a\n    ```\n    {.c}\n    ```",
                "<ul>\n<li>\n<ul>\n<li>\na\n<code>\n{.c}\n</code>\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'attribute line below the code span of a marker-line sublist' => [
                "- - `foo\n  {.outer}\n- next",
                "<ul>\n<li class=\"outer\">\n<ul>\n<li>\n<code>foo</code>\n</li>\n</ul>\n</li>\n<li>\nnext\n</li>\n</ul>\n",
            ],
            'link that starts like an abbreviation below a marker-line sublist' => [
                "- - a\n\n  - # h\n    ---\n *[link](url)*",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<h1 id=\"h\">h</h1>\n<hr>\n</li>\n</ul>\n<strong><a href=\"url\">link</a></strong>\n</li>\n</ul>\n",
            ],
        ];
    }

    #[DataProvider('provideOpenBlocks')]
    public function testNestingModeKeepsOpenBlock(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter(nestedBlocksInLists: true))->convert($djot));
        $this->assertSame($expected, (new DjotConverter(blocksInterruptParagraphs: true))->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideOpenBlocks(): array
    {
        return [
            'fence in a quote' => [
                "- > ```\n  > code\n  > ```",
                "<ul>\n<li>\n<blockquote>\n<pre><code>code\n</code></pre>\n</blockquote>\n</li>\n</ul>\n",
            ],
            'div in a quote' => [
                "- > :::\n  > x\n  > :::",
                "<ul>\n<li>\n<blockquote>\n<div>\n<p>x</p>\n</div>\n</blockquote>\n</li>\n</ul>\n",
            ],
            'fence in the quote of a task' => [
                "- [ ] > ~~~\n  > q\n  # h",
                "<ul class=\"task-list\">\n<li>\n<input disabled=\"\" type=\"checkbox\"/>\n<blockquote>\n<pre><code>q\n</code></pre>\n</blockquote>\n<h1 id=\"h\">h</h1>\n</li>\n</ul>\n",
            ],
            'text after a div in a quote' => [
                "- > ::: note\n  > a\n  > :::\n  >\n  > b",
                "<ul>\n<li>\n<blockquote>\n<div class=\"note\">\n<p>a</p>\n</div>\n<p>b</p>\n</blockquote>\n</li>\n</ul>\n",
            ],
            'open fence of a marker-line sublist before its next item' => [
                "- - ~~~\n    a\n  - b",
                "<ul>\n<li>\n<ul>\n<li>\n<pre><code>a\n</code></pre>\n</li>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'nested divs with equal fences' => [
                "- ::: a\n  ::: b\n  x\n  :::\n  :::\n\n- y",
                "<ul>\n<li>\n<div class=\"a\">\n<div class=\"b\">\n<p>x</p>\n</div>\n</div>\n<div>\n</div>\n</li>\n<li>\n<p>y</p>\n</li>\n</ul>\n",
            ],
        ];
    }

    public function testTildeFenceInAnItemKeepsItsLines(): void
    {
        $this->assertSame(
            "<ul>\n<li>\na\n<pre><code># b\n</code></pre>\n</li>\n</ul>\n",
            (new DjotConverter(blocksInterruptParagraphs: true))->convert("- a\n  ~~~\n  # b\n  ~~~"),
        );
    }
}
