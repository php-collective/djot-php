<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Empty-label references in quotes and whitespace-only lines in item code (as djot.js),
 * trailing tabs trimmed from cells (djot.js keeps them, see jgm/djot.js#176), and captions,
 * footnotes, terms, reference definitions and block attributes as djot.js reads them.
 */
class ConformanceFollowupsTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testOutput(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
        $this->assertSame($expected, (new DjotConverter(warnings: true))->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'reference definition with an empty label in a quote' => [
                "> []: p\npara\n",
                "<blockquote>\n</blockquote>\n<p>para</p>\n",
            ],
            'reference definition with an empty label after quoted text' => [
                "> x\n>\n> []: <u>\nr\n",
                "<blockquote>\n<p>x</p>\n</blockquote>\n<p>r</p>\n",
            ],
            'tab after an escaped space in a cell is trimmed' => [
                "| a\\ \t|\n",
                "<table>\n<tr>\n<td>a&nbsp;</td>\n</tr>\n</table>\n",
            ],
            'tab and spaces after the text of a cell are trimmed' => [
                "| a \t |\n",
                "<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'whitespace-only line in a raw block in a tight item' => [
                "- ``` =html\n  x\n   \n  y\n  ```\n",
                "<ul>\n<li>\nx\n \ny\n</li>\n</ul>\n",
            ],
            'whitespace-only line in a code block in a tight item' => [
                "- ```\n  x\n    \n  ```\n",
                "<ul>\n<li>\n<pre><code>x\n  \n</code></pre>\n</li>\n</ul>\n",
            ],
            'whitespace-only line in a code block in a loose item' => [
                "- a\n\n  ```\n  x\n     \n  y\n  ```\n",
                "<ul>\n<li>\n<p>a</p>\n<pre><code>x\n   \ny\n</code></pre>\n</li>\n</ul>\n",
            ],
            'whitespace-only line in a raw block in a loose item' => [
                "- a\n\n  ``` =html\n  x\n    \n  y\n  ```\n",
                "<ul>\n<li>\n<p>a</p>\nx\n  \ny\n</li>\n</ul>\n",
            ],
            'caption after a caret and a tab' => [
                "| a |\n^\tcap\n",
                "<table>\n<caption>cap</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'caption that goes on with a pipe' => [
                "| a |\n^ cap\n|\n",
                "<table>\n<caption>cap\n|</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'caption that goes on with a table row' => [
                "| a |\n^ cap\n| b |\n",
                "<table>\n<caption>cap\n| b |</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'indented caption line' => [
                "| a |\n^ cap\n  more\n\tend\n",
                "<table>\n<caption>cap\nmore\nend</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'lazy line after a table row in a quoted caption' => [
                "> | a |\n> ^ cap\n> | b |\ntail\n",
                "<blockquote>\n<table>\n<caption>cap\n| b |\ntail</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</blockquote>\n",
            ],
            'code over an indented caption line' => [
                "| a |\n^ `a\n b`\n",
                "<table>\n<caption><code>a\nb</code></caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'attributes before a footnote do not reach the next block' => [
                "{.x}\n[^a]:\n---\n",
                "<hr>\n",
            ],
            'attributes before a footnote with two blocks do not reach the next block' => [
                "{.x}\n[^a]: a\n\n  b\n# h\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'attributes before a used footnote' => [
                "t[^a]\n\n{.x}\n[^a]: a\n\npara\n",
                "<p>t<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<p>para</p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>a<a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'unfinished attribute key continues a term' => [
                ": x\n{a\n",
                "<dl>\n<dt>x\n{a</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'unfinished attribute key continues a term with a definition' => [
                ": x\n{a\n\n  d\n",
                "<dl>\n<dt>x\n{a</dt>\n<dd>\n<p>d</p>\n</dd>\n</dl>\n",
            ],
            'braced markup continues a term' => [
                ": x\n{=a=} b\n",
                "<dl>\n<dt>x\n<mark>a</mark> b</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'open attribute line ends a term' => [
                ": x\n{a=b\n",
                "<dl>\n<dt>x</dt>\n<dd>\n</dd>\n</dl>\n<p>{a=b</p>\n",
            ],
            'open attribute block ends a term' => [
                ": x\n{a=b\n c=d}\ny\n",
                "<dl>\n<dt>x</dt>\n<dd>\n</dd>\n</dl>\n<p a=\"b\" c=\"d\">y</p>\n",
            ],
            'empty attribute line ends a term' => [
                ": x\n{}\n",
                "<dl>\n<dt>x</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'reference continuation that ends in a colon' => [
                "[x]:\n []:\n\n[x][]\n",
                "<p><a href=\"[]:\">x</a></p>\n",
            ],
            'reference continuation shaped like a definition' => [
                "[x]: a\n [y]:\n b\n\n[x][] [y][]\n",
                "<p><a href=\"a[y]:b\">x</a> <a>y</a></p>\n",
            ],
            'indented definition with a target is its own' => [
                "[x]:\n [y]: b\n\n[x][] [y][]\n",
                "<p><a href=\"\">x</a> <a href=\"b\">y</a></p>\n",
            ],
            'unindented definition is its own' => [
                "[x]:\n[y]:\n\n[x][] [y][]\n",
                "<p><a href=\"\">x</a> <a href=\"\">y</a></p>\n",
            ],
            'reference continuation in a quote' => [
                "> [x]:\n>  [y]:\n\n[x][]\n",
                "<blockquote>\n</blockquote>\n<p><a href=\"[y]:\">x</a></p>\n",
            ],
            'numeric attribute name before a paragraph' => [
                "{0=x}\na\n",
                "<p 0=\"x\">a</p>\n",
            ],
            'numeric attribute name over two lines' => [
                "{0=x\n b=c}\na\n",
                "<p 0=\"x\" b=\"c\">a</p>\n",
            ],
            'numeric attribute name after a list' => [
                "- a\n{0=x}\nb\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p 0=\"x\">b</p>\n",
            ],
            'non-ASCII id before a paragraph' => [
                "{#é}\na\n",
                "<p id=\"é\">a</p>\n",
            ],
            'non-ASCII id over two lines' => [
                "{#é\n .b}\na\n",
                "<p id=\"é\" class=\"b\">a</p>\n",
            ],
            'non-ASCII class stays text' => [
                "{.é}\na\n",
                "<p>{.é}\na</p>\n",
            ],
            'no-break space in an id stays text' => [
                "{#a b}\na\n",
                "<p>{#a b}\na</p>\n",
            ],
        ];
    }

    public function testCaptionTakesTheAttributesBeforeIt(): void
    {
        $document = (new DjotConverter())->parse("| a |\n{#c .d}\n^ cap\n---\n\n***\n");
        $table = $document->getChildren()[0];
        self::assertInstanceOf(Table::class, $table);

        self::assertSame(['id' => 'c', 'class' => 'd'], $table->getCaption()?->getAttributes());
        self::assertSame([], $document->getChildren()[1]->getAttributes());
    }

    public function testFootnoteTakesTheAttributesBeforeIt(): void
    {
        $document = (new DjotConverter())->parse("{.x}\n[^a]: note\n---\n");
        $footnotes = array_values(array_filter($document->getChildren(), static fn ($node): bool => $node instanceof Footnote));

        self::assertCount(1, $footnotes);
        self::assertSame(['class' => 'x'], $footnotes[0]->getAttributes());
    }

    public function testQuoteCaptionAfterACaretAndATab(): void
    {
        $converter = new DjotConverter();

        self::assertSame($converter->convert("> q\n^ cap\n"), $converter->convert("> q\n^\tcap\n"));
    }

    public function testNestedQuoteCaptionAfterACaretAndATabTakesALazyLine(): void
    {
        $converter = new DjotConverter();
        $expected = $converter->convert("> > q\n> ^ cap\n> | b |\ntail\n");

        self::assertStringContainsString("<figcaption>cap\n| b |\ntail</figcaption>", $expected);
        self::assertSame($expected, $converter->convert("> > q\n> ^\tcap\n> | b |\ntail\n"));
    }

    public function testCommentOnlyAttributesBeforeAFootnoteStayOutOfItsDiv(): void
    {
        $document = (new DjotConverter())->parse("{ %x% }\n[^a]: ::: note\n  text\n  :::\n");
        $footnotes = array_values(array_filter($document->getChildren(), static fn ($node): bool => $node instanceof Footnote));

        self::assertCount(1, $footnotes);
        $div = $footnotes[0]->getChildren()[0];
        self::assertInstanceOf(Div::class, $div);
        self::assertStringNotContainsString('%x%', (string)$div->getSource());
    }

    /**
     * @param string $djot Document with `{C}` for the character after the caret.
     */
    #[DataProvider('caretLineProvider')]
    public function testCaretAndTabReadLikeCaretAndSpace(string $djot): void
    {
        $converter = new DjotConverter();
        $space = $converter->convert(str_replace('{C}', ' ', $djot));
        $tab = $converter->convert(str_replace('{C}', "\t", $djot));

        self::assertSame($space, str_replace("^\t", '^ ', $tab));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function caretLineProvider(): array
    {
        return [
            'after a quote in an item' => ["- > q\n^{C}cap\n"],
            'after a quote in an item, indented' => ["- > q\n  ^{C}cap\n"],
            'after a quote in an item, one column' => ["- > q\n ^{C}cap\n"],
            'after a quote in an item in a quote' => ["> - > q\n> ^{C}cap\n> | b |\ntail\n"],
            'after an item' => ["- a\n^{C}cap\ntail\n"],
            'after an item in a quote' => ["> - a\n> ^{C}cap\n> | b |\ntail\n"],
            'in the marker column of an indented item' => ["  - a\n  ^{C}cap\n> q\n"],
            'left of the marker of an indented item' => ["  - ::: d\n    x\n ^{C}cap\n"],
            'after a table in an item' => ["- | a |\n^{C}cap\n"],
            'after an image in an item' => ["- ![a](u)\n^{C}cap\n"],
            'after an image and a blank line in an item' => ["- ![a](u)\n\n  ^{C}cap\n"],
            'after code in an item' => ["- ```\n  x\n  ```\n^{C}cap\n"],
            'after a quote in a div' => ["::: d\n> q\n^{C}cap\n:::\n"],
            'after a quote in a definition' => [": t\n\n  > q\n^{C}cap\n"],
            'after a definition' => [": t\n\n  d\n^{C}cap\n"],
            'after an image in a definition' => [": t\n\n  ![a](u)\n^{C}cap\n"],
            'after a div in an item in a quote' => ["> - ::: d\n>   x\n  ^{C}cap\n"],
            'after a quote in a footnote' => ["t[^a]\n\n[^a]: > q\n^{C}cap\n"],
            'after a footnote' => ["t[^a]\n\n[^a]: note\n^{C}cap\n"],
            'after a heading' => ["# h\n^{C}cap\n"],
            'after a heading in a quote' => ["> # h\n> ^{C}cap\ntail\n"],
        ];
    }

    public function testCaretAndTabInAParagraphIsText(): void
    {
        $converter = new DjotConverter();

        self::assertSame("<p>t\n^\tcap</p>\n", $converter->convert("t\n^\tcap\n"));
        self::assertSame("<p><img alt=\"a\" src=\"u\">\n^\tcap</p>\n", $converter->convert("![a](u)\n^\tcap\n"));
    }
}
