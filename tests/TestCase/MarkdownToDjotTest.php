<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownToDjotTest extends TestCase
{
    protected MarkdownToDjot $converter;

    protected function setUp(): void
    {
        $this->converter = new MarkdownToDjot();
    }

    public function testBoldDoubleAsterisk(): void
    {
        $markdown = 'This is **bold** text';
        $expected = 'This is *bold* text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBoldDoubleUnderscore(): void
    {
        $markdown = 'This is __bold__ text';
        $expected = 'This is *bold* text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testItalicSingleAsterisk(): void
    {
        $markdown = 'This is *italic* text';
        $expected = 'This is _italic_ text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testStrikethrough(): void
    {
        $markdown = 'This is ~~deleted~~ text';
        $expected = 'This is {-deleted-} text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testHighlight(): void
    {
        $markdown = 'This is ==highlighted== text';
        $expected = 'This is {=highlighted=} text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testSuperscript(): void
    {
        // ^text^ is already valid Djot, no conversion needed
        $markdown = 'E=mc^2^';
        $expected = 'E=mc^2^';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testSubscript(): void
    {
        // ~text~ is already valid Djot, no conversion needed
        $markdown = 'H~2~O';
        $expected = 'H~2~O';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMixedFormatting(): void
    {
        $markdown = 'This has **bold** and *italic* and ~~strike~~';
        $expected = 'This has *bold* and _italic_ and {-strike-}';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeSpanPreserved(): void
    {
        $markdown = 'Use `**not bold**` in code';
        $expected = 'Use `**not bold**` in code';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeBlockPreserved(): void
    {
        $markdown = "Normal **bold**\n\n```\n**not bold**\n```\n\nNormal **bold**";
        $expected = "Normal *bold*\n\n```\n**not bold**\n```\n\nNormal *bold*";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeBlockWithLanguage(): void
    {
        $markdown = "Some text\n\n```php\n\$x = **value**;\n```";
        $expected = "Some text\n\n```php\n\$x = **value**;\n```";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTildeFencedCodeBlock(): void
    {
        $markdown = "Some text\n\n~~~\n**not bold**\n~~~";
        $expected = "Some text\n\n~~~\n**not bold**\n~~~";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testLinksUnchanged(): void
    {
        $markdown = '[link text](https://example.com)';
        $expected = '[link text](https://example.com)';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testImagesUnchanged(): void
    {
        $markdown = '![alt text](image.png)';
        $expected = '![alt text](image.png)';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testSimpleListsUnchanged(): void
    {
        $markdown = "- item 1\n- item 2\n- item 3";
        $expected = "- item 1\n- item 2\n- item 3";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testNumberedListsUnchanged(): void
    {
        $markdown = "1. first\n2. second\n3. third";
        $expected = "1. first\n2. second\n3. third";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBlockquotesUnchanged(): void
    {
        $markdown = "> This is a quote\n> with multiple lines";
        $expected = "> This is a quote\n> with multiple lines";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testThematicBreakUnchanged(): void
    {
        $markdown = "Before\n\n---\n\nAfter";
        $expected = "Before\n\n---\n\nAfter";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBoldAndItalicCombined(): void
    {
        $markdown = 'This is ***bold and italic*** text';
        // **bold** becomes *bold*, then remaining *italic* becomes _italic_
        $expected = 'This is *_bold and italic_* text';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testNestedFormatting(): void
    {
        $markdown = '**bold with *italic* inside**';
        $expected = '*bold with _italic_ inside*';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testDjotBracedSyntaxUnchanged(): void
    {
        // Braced Djot syntax should remain unchanged
        $djot = 'This is {-delete-} and {=highlight=} and {^super^} and {~sub~}';

        $this->assertSame($djot, $this->converter->convert($djot));
    }

    public function testDjotSuperscriptUnchanged(): void
    {
        // Already in Djot format should not be double-wrapped
        $djot = 'E=mc{^2^}';

        $this->assertSame($djot, $this->converter->convert($djot));
    }

    public function testDjotSubscriptUnchanged(): void
    {
        // Already in Djot format should not be double-wrapped
        $djot = 'H{~2~}O';

        $this->assertSame($djot, $this->converter->convert($djot));
    }

    public function testEmptyString(): void
    {
        $this->assertSame('', $this->converter->convert(''));
    }

    public function testWhitespaceOnly(): void
    {
        $markdown = "   \n\n   ";
        $this->assertSame($markdown, $this->converter->convert($markdown));
    }

    public function testMultipleCodeSpans(): void
    {
        $markdown = 'Use `**bold**` and `*italic*` in code';
        $expected = 'Use `**bold**` and `*italic*` in code';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testInlineCodeNextToFormatting(): void
    {
        $markdown = '**bold** then `code` then *italic*';
        $expected = '*bold* then `code` then _italic_';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    // HTML tag to Djot conversion tests (for round-trip support)

    public function testHtmlMarkToHighlight(): void
    {
        $html = 'This is <mark>highlighted</mark> text';
        $expected = 'This is {=highlighted=} text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlInsToInsert(): void
    {
        $html = 'This is <ins>inserted</ins> text';
        $expected = 'This is {+inserted+} text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlDelToDelete(): void
    {
        $html = 'This is <del>deleted</del> text';
        $expected = 'This is {-deleted-} text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlSToDelete(): void
    {
        $html = 'This is <s>strikethrough</s> text';
        $expected = 'This is {-strikethrough-} text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlSupToSuperscript(): void
    {
        $html = 'E=mc<sup>2</sup>';
        $expected = 'E=mc^2^';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlSubToSubscript(): void
    {
        $html = 'H<sub>2</sub>O';
        $expected = 'H~2~O';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlEmToEmphasis(): void
    {
        $html = 'This is <em>emphasis</em> text';
        $expected = 'This is _emphasis_ text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlStrongToStrong(): void
    {
        $html = 'This is <strong>strong</strong> text';
        $expected = 'This is *strong* text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlBToBold(): void
    {
        $html = 'This is <b>bold</b> text';
        $expected = 'This is *bold* text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlIToItalic(): void
    {
        $html = 'This is <i>italic</i> text';
        $expected = 'This is _italic_ text';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlCodeToCode(): void
    {
        $html = 'Use the <code>convert</code> method';
        $expected = 'Use the `convert` method';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testHtmlTagsCaseInsensitive(): void
    {
        $html = '<MARK>highlight</MARK> and <SUP>super</SUP>';
        $expected = '{=highlight=} and ^super^';

        $this->assertSame($expected, $this->converter->convert($html));
    }

    public function testMathDollarToBacktick(): void
    {
        $markdown = 'Inline $E=mc^2$ math';
        $expected = 'Inline $`E=mc^2` math';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMathDollarNotCurrency(): void
    {
        // Currency like $5 should not be converted
        $markdown = 'It costs $5 or $100';
        $expected = 'It costs $5 or $100';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMathDollarComplexExpression(): void
    {
        $markdown = 'The formula $\\sum_{i=0}^{n} i$ works';
        $expected = 'The formula $`\\sum_{i=0}^{n} i` works';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMixedHtmlAndMarkdown(): void
    {
        $mixed = '**bold** and <mark>highlight</mark> and *italic*';
        $expected = '*bold* and {=highlight=} and _italic_';

        $this->assertSame($expected, $this->converter->convert($mixed));
    }

    public function testRoundTripHighlight(): void
    {
        // Simulates djot -> markdown -> djot conversion
        $html = '<mark>text</mark>';
        $djot = $this->converter->convert($html);

        $this->assertSame('{=text=}', $djot);
    }

    public function testRoundTripSuperSubscript(): void
    {
        $html = 'H<sub>2</sub>O and E=mc<sup>2</sup>';
        $djot = $this->converter->convert($html);

        $this->assertSame('H~2~O and E=mc^2^', $djot);
    }

    // =========================================================================
    // Blank Line Handling Tests - Djot requires blank lines around block elements
    // =========================================================================

    public function testHeadingFollowedByText(): void
    {
        // Djot requires blank line after heading when followed by text
        $markdown = "# Heading 1\nSome text here.";
        $expected = "# Heading 1\n\nSome text here.";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testHeadingFollowedByHeading(): void
    {
        // Consecutive headings don't need blank line between them
        $markdown = "# Heading 1\n## Heading 2\n### Heading 3";
        $expected = "# Heading 1\n## Heading 2\n### Heading 3";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTextFollowedByHeading(): void
    {
        // Djot requires blank line before heading when preceded by text
        $markdown = "Some text.\n# Heading";
        $expected = "Some text.\n\n# Heading";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMultipleHeadingsWithText(): void
    {
        $markdown = "# Heading 1\nText 1\n## Heading 2\nText 2";
        $expected = "# Heading 1\n\nText 1\n\n## Heading 2\n\nText 2";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeFencePrecededByText(): void
    {
        // Djot requires blank line before code fence
        $markdown = "Some text\n```\ncode\n```";
        $expected = "Some text\n\n```\ncode\n```";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeFenceFollowedByText(): void
    {
        // Djot requires blank line after code fence
        $markdown = "```\ncode\n```\nSome text";
        $expected = "```\ncode\n```\n\nSome text";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testCodeFencePreservedContent(): void
    {
        // Content inside code fence should not be modified
        $markdown = "```php\n# Not a heading\n- Not a list\n**Not bold**\n```";
        $expected = "```php\n# Not a heading\n- Not a list\n**Not bold**\n```";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTextFollowedByList(): void
    {
        // Djot requires blank line before list when preceded by text
        $markdown = "Some text\n- Item 1\n- Item 2";
        $expected = "Some text\n\n- Item 1\n- Item 2";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTextFollowedByNumberedList(): void
    {
        $markdown = "Some text\n1. First\n2. Second";
        $expected = "Some text\n\n1. First\n2. Second";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testNestedUnorderedList(): void
    {
        // Djot requires blank line before nested list content
        $markdown = "- Item 1\n- Item 2\n  - Nested 1\n  - Nested 2\n- Item 3";
        $expected = "- Item 1\n- Item 2\n\n  - Nested 1\n  - Nested 2\n- Item 3";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testNestedOrderedList(): void
    {
        // Djot requires blank line before nested list content
        $markdown = "1. First\n2. Second\n   1. Sub first\n   2. Sub second\n3. Third";
        $expected = "1. First\n2. Second\n\n   1. Sub first\n   2. Sub second\n3. Third";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testDeeplyNestedList(): void
    {
        $markdown = "- Level 1\n  - Level 2\n    - Level 3\n      - Level 4";
        // Each nested level gets a blank line before it
        $expected = "- Level 1\n\n  - Level 2\n\n    - Level 3\n\n      - Level 4";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testMixedNestedList(): void
    {
        $markdown = "- Unordered\n  1. Nested ordered 1\n  2. Nested ordered 2\n- Back to unordered";
        $expected = "- Unordered\n\n  1. Nested ordered 1\n  2. Nested ordered 2\n- Back to unordered";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTextFollowedByBlockquote(): void
    {
        $markdown = "Some text\n> Quote line";
        $expected = "Some text\n\n> Quote line";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBlockquoteAfterHeading(): void
    {
        // Heading already adds blank line after
        $markdown = "# Heading\n> Quote";
        $expected = "# Heading\n\n> Quote";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBlockquoteFollowedByList(): void
    {
        // Blank line required between blockquote and list
        $markdown = "> Quote\n- List item";
        $expected = "> Quote\n\n- List item";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testListFollowedByBlockquote(): void
    {
        // Blank line required between list and blockquote
        $markdown = "- List item\n> Quote";
        $expected = "- List item\n\n> Quote";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testExcessiveBlankLinesNormalized(): void
    {
        // Multiple blank lines should be normalized to max 2
        $markdown = "Line 1\n\n\n\n\nLine 2";
        $expected = "Line 1\n\nLine 2";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testAlreadyProperBlankLines(): void
    {
        // If blank lines already exist, don't double them
        $markdown = "# Heading\n\nSome text\n\n- List item";
        $expected = "# Heading\n\nSome text\n\n- List item";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    // =========================================================================
    // Integration Tests - Full document conversion with rendering verification
    // =========================================================================

    public function testComplexDocumentWithBlankLines(): void
    {
        $markdown = <<<'MD'
# Welcome
This is a **bold** statement with *emphasis*.
## Features
- Item with ~~strikethrough~~
- Item with ==highlight==
  - Nested item 1
  - Nested item 2
- Item with `code`
```php
$bold = "**not converted**";
```
> A quote with **bold** text
[Link](https://example.com) and ![Image](img.png)
MD;

        $expected = <<<'DJOT'
# Welcome

This is a *bold* statement with _emphasis_.

## Features

- Item with {-strikethrough-}
- Item with {=highlight=}

  - Nested item 1
  - Nested item 2
- Item with `code`

```php
$bold = "**not converted**";
```

> A quote with *bold* text
[Link](https://example.com) and ![Image](img.png)
DJOT;

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTaskListConversion(): void
    {
        $markdown = "Some tasks:\n- [ ] Task 1\n- [x] Task 2\n- [ ] Task 3";
        // Task list syntax is preserved, but needs blank line before list
        $expected = "Some tasks:\n\n- [ ] Task 1\n- [x] Task 2\n- [ ] Task 3";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testTableConversion(): void
    {
        // Tables should be unchanged except for blank line handling
        $markdown = "A table:\n| Header 1 | Header 2 |\n|----------|----------|\n| Cell 1   | Cell 2   |";
        // The table content is text, so it gets blank line treatment based on context
        $result = $this->converter->convert($markdown);

        // Just verify the table content is preserved
        $this->assertStringContainsString('| Header 1 | Header 2 |', $result);
        $this->assertStringContainsString('| Cell 1   | Cell 2   |', $result);
    }

    public function testMultipleCodeBlocksInDocument(): void
    {
        $markdown = <<<'MD'
First paragraph.
```js
const x = 1;
```
Second paragraph.
```python
x = 1
```
Third paragraph.
MD;

        $expected = <<<'DJOT'
First paragraph.

```js
const x = 1;
```

Second paragraph.

```python
x = 1
```

Third paragraph.
DJOT;

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testHeadingHierarchyWithContent(): void
    {
        $markdown = <<<'MD'
# Main Title
Introduction text.
## Section 1
Content for section 1.
### Subsection 1.1
Details here.
## Section 2
Content for section 2.
MD;

        $expected = <<<'DJOT'
# Main Title

Introduction text.

## Section 1

Content for section 1.

### Subsection 1.1

Details here.

## Section 2

Content for section 2.
DJOT;

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testListWithInlineFormatting(): void
    {
        $markdown = "Shopping list:\n- **Bold item**\n- *Italic item*\n- ~~Deleted item~~";
        $expected = "Shopping list:\n\n- *Bold item*\n- _Italic item_\n- {-Deleted item-}";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testBlockquoteWithNestedFormatting(): void
    {
        $markdown = "> Quote with **bold** and *italic* text\n> Second line";
        // Blockquote preceded by start of document doesn't need extra blank line
        $expected = "> Quote with *bold* and _italic_ text\n> Second line";

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testKbdTag(): void
    {
        $markdown = 'Press <kbd>Ctrl</kbd> to copy';
        $expected = 'Press [Ctrl]{kbd} to copy';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testSampTag(): void
    {
        $markdown = 'Output: <samp>done</samp>';
        $expected = 'Output: [done]{samp}';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testVarTag(): void
    {
        $markdown = 'The <var>x</var> value';
        $expected = 'The [x]{var} value';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testAbbrTagWithTitle(): void
    {
        $markdown = '<abbr title="HyperText Markup Language">HTML</abbr> spec';
        $expected = '[HTML]{abbr="HyperText Markup Language"} spec';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testAbbrTagWithoutTitle(): void
    {
        // A title-less abbr is preserved as a flag span (matches HtmlToDjot),
        // so it round-trips back to <abbr>.
        $markdown = 'A plain <abbr>CSS</abbr> abbreviation';
        $expected = 'A plain [CSS]{abbr} abbreviation';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testDfnTagWithTitle(): void
    {
        $markdown = 'A <dfn title="A definition">term</dfn> here';
        $expected = 'A [term]{dfn="A definition"} here';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testDfnTagWithoutTitle(): void
    {
        $markdown = 'A <dfn>term</dfn> here';
        $expected = 'A [term]{dfn} here';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testAbbrTitleEscapesBackslash(): void
    {
        $markdown = '<abbr title="a\\b">X</abbr>';
        $expected = '[X]{abbr="a\\\\b"}';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testAbbrTitleWithApostropheInDoubleQuotes(): void
    {
        $markdown = '<abbr title="Bob\'s API">API</abbr>';
        $expected = '[API]{abbr="Bob\'s API"}';

        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    public function testForeignCodeFenceCannotMintRawHtmlBlock(): void
    {
        // An untrusted code fence whose info string is `=html` must NOT
        // become a raw-HTML block; it stays an inert, escaped code block.
        foreach (["```=html\n<script>alert(1)</script>\n```\n", "``` =html\n<script>x</script>\n```\n"] as $md) {
            $out = $this->converter->convert($md);
            $html = (new DjotConverter())->convert($out);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    public function testPlaceholderRestoreIsSinglePass(): void
    {
        // A restored span is never scanned again, so text shaped like a later placeholder stays literal.
        $this->assertSame("`a\u{FFFD}PROTECTED1\u{FFFD}` and `b`", $this->converter->convert("`a\x00PROTECTED1\x00` and `b`"));
        $this->assertSame("`x\u{FFFD}PROTECTED2\u{FFFD}` `y` `z`", $this->converter->convert("`x\x00PROTECTED2\x00` `y` `z`"));
    }

    public function testManyProtectedSpansOnOneLine(): void
    {
        $markdown = str_repeat('`a`a', 2000);

        $this->assertSame($markdown, $this->converter->convert($markdown));
    }

    public function testFootnoteReferenceKeepsItsForm(): void
    {
        $markdown = "One[^a] and [^b c].\n\n[^a]: note\n";

        $this->assertSame($markdown, $this->converter->convert($markdown));
    }

    public function testShortcutReferenceNextToFootnoteStaysCollapsed(): void
    {
        $this->assertSame(
            "[link][] and[^1]\n\n[link]: /url\n[^1]: note\n",
            $this->converter->convert("[link] and[^1]\n\n[link]: /url\n[^1]: note\n"),
        );
    }

    public function testTaskBoxGapScalesLinearly(): void
    {
        // CPU time, not wall clock, so a loaded machine does not skew the ratio.
        $cpu = function (int $items): float {
            $markdown = str_repeat("-  [x] a\r", $items);
            $best = INF;
            for ($i = 0; $i < 2; $i++) {
                $usage = getrusage();
                $start = $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
                $this->converter->convert($markdown);
                $usage = getrusage();
                $best = min($best, $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6 - $start);
            }

            return $best;
        };

        // Sixteen times the lines: linear work takes about sixteen times as long, quadratic 256.
        $this->assertLessThan(64, $cpu(320000) / max(0.001, $cpu(20000)));
    }

    public function testCarriageReturnsNeedNoMoreMemoryThanLineFeeds(): void
    {
        $peak = function (string $markdown): int {
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $this->converter->convert($markdown);

            return memory_get_peak_usage() - $before;
        };
        // Loads the classes
        $this->converter->convert('a');

        $this->assertLessThan(1.5 * $peak(str_repeat("text\n", 50000)), $peak(str_repeat("text\r", 50000)));
    }

    #[DataProvider('taskBoxSpacingProvider')]
    public function testTaskBoxSpacing(string $markdown, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function taskBoxSpacingProvider(): array
    {
        return [
            'two spaces' => ['-  [x] a', '- [x] a'],
            'four spaces' => ['*    [ ] a', '* [ ] a'],
            'five spaces make code' => ['-     [x] a', "- ```\n  [x] a\n  ```"],
            'box at the end of the line' => ['+  [X]', '+ [X]'],
            'tab inside the box' => ["-  [\t] a", "- [\t] a"],
            'no box' => ['-  [y] a', '-  [y] a'],
            'known loss: in a blockquote' => ['>  -  [x] a', '>  -  [x] a'],
            'nested item indented four or more is left alone' => ["- a\n\n    -  [x] b", "- a\n\n    -  [x] b"],
            'nested item indented under four' => ["- a\n\n  -  [x] b", "- a\n\n  - [x] b"],
            'indented code in an outer item' => ["- > - foo\n\n      -  [x] literal\n", "- > - foo\n\n  ```\n  -  [x] literal\n  ```\n"],
            'fence in an item that ends before the closer' => ["- para\n   ~~~\n    b\n +   [ ]\n   ~~~\n\n-  [x] last", "- para\n\n   ~~~\n    b\n + [ ]\n\n   ~~~\n\n-  [x] last"],
            'fence after a long gap is indented code' => ["-      ~~~\n\n~~~\n-  [x] code\n~~~", "- ```\n   ~~~\n  ```\n\n~~~\n-  [x] code\n~~~"],
            'fence in a quote in an item' => ["- > ~~~\n-  [x] a", "- > ~~~\n- [x] a"],
            'indented closer of a column-0 fence' => ["~~~\ncode\n  ~~~\n\n-  [x] done", "~~~\ncode\n  ~~~\n\n- [x] done"],
            'column-0 fence not closed by a shorter run' => ["````\ncode\n```\n-  [x] code", "````\ncode\n```\n-  [x] code"],
            'inline code span is no fence' => ["```a```\n```\n-  [x] code\n```", "```a```\n\n```\n\n-  [x] code\n\n```"],
            'quote line in a list fence' => ["- ~~~\n>   text\n\n  ~~~\n  -  [x] literal\n  ~~~", "- ~~~\n\n>   text\n\n  ~~~\n  -  [x] literal\n  ~~~"],
            'fence-looking line in an HTML block' => ["<div>\n```\n\n```\n-  [x] code", "<div>\n\n```\n\n```\n\n-  [x] code"],
            'HTML block of unclear end' => ["<pre>\n```\n</pre>\n\n```\n-  [x] code", "<pre>\n\n```\n</pre>\n\n```\n\n-  [x] code"],
            'ordered item that cannot interrupt a paragraph' => ["a\n2. ```\n   ```\n-  [x] code", "a\n\n2. ```\n\n   ```\n-  [x] code"],
            'after an HTML block' => ["<div>\n-  [x] raw\n\n-  [x] done", "<div>\n\n-  [x] raw\n\n- [x] done"],
            'indented code in a footnote' => ["[^a]: note\n\n        -  [x] code\n", "[^a]: note\n\n    ```\n    -  [x] code\n    ```\n"],
            'known loss: bullet after an ordered marker' => ['1. -   [ ] a', '1. -   [ ] a'],
            'tab before the marker makes code' => ["\t-  [x] a", "```\n-  [x] a\n```"],
            'top-level fence' => ["```\n-  [x] a\n```", "```\n-  [x] a\n```"],
            'an unclosed fence in a quote ends with the quote' => ["> ```\n\n-  [x] a", "> ```\n\n- [x] a"],
            'an unclosed fence in an item ends with the item' => ["- a\n\n  ```\n-  [x] b", "- a\n\n  ```\n\n- [x] b"],
            'any backtick in the document' => ["+    [ ] y\n    ````\n-  [x] a", "+ [ ] y\n    ````\n\n- [x] a"],
            'after a fence in a quote' => ["> ```\n> -  [x] a\n> ```\n\n-  [x] b", "> ```\n> -  [x] a\n> ```\n\n- [x] b"],
            'a fence line with an info string closes nothing' => ["> ```\n> 1. ```md\n> -  [x] a\n> ```", "> ```\n> 1. ```md\n> -  [x] a\n> ```"],
            'a closer under another prefix stops normalizing' => [" ~~~\n   ~~~\n ~~~\n\n-  [ ] y", " ~~~\n   ~~~\n ~~~\n\n-  [ ] y"],
            'after a fence in an item' => ["- ```\n  -  [x] a\n  ```\n-  [x] b", "- ```\n  -  [x] a\n  ```\n- [x] b"],
            'before a fence' => ["-  [x] a\n```\n-  [x] b\n```", "- [x] a\n\n```\n-  [x] b\n```"],
            'quote leaving an item' => ["- item\n\n  > ~~~\n> ~~~\n> -  [x] literal\n> ~~~", "- item\n\n  > ~~~\n> ~~~\n> -  [x] literal\n> ~~~"],
            'HTML block in an item' => ["- item\n\n    <pre>\n  -  [x] literal\n  </pre>", "- item\n\n    <pre>\n  -  [x] literal\n  </pre>"],
            'quote line in a column-0 fence' => ["```\n> q\n```\n-  [x] a", "```\n> q\n```\n\n- [x] a"],
            'one-line HTML comment' => ["<!-- c -->\n\n-  [x] a", "<!-- c -->\n\n- [x] a"],
            'autolink line' => ["<https://x.y>\n\n-  [x] a", "<https://x.y>\n\n- [x] a"],
            'inline HTML line' => ["<em>a</em>\n\n-  [x] a", "_a_\n\n- [x] a"],
            'known loss: HTML block in a quote' => ["> <div>\n>\n> -  [x] a", "> <div>\n>\n> -  [x] a"],
            'indented code outside a list' => ["Example:\n\n    -  [x] literal\n", "Example:\n\n```\n-  [x] literal\n```\n"],
            'a blank line ends the quote around a fence' => ["> ~~~\n\n> ~~~\n> -  [x] literal\n> ~~~\n", "> ~~~\n\n> ~~~\n> -  [x] literal\n> ~~~\n"],
            'a fence line with a list marker inside code closes nothing' => ["> ```\n> - ```\n> -  [x] literal\n> ```", "> ```\n> - ```\n> -  [x] literal\n> ```"],
            'indented code in a quote inside an item' => ['- >     -  [x] literal', "- > ```\n  > -  [x] literal\n  > ```"],
            'known loss: one-column tab gap in a quote' => ["> -\t[x] done", "> -\t[x] done"],
            'one-column tab gap after indent' => ["  -\t[x] done", '  - [x] done'],
            'known loss: tab after a quote marker' => [">\t-  [x] a", '>   -  [x] a'],
            'known loss: quote inside an item' => ['- > -  [x] a', '- > -  [x] a'],
            'an empty item ends at a blank line' => ["-\n\n    -  [x] example", "-\n\n```\n-  [x] example\n```"],
            'a blank line without markers ends the quote' => ["> - a\n\n>     -  [x] b", "> - a\n\n> ```\n> -  [x] b\n> ```"],
            'a fence-looking line too far in is text' => ["- a\n  para\n      ~~~\n  -  [x] b", "- a\n  para\n      ~~~\n\n  - [x] b"],
            'a thematic break ends the list' => ["- a\n\n***\n\n  -  [x] b", "- a\n\n***\n\n  - [x] b"],
            'the end of an item ends its fence' => ["- ```\n  x\n- b\n  -  [x] c", "- ```\n  x\n\n- b\n\n  - [x] c"],
            'code after an inner marker' => ["1. -     code\n   -  [x] a", "1. - ```\n     code\n     ```\n\n   - [x] a"],
            'known loss: nested on the same line' => ["- \t-  [x] done\n", "- \t-  [x] done\n"],
            'known loss: footnote definition' => ['[^a]: -  [x] done', '[^a]: -  [x] done'],
            'code span across lines' => ["hello `foo\n2) -  [x] literal`", "hello `foo\n2) -  [x] literal`"],
            'a bullet ends the paragraph of an open backtick' => ["hello `foo\n-  [x] literal`", "hello \\`foo\n\n- [x] literal\\`"],
            'code span before a blank line' => ["a `b`\n\n-  [x] c", "a `b`\n\n- [x] c"],
            'ordered item after text' => ["text\n2. -  [x] a", "text\n2. -  [x] a"],
            'known loss: bullet in an ordered item after text' => ["text\n1. -  [x] a", "text\n\n1. -  [x] a"],
            'after a Djot list marker, which is text in Markdown' => ["a. ~~~\n  -  [x] code\n  ~~~", "a. ~~~\n\n  - [x] code\n\n  ~~~"],
            'closed code span' => ["-  [x] run `test`\n-  [x] deploy", "- [x] run `test`\n- [x] deploy"],
            'known loss: consecutive ordered items' => ["1. -  [x] foo\n2. -  [x] bar", "1. -  [x] foo\n2. -  [x] bar"],
            'Djot-specific markers' => ["a. -  [x] x\n\ni) -  [x] y\n\n-{.x}  [x] z\n\n: -  [x] d\n\n-  [x] e", "a. -  [x] x\n\ni) -  [x] y\n\n-{.x}  [x] z\n\n: -  [x] d\n\n- [x] e"],
            'less-than sign that is no HTML' => ["-  [x] Verify latency < 50ms\n-  [ ] a <= b", "- [x] Verify latency < 50ms\n- [ ] a <= b"],
            'less-than sign before a letter' => ['-  [x] a<b', '- [x] a<b'],
            'box alone before CRLF' => ["-  [x]\r\n", "- [x]\r\n"],
            'lone CR and a less-than sign' => ["-  [x] a\r-  [ ] b < `c`", "- [x] a\n- [ ] b < `c`"],
            'lone CR in preformatted text' => ["- <pre>\n  a\r  -  [x] test\n  </pre>", "- <pre>\n  a\n  -  [x] test\n  </pre>"],
            'lone CR in preformatted text of an ordered item' => ["1. <pre>\r   -  [x] foo</pre>", "1. <pre>\n   -  [x] foo</pre>"],
            'list in preformatted text of an item' => ["1. <pre>abc\n   -  thing\n   </pre>", "1. <pre>abc\n   -  thing\n   </pre>"],
            'lone CR in a fence of an ordered item' => ["1. ~~~\r   -  [x] foo\r   ~~~", "1. ~~~\n   -  [x] foo\n   ~~~"],
            'lone CR after an HTML block' => ["<div>\nText\r\r-  [x] Done", "<div>\nText\n\n- [x] Done"],
            'lone CR beside CRLF' => ["a\r\n\r-  [x] b\r\n", "a\r\n\n- [x] b\r\n"],
            'lone CR after text' => ["Notes\r\r-  [x] Done", "Notes\n\n- [x] Done"],
            'lone CR line ends' => ["-  [x] first\r-  [ ] second", "- [x] first\n- [ ] second"],
            'CRLF line ends' => ["-  [x] first\r\n-  [ ] second\r\n", "- [x] first\r\n- [ ] second\r\n"],
            'top-level item indented three columns' => ['   *  [ ] a', '   * [ ] a'],
            'after a fence line behind a task box, which is text' => ["- [x] ```text\n  -  [x] literal\n  ```", "- [x] \\`\\`\\`text\n\n  - [x] literal\n\n  ```"],
            'indented code in a footnote definition' => ['[^a]:    -  [x] example', '[^a]:    -  [x] example'],
            'footnote label in multibyte characters' => ["[^éé]: -\t [x] example", "[^éé]: -\t [x] example"],
            'known loss: footnote definition in an item' => ['- [^a]: -  [x] done', '- [^a]: -  [x] done'],
            'outer marker gap of five makes code' => ['-     -  [x] literal', "- ```\n  -  [x] literal\n  ```"],
            'a backtick run with a backtick after it is no fence' => ["  ``` a`b\n-  [x] a", "  \\`\\`\\` a\\`b\n\n- [x] a"],
        ];
    }

    #[DataProvider('setextHeadingProvider')]
    public function testSetextHeadings(string $markdown, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function setextHeadingProvider(): array
    {
        return [
            'both levels' => ["Heading\n=======\n\nSub\n---\n\nText\n", "# Heading\n\n## Sub\n\nText\n"],
            'no blank line after' => ["Heading\n===\nText\n", "# Heading\n\nText\n"],
            'one-character underline' => ["Heading\n=\n\nSub\n-\n", "# Heading\n\n## Sub\n"],
            'indented text and underline' => ["   Heading\n  ===  \n", "# Heading\n"],
            'inline formatting' => ["A **b** and *c*\n===", '# A *b* and _c_'],
            'several lines' => ["One\n  two\nthree\n---\n", "## One\n## two\n## three\n"],
            'directly after an ATX heading' => ["# One\nTwo\n===\n# Three\n", "# One\n\n# Two\n\n# Three\n"],
            'after a thematic break' => ["***\nHeading\n===\n", "***\n\n# Heading\n"],
            'after a closed code fence' => ["```\na\n```\nHeading\n===\n", "```\na\n```\n\n# Heading\n"],
            'after indented code' => ["    code\nHeading\n===\n", "```\ncode\n```\n\n# Heading\n"],
            'after an indented code fence' => ["  ~~~\na\n  ~~~\nHeading\n===\n", "  ~~~\na\n  ~~~\n\n# Heading\n"],
            'after indented code that looks like a fence' => ["    ~~~\n\nHeading\n===\n", "```\n~~~\n```\n\n# Heading\n"],
            'after an HTML block that holds a fence' => [
                "<div>\n  ~~~\n</div>\n\nHeading\n---\n",
                "<div>\n  ~~~\n</div>\n\n## Heading\n",
            ],
            'inline HTML' => ["<em>Heading</em>\n===\n", "# _Heading_\n"],
            'autolink' => ["<https://example.com>\n---\n", "## <https://example.com>\n"],
            'after a list and a blank line' => ["- a\n\nHeading\n---\n", "- a\n\n## Heading\n"],
            'CRLF line endings' => ["Heading\r\n===\r\n\r\nText\r\n", "# Heading\n\r\nText\r\n"],
            'hard break' => ["a  \nb\n---\n", "## a\\\n## b\n"],
        ];
    }

    public function testLinkTitleInTrustedHtmlAttributeStaysAsWritten(): void
    {
        $html = (new MarkdownToDjot(true))->convert("<span data-foo='[x](url \"tip\")'>hi</span>\n");

        $this->assertStringContainsString("data-foo='[x](url \"tip\")'", $html);
        $this->assertStringNotContainsString("\x00", $html);
    }

    #[DataProvider('hardBreakProvider')]
    public function testHardBreaks(string $markdown, string $expected): void
    {
        $this->assertSame($expected, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hardBreakProvider(): array
    {
        return [
            'paragraph' => ["a  \nb\n", "a\\\nb\n"],
            'paragraph after a list' => ["- a\n\nb  \nc\n", "- a\n\nb\\\nc\n"],
            'list item' => ["- a   \n  b\n", "- a\\\n  b\n"],
            'before a caption' => ["a  \n^ b\n", "a  \n^ b\n"],
            'before an indented heading' => ["a  \n    # b\n", "a\\\n    \\# b\n"],
            'attribute block' => ["{.a}  \nb\n", "{.a}  \nb\n"],
            'footnote definition' => ["[^1]:  \n    text\n", "[^1]:  \n    text\n"],
            'after a run that may open code' => ["` a  \nb\n- c `\n", "\\` a\\\nb\n\n- c \\`\n"],
            'end of a paragraph' => ["a  \n\nb\n", "a  \n\nb\n"],
            'before a heading' => ["a  \n# h\n", "a  \n\n# h\n"],
            'one space' => ["a \nb\n", "a \nb\n"],
            'escaped backslash before the spaces' => ["a\\  \nb\n", "a\\  \nb\n"],
            'inside a code span' => ["`a  \nb`\n", "`a  \nb`\n"],
            'indented code' => ["    a  \n    b\n", "```\na  \nb\n```\n"],
            'table row' => ["a | b  \nc | d\n", "a | b\\\nc | d\n"],
            'CRLF line endings' => ["a  \r\nb\r\n", "a\\\r\nb\r\n"],
            'spaces from character references' => ["a&#32;&#32;\nb\n", "a  \nb\n"],
            'before the next ordered item' => ["1. one  \n2. two\n", "1. one  \n2. two\n"],
            'marker-only item' => ["-  \n  test\n", "-  \n  test\n"],
            'task box only' => ["- [ ]  \n  test\n", "- [ ]  \n  test\n"],
        ];
    }

    #[DataProvider('notSetextHeadingProvider')]
    public function testSetextLookalikesStayUnchanged(string $markdown, ?string $djot = null): void
    {
        $this->assertSame($djot ?? $markdown, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notSetextHeadingProvider(): array
    {
        return [
            'thematic break after a blank line' => ["Text\n\n---\n\nMore\n"],
            'underline without text' => ["===\n\nText\n"],
            'fenced code' => ["```\nHeading\n===\n```\n"],
            'list item' => ["- a\n---\n", "- a\n\n---\n"],
            'block quote' => ["> a\n---\n", "> a\n\n---\n"],
            'table' => ["| a | b |\n|---|---|\n| c | d |\n---\n"],
            'spaced underline' => ["Text\n= =\n"],
            'mixed underline' => ["Text\n=-=\n"],
            'HTML block' => ["<div>\na\n---\n</div>\n"],
            'thematic break in an HTML block' => ["<div>\n***\na\n---\n</div>\n"],
            'indented code fence' => ["  ~~~\n\nkey\n---\n\n  ~~~\n"],
            'longer code fence' => ["~~~~\n\na\n~~~\n\nkey\n---\n\n~~~~\n"],
            'code fence in a list item' => ["- a\n\n  ~~~\n\nkey\n---\n"],
            'code fence in a block quote' => ["> ~~~\n\nkey\n---\n"],
            'pre element with a blank line' => ["<pre>\n\nkey\n---\n</pre>\n"],
            'HTML comment with a blank line' => ["<!--\n\nkey\n---\n-->\n"],
            'metadata block with a format' => ["---yaml\ntitle: One\n---\n"],
            'metadata block with a blank line' => ["---\n\ntitle: One\n---\n"],
            'metadata block with a longer dash run' => ["---\na: \"One\n----\ntwo\"\n---\n"],
            'HTML tag with an angle bracket in an attribute' => ["<span title=\"a > b\">\nText\n---\n</span>\n"],
            'very long indented code fence' => [
                '  ' . str_repeat('~', 65536) . "\n\nkey\n---\n\n  " . str_repeat('~', 65536) . "\n",
            ],
            'Djot div' => ["::: note\nText\n---\n:::\n"],
            'Djot table without a header' => ["| a | b |\n---\n"],
            'Djot attribute line' => ["{.note}\nText\n---\n"],
            'link reference definition' => ["[a]: /url\n===\n"],
            'metadata block' => ["---\ntitle: One\n---\n\nText\n"],
        ];
    }

    public function testAdjacentHeadingsStaySeparate(): void
    {
        $djot = $this->converter->convert("# One\n# Two\n## Three\nText\n");

        $this->assertSame("# One\n\n# Two\n## Three\n\nText\n", $djot);
        $this->assertStringContainsString('<h1>Two</h1>', (new DjotConverter())->convert($djot));
    }

    #[DataProvider('adjacentCommentProvider')]
    public function testAdjacentCommentsInCodeStayTogether(string $markdown): void
    {
        $this->assertStringContainsString("# one\n", $this->converter->convert($markdown));
        $this->assertDoesNotMatchRegularExpression('/# one\n\n/', $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adjacentCommentProvider(): array
    {
        return [
            'fence' => ["```\n# one\n# two\n```\n"],
            'indented fence' => ["  ```\n  # one\n  # two\n  ```\n"],
            'fence in a list item' => ["- a\n\n  ```\n  # one\n  # two\n  ```\n"],
            'indented code' => ["Text\n\n    # one\n    # two\n"],
            'HTML block' => ["<pre>\n# one\n# two\n</pre>\n"],
            'tab-indented code' => ["\t# one\n\t# two\n"],
        ];
    }

    public function testMetadataAfterBlankLinesOrAttributesStaysUnchanged(): void
    {
        foreach (["{}\n---\ntitle: X\n---\n", "{a=\"{b}\"}\n---\ntitle: X\n---\n", "\n---yaml\ntitle: X\n---\n\nBody\n", "{.a}\n---\ntitle: X\n---\n\nBody\n"] as $markdown) {
            $this->assertStringContainsString("\ntitle: X\n---\n", $this->converter->convert($markdown));
        }
    }

    public function testSetextHeadingRightAfterClosedPre(): void
    {
        $djot = $this->converter->convert("<pre>\ncode\n</pre>\nTitle\n---\n");

        $this->assertStringContainsString("\n\n## Title\n", $djot);
    }

    public function testIndentedCodeAfterHeadingThatEndsList(): void
    {
        $djot = $this->converter->convert("- item\n# H\n\n    Title\n    ===\n");

        $this->assertSame("- item\n\n# H\n\n```\nTitle\n===\n```\n", $djot);
    }

    public function testOrderedHeadingItemAfterThematicBreakBelowList(): void
    {
        $this->assertSame("- a\n\n* * *\n\n2. # Title\n", $this->converter->convert("- a\n* * *\n2. Title\n   ===\n"));
    }

    #[DataProvider('inlineLiteralProvider')]
    public function testInlineLiterals(string $markdown, string $djot): void
    {
        $this->assertSame($djot, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inlineLiteralProvider(): array
    {
        return [
            'unclosed run' => ['Use ```md and **bold**', 'Use \\`\\`\\`md and *bold*'],
            'run closed on a later line' => ["a `*x*\n*y*` *z*", "a `*x*\n*y*` _z_"],
            'run closed in another block' => ["a ` *b*\n- c ` d", "a \\` _b_\n\n- c \\` d"],
            'unclosed run in a fence in an item' => ["- a\n\n  ~~~\n  b ` c\n  ~~~", "- a\n\n  ~~~\n  b ` c\n  ~~~"],
            'unclosed run in indented code' => ["a\n\n    b ` c", "a\n\n```\nb ` c\n```"],
            'padded span' => ['a `` x `` b', 'a ``x`` b'],
            'padding next to a backtick' => ['`` `a` ``', '`` `a` ``'],
            'span of spaces' => ['a `  ` b', 'a `  ` b'],
            'escaped markers' => ['\*x\* and *y*', '\*x\* and _y_'],
            'escaped dollar signs' => ['\$5 and \$6', '\$5 and \$6'],
            'escaped backtick' => ['\`a\` *b*', '\`a\` _b_'],
            'backslash in a code span' => ['`a\` *b*', '`a\` _b_'],
            'escape in an abbreviation title' => ['<abbr title="a\*b">x</abbr>', '[x]{abbr="a\\\\*b"}'],
            'escape in a reference label' => ["![a\\.b]\n\n[a\\.b]: /u", "![a\\.b][]\n\n[a\\.b]: /u"],
            'decoded pipe in a table' => ["|h|\n|-|\n|a&#124;b|", "|h|\n|-|\n|a\\|b|"],
            'decoded pipe in a reference definition' => ['[x]: /a&#124;b', '[x]: /a|b'],
            'empty pointy destination' => ['[a](<> "tip")', '[a](){title="tip"}'],
            'escape in a pointy destination' => ['[x](</a\>b>)', '[x](/a\>b)'],
            'run in a heading' => ["# Use `\n*a* and `b`", "# Use \\`\n\n_a_ and `b`"],
            'pipe in a span over two lines' => ["run `a\n| grep b` or `c`", "run `a\n| grep b` or `c`"],
            'run in a reference definition' => ["[r]: /a`b\n\n[r]", "[r]: /a`b\n\n[r][]"],
            'emphasis after an escaped marker' => ['Use \*literal* and *em*.', 'Use \*literal* and _em_.'],
            'spaced stars' => ['2 * 3 * 4', '2 * 3 * 4'],
            'run in a reference label' => ["[x][a`b]\n\n[a`b]: /u", "[x][a`b]\n\n[a`b]: /u"],
            'code with emphasis in a reference label' => ["[x][`*r*`]\n\n[`*r*`]: /u", "[x][`*r*`]\n\n[`*r*`]: /u"],
            'link end without an opener' => ['Use ](`foo)bar`) *e*', 'Use ](`foo)bar`) _e_'],
            'code and emphasis in a reference label' => ["[x][*f*`b`]\n\n[*f*`b`]: /u", "[x][*f*`b`]\n\n[*f*`b`]: /u"],
            'reference after a stray bracket' => ["] [x][a`b]\n\n[a`b]: /u", "] [x][a`b]\n\n[a`b]: /u"],
            'entity in a destination with a backtick' => ['[x](/?q=`a`&amp;l=en)', '[x](/?q=`a`&l=en)'],
            'label-like code in link text' => ['[See `a[0]:*v*`](/u)', '[See `a[0]:*v*`](/u)'],
            'label-like code with an escaped bracket' => ['[See `a\\]b]: *v* c`](/u)', '[See `a\\]b]: *v* c`](/u)'],
            'escaped bracket in a definition label' => ["[x][a\\[*f*`b`]\n\n[a\\[*f*`b`]: /u", "[x][a\\[*f*`b`]\n\n[a\\[*f*`b`]: /u"],
            'link over two lines' => ["[x\ny](a`b) *em* `code`", "[x\ny](a`b) _em_ `code`"],
            'run in a link title' => ["[x](/u \"a`b\")\n`z` *e*", "[x](/u){title=\"a`b\"}\n`z` _e_"],
            'bracket in a code span before a link end' => ["Use `[`\n](`foo)bar`)", "Use `[`\n](`foo)bar`)"],
            'emphasis markers in a destination' => ['[x](/a/*c*/_d_) *e*', '[x](/a/*c*/_d_) _e_'],
            'emphasis markers in an image source' => ['![x](/a/*c*)', '![x](/a/*c*)'],
            'link title' => ['[x](/u "t *e*") *f*', '[x](/u){title="t *e*"} _f_'],
            'single-quoted image title' => ["![i](p.png 'a \"b')", '![i](p.png){title="a \\"b"}'],
            'empty link title' => ['[x](/u "")', '[x](/u)'],
            'padding after a destination' => ['[x](/a*b* )', '[x](/a*b* )'],
            'link title in indented code' => ['    [x](/u "t")', "```\n[x](/u \"t\")\n```"],
            'link title in an HTML block' => ["<div>\n[x](/u \"t\")\n</div>", "<div>\n[x](/u \"t\")\n</div>"],
            'link title in a raw block' => ["<pre>\n[x](/u \"t\")\n</pre>", "<pre>\n[x](/u \"t\")\n</pre>"],
            'link title after a run that may open code' => ["` a\n[x](/u \"t\")\n- c `", "\\` a\n[x](/u){title=\"t\"}\n\n- c \\`"],
            'link title after a label with a colon' => ['- [a]: [x](/u "t")', '- \[a]: [x](/u){title="t"}'],
            'link title after a div marker' => ['::: [x](/u "t")', '::: [x](/u "t")'],
            'line breaks in a title' => ['[x](/u "a&#10;&#10;b")', '[x](/u){title="a  b"}'],
            'pipe reference in a table title' => ["| h |\n|---|\n| [x](/u \"a&#124;b\") |", "| h |\n|---|\n| [x](/u){title=\"a\\|b\"} |"],
            'escaped pipe in a table title' => ["| h |\n|---|\n| [x](/u \"a\\|b\") |", "| h |\n|---|\n| [x](/u){title=\"a\\|b\"} |"],
            'cell end in a title' => ["| h | i |\n|---|---|\n| [x](/u \"a|b\") |", "| h | i |\n|---|---|\n| [x](/u \"a|b\") |"],
            'cell end in link text' => ["| h | i |\n|---|---|\n| [x | y](/u \"t\") |", "| h | i |\n|---|---|\n| [x | y](/u \"t\") |"],
            'cell end in link text before a destination' => ["| h | i |\n|---|---|\n| [x | y](/a*b*) |", "| h | i |\n|---|---|\n| [x | y](/a_b_) |"],
            'open bracket in a heading' => ["# a [b\nc](/u \"t\")", "# a [b\n\nc](/u \"t\")"],
            'open bracket in a list item' => ["- a [b\n- c](/u \"t\")", "- a [b\n- c](/u \"t\")"],
            'open bracket before a list' => ["a [b\n- c](/u \"t\")", "a [b\n\n- c](/u \"t\")"],
            'open bracket in a definition' => ["[r]: ![x\ny](/u \"t\")", "[r]: ![x\ny](/u \"t\")"],
            'open bracket in a comment' => ["<!-- [ -->\nc](/u \"t\")", "<!-- [ -->\nc](/u \"t\")"],
            'open bracket before a blank quote line' => ["> a [x\n>\n> y](/u \"t\")", "> a [x\n>\n> y](/u \"t\")"],
            'link over two quote lines' => ["> [x\n> y](/u \"t\")", "> [x\n> y](/u){title=\"t\"}"],
            'title-like text without a link' => ['a](/u "t")', 'a](/u "t")'],
            'title-like text before a link' => ['try ](abc "x") then [a](url)', 'try ](abc "x") then [a](url)'],
            'character reference in a title' => ['[x](/u "A &amp; B")', '[x](/u){title="A & B"}'],
            'character reference in a pointy title' => ['[x](</u> "A &amp; B")', '[x](/u){title="A & B"}'],
            'backslash before a letter in a title' => ['[x](/u "C:\\Temp")', '[x](/u){title="C:\\\\Temp"}'],
            'escaped ampersand in a destination' => ['[x](/a?x=1\\&amp;y=2)', '[x](/a?x=1\\&amp;y=2)'],
            'code span over two lines before a link' => [
                "Use `a\nb` and [link `c`\ny](a`b) *em* `code`",
                "Use `a\nb` and [link `c`\ny](a`b) _em_ `code`",
            ],
            'link in a code span' => ['`[x](/u "a` *b*', '`[x](/u "a` _b_'],
            'runs in two table rows' => ["|h|\n|-|\n|a ` b|\n|*c* ` d|", "|h|\n|-|\n|a ` b|\n|_c_ ` d|"],
            'comment between code spans' => ['`a`<!-- -->`b`', '`a`{}`b`'],
        ];
    }

    public function testCodeSpanDelimiterLongerThanThePcreLimit(): void
    {
        $run = str_repeat('`', 70000);

        $this->assertSame("a {$run}b\nc{$run} _d_", $this->converter->convert("a {$run}b\nc{$run} *d*"));
    }

    #[DataProvider('scalingProvider')]
    public function testInlineScanScalesLinearly(string $unit): void
    {
        $cpu = function (int $count) use ($unit): float {
            $markdown = str_repeat($unit, $count);
            $best = INF;
            for ($i = 0; $i < 2; $i++) {
                $start = getrusage()['ru_utime.tv_sec'] + getrusage()['ru_utime.tv_usec'] / 1e6;
                $this->converter->convert($markdown);
                $best = min($best, getrusage()['ru_utime.tv_sec'] + getrusage()['ru_utime.tv_usec'] / 1e6 - $start);
            }

            return $best;
        };

        // Eight times the lines: linear work takes about eight times as long, quadratic 64.
        $this->assertLessThan(32, $cpu(8000) / max(0.001, $cpu(1000)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scalingProvider(): array
    {
        return [
            'runs closed on the next line' => ["a ` b\n"],
            'runs of several lengths' => ["a ` b `` c ``` d\n"],
            'escapes and brackets on one line' => ['[a] \* '],
            'link ends on one line' => ['[a](<b "c` '],
            'highlights on one line' => ['{=x=} '],
            'unclosed container fences' => ["  ```x\n"],
        ];
    }

    #[DataProvider('containerFenceProvider')]
    public function testFenceInContainerStaysCode(string $markdown): void
    {
        $this->assertSame($markdown, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function containerFenceProvider(): array
    {
        return [
            'indented' => ["  ~~~\n  **b**\n  ~~~"],
            'item' => ["- a\n\n  ```\n  **b**\n  ```"],
            'marker line' => ["- ```\n  **b**\n  ```"],
            'ordered with parenthesis' => ["1) a\n\n   ~~~\n   **b**\n   ~~~"],
            'nested items' => ["- a\n\n  - b\n\n    ~~~\n    # c\n    **d**\n    ~~~"],
            'quote' => ["> ```\n> **b**\n> ```"],
            'item in a quote' => ["> - ~~~\n>   **b**\n>   ~~~"],
            'blank lines' => ["  ~~~\n  a\n\n\n\n  b\n  ~~~"],
            'spaces in a blank line' => ["  ~~~\n  x\n    \n  y\n  ~~~"],
            'longer closer' => ["  ```\n  ``\n  **b**\n  ````"],
        ];
    }

    public function testHeadingAfterFenceOnMarkerLineStaysInTheItem(): void
    {
        $markdown = "- ~~~\n  x\n  ~~~\n\n  A\n  ===";

        $this->assertSame("- ~~~\n  x\n  ~~~\n\n  # A", $this->converter->convert($markdown));
    }

    #[DataProvider('notAFenceProvider')]
    public function testUnclearContainerFenceIsLeftToTheLineRules(string $markdown, string $expected): void
    {
        $this->assertStringContainsString($expected, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notAFenceProvider(): array
    {
        return [
            'indented too far' => ["Example\n    ~~~\n    **b**\n    ~~~", ' *b*'],
            'quote ends before the closer' => ["> ~~~\n\n**b**\n\n> ~~~", '*b*'],
            'item ends before the closer' => ["- ~~~\n**b**\n  ~~~", '*b*'],
            'never closed' => ["  ~~~\n\n  **b**", ' *b*'],
        ];
    }

    public function testTaskBoxInMetadataStaysUnchanged(): void
    {
        $markdown = "---yaml\nexample: |\n  -  [x] task\n---\n";

        $this->assertStringContainsString("\n  -  [x] task\n", $this->converter->convert($markdown));
    }

    public function testHtmlInCodeOpensNoHtmlBlock(): void
    {
        $djot = $this->converter->convert("  ~~~html\n<div>\n  ~~~\nTitle\n---\n");

        $this->assertStringContainsString("\n## Title\n", $djot);
    }

    public function testQuoteInAFencedItemKeepsTheList(): void
    {
        $markdown = "- ~~~\n  x\n  ~~~\n\n  > quote\n\n  Title\n  ===";

        $this->assertSame("- ~~~\n  x\n  ~~~\n\n  > quote\n\n  # Title", $this->converter->convert($markdown));
    }

    public function testHeadingBelowAFencedItemEndsTheList(): void
    {
        $djot = $this->converter->convert("1. ~~~\n   x\n   ~~~\n\n  Title\n  ===\n");

        $this->assertStringContainsString("\n# Title\n", $djot);
    }

    public function testSeparatorInAFenceMakesNoTableBelow(): void
    {
        $markdown = "~~~\n|---|\n~~~\nTry `ls\n| grep *foo*` next.";

        $this->assertStringContainsString("Try `ls\n| grep *foo*` next.", $this->converter->convert($markdown));
    }

    public function testHardBreakBeforeHashOrColonText(): void
    {
        $converter = new MarkdownToDjot();

        $this->assertSame("First\\\n#42 is fixed", trim($converter->convert("First  \n#42 is fixed\n")));
        $this->assertSame("First\\\n:smile: x", trim($converter->convert("First  \n:smile: x\n")));
    }

    #[DataProvider('rareBlockProvider')]
    public function testRareBlocksKeepTheirMarkdownStructure(string $markdown, string $djot): void
    {
        $this->assertSame($djot, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rareBlockProvider(): array
    {
        return [
            'setext heading after a reference definition' => ["[r]: /u\nTitle\n---\n", "[r]: /u\n\n## Title\n"],
            'setext heading after a list, indented less than the item' => ["- item\n\n Title\n ---\n", "- item\n\n## Title\n"],
            'setext heading after a fence with an indented closer' => ["~~~\ncode\n  ~~~\n\nTitle\n===\n", "~~~\ncode\n  ~~~\n\n# Title\n"],
            'indented code after a heading' => ["# Heading\n\t# comment\n", "# Heading\n\n```\n# comment\n```\n"],
            'indented code with a blank line and a backtick fence' => [
                "Text\n\n    a\n\n      ```\n\t b\nAfter\n",
                "Text\n\n````\na\n\n  ```\n b\n````\n\nAfter\n",
            ],
            'indented code with CRLF line ends' => ["    a\r\n", "```\r\na\r\n```\r\n"],
            'indented footnote text stays' => ["[^a]: note\n\n    more\n", "[^a]: note\n\n    more\n"],
            'fence under the text of a list item' => [
                "- item\n  ~~~\n  `x`{=tex}\n  ~~~\n",
                "- item\n\n  ~~~\n  `x`{=tex}\n  ~~~\n",
            ],
            'setext heading in a block quote' => ["> Title\n> ===\n> text\n", "> # Title\n>\n> text\n"],
            'setext heading in a nested block quote' => ["> > a\n> > b\n> > ---\n> after\n", "> > ## a\n> > ## b\n>\n> after\n"],
            'setext heading in a block quote before a paragraph' => ["> Title\n> ---\nafter\n", "> ## Title\n\nafter\n"],
            'setext heading on a list marker line' => ["- Title\n  ===\n", "- # Title\n"],
            'setext heading on a list marker line after a paragraph' => ["Text\n- Title\n  ---\n", "Text\n\n- ## Title\n"],
            'ordered item other than 1 continues a paragraph' => ["Text\n2. Title\n   ---\n", "## Text\n## 2. Title\n"],
            'setext heading in a list item paragraph' => ["1) a\n\n   Heading\n   ---\n   text\n", "1) a\n\n   ## Heading\n\n   text\n"],
            'paragraph in a list item ends before the underline' => ["- a\n\n  Heading\n---\n", "- a\n\n  Heading\n\n---\n"],
            'indented code after a footnote ends' => ["[^a]: note\n\nText\n\n    code\n", "[^a]: note\n\nText\n\n```\ncode\n```\n"],
            'tab after a quote marker' => [">\tTitle\n> ===\n", ">   Title\n> ===\n"],
            'two-line setext heading in a block quote' => ["> a\n> Title\n> ===\n", "> # a\n> # Title\n"],
            'indented code in a list item' => ["- a\n\n      Title\n      ---\n", "- a\n\n  ```\n  Title\n  ---\n  ```\n"],
            'thematic break on a list marker line' => ["- * * *\n  ---\n", "- * * *\n  ---\n"],
            'setext heading in a block quote in a list item' => [
                "- item\n\n  > Title\n  > ===\n  > body\n",
                "- item\n\n  > # Title\n  >\n  > body\n",
            ],
            'tab-indented footnote paragraph' => ["Note[^a]\n\n[^a]: note\n\n\tmore\n", "Note[^a]\n\n[^a]: note\n\n\tmore\n"],
            'setext headings on sibling ordered items' => ["1. First\n   ===\n2. Second\n   ===\n", "1. # First\n2. # Second\n"],
            'setext heading on a parenthesis item after a paragraph' => ["Text\n1) Title\n   ---\n", "Text\n\n1) ## Title\n"],
            'two setext headings after a reference definition' => ["[r]: /u\nFirst\n===\nSecond\n---\n", "[r]: /u\n\n# First\n\n## Second\n"],
            'shorter run in a fence' => ["````\na\n```\n````\nT\n=\n", "````\na\n```\n````\n\n# T\n"],
            'setext heading after a footnote and a thematic break' => ["* * *\n\n[^1]: note\n\n  Title\n  ---\n", "* * *\n\n[^1]: note\n\n## Title\n"],
            'indented code after a spaced thematic break' => ["* * *\n\n    Title\n    ---\n", "* * *\n\n```\nTitle\n---\n```\n"],
            'indented code after a wide ordered item' => ["100. item\n\n    *literal*\n", "100. item\n\n```\n*literal*\n```\n"],
            'quote marker indented too far to continue' => ["   > Title\n    > ---\n", "   > Title\n    \\> ---\n"],
            'less indented quote marker continues' => ["  > Title\n> ---\n", "  > ## Title\n"],
            'HTML block in a list item' => ["- <div>\n  - Title\n    ---\n  </div>\n", "- <div>\n\n  - Title\n    ---\n  </div>\n"],
            'two setext headings in a list item' => ["- First\n  ===\n  Second\n  ---\n", "- # First\n\n  ## Second\n"],
            'setext heading on a nested item before a sibling' => ["- parent\n  - Title\n    ===\n  - plain\n", "- parent\n\n  - # Title\n  - plain\n"],
            'tab-indented paragraph in a list item' => ["- item\n\n\tcode\n", "- item\n\n    code\n"],
            'indented code after a paragraph that left the list' => ["- item\n\n Text\n\n    *literal*\n", "- item\n\n Text\n\n```\n*literal*\n```\n"],
            'setext heading in a tight parenthesis list' => ["1) first\n2) Title\n   ---\n3) next\n", "1) first\n2) ## Title\n3) next\n"],
            'indented code marker after a wide ordered item' => ["100. item\n\n    - *literal*\n", "100. item\n\n```\n- *literal*\n```\n"],
            'tab-indented nested list' => ["- parent\n\n\t10. child\n\t11. sibling\n", "- parent\n\n    10. child\n    11. sibling\n"],
            'setext heading on a nested sibling after a continuation line' => [
                "- parent\n  - first\n    continuation\n  - Title\n    ===\n",
                "- parent\n\n  - first\n    continuation\n  - # Title\n",
            ],
            'setext heading after a fenced nested item' => [
                "- parent\n  - ~~~\n    code\n    ~~~\n  - Title\n    ===\n  - plain\n",
                "- parent\n\n  - ~~~\n    code\n    ~~~\n  - # Title\n  - plain\n",
            ],
            'setext heading on an outer sibling after a closed nested item' => [
                "- parent\n  - ~~~\n    code\n    ~~~\n  more\n- Title\n  ===\n",
                "- parent\n\n  - ~~~\n    code\n    ~~~\n  more\n- # Title\n",
            ],
            'paragraph after a fenced item keeps its list' => [
                "-    item\n- ~~~\n  x\n  ~~~\n\n    nested *emphasis*\n",
                "-    item\n- ~~~\n  x\n  ~~~\n\n    nested _emphasis_\n",
            ],
            'reference label with a character reference with its title on the next line' => [
                "[x][a&amp;b]\n\n[a&amp;b]: /u\n\"t\"\n",
                "[x][a&b]\n\n{title=\"t\"}\n[a&b]: /u\n",
            ],
            'unbalanced parenthesis is no reference destination' => ["[r]: /path) \"Tip\"\n", "[r]: /path) \"Tip\"\n"],
            'escaped parenthesis is no balance' => ["[r]: /a\\(b) \"Tip\"\n", "[r]: /a\\(b) \"Tip\"\n"],
            'trailing backslash in an unbalanced destination' => ["[r]: /a(b\\ \"Tip\"\n", "[r]: /a(b\\ \"Tip\"\n"],
            'definition after a rejected one stays paragraph text' => [
                "[r]: /foo) \"Tip\"\n[other]: /valid \"Title\"\n",
                "[r]: /foo) \"Tip\"\n[other]: /valid \"Title\"\n",
            ],
            'indented list marker at the root is code' => ["    - example\n    *literal*\n", "```\n- example\n*literal*\n```\n"],
            'quote outside the list item' => ["- item\n\n  > Title\n> ---\n", "- item\n\n  > Title\n\n> ---\n"],
            'pre element in a block quote' => ["> <pre>\n>\n> Title\n> ---\n> </pre>\n", "> <pre>\n>\n> Title\n> ---\n> </pre>\n"],
            'comment closed on its line in a block quote' => ["> <!-- c -->\n>\n> Title\n> ---\n", "> <!-- c -->\n>\n> ## Title\n"],
            'block quote after a paragraph' => ["Intro\n> Title\n> ---\n", "Intro\n\n> ## Title\n"],
            'two setext headings in a block quote' => ["> First\n> ===\n> Second\n> ---\n", "> # First\n>\n> ## Second\n"],
            'lazy line before a quoted underline' => ["> a\nb\n> Title\n> ---\n", "> a\nb\n> Title\n> ---\n"],
            'setext heading after a wide ordered item' => ["1. item\n\n  Title\n  ---\n", "1. item\n\n## Title\n"],
            'setext heading indented inside a list item' => ["- item\n\n    Title\n    ---\n", "- item\n\n  ## Title\n"],
            'setext heading before a sibling item' => ["- Title\n  ===\n- plain\n", "- # Title\n- plain\n"],
            'consecutive fences in a tight item' => [
                "- ~~~\n  x\n  ~~~\n  ~~~\n  y\n  ~~~\n- last\n",
                "- ~~~\n  x\n  ~~~\n  ~~~\n  y\n  ~~~\n- last\n",
            ],
            'indented setext text in a list inside a quote' => ["> - item\n>\n>   Title\n>   ---\n> - next\n", "> - item\n>\n>   Title\n>   ---\n> - next\n"],
            'quoted break below an item inside a quote' => ["> - item\n>\n>   Title\n> ---\n", "> - item\n>\n>   Title\n>\n> ---\n"],
            'fence lines in container HTML' => ["- <pre>\n  ~~~\n  example\n  ~~~\n  </pre>\n", "- <pre>\n  ~~~\n  example\n  ~~~\n  </pre>\n"],
            'fence after a heading in a tight item' => ["- # heading\n  ~~~\n  a\n  ~~~\n- last\n", "- # heading\n  ~~~\n  a\n  ~~~\n- last\n"],
            'tab-indented paragraph after a fenced item' => ["- ~~~\n  code\n  ~~~\n\n\tmore *text*\n", "- ~~~\n  code\n  ~~~\n\n    more _text_\n"],
            'ordered item other than 1 in a parent paragraph' => ["- parent\n  10. Title\n      ===\n", "- parent\n\n  10. Title\n      ===\n"],
            'blank reference label with a title' => ["[ ]: /url \"Tip\"\n", "[ ]: /url \"Tip\"\n"],
            'reference label with an unescaped bracket and a title' => ["[[text]: /url \"Tip\"\n", "[[text]: /url \"Tip\"\n"],
            'quoted underline below a quote in a nested item' => [
                "- parent\n  - child\n  > title\n> ---\n",
                "- parent\n\n  - child\n\n  > title\n\n> ---\n",
            ],
        ];
    }

    public function testDeepQuoteAndLongContainersStayLinear(): void
    {
        $deep = str_repeat('>', 5000) . " text\n";
        $this->assertSame(str_repeat('> ', 500) . str_repeat('>', 4500) . " text\n", $this->converter->convert($deep));

        $start = microtime(true);
        $this->converter->convert(str_repeat("> a\n>\n", 4000));
        $this->converter->convert(str_repeat("- a\n\n  b\n", 4000));
        $this->converter->convert(str_repeat("> a\n", 16000));
        $staircase = '';
        for ($i = 0; $i < 800; $i++) {
            $staircase .= str_repeat(' ', 3 * $i) . "2. item\n";
        }
        $this->converter->convert($staircase . str_repeat(' ', 2400) . "---\n");
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    #[DataProvider('rareBlockHtmlProvider')]
    public function testRareBlocksRenderLikeCommonMark(string $markdown, string $html): void
    {
        $this->assertSame($html, (new DjotConverter())->convert($this->converter->convert($markdown)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rareBlockHtmlProvider(): array
    {
        return [
            'indented code' => ["# H\n\n    *a*\n", "<section id=\"H\">\n<h1>H</h1>\n<pre><code>*a*\n</code></pre>\n</section>\n"],
            'fence under the text of a list item' => [
                "- item\n  ~~~\n  `x`{=tex}\n  ~~~\n",
                "<ul>\n<li>\n<p>item</p>\n<pre><code>`x`{=tex}\n</code></pre>\n</li>\n</ul>\n",
            ],
            'setext heading in a block quote' => [
                "> Title\n> ===\n",
                "<blockquote>\n<h1 id=\"Title\">Title</h1>\n</blockquote>\n",
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titledDefinitions(): array
    {
        return [
            'double quotes' => ["[x][r]\n\n[r]: /u \"t\"\n", "[x][r]\n\n{title=\"t\"}\n[r]: /u\n"],
            'single quotes' => ["[r]: /u 'a \"b\"'\n", "{title=\"a \\\"b\\\"\"}\n[r]: /u\n"],
            'parentheses' => ["[r]: /u (t)\n", "{title=\"t\"}\n[r]: /u\n"],
            'next line' => ["[r]: /u\n  \"t\"\n", "{title=\"t\"}\n[r]: /u\n"],
            'empty title' => ["[r]: /u \"\"\n", "[r]: /u\n"],
            'consecutive definitions' => [
                "[r]: /u \"t\"\n[s]: /v \"w\"\n",
                "{title=\"t\"}\n[r]: /u\n\n{title=\"w\"}\n[s]: /v\n",
            ],
            'pointy destination' => ["[r]: </u> \"t\"\n", "{title=\"t\"}\n[r]: /u\n"],
            'markup and escapes in the destination' => [
                "[r]: /a*b*_c_\\)&amp;d \"t\"\n",
                "{title=\"t\"}\n[r]: /a*b*_c_)&d\n",
            ],
            'in a list item' => ["- a\n\n  [r]: /u \"t\"\n", "- a\n\n  {title=\"t\"}\n  [r]: /u\n"],
            'paragraph after it' => ["[r]: /u \"t\"\n   text\n", "{title=\"t\"}\n[r]: /u\n\n   text\n"],
            'CRLF' => ["[r]: /u \"t\"\r\n", "{title=\"t\"}\r\n[r]: /u\r\n"],
            // Markdown takes the first definition of a label, Djot the last.
            'label defined twice' => ["[r]: /u \"t\"\n[R]: /v\n", "{title=\"t\"}\n[r]: /u\n\n{title=\"t\"}\n[R]: /u\n"],
            'label first defined in a quote' => [
                "> [r]: /u\n\n[R]: /v \"t\"\n",
                "> [r]: /u\n\n[R]: /u\n",
            ],
            'pointy destination with a space' => ["[r]: </a b> \"t\"\n", "{title=\"t\"}\n[r]: /a%20b\n"],
            'labels that are the same after decoding' => [
                "[a&b]: /u\n\n[a&amp;b]: /v \"t\"\n",
                "[a&b]: /u\n\n[a&b]: /v \"t\"\n",
            ],
            'same label in a fenced example' => [
                "~~~\n[r]: /e\n~~~\n\n[r]: /u \"t\"\n",
                "~~~\n[r]: /e\n~~~\n\n{title=\"t\"}\n[r]: /u\n",
            ],
            'inside HTML in a list item' => [
                "- <pre>\n\n  [r]: /u \"t\"\n  </pre>\n",
                "- <pre>\n\n  [r]: /u \"t\"\n  </pre>\n",
            ],
            'escaped closing angle bracket' => ["[r]: </u\\> \"t\"\n", "[r]: </u\\> \"t\"\n"],
            'escaped angle bracket in the destination' => ["[r]: </u\\>> \"t\"\n", "{title=\"t\"}\n[r]: /u>\n"],
            'after HTML in a quote' => [
                "> <pre>\n\n[r]: /u \"t\"\n",
                "> <pre>\n\n{title=\"t\"}\n[r]: /u\n",
            ],
            'labels that differ by an escape' => [
                "[a\\!b]: /u \"t\"\n\n[a!b]: /v \"w\"\n",
                "{title=\"t\"}\n[a\\!b]: /u\n\n{title=\"w\"}\n[a!b]: /v\n",
            ],
            'label defined before indented fences' => [
                " ~~~\n~~~\n\n[r]: /u\n\n~~~\n ~~~\n\n[r]: /v \"t\"\n",
                " ~~~\n\n~~~\n\n[r]: /u\n\n~~~\n\n ~~~\n\n[r]: /v \"t\"\n",
            ],
            'references that differ only in case' => [
                "[&eacute;]: /u\n\n[&Eacute;]: /v \"t\"\n",
                "[é]: /u\n\n[É]: /u\n",
            ],
            'escaped closing bracket in the label' => [
                "[a\\]b]: /u \"t\"\n",
                "[a\\]b]: /u \"t\"\n",
            ],
            'labels that differ in case after decoding' => [
                "[&#201;]: /v\n\n[é]: /u \"t\"\n",
                "[É]: /v\n\n{title=\"t\"}\n[é]: /u\n",
            ],
            'label ending in an escaped backslash' => [
                "[a\\\\]: /u \"t\"\n",
                "{title=\"t\"}\n[a\\\\]: /u\n",
            ],
            'text after the title' => ["[r]: /u \"t\" x\n", "[r]: /u \"t\" x\n"],
            'inside a paragraph' => ["p\n[r]: /u \"t\"\n", "p\n[r]: /u \"t\"\n"],
            'inside a fence' => ["```\n[r]: /u \"t\"\n```\n", "```\n[r]: /u \"t\"\n```\n"],
        ];
    }

    #[DataProvider('titledDefinitions')]
    public function testReferenceDefinitionTitleBecomesAttribute(string $markdown, string $djot): void
    {
        $this->assertSame($djot, (new MarkdownToDjot())->convert($markdown));
    }

    /**
     * Djot for Markdown whose links depend on the lines around them. The HTML is what commonmark.js
     * renders, apart from whitespace, quotes and `<p>` in loose lists.
     *
     * @return array<string, array{string, string}>
     */
    public static function linksAcrossLines(): array
    {
        return [
            'title on a list continuation line' => [
                "10. Install\n    [Guide](/guide \"Setup\")\n",
                '<ol start="10"><li>Install<a href="/guide" title="Setup">Guide</a></li></ol>',
            ],
            'title on an indented paragraph line' => [
                "para\n     [Guide](/guide \"Setup\")\n",
                '<p>para<a href="/guide" title="Setup">Guide</a></p>',
            ],
            'title in the second paragraph of an item' => [
                "10. a\n\n    [x](/u \"T\")\n",
                '<ol start="10"><li><p>a</p><p><a href="/u" title="T">x</a></p></li></ol>',
            ],
            'title right after a footnote reference' => [
                "a[^r][b](/u \"t\")\n",
                '<p>a<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a><a href="/u" title="t">b</a></p>'
                    . '<section role="doc-endnotes"><hr><ol><li id="fn1"><p><a href="#fnref1" role="doc-backlink">↩︎</a></p></li></ol></section>',
            ],
            'title on an indented quote line' => [
                "> para\n>     [x](/u \"T\")\n",
                '<blockquote><p>para<a href="/u" title="T">x</a></p></blockquote>',
            ],
            'title after a label and text' => [
                "[Docs]: Read [this](/u \"Title\") before setup\n",
                '<p>[Docs]: Read <a href="/u" title="Title">this</a> before setup</p>',
            ],
            'title right after a label' => [
                "[a]: [x](/u \"t\")\n",
                '<p>[a]: <a href="/u" title="t">x</a></p>',
            ],
            'title after a code span over two quote lines' => [
                "> `a\n> b` [x](/u \"T\")\n",
                '<blockquote><p><code>ab</code> <a href="/u" title="T">x</a></p></blockquote>',
            ],
            'link text with a list number' => [
                "[a\n2) b](/u \"T\")\n",
                '<p><a href="/u" title="T">a2) b</a></p>',
            ],
            'link text with a list number and a period' => [
                "[a\n2. b](/u \"T\")\n",
                '<p><a href="/u" title="T">a2. b</a></p>',
            ],
            'pipe without a table row' => [
                "| Choose [A | B](/a*b*) now\n",
                '<p>| Choose <a href="/a*b*">A | B</a> now</p>',
            ],
            'open bracket in the item before' => [
                "- [ x\n- plain ](/u \"T\") z\n",
                '<ul><li>[ x</li><li>plain ](/u “T”) z</li></ul>',
            ],
            'open bracket in the row before' => [
                "| [ x | b |\n|---|---|\n| plain ](/u \"T\") z | c |\n",
                '<table><tr><th>[ x</th><th>b</th></tr><tr><td>plain ](/u “T”) z</td><td>c</td></tr></table>',
            ],
            'open bracket in indented code' => [
                "    [ x\n\nplain ](/u \"T\") z\n",
                '<pre><code>[ x</code></pre><p>plain ](/u “T”) z</p>',
            ],
        ];
    }

    #[DataProvider('linksAcrossLines')]
    #[DataProvider('referenceDefinitions')]
    public function testLinksRenderAsInMarkdown(string $markdown, string $html): void
    {
        $rendered = (new DjotConverter())->convert((new MarkdownToDjot())->convert($markdown));

        $this->assertSame($html, str_replace("\n", '', $rendered));
    }

    /**
     * See linksAcrossLines().
     *
     * @return array<string, array{string, string}>
     */
    public static function referenceDefinitions(): array
    {
        return [
            'markup characters in the destination' => ["[r]: /a*b*_c_\n\n[r]\n", '<p><a href="/a*b*_c_">r</a></p>'],
            'markup characters in a quoted definition' => [
                "> [r]: /a*b*\n\n[x][R]\n",
                '<blockquote></blockquote><p><a href="/a*b*">x</a></p>',
            ],
            'markup characters in an item definition' => [
                "10. a\n\n    [r]: /a*b*\n\n[x][r]\n",
                '<ol start="10"><li><p>a</p></li></ol><p><a href="/a*b*">x</a></p>',
            ],
            'escape and character reference' => ["[r]: /a\\*b&amp;c\n\n[r]\n", '<p><a href="/a*b&amp;c">r</a></p>'],
            'angle brackets' => ["[r]: </u>\n\n[r]\n", '<p><a href="/u">r</a></p>'],
            'angle brackets with a space' => ["[r]: </a b>\n\n[r]\n", '<p><a href="/a%20b">r</a></p>'],
            'empty angle brackets' => ["[r]: <>\n\n[r]\n", '<p><a href="">r</a></p>'],
            'indented text below' => ["[r]: /1\n   foo\n\n[r]\n", '<p>foo</p><p><a href="/1">r</a></p>'],
            'defined twice' => ["[r]: /1\n[r]: /2\n\n[r]\n", '<p><a href="/1">r</a></p>'],
            'defined twice, title first' => ["[r]: /1 \"t\"\n[r]: /2\n\n[r]\n", '<p><a href="/1" title="t">r</a></p>'],
            'defined twice, title last' => ["[r]: /1\n\n[r]\n\n[r]: /2 \"t\"\n", '<p><a href="/1">r</a></p>'],
            'defined twice in different case' => [
                "[r]: /1\n[R]: /2\n\n[r] [R] [x][R]\n",
                '<p><a href="/1">r</a> <a href="/1">R</a> <a href="/1">x</a></p>',
            ],
            'defined twice, text below' => ["[r]: /1\n[r]: /2\n  text\n\n[r]\n", '<p>text</p><p><a href="/1">r</a></p>'],
            'defined again in a quote' => [
                "[r]: /1\n\n> [r]:/2\n\n[r]\n",
                '<blockquote></blockquote><p><a href="/1">r</a></p>',
            ],
            'defined again in an item' => [
                "[r]: /1\n\n- [R]: /2\n  text\n\n[r] [R]\n",
                '<ul><li>text</li></ul><p><a href="/1">r</a> <a href="/1">R</a></p>',
            ],
            'example in HTML in an item' => [
                "- <pre>\n\n  [r]: /1\n  </pre>\n\n[r]: /2\n\n[r]\n",
                '<ul><li><p>&lt;pre&gt;</p><p>[r]: /1&lt;/pre&gt;</p></li></ul><p><a href="/2">r</a></p>',
            ],
            'example in an indented fence' => ["  ~~~\n\n[r]:/a*b*\n  ~~~\n", '<pre><code>[r]:/a*b*</code></pre>'],
            'example in HTML' => [
                "[r]: /1\n\n<div>\n[r]: /2\n</div>\n\n[r]\n",
                '<p>&lt;div&gt;[r]: /2&lt;/div&gt;</p><p><a href="/1">r</a></p>',
            ],
            'after unclosed HTML in a quote' => [
                "> <pre>\n\n  [r]:/u\n\n[r]\n",
                '<blockquote><p>&lt;pre&gt;</p></blockquote><p><a href="/u">r</a></p>',
            ],
            'after a number that starts no list' => [
                "[r]: /1\n\np\n2. [r]: /2\n",
                '<p>p2. [r]: /2</p>',
            ],
            'defined again in a third-level item' => [
                "[r]: /1\n\n- - - [r]: /2\n\n[r]\n",
                '<ul><li><ul><li><ul><li></li></ul></li></ul></li></ul><p><a href="/1">r</a></p>',
            ],
            'labels that read the same in Djot' => [
                "[&eacute;]: /1\n[É]: /2\n[&Eacute;]: /3\n\n[x][É] [y][&eacute;]\n",
                '<p><a href="/2">x</a> <a href="/1">y</a></p>',
            ],
            'link right after a reference' => [
                "[r]: /1\n\n[x][r][R](/foo)\n",
                '<p><a href="/1">x</a><a href="/foo">R</a></p>',
            ],
            'title right after a collapsed reference' => [
                "[r]: /1\n\n[r][][b](/u \"t\")\n",
                '<p><a href="/1">r</a><a href="/u" title="t">b</a></p>',
            ],
            'example in top-level HTML' => [
                "[r]: /1\n\n<pre>\n[r]: /a&amp;b\n</pre>\n\n[r]\n",
                '<p>&lt;pre&gt;[r]: /a&amp;b&lt;/pre&gt;</p><p><a href="/1">r</a></p>',
            ],
            'after unclosed HTML in the item before' => [
                "- <pre>\n- new\n\n  [r]: /u\n\n[r]\n",
                '<ul><li><p>&lt;pre&gt;</p></li><li><p>new</p></li></ul><p><a href="/u">r</a></p>',
            ],
            'defined again in a third-level item, with a title' => [
                "[r]: /1 \"t\"\n\n- - - [r]: /2\n\n[r]\n",
                '<ul><li><ul><li><ul><li></li></ul></li></ul></li></ul><p><a href="/1" title="t">r</a></p>',
            ],
            'brackets in a link destination' => ["[r]: /1\n\n[x](/u?[r]=1)\n", '<p><a href="/u?[r]=1">x</a></p>'],
            'label over two lines' => ["[a b]: /1\n[A B]: /2\n\n[x][A\nB]\n", '<p><a href="/1">x</a></p>'],
            'different case and a character reference' => [
                "[a&amp;b]: /u\n\n[A&amp;B] [A&amp;B][]\n",
                '<p><a href="/u">A&amp;B</a> <a href="/u">A&amp;B</a></p>',
            ],
            'image reference in a link with a title' => [
                "[![i][r]](/u \"t\")\n\n[r]: /i\n",
                '<p><a href="/u" title="t"><img alt="i" src="/i"></a></p>',
            ],
            'hyphen before a label' => ["-[r]: <https://e.x>\n", '<p>-[r]: <a href="https://e.x">https://e.x</a></p>'],
            'different case' => ["[x][R]\n\n[r]: /u\n", '<p><a href="/u">x</a></p>'],
            'after an HTML block in a list item' => ["- item\n\n  <pre>\n\n[r]: /u\n\n[r]\n", '<ul><li><p>item</p><p>&lt;pre&gt;</p></li></ul><p><a href="/u">r</a></p>'],
            'example in an HTML block in a quote in a list item' => [
                "- > <pre>\n  > [r]: /2\n  > </pre>\n\n[x][r]\n",
                '<ul><li><blockquote><p>&lt;pre&gt;[r]: /2&lt;/pre&gt;</p></blockquote></li></ul><p><a>x</a></p>',
            ],
            'image text with a caret' => ["[r]: /a\n\n![^alt][R]\n", '<p><img alt="^alt" src="/a"></p>'],
            'different case, collapsed' => ["[R][]\n\n[r]: /u\n", '<p><a href="/u">R</a></p>'],
            'different case, shortcut' => ["[É]\n\n[é]: /u\n", '<p><a href="/u">É</a></p>'],
            'different case, image' => ["![x][R]\n\n[r]: /u\n", '<p><img alt="x" src="/u"></p>'],
            'different case and emphasis' => ["[x][*Q*]\n\n[*q*]: /u\n", '<p><a href="/u">x</a></p>'],
            'different case and code' => ["[x][`Q`]\n\n[`q`]: /u\n", '<p><a href="/u">x</a></p>'],
            'underscore in a shortcut' => ["[foo_bar]\n\n[foo_bar]: /u\n", '<p><a href="/u">foo_bar</a></p>'],
            'no reference without an open bracket' => ["a][R]\n\n[r]: /u\n", '<p>a][R]</p>'],
            'different case in code' => ["`[x][R]`\n\n[r]: /u\n", '<p><code>[x][R]</code></p>'],
        ];
    }

    public function testReferenceMarksStayOutOfTrustedHtml(): void
    {
        $markdown = "<a title=\"[x][R] [R]\">y</a>\n\n[r]: /u\n";

        $this->assertStringContainsString('<a title="[x][R] [R]">', (new MarkdownToDjot(true))->convert($markdown));
    }

    public function testNumberOtherThanOneDoesNotInterruptAParagraph(): void
    {
        $converter = new MarkdownToDjot();

        $this->assertSame("text\n2. b\n", $converter->convert("text\n2. b\n"));
        $this->assertSame("text\n\n1. b\n", $converter->convert("text\n1. b\n"));
        $this->assertSame("1. a\n2. b\n", $converter->convert("1. a\n2. b\n"));
    }

    public function testRawSyntaxInItemFenceStaysCodeWithNestedBlocks(): void
    {
        $djot = (new MarkdownToDjot())->convert("- a\n  ~~~\n  `x`{=tex}\n  ~~~\n");

        foreach ([false, true] as $nested) {
            $this->assertStringContainsString("<code>`x`{=tex}\n</code>", (new DjotConverter(nestedBlocksInLists: $nested))->convert($djot));
        }
    }

    #[DataProvider('literalMarkdownProvider')]
    public function testMarkdownTextIsNoDjotMarkup(string $markdown, string $djot): void
    {
        $this->assertSame($djot, $this->converter->convert($markdown));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function literalMarkdownProvider(): array
    {
        return [
            'merge markers in cells' => ["Name | Op\n--- | ---\nLess | <\nPower | ^", "| Name | Op |\n|---|---|\n| Less | \\< |\n| Power | \\^ |"],
            'merge markers without spaces' => ["|^|<|\n|---|---|\n|<|^|", "|\\^|\\<|\n|---|---|\n|\\<|\\^|"],
            'no merge markers' => ["| a | b |\n|---|---|\n| \\^ | <b |\n| x \\| ^ | ^^ |", "| a | b |\n|---|---|\n| \\^ | <b |\n| x \\| ^ | ^^ |"],
            'option labels' => ["- [a] Option A\n- [b]\n  - [-] C\n\n> * [/] d", "- \\[a] Option A\n- \\[b]\n\n  - \\[-] C\n\n> * \\[/] d"],
            'labels that are no task box' => ["- [a](u) x\n- [b]{.k} y\n- [ab] z\n-  [c] w\n\n1. [d] v", "- [a](u) x\n- [b]{.k} y\n- [ab] z\n-  [c] w\n\n1. [d] v"],
            'label of a reference' => ["- [a] x\n\n[a]: /u", "- [a][] x\n\n[a]: /u"],
            'label in code' => ["```\n- [a] {x}\n```", "```\n- [a] {x}\n```"],
            'placeholders' => ['Hello {name}, {first name}! /users/{id} {{x}}', 'Hello \{name\}, \{first name\}! /users/\{id\} {\{x\}}'],
            'placeholders in markup' => ['# {a}' . "\n\n**{b}** _{c}_ [{d}](u) ~~{e}~~", "# \\{a\\}\n\n*\\{b\\}* _\\{c\\}_ [\\{d\\}](u) {-\\{e\\}-}"],
            'attributes' => ['w{.a} [b](u){download} `c`{k} *d*{e} x{#i y=z}', 'w{.a} [b](u){download} `c`{k} _d_{e} x{#i y=z}'],
            'braces in code, math and autolinks' => ['`{a}` $\frac{a}{b}$ <http://a.b/{id}>', '`{a}` $`\frac{a}{b}` <http://a.b/{id}>'],
            'attributes of other spans' => ['~~a~~{b} ==a=={b} ^a^{b} ~a~{b} id={id}', '{-a-}{b} {=a=}{b} ^a^{b} ~a~{b} id=\{id\}'],
            'placeholder in a span with attributes' => ['~~Hello {name}~~{.old}', '{-Hello \{name\}-}{.old}'],
            'no frontmatter' => ["{first} to {last}\n\n---\n\n{name}\n\n---", "\\{first\\} to \\{last\\}\n\n---\n\n\\{name\\}\n\n---"],
            'frontmatter' => ["---\ntitle: \"Hello {name}\"\n---\n\n{name}", "---\ntitle: \"Hello {name}\"\n---\n\n\\{name\\}"],
            'no attributes' => ['{0} { } \{a}', '{0} { } \{a}'],
        ];
    }

    public function testTaskNextToACodeBlockStaysATask(): void
    {
        $this->assertSame("- [x] Done\n\n~~~sh\n-  [x] make\n~~~", $this->converter->convert("-  [x] Done\n\n~~~sh\n-  [x] make\n~~~"));
    }
}
