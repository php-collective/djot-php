<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Parser\BlockParser;
use Djot\Parser\Utility\IndentationHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for tab character handling in djot parsing.
 *
 * Related to upstream issue: https://github.com/jgm/djot/issues/255
 * The djot spec doesn't explicitly define tab handling, so these tests
 * document current behavior for reference.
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
        $input = "- Level 1\n\t\t- Level 2";
        $result = $converter->convert($input);

        $this->assertSame(2, substr_count($result, '<ul>'));
    }

    public function testNestedBlockquoteWithTabsNoBlankLine(): void
    {
        $converter = DjotConverter::withNestedBlocksInLists();
        $input = "- Level 1\n\t\t> quoted\n\t\t> continued";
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
     * A tab before a heading marker is indentation (matches djot.js).
     */
    public function testHeadingWithLeadingTab(): void
    {
        $this->assertSame(
            "<section id=\"Heading\">\n<h1>Heading</h1>\n</section>\n",
            $this->converter->convert("\t# Heading"),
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
            'tab-indented definition marker keeps the attributes' => [
                "{#anchor}\n\t:\tterm\n",
                "<p id=\"anchor\">:\tterm</p>\n",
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function tabColumnProvider(): array
    {
        return [
            'tab under a one-space item leaves the list' => [
                " - a\n\n\tb",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>b</p>\n",
            ],
            'two tabs under a two-space item leave the list' => [
                "  - a\n\n\t\tb",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>b</p>\n",
            ],
            'tab under an unindented item stays in it' => [
                "- a\n\n\tb",
                "<ul>\n<li>\n<p>a</p>\n<p>b</p>\n</li>\n</ul>\n",
            ],
            'bare marker over a tab-indented sublist' => [
                "-\n\t- a\n\t\t- b\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'bare marker over a tab-indented sublist after a blank line' => [
                "-\n\t- a\n\n\t\t- b\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n<ul>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'braced insert under a marker-line sublist' => [
                "- - a\n\t\t{+added+}\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n<ins>added</ins>\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'braced insert under an item' => [
                "- a\n  {+added+}\n",
                "<ul>\n<li>\na\n<ins>added</ins>\n</li>\n</ul>\n",
            ],
            'marker-line sublist with a tab-indented sibling and lazy marker' => [
                "- - x\n\t- a\n\t\t- b\n",
                "<ul>\n<li>\n<ul>\n<li>\nx\n</li>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'marker-line sublist with a space-indented sibling and lazy marker' => [
                "- - x\n - a\n  - b\n",
                "<ul>\n<li>\n<ul>\n<li>\nx\n</li>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'bare marker with an attribute line before a tab-indented sublist' => [
                "-\n  {.c}\n\t- b\n",
                "<ul>\n<li>\n<ul class=\"c\">\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'bare marker with an attribute line before a space-indented sublist' => [
                "-\n  {.c}\n - b\n",
                "<ul>\n<li>\n<ul class=\"c\">\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'bare marker over a space-indented sublist' => [
                "-\n - a\n  - b\n",
                "<ul>\n<li>\n<ul>\n<li>\na\n- b\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'bare marker over a tab-indented fence' => [
                "-\n\t~~~\n\t x\n\t~~~\n",
                "<ul>\n<li>\n<pre><code> x\n</code></pre>\n</li>\n</ul>\n",
            ],
            'bare marker over a space-indented fence' => [
                "-\n ~~~\n  x\n ~~~\n",
                "<ul>\n<li>\n<pre><code> x\n</code></pre>\n</li>\n</ul>\n",
            ],
            'fence on a definition marker line closed by a tab' => [
                ": ~~~\n  x\n\t~~~\n",
                "<dl>\n<dt></dt>\n<dd>\n<pre><code>x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'definition body indented by one tab keeps its relative indent' => [
                ": t\n\n\t- b\n\n\t text",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>b</p>\n<p>text</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'tab and space under a one-space body line' => [
                ": t\n\n - b\n\n\t text",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>b</p>\n<p>text</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition body fence with a tab and a space in either order' => [
                ": a\n\n\t ~~~\n \tfoo\n  ~~~",
                "<dl>\n<dt>a</dt>\n<dd>\n<pre><code>foo\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'definition body code keeps the spaces after a tab' => [
                ": t\n\n\t```\n\t x\n\t```",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'tab-indented sublist next to a space-indented marker' => [
                "> - x\n\n\t- a\n  \n - a\n  > - q",
                "<blockquote>\n<ul>\n<li>\nx\n</li>\n</ul>\n</blockquote>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<p>a\n&gt; - q</p>\n</li>\n</ul>\n",
            ],
        ];
    }

    /**
     * A tab in the indentation counts as one column, as in djot.js.
     */
    #[DataProvider('tabColumnProvider')]
    public function testTabCountsAsOneColumn(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($input));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nestingModeTabProvider(): array
    {
        return [
            'tab-indented siblings' => ["\t\t- a\n\t\t- b"],
            'one tab under a bullet' => ["- a\n\t- b"],
            'two tabs under a bullet' => ["- a\n\t\t- b"],
            'marker-line sublist' => ["- - a\n\t- b"],
            'attribute line before a sublist' => ["- a\n\t{.foo}\n\t- b"],
            'tab-indented item and a space-indented sublist' => ["\t- a\n   - b"],
        ];
    }

    /**
     * The list nesting modes read a tab as one column too, the same as a space.
     */
    #[DataProvider('nestingModeTabProvider')]
    public function testNestingModesReadATabAsOneSpace(string $djot): void
    {
        $converter = new DjotConverter(parser: new BlockParser(nestedListsWithoutBlankLine: true));

        $this->assertSame(
            $converter->convert(str_replace("\t", ' ', $djot)),
            $converter->convert($djot),
        );
    }

    public function testTabIndentedFootnoteKeepsItsSublistColumns(): void
    {
        $this->assertStringContainsString(
            "<li id=\"fn1\">\n<ul>\n<li>\na\n- b\n</li>\n</ul>\n",
            $this->converter->convert("x[^n]\n\n\t[^n]:\n\t - a\n\t  - b\n"),
        );
    }

    public function testIndentedTableParsesAsUnindented(): void
    {
        $table = "| `foo |\n+ bar` |\n";

        $this->assertSame(
            $this->converter->convert($table),
            $this->converter->convert(" | `foo |\n + bar` |\n"),
        );
        $this->assertSame(
            $this->converter->convert($table),
            $this->converter->convert("\t| `foo |\n\t+ bar` |\n"),
        );
    }

    public function testCreatedTabIndentMeasuresItsWidth(): void
    {
        $this->assertTrue(IndentationHelper::hasMinIndent(IndentationHelper::createIndent(2, true), 2));
        $this->assertSame(3, IndentationHelper::getLeadingSpaces(IndentationHelper::createIndent(3, true)));
        $this->assertSame('', IndentationHelper::stripLeadingIndent(IndentationHelper::createIndent(4, true), 4));
    }
}
