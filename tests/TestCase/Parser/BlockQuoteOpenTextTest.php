<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Node\Block\Div;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An unmarked line continues a block quote only while the quote leaves a paragraph or heading open.
 */
class BlockQuoteOpenTextTest extends TestCase
{
    #[DataProvider('quoteProvider')]
    public function testUnmarkedLine(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function quoteProvider(): array
    {
        $heading = '<h1 id="h">h</h1>';
        $fence = '<pre><code></code></pre>';
        $list = "<ul>\n<li>\nb\n</li>\n</ul>";

        return [
            'fence after a heading' => ["> # h\n> ~~~\nx", "<blockquote>\n$heading\n$fence\n</blockquote>\n<p>x</p>\n"],
            'fence after a heading, indented quote' => ["  > # h\n  > ~~~\nx", "<blockquote>\n$heading\n$fence\n</blockquote>\n<p>x</p>\n"],
            'fence after a heading, tab before the marker' => ["> # h\n\t> ~~~\nx", "<blockquote>\n$heading\n$fence\n</blockquote>\n<p>x</p>\n"],
            'fence after a list item' => ["> - b\n> ~~~\nx", "<blockquote>\n$list\n$fence\n</blockquote>\n<p>x</p>\n"],
            'fence at the column of an indented item' => [
                ">   2) y\n>   ~~~\nz",
                "<blockquote>\n<ol start=\"2\">\n<li>\ny\n</li>\n</ol>\n$fence\n</blockquote>\n<p>z</p>\n",
            ],
            'indented comment marker under an indented quote' => [" > hi\n %%%\ntail", "<blockquote>\n<p>hi\n%%%\ntail</p>\n</blockquote>\n"],
            'indented comment marker after an indented item' => [
                " >   - a\n  %%%\nx",
                "<blockquote>\n<ul>\n<li>\na\n%%%\nx\n</li>\n</ul>\n</blockquote>\n",
            ],
            'comment marker below an empty definition term' => [
                "> :\n>    %%%\nx",
                "<blockquote>\n<dl>\n<dt>%%%\nx</dt>\n<dd>\n</dd>\n</dl>\n</blockquote>\n",
            ],
            'indented comment marker in the body of an empty item' => [
                "> -\n>\n>   a\n   %%%\ntail",
                "<blockquote>\n<ul>\n<li>\n<p>a\n%%%\ntail</p>\n</li>\n</ul>\n</blockquote>\n",
            ],
            'indented comment marker in the body of a task item' => [
                "> - [ ] a\n>\n>   b\n   %%%\ntail",
                "<blockquote>\n<ul class=\"task-list\">\n<li>\n<input disabled=\"\" type=\"checkbox\"/>\n<p>a</p>\n<p>b\n%%%\ntail</p>\n</li>\n</ul>\n</blockquote>\n",
            ],
            'indented comment marker in an item with spaces after its marker' => [
                "> -   | t\n   %%%\ntail",
                "<blockquote>\n<ul>\n<li>\n| t\n%%%\ntail\n</li>\n</ul>\n</blockquote>\n",
            ],
            'comment marker after an empty definition term' => [
                "> :\n> %%%\ntail",
                "<blockquote>\n<dl>\n<dt></dt>\n<dd>\n</dd>\n</dl>\n</blockquote>\n<p>tail</p>\n",
            ],
            'block-looking line in a caption' => [
                "> | a |\n> ^ caption\n> ---\ntail",
                "<blockquote>\n<table>\n<caption>caption\n\u{2014}\ntail</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</blockquote>\n",
            ],
            'abbreviation definition below a heading' => [
                "> # title\n> *[ABC]: x\ntail",
                "<blockquote>\n<h1 id=\"title-ABC-x-tail\">title\n*[ABC]: x\ntail</h1>\n</blockquote>\n",
            ],
            'abbreviation definition at the start of an item' => [
                "> - *[ABC]: x\ntail",
                "<blockquote>\n<ul>\n<li>\n*[ABC]: x\ntail\n</li>\n</ul>\n</blockquote>\n",
            ],
            'lazy lines of a list in a note of an indented quote' => [
                " > [^n]: - l\n a\na",
                "<blockquote>\n</blockquote>\n",
            ],
            'caption below an indented quote' => [
                " > a\n ^ cap",
                "<figure>\n<blockquote>\n<p>a</p>\n</blockquote>\n<figcaption>cap</figcaption>\n</figure>\n",
            ],
            'attribute line between heading and fence' => [
                "> # h\n> {.c}\n> ~~~\nx",
                "<blockquote>\n$heading\n<pre class=\"c\"><code></code></pre>\n</blockquote>\n<p>x</p>\n",
            ],
            'comment line between heading and fence' => ["> # h\n> {%%}\n> ~~~\nx", "<blockquote>\n$heading\n$fence\n</blockquote>\n<p>x</p>\n"],
            'attributes over two lines' => ["> # h\n> {.c\n>  .d}\nx", "<blockquote>\n$heading\n</blockquote>\n<p>x</p>\n"],
            'open attribute line' => ["> {.c\nx", "<blockquote>\n<p>{.c</p>\n</blockquote>\n<p>x</p>\n"],
            'attribute line that turned into text' => ["> {.c\n> y\nx", "<blockquote>\n<p>{.c\ny\nx</p>\n</blockquote>\n"],
            'indented comment marker after an open attribute line' => ["> {.c\n %%%\nx", "<blockquote>\n<p>{.c\n%%%\nx</p>\n</blockquote>\n"],
            'heading in a list item' => [
                "> - # h\nx",
                "<blockquote>\n<ul>\n<li>\n<h1 id=\"h-x\">h\nx</h1>\n</li>\n</ul>\n</blockquote>\n",
            ],
            'fence line inside a paragraph is text' => ["> a\n> ~~~\nx", "<blockquote>\n<p>a\n~~~\nx</p>\n</blockquote>\n"],
            'closed fence, then text' => ["> - ~~~\n>   c\n>   ~~~\n> a\nx", "<blockquote>\n<ul>\n<li>\n<pre><code>c\n</code></pre>\n</li>\n</ul>\n<p>a\nx</p>\n</blockquote>\n"],
            'table' => ["> | a |\nx", "<blockquote>\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</blockquote>\n<p>x</p>\n"],
            'comment marker as a definition term' => [
                "> : %%%\nx",
                "<blockquote>\n<dl>\n<dt>%%%\nx</dt>\n<dd>\n</dd>\n</dl>\n</blockquote>\n",
            ],
            'open brace keeps a comment marker in the paragraph' => ["> a{b\n> %%%\nx", "<blockquote>\n<p>a{b\n%%%\nx</p>\n</blockquote>\n"],
        ];
    }

    public function testIndentedCommentMarkerStaysInsideAFootnote(): void
    {
        $html = (new DjotConverter())->convert("> [^note]: a\n>    %%%\n   tail\n\nref[^note]");

        $this->assertStringContainsString("<p>a\n%%%\ntail<a href=\"#fnref1\"", $html);
        $this->assertStringNotContainsString('<p>tail</p>', $html);
    }

    public function testIndentedCommentMarkerInAnItemInsideADiv(): void
    {
        $this->assertSame(
            "<blockquote>\n<div class=\"note\">\n<ul>\n<li>\na\n%%%\ntail\n</li>\n</ul>\n</div>\n</blockquote>\n",
            (new DjotConverter(nestedBlocksInLists: true))->convert("> :::note\n> - a\n %%%\ntail\n> :::"),
        );
    }

    public function testTabReachesTheContentColumnOfAnItem(): void
    {
        $this->assertSame(
            "<blockquote>\n<ul>\n<li>\na\n<div class=\"note\">\n</div>\n</li>\n</ul>\n</blockquote>\n<p>tail</p>\n",
            (new DjotConverter(blocksInterruptParagraphs: true))->convert("> - a\n> \t::: note\n> \t:::\ntail"),
        );
    }

    public function testNestedBlockOptionOpensAFenceInAnItem(): void
    {
        $converter = new DjotConverter(nestedBlocksInLists: true);

        $this->assertSame(
            "<blockquote>\n<ul>\n<li>\nb\n<pre><code></code></pre>\n</li>\n</ul>\n</blockquote>\n<p>x</p>\n",
            $converter->convert("> - b\n>   ~~~\nx"),
        );
    }

    public function testCustomBlocksRunOncePerQuote(): void
    {
        $converter = new DjotConverter();
        $calls = 0;
        $converter->getParser()->addBlockPattern(
            '/^!!! /',
            function (array $lines, int $start, Node $parent, BlockParser $parser) use (&$calls): int {
                $calls++;
                $parent->appendChild(new Div());

                return 1;
            },
        );
        $converter->convert("> > !!! a\n> > b\nc\n> d\ne\n");

        $this->assertSame(1, $calls);
    }
}
