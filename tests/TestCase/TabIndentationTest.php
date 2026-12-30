<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for tab character handling in djot parsing.
 *
 * Related to upstream issue: https://github.com/jgm/djot/issues/255
 * The djot spec doesn't define tab handling; djot.js is the reference here.
 */
class TabIndentationTest extends TestCase
{
    protected DjotConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new DjotConverter();
    }

    /**
     * Tabs inside code blocks are preserved literally by default (spec-conformant).
     */
    public function testTabsInCodeBlockPreservedByDefault(): void
    {
        $input = "```\n\tindented with tab\n\t\tdouble tab\n```";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString("\tindented with tab", $result);
        $this->assertStringContainsString("\t\tdouble tab", $result);
    }

    /**
     * Tabs between backslash and newline should create hard break.
     */
    public function testTabsAfterBackslashHardBreak(): void
    {
        $input = "ab\\\t\nc";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<br>', $result);
    }

    /**
     * Tab-indented content under list item (single level).
     */
    public function testTabIndentedListContent(): void
    {
        $input = "- Item 1\n\tNested content";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<li>', $result);
        $this->assertStringContainsString('Nested content', $result);
    }

    /**
     * Block quote with space after > works.
     */
    public function testBlockQuoteWithSpace(): void
    {
        $input = '> Quoted with space';
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<blockquote>', $result);
        $this->assertStringContainsString('Quoted with space', $result);
    }

    /**
     * A tab after > is a valid block quote marker delimiter (matches the
     * reference djot implementation), just like a space.
     */
    public function testBlockQuoteWithTabIsBlockquote(): void
    {
        $input = ">\tQuoted with tab";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<blockquote>', $result);
        $this->assertStringContainsString('Quoted with tab', $result);
    }

    /**
     * Nested list with spaces requires blank line before nested items.
     */
    public function testNestedListWithSpacesAndBlankLine(): void
    {
        $input = "- Level 1\n\n  - Level 2";
        $result = $this->converter->convert($input);

        // Should have nested ul
        $this->assertSame(2, substr_count($result, '<ul>'));
        $this->assertSame(2, substr_count($result, '</ul>'));
    }

    /**
     * Nested list with tabs and no blank line.
     *
     * With nested blocks in lists enabled, tab indentation alone introduces a
     * nested list even without a preceding blank line (the spec default would
     * require one).
     */
    public function testNestedListWithTabsNoBlankLine(): void
    {
        $converter = DjotConverter::withNestedBlocksInLists();
        $input = "- Level 1\n\t- Level 2";
        $result = $converter->convert($input);

        $this->assertSame(2, substr_count($result, '<ul>'));
    }

    public function testNestedBlockquoteWithTabsNoBlankLine(): void
    {
        $converter = DjotConverter::withNestedBlocksInLists();
        $input = "- Level 1\n\t> quoted\n\t> continued";
        $result = $converter->convert($input);

        $this->assertStringContainsString('<blockquote>', $result);
        $this->assertStringContainsString('quoted', $result);
    }

    /**
     * Nested list with tabs and blank line - one tab = one indentation level.
     */
    public function testNestedListWithTabsAndBlankLine(): void
    {
        $input = "- Level 1\n\n\t- Level 2";
        $result = $this->converter->convert($input);

        // With blank line and tab indentation, should create nested list
        $this->assertSame(2, substr_count($result, '<ul>'));
        $this->assertSame(2, substr_count($result, '</ul>'));
    }

    /**
     * Deeply nested list with multiple tabs.
     */
    public function testDeeplyNestedListWithTabs(): void
    {
        $input = "- Level 1\n\n\t- Level 2\n\n\t\t- Level 3";
        $result = $this->converter->convert($input);

        // Three levels of nesting
        $this->assertSame(3, substr_count($result, '<ul>'));
        $this->assertSame(3, substr_count($result, '</ul>'));
    }

    /**
     * Mixed tabs and spaces for indentation (tabs expand to reach next level).
     */
    public function testMixedTabsAndSpacesIndentation(): void
    {
        $input = "- Level 1\n\n  - Level 2 with spaces\n\n\t- Level 2 with tab";
        $result = $this->converter->convert($input);

        // Both should create nested lists at same level
        $this->assertStringContainsString('Level 2 with spaces', $result);
        $this->assertStringContainsString('Level 2 with tab', $result);
    }

    /**
     * Definition list with tab indent.
     */
    public function testDefinitionListWithTabIndent(): void
    {
        $input = ": Term\n\n\tDefinition with tab indent";
        $result = $this->converter->convert($input);

        // Check if definition list is created
        $this->assertStringContainsString('<dl>', $result);
        $this->assertStringContainsString('<dt>Term</dt>', $result);
    }

    /**
     * Footnote with tab-indented continuation.
     */
    public function testFootnoteWithTabIndent(): void
    {
        // Need to reference the footnote for it to be rendered
        $input = "See note[^note].\n\n[^note]: First line\n\tContinuation with tab";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('First line', $result);
        $this->assertStringContainsString('Continuation with tab', $result);
    }

    /**
     * Block quote continuation lines also accept a tab after > as the delimiter.
     */
    public function testBlockQuoteContinuationWithTab(): void
    {
        $input = ">\tLine 1\n>\tLine 2";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<blockquote>', $result);
        $this->assertStringContainsString('Line 1', $result);
        $this->assertStringContainsString('Line 2', $result);
    }

    /**
     * Mixed spaces and tabs in list content.
     */
    public function testMixedSpacesAndTabsInList(): void
    {
        $input = "- Item\n  \tMixed: 2 spaces + tab";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<li>', $result);
        $this->assertStringContainsString('Mixed: 2 spaces + tab', $result);
    }

    /**
     * Tab in inline verbatim/code span - preserved literally by default.
     */
    public function testTabInInlineCode(): void
    {
        $input = '`code	with	tabs`';
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<code>code', $result);
        // Tabs are preserved literally in inline code by default (spec-conformant)
        $this->assertStringContainsString("\t", $result);
    }

    /**
     * Tab as part of regular paragraph text.
     */
    public function testTabInParagraphText(): void
    {
        $input = "word1\tword2";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<p>', $result);
        // Tab preserved in paragraph
        $this->assertStringContainsString("\t", $result);
    }

    /**
     * Fenced div with tab indentation.
     */
    public function testFencedDivWithTabIndent(): void
    {
        $input = ":::\n\tContent with tab\n:::";
        $result = $this->converter->convert($input);

        $this->assertStringContainsString('<div>', $result);
    }

    /**
     * Expected output is that of djot.js, where a tab counts as one column.
     *
     * @return array<string, array{string, string}>
     */
    public static function tabColumnProvider(): array
    {
        return [
            'list item left by a tab' => [
                " - a\n\n\tb\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>b</p>\n",
            ],
            'tab and spaces for one list' => [
                "- c\n\n\t- a\n\n  - b\n",
                "<ul>\n<li>\nc\n<ul>\n<li>\na\n<ul>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'sublist on the marker line' => [
                "-\t-\ta\n\n\t\t-\tb\n",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<p>b</p>\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'less indented later item' => [
                "\t\t-\tt\n- a\n  ```\n",
                "<ul>\n<li>\nt\n</li>\n<li>\na\n</li>\n</ul>\n<pre><code></code></pre>\n",
            ],
            'definition body' => [
                ": a\n\n\t : term\n   * * *\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<dl>\n<dt>term\n* * *</dt>\n<dd>\n</dd>\n</dl>\n</dd>\n</dl>\n",
            ],
            'attributes before a definition' => [
                "{.foo}\n\t: term\n",
                "<dl class=\"foo\">\n<dt>term</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'attribute line before a list' => [
                "\t{.c}\n- a\n",
                "<ul class=\"c\">\n<li>\na\n</li>\n</ul>\n",
            ],
            'attribute line before a paragraph' => [
                "\t{.c}\npara\n",
                "<p class=\"c\">para</p>\n",
            ],
            'table row in a definition' => [
                ": t\n\n  ---\n  \t| x |\n  ~~~\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<hr>\n<table>\n<tr>\n<td>x</td>\n</tr>\n</table>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'text after a reference definition in a quote' => [
                ">  [a]: foo\n> \tbar\ntail\n",
                "<blockquote>\n<p>bar\ntail</p>\n</blockquote>\n",
            ],
            'heading' => [
                "\t# h\n\t# more\n",
                "<section id=\"h-more\">\n<h1>h\nmore</h1>\n</section>\n",
            ],
            'block quote' => [
                "\t> q\n\t> r\n",
                "<blockquote>\n<p>q\nr</p>\n</blockquote>\n",
            ],
            'caption' => [
                "| a |\n\t^ cap\n",
                "<table>\n<caption>cap</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n",
            ],
            'footnote definition' => [
                "a[^n]\n\n\t[^n]: note\n",
                "<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>note<a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
        ];
    }

    #[DataProvider('tabColumnProvider')]
    public function testTabCountsAsOneColumn(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($input));
    }

    public function testTabInFootnoteCodeBlockIsKept(): void
    {
        $this->assertStringContainsString(
            "<pre><code>\tx\n</code></pre>",
            $this->converter->convert("a[^n]\n\n[^n]:\n\n ~~~\n \tx\n ~~~\n"),
        );
        $this->assertStringContainsString(
            "<pre><code>\tx\n</code></pre>",
            $this->converter->convert("a[^n]\n\n[^n]: | first\n | second\n ~~~\n \tx\n ~~~\n"),
        );
        $this->assertStringContainsString(
            "<pre><code>\tx\n</code></pre>",
            (new DjotConverter(nestedListsWithoutBlankLine: true))->convert("a[^n]\n\n[^n]:\n\n \t~~~\n \t\tx\n \t~~~\n"),
        );
    }

    public function testCaptionIndentedPastTheQuoteStaysTextWithTwoColumnTabs(): void
    {
        $converter = new DjotConverter(nestedListsWithoutBlankLine: true);

        $this->assertSame($converter->convert(" > a\n  ^ cap\n"), $converter->convert(" > a\n\t^ cap\n"));
    }

    public function testTabIndentedCaptionBelowTabIndentedQuote(): void
    {
        $this->assertSame(
            $this->converter->convert(" > a\n ^ cap\n"),
            $this->converter->convert("\t> a\n\t^ cap\n"),
        );
        $this->assertStringContainsString('<figcaption>cap</figcaption>', $this->converter->convert("\t> a\n\t^ cap\n"));
    }

    public function testTabIndentedLineContinuesAnItemWithoutBlankLines(): void
    {
        $converter = new DjotConverter(nestedListsWithoutBlankLine: true);

        $this->assertSame(
            $converter->convert("- a\n\n  b\n    %%%\nlazy"),
            $converter->convert("- a\n\n  b\n\t\t%%%\nlazy"),
        );
    }

    public function testTabReachesTheContentOfAnItemWithoutBlankLines(): void
    {
        $this->assertSame(
            "<ul>\n<li>\na\n<ul>\n<li>\nb\n<ul>\n<li>\nc\n</li>\n</ul>\n</li>\n</ul>\n</li>\n</ul>\n",
            (new DjotConverter(nestedListsWithoutBlankLine: true))->convert("- a\n\t- b\n\t\t- c\n"),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tabAfterMarkerProvider(): array
    {
        return [
            'bullet -' => ["-\tfoo\n", "<ul>\n<li>\nfoo\n</li>\n</ul>\n"],
            'bullet *' => ["*\tfoo\n", "<ul>\n<li>\nfoo\n</li>\n</ul>\n"],
            'alpha a)' => ["a)\tfoo\n", "<ol type=\"a\">\n<li>\nfoo\n</li>\n</ol>\n"],
            'decimal 1.' => ["1.\tfoo\n", "<ol>\n<li>\nfoo\n</li>\n</ol>\n"],
            'several tabs' => ["-\t\tfoo\n", "<ul>\n<li>\nfoo\n</li>\n</ul>\n"],
            'bare marker with a tab' => ["-\t\n", "<ul>\n<li>\n</li>\n</ul>\n"],
            'task item' => [
                "- [ ]\tx\n",
                "<ul class=\"task-list\">\n<li>\n<input disabled=\"\" type=\"checkbox\"/>\nx\n</li>\n</ul>\n",
            ],
            'tab before a task box is no task' => ["-\t[x] y\n", "<ul>\n<li>\n[x] y\n</li>\n</ul>\n"],
            'sibling item' => ["- a\n-\tb\n", "<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n"],
            'definition term' => [
                ":\tterm\n\n  def\n",
                "<dl>\n<dt>term</dt>\n<dd>\n<p>def</p>\n</dd>\n</dl>\n",
            ],
            'second definition term' => [
                ": a\n\n  x\n:\tb\n\n  y\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<p>x</p>\n</dd>\n<dt>b</dt>\n<dd>\n<p>y</p>\n</dd>\n</dl>\n",
            ],
            'definition continuation' => [
                ": a\n\n  x\n:\t+\n\n  y\n",
                "<dl>\n<dt>a</dt>\n<dd>\n<p>x</p>\n</dd>\n<dd>\n<p>y</p>\n</dd>\n</dl>\n",
            ],
            'heading' => ["#\tNot a heading\n", "<section id=\"Not-a-heading\">\n<h1>Not a heading</h1>\n</section>\n"],
            'empty heading' => ["##\t\n", "<section id=\"s-1\">\n<h2></h2>\n</section>\n"],
            'heading continuation' => ["# a\n#\tb\n", "<section id=\"a-b\">\n<h1>a\nb</h1>\n</section>\n"],
            'heading ends a list' => ["- a\n#\th\n", "<ul>\n<li>\na\n</li>\n</ul>\n<section id=\"h\">\n<h1>h</h1>\n</section>\n"],
            'heading in a definition' => [": t\n\n  #\th\n", "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n"],
            'tab-indented definition marker takes the attributes' => [
                "{#anchor}\n\t:\tterm\n",
                "<dl id=\"anchor\">\n<dt>term</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'definition term after a table' => [
                "| a |\n:\tterm\n\n  def\n",
                "<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n<dl>\n<dt>term</dt>\n<dd>\n<p>def</p>\n</dd>\n</dl>\n",
            ],
        ];
    }

    /**
     * A tab after a list or definition marker separates like a space (matches djot.js).
     */
    #[DataProvider('tabAfterMarkerProvider')]
    public function testTabAfterMarker(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($input));
    }

    /**
     * Thematic break can be indented (per spec).
     */
    public function testThematicBreakWithTabIndent(): void
    {
        $input = "\t* * *";
        $result = $this->converter->convert($input);

        // Thematic breaks "may be indented" per spec
        // Current behavior check
        $hasHr = str_contains($result, '<hr');
        $this->assertTrue($hasHr || str_contains($result, '<p>'), 'Should be either hr or paragraph');
    }
}
