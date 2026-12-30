<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Node\Document;
use Djot\Parser\BlockParser;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A container holds a line by the column its text has in the source, as in djot.js.
 */
class SourceColumnTest extends TestCase
{
    /**
     * An item left of its list's first item holds no line up to the first item's column.
     */
    #[DataProvider('provideSiblingOfIndentedItem')]
    public function testSiblingOfIndentedItem(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSiblingOfIndentedItem(): array
    {
        return [
            'thematic break at the first item column' => [
                " - a\n- b\n ---\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<hr>\n",
            ],
            'list in a definition body' => [
                ": t\n\n  - a\n - b\n\n  - c\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n<ul>\n<li>\nc\n</li>\n</ul>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'heading after an outdented sibling' => [
                ": t\n\n  - a\n - b\n  # h\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n",
            ],
            'marker at the first item column' => [
                " - a\n- b\n - c\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n- c\n</li>\n</ul>\n",
            ],
            'line past the first item column' => [
                " - a\n- b\n  ---\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n—\n</li>\n</ul>\n",
            ],
        ];
    }

    /**
     * The indentation of a quote marker counts for the columns of the text after it.
     */
    #[DataProvider('provideDifferentlyIndentedQuoteMarkers')]
    public function testDifferentlyIndentedQuoteMarkers(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideDifferentlyIndentedQuoteMarkers(): array
    {
        return [
            'marker further right' => [
                ">  - b\n >  : t2\n",
                "<blockquote>\n<ul>\n<li>\nb\n: t2\n</li>\n</ul>\n</blockquote>\n",
            ],
            'nested quotes' => [
                "> >   - [ ] task\n>~~~\n    > >   :::\n",
                "<blockquote>\n<blockquote>\n<ul class=\"task-list\">\n<li>\n<input disabled=\"\" type=\"checkbox\"/>\ntask\n&gt;~~~\n:::\n</li>\n</ul>\n</blockquote>\n</blockquote>\n",
            ],
            'marker further left' => [
                " > - b\n> - c\n",
                "<blockquote>\n<ul>\n<li>\nb\n</li>\n<li>\nc\n</li>\n</ul>\n</blockquote>\n",
            ],
            'code content' => [
                "> - ~~~\n >    x\n>   ~~~\n",
                "<blockquote>\n<ul>\n<li>\n<pre><code>  x\n</code></pre>\n</li>\n</ul>\n</blockquote>\n",
            ],
        ];
    }

    /**
     * An indented block below an empty term is the definition body.
     */
    #[DataProvider('provideBlockBelowEmptyTerm')]
    public function testBlockBelowEmptyTerm(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideBlockBelowEmptyTerm(): array
    {
        return [
            'list' => [
                ":\n  - a\n",
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'quote' => [
                ":\n  > q\n",
                "<dl>\n<dt></dt>\n<dd>\n<blockquote>\n<p>q</p>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'heading' => [
                ":\n  # h\n",
                "<dl>\n<dt></dt>\n<dd>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n",
            ],
            'fence' => [
                ":\n  ~~~\n  x\n  ~~~\n",
                "<dl>\n<dt></dt>\n<dd>\n<pre><code>x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'table' => [
                ":\n  | x |\n",
                "<dl>\n<dt></dt>\n<dd>\n<table>\n<tr>\n<td>x</td>\n</tr>\n</table>\n</dd>\n</dl>\n",
            ],
            'text stays the term' => [
                ":\n  text\n",
                "<dl>\n<dt>text</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
        ];
    }

    /**
     * A bare marker and a sublist on the marker line keep the relative indentation of the lines below.
     */
    #[DataProvider('provideBodyOfBareMarker')]
    public function testBodyOfBareMarker(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideBodyOfBareMarker(): array
    {
        return [
            'list' => [
                "-\n - a\n  - b\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'code' => [
                "-\n ~~~\n  x\n ~~~\n",
                "<ul>\n<li>\n<pre><code> x\n</code></pre>\n</li>\n</ul>\n",
            ],
            'marker-line sublist' => [
                "- - x\n - a\n  - b\n",
                "<ul>\n<li>\n<ul>\n<li>\nx\n</li>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'attribute line' => [
                "-\n  {.c}\n - b\n",
                "<ul>\n<li>\n<ul class=\"c\">\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'ordered marker' => [
                "1.\n - a\n  - b\n",
                "<ol>\n<li>\n<ul>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ol>\n",
            ],
            'marker-line sublist, two levels' => [
                "- - - x\n   - a\n  - b\n",
                "<ul>\n<li>\n<ul>\n<li>\n<ul>\n<li>\nx\n</li>\n<li>\na\n</li>\n</ul>\n</li>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
        ];
    }

    /**
     * A line held by its marker says nothing about the next line at its column.
     */
    #[DataProvider('provideLineThatRepeatsThePrefix')]
    public function testLineThatRepeatsThePrefix(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideLineThatRepeatsThePrefix(): array
    {
        return [
            'text after a marker' => [
                ">   - a\n> - b\n>   - c\n>   ---\nlazy\n",
                "<blockquote>\n<ul>\n<li>\na\n</li>\n<li>\nb\n- c\n</li>\n</ul>\n<hr>\n</blockquote>\n<p>lazy</p>\n",
            ],
        ];
    }

    /**
     * A tab across the column of the body counts as stripped whole.
     */
    #[DataProvider('provideTabBelowBareMarker')]
    public function testTabBelowBareMarker(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideTabBelowBareMarker(): array
    {
        return [
            'code' => [
                "-\n ~~~\n\tx\n ~~~\n",
                "<ul>\n<li>\n<pre><code>x\n</code></pre>\n</li>\n</ul>\n",
            ],
            'list' => [
                "-\n - a\n\t- b\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
        ];
    }

    /**
     * Columns count UTF-16 code units, not bytes.
     */
    #[DataProvider('provideNonAsciiFootnoteLabel')]
    public function testNonAsciiFootnoteLabel(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideNonAsciiFootnoteLabel(): array
    {
        return [
            'two bytes' => [
                "a[^é]\n\n[^é]: ~~~\n       x\n  ~~~\n",
                "<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<pre><code> x\n</code></pre>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'same length in ASCII' => [
                "a[^e]\n\n[^e]: ~~~\n       x\n  ~~~\n",
                "<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<pre><code> x\n</code></pre>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'outside the BMP' => [
                "a[^😀]\n\n[^😀]: ~~~\n         x\n  ~~~\n",
                "<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<pre><code>  x\n</code></pre>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'braces in the label' => [
                "a[^b.{c}]\n\n[^b.{c}]: ~~~\n             x\n  ~~~\n",
                "<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<pre><code>   x\n</code></pre>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
        ];
    }

    public function testBlankLineEndsAttributesInAnItem(): void
    {
        $html = (new DjotConverter())->convert("- [x] intro\n\n  {.a\n\n   .b}\n  hi\n");

        $this->assertStringContainsString('{.a', $html);
        $this->assertStringNotContainsString('class="a b"', $html);
    }

    public function testLazyLineLeavesNoColumnForTheNextContent(): void
    {
        $parser = new BlockParser();
        $parser->parseBlockContent(new Document(), ['> text', ' %%%']);
        $document = new Document();
        $parser->parseBlockContent($document, ['- c', '', '  - d']);

        $this->assertSame(
            "<ul>\n<li>\nc\n<ul>\n<li>\nd\n</li>\n</ul>\n</li>\n</ul>\n",
            (new HtmlRenderer())->render($document),
        );
    }

    public function testInnermostItemDecidesBelowAWideOuterMarker(): void
    {
        $this->assertSame(
            "<blockquote>\n<ol start=\"100\">\n<li>\n<ul>\n<li>\na\n<hr>\n</li>\n</ul>\n</li>\n</ol>\n</blockquote>\n<p>lazy</p>\n",
            (new DjotConverter(blocksInterruptParagraphs: true))->convert("> 100.\n>  - a\n>    ---\nlazy\n"),
        );
    }
}
