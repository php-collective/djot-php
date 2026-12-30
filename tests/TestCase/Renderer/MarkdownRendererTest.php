<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Renderer;

use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Node\Block\Paragraph;
use Djot\Node\Document;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\Symbol;
use Djot\Renderer\MarkdownRenderer;
use Djot\Util\StringUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class MarkdownRendererTest extends TestCase
{
    protected DjotConverter $converter;

    protected MarkdownRenderer $renderer;

    protected function setUp(): void
    {
        $this->converter = new DjotConverter();
        $this->renderer = new MarkdownRenderer();
    }

    public function testBasicParagraph(): void
    {
        $djot = 'Hello world!';
        $document = $this->converter->parse($djot);

        $this->assertSame("Hello world!\n", $this->renderer->render($document));
    }

    public function testEmphasis(): void
    {
        $djot = 'This is _emphasized_ text.';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('*emphasized*', $this->renderer->render($document));
    }

    public function testStrong(): void
    {
        $djot = 'This is *strong* text.';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('**strong**', $this->renderer->render($document));
    }

    public function testHeadings(): void
    {
        $djot = "# Heading 1\n\n## Heading 2\n\n### Heading 3";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('# Heading 1', $result);
        $this->assertStringContainsString('## Heading 2', $result);
        $this->assertStringContainsString('### Heading 3', $result);
    }

    public function testLinks(): void
    {
        $djot = '[Example](https://example.com)';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('[Example](https://example.com)', $this->renderer->render($document));
    }

    public function testLinkWithTitle(): void
    {
        $djot = '[Example](https://example.com){title="Title"}';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('[Example](<https://example.com> "Title")', $this->renderer->render($document));
    }

    public function testLinkDestinationWithQuotedTextStaysTheDestination(): void
    {
        // Djot has no link titles: the space and quotes belong to the href.
        $document = $this->converter->parse('[Example](https://example.com "Title")');

        $this->assertSame("[Example](<https://example.com \"Title\">)\n", $this->renderer->render($document));
    }

    public function testImages(): void
    {
        $djot = '![Alt text](image.png)';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('![Alt text](image.png)', $this->renderer->render($document));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function imageAltProvider(): array
    {
        return [
            'escaped backticks in two images' => ['![a\\`b](/a) and ![c\\`d](/b)', "![a&#96;b](/a) and ![c&#96;d](/b)\n"],
            'escaped emphasis markers' => ['![\\*x\\*](/u)', "![`*`x`*`](/u)\n"],
            'code span with link syntax' => ['![`[a](b)`](/u)', "![\\[a\\]\\(b\\)](/u)\n"],
            'code span with a line break' => ["![`a\n# b`](/u)", "![a \\# b](/u)\n"],
            'dollars' => ['![Price: \$\$](/u)', "![Price\\: `$$`](/u)\n"],
            'unmatched closing bracket' => ['![a\\]b](/u)', "![a\\]b](/u)\n"],
            'nested brackets' => ['![a \\[b \\[c\\]\\] d](/u)', "![a \\[b \\[c\\]\\] d](/u)\n"],
            'trailing backslash' => ['![a\\\\](/u)', "![a\\\\](/u)\n"],
            'pipe before a delimiter-like line' => ["![a\\|b](/u)\n-|-", "![a\\|b](/u)\n-|-\n"],
            'pipe in a table cell' => ["| h |\n|---|\n| ![x\\|y `p|q`](/u) |", "| h |\n| --- |\n| ![x\\|y p\\|q](/u) |\n"],
            'autolink shapes' => ['![www.e.x a@b.cd](/u)', "![www\\.e\\.x a\\@b\\.cd](/u)\n"],
            'caret' => ['![^a](/u)', "![\\^a](/u)\n"],
            'dollar in two images' => ['![Cost \$](/a) and ![Cost \$](/b)', "![Cost `$`](/a) and ![Cost `$`](/b)\n"],
            'two asterisks' => ['![\\*\\*](/u)', "![`**`](/u)\n"],
        ];
    }

    /**
     * Alt text is written as literal text that GFM and MarkdownToDjot read back.
     */
    #[DataProvider('imageAltProvider')]
    public function testImageAltIsLiteralText(string $djot, string $markdown): void
    {
        $this->assertSame($markdown, $this->renderer->render($this->converter->parse($djot)));

        $images = static function (string $html): array {
            preg_match_all('/<img alt="([^"]*)" src="([^"]*)">/', $html, $matches, PREG_SET_ORDER);

            return array_map(static fn (array $m): array => [str_replace("\n", ' ', $m[1]), $m[2]], $matches);
        };
        $expected = $images($this->converter->convert($djot));
        $this->assertNotSame([], $expected);
        $this->assertSame($expected, $images($this->converter->convert((new MarkdownToDjot())->convert($markdown))));
    }

    /**
     * MarkdownToDjot pairs any backtick on the line with one a code span would add.
     *
     * @return array<string, array{string, string}>
     */
    public static function imageAltAfterBacktickProvider(): array
    {
        return [
            'escaped backtick' => ['\\` ![Price \\$5](/a) or ![x\\*](/b)', "\\` ![Price \\$5](/a) or ![x\\*](/b)\n"],
            'code span' => ['`c` ![\\*\\*](/u)', "`c` ![\\*\\*](/u)\n"],
            'next line' => ["a \\`\n![\\$](/u)", "a \\`\n![`$`](/u)\n"],
            'inside a link' => ['[\\` ![\\$](/i)](/l)', "[\\` ![\\$](/i)](/l)\n"],
            'before a link' => ['\\` [![\\$](/i)](/l)', "\\` [![\\$](/i)](/l)\n"],
            'earlier table cell' => ["| \\` | ![\\$](/u) |\n|--|--|", "| \\` | ![\\$](/u) |\n| --- | --- |\n"],
        ];
    }

    #[DataProvider('imageAltAfterBacktickProvider')]
    public function testImageAltAfterBacktickEscapes(string $djot, string $markdown): void
    {
        $this->assertSame($markdown, $this->renderer->render($this->converter->parse($djot)));
    }

    public function testBacktickCheckScalesWithTheCellsOfARow(): void
    {
        $time = function (string $source): float {
            $document = $this->converter->parse($source);
            $this->renderer->render($document);
            $best = INF;
            for ($run = 0; $run < 5; $run++) {
                $usage = getrusage();
                $this->renderer->render($document);
                $after = getrusage();
                $best = min($best, ($after['ru_utime.tv_sec'] - $usage['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $usage['ru_utime.tv_usec']) / 1e6);
            }

            return $best;
        };
        $narrow = $time(str_repeat('|' . str_repeat(' x |', 1000) . "\n", 16));
        $wide = $time('|' . str_repeat(' x |', 16000));

        // Both tables have as many cells, so linear work takes about as long; a scan
        // of the row per cell makes the single wide row about 16x slower.
        $this->assertLessThan(3.0, $wide / max($narrow, 0.0001));
    }

    public function testTableCellStateEndsWithTheCell(): void
    {
        $this->renderer->render($this->converter->parse("| h |\n|---|\n| ![a\\|b](/u) |"));

        $this->assertSame("![a\\|b](/u)\n", $this->renderer->render($this->converter->parse('![a\\|b](/u)')));
    }

    public function testCodeBlock(): void
    {
        $djot = "```php\necho \"Hello\";\n```";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('```php', $result);
        $this->assertStringContainsString('echo "Hello";', $result);
        $this->assertStringContainsString('```', $result);
    }

    public function testInlineCode(): void
    {
        $djot = 'Use `print()` function.';
        $document = $this->converter->parse($djot);

        $this->assertStringContainsString('`print()`', $this->renderer->render($document));
    }

    public function testEscapesLessThanThatWouldOpenMarkup(): void
    {
        $document = $this->converter->parse('a<b>c');

        $this->assertSame("a\\<b>c\n", $this->renderer->render($document));
    }

    public function testLeavesComparisonOperatorsUnescaped(): void
    {
        $document = $this->converter->parse('a < b and 3 > 2');

        $this->assertSame("a < b and 3 > 2\n", $this->renderer->render($document));
    }

    public function testAutolinkLessThanIsNotEscaped(): void
    {
        $document = $this->converter->parse('<https://example.com>');

        $this->assertSame("[https://example.com](https://example.com)\n", $this->renderer->render($document));
    }

    public function testCodeSpanLessThanIsNotEscaped(): void
    {
        $document = $this->converter->parse('`<b>`');

        $this->assertSame("`<b>`\n", $this->renderer->render($document));
    }

    public function testLessThanEscapeLookahead(): void
    {
        $document = $this->converter->parse("5 < 6\n\nx<!DOCTYPE y\n\nz</b> w\n\nq<?php r");

        $this->assertSame(
            "5 < 6\n\nx\\<!DOCTYPE y\n\nz\\</b> w\n\nq\\<?php r\n",
            $this->renderer->render($document),
        );
    }

    public function testUnorderedList(): void
    {
        // Test dash marker
        $djot = "- Item 1\n- Item 2\n- Item 3";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('- Item 1', $result);
        $this->assertStringContainsString('- Item 2', $result);
        $this->assertStringContainsString('- Item 3', $result);

        // Test asterisk marker (round-trip)
        $djot = "* Item 1\n* Item 2";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('* Item 1', $result);
        $this->assertStringContainsString('* Item 2', $result);

        // Test plus marker (round-trip)
        $djot = "+ Item 1\n+ Item 2";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('+ Item 1', $result);
        $this->assertStringContainsString('+ Item 2', $result);
    }

    public function testOrderedList(): void
    {
        // Numeric with dot - preserved
        $djot = "1. First\n2. Second\n3. Third";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('1. First', $result);
        $this->assertStringContainsString('2. Second', $result);
        $this->assertStringContainsString('3. Third', $result);

        // Numeric with parenthesis - preserved (valid CommonMark)
        $djot = "1) First\n2) Second";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('1) First', $result);
        $this->assertStringContainsString('2) Second', $result);

        // Alphabetic - normalized to numeric (not standard Markdown)
        $djot = "a. First\nb. Second\nc. Third";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('1. First', $result);
        $this->assertStringContainsString('2. Second', $result);

        // Roman numerals - normalized to numeric (not standard Markdown)
        $djot = "i. First\nii. Second\niii. Third";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('1. First', $result);
        $this->assertStringContainsString('2. Second', $result);

        // Parenthesized format - normalized to dot (not standard Markdown)
        $djot = "(1) First\n(2) Second";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('1. First', $result);
        $this->assertStringContainsString('2. Second', $result);
    }

    public function testTaskList(): void
    {
        $djot = "- [ ] Todo\n- [x] Done";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('[ ]', $result);
        $this->assertStringContainsString('[x]', $result);
    }

    public function testNestedListIndentsByParentMarkerWidth(): void
    {
        $result = $this->renderer->render($this->converter->parse("- a\n\n  - b\n\n    - c"));

        $this->assertStringContainsString("\n  - b\n", $result);
        $this->assertStringContainsString("\n    - c\n", $result);

        $result = $this->renderer->render($this->converter->parse("1. a\n\n   1. b\n\n      1. c"));

        $this->assertStringContainsString("\n   1. b\n", $result);
        $this->assertStringContainsString("\n      1. c\n", $result);
    }

    public function testTaskListContentIndentIgnoresCheckbox(): void
    {
        $result = $this->renderer->render($this->converter->parse("- [x] a\n\n  second\n\n  - b"));

        $this->assertStringContainsString("\n  second\n", $result);
        $this->assertStringContainsString("\n  - b\n", $result);
    }

    public function testListBlankLinesCarryNoTrailingWhitespace(): void
    {
        $result = $this->renderer->render($this->converter->parse("- a\n\n  - b\n\n    para\n\n    ```\n    x\n\n    y\n    ```"));

        $this->assertSame("- a\n\n  - b\n\n    para\n\n    ```\n    x\n\n    y\n    ```\n", $result);
    }

    public function testListKeepsConsecutiveBlankLinesInCode(): void
    {
        $result = $this->renderer->render($this->converter->parse("- a\n\n  ```\n  x\n\n\n  y\n  ```"));

        $this->assertStringContainsString("  ```\n  x\n  \n  \n  y\n  ```\n", $result);
    }

    public function testCodeBlockKeepsConsecutiveBlankLines(): void
    {
        $result = $this->renderer->render($this->converter->parse("```\nx\n\n\ny\n```\n"));

        $this->assertSame("```\nx\n\n\ny\n```\n", $result);
    }

    public function testCodeBlockInDivKeepsConsecutiveBlankLines(): void
    {
        $result = $this->renderer->render($this->converter->parse("a\n\n::: d\n```\nx\n\n\ny\n```\n:::\n\nb\n"));

        $this->assertSame("a\n\n```\nx\n\n\ny\n```\n\nb\n", $result);
    }

    public function testRawHtmlKeepsConsecutiveBlankLinesButNotAtItsEdges(): void
    {
        $result = $this->renderer->render($this->converter->parse("a\n\n```=html\n\n\n<pre>\n\n\n</pre>\n\n\n```\n\nb\n"));

        $this->assertSame("a\n\n<pre>\n\n\n</pre>\n\nb\n", $result);
    }

    public function testListenerBlockOutputKeepsConsecutiveBlankLines(): void
    {
        $this->renderer->on('render.code_block', function (RenderEvent $event): void {
            $event->setHtml("~~~\nx\n\n\ny\n~~~\n\n\n\n");
        });

        $result = $this->renderer->render($this->converter->parse("a\n\n```\nignored\n```\n\nb\n"));

        $this->assertSame("a\n\n~~~\nx\n\n\ny\n~~~\n\nb\n", $result);
    }

    public function testListenerNewlineOnlyBlockKeepsSeparator(): void
    {
        $this->renderer->on('render.heading', function (RenderEvent $event): void {
            $event->setHtml('Title');
        });
        $this->renderer->on('render.thematic_break', function (RenderEvent $event): void {
            $event->setHtml("\n\n\n\n");
        });

        $result = $this->renderer->render($this->converter->parse("# Title\n\n---\n\nBody\n"));

        $this->assertSame("Title\n\nBody\n", $result);
    }

    public function testListenerCrlfSeparatorCountsOnce(): void
    {
        $this->renderer->on('render.heading', function (RenderEvent $event): void {
            $event->setHtml("Title\r\n\r\n\r\n\r\n");
        });

        $result = $this->renderer->render($this->converter->parse("# Title\n\nBody\n"));

        $this->assertSame("Title\n\nBody\n", $result);
    }

    public function testControlCharacterParagraphKeepsOneSeparator(): void
    {
        $result = $this->renderer->render($this->converter->parse("a\n\n\x01\n\nb"));

        $this->assertSame("a\n\nb\n", $result);
    }

    public function testListenerSeparatorSurvivesUntitledDiv(): void
    {
        $this->renderer->on('render.heading', function (RenderEvent $event): void {
            $event->setHtml('Title');
        });
        $this->renderer->on('render.paragraph', function (RenderEvent $event): void {
            $event->setHtml("\n\nBody");
        });

        $result = $this->renderer->render($this->converter->parse("# Title\n\n::: note\nbody\n:::\n"));

        $this->assertSame("Title\n\nBody\n", $result);
    }

    public function testListenerSeparatorInDefinitionListIsLimited(): void
    {
        $this->renderer->on('render.definition_term', function (RenderEvent $event): void {
            $event->setHtml("Term\n\n\n\n");
        });

        $result = $this->renderer->render($this->converter->parse(": t\n\n  a\n"));

        $this->assertSame("Term\n\n: a\n", $result);
    }

    public function testBlockSeparatorsStayOneBlankLine(): void
    {
        $result = $this->renderer->render($this->converter->parse("::: note\n# t\n\nx\n:::\n\n- a\n- b\n\n{% note %}\n\n: term\n\n  def\n\nend\n"));

        $this->assertSame("# t\n\nx\n\n- a\n- b\n\n**term**\n: def\n\nend\n", $result);
    }

    public function testBlockQuote(): void
    {
        $djot = '> This is quoted text.';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('> This is quoted text.', $result);
    }

    public function testThematicBreak(): void
    {
        $djot = "Above\n\n***\n\nBelow";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('***', $result);

        // Test with dashes
        $djot = "Above\n\n---\n\nBelow";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('---', $result);
    }

    public function testTable(): void
    {
        $djot = "| A | B |\n|---|---|\n| 1 | 2 |";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('| A | B |', $result);
        $this->assertStringContainsString('| --- | --- |', $result);
        $this->assertStringContainsString('| 1 | 2 |', $result);
    }

    public function testTableAlignment(): void
    {
        $djot = "| Left | Center | Right |\n|:-----|:------:|------:|\n| L | C | R |";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString(':---', $result);
        $this->assertStringContainsString(':---:', $result);
        $this->assertStringContainsString('---:', $result);
    }

    public function testSuperscript(): void
    {
        $djot = 'E=mc^2^';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('<sup>2</sup>', $result);
    }

    public function testSubscript(): void
    {
        $djot = 'H~2~O';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('<sub>2</sub>', $result);
    }

    public function testHighlight(): void
    {
        $djot = 'Text {=highlighted=} here';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('<mark>highlighted</mark>', $result);
    }

    public function testDelete(): void
    {
        $djot = 'Text {-deleted-} here';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('~~deleted~~', $result);
    }

    public function testInsert(): void
    {
        $djot = 'Text {+inserted+} here';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('<ins>inserted</ins>', $result);
    }

    public function testFootnote(): void
    {
        $djot = "Text[^1]\n\n[^1]: Footnote content";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('[^1]', $result);
        $this->assertStringContainsString('[^1]: Footnote content', $result);
    }

    public function testMathInline(): void
    {
        $djot = 'Equation $`E = mc^2` here.';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('$E = mc^2$', $result);
    }

    public function testMathDisplay(): void
    {
        $djot = '$$`x^2 + y^2 = z^2`';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('$$x^2 + y^2 = z^2$$', $result);
    }

    public function testHardBreak(): void
    {
        $djot = "Line 1\\\nLine 2";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        // Hard break in Markdown is two spaces before newline
        $this->assertStringContainsString("  \n", $result);
    }

    public function testRawHtml(): void
    {
        $djot = 'Text `<span>raw</span>`{=html} more';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('<span>raw</span>', $result);
    }

    public function testDefinitionList(): void
    {
        $djot = ": Term\n\n  Definition";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        // Definition lists approximated with bold + colon prefix
        $this->assertStringContainsString('**Term**', $result);
        $this->assertStringContainsString(': Definition', $result);
    }

    public function testDefinitionListMultipleTermsMultipleDefinitions(): void
    {
        // Use `: +` continuation marker to create multiple dd elements
        $djot = ": color\n: colour\n\n  The visual property.\n\n: +\n\n  Used in design.";
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        // Multiple terms
        $this->assertStringContainsString('**color**', $result);
        $this->assertStringContainsString('**colour**', $result);
        // Multiple definitions (created via `: +` marker)
        $this->assertSame(2, substr_count($result, ': '));
        $this->assertStringContainsString('The visual property.', $result);
        $this->assertStringContainsString('Used in design.', $result);
    }

    public function testComplexDocument(): void
    {
        $djot = <<<'DJOT'
# Welcome

This is a *paragraph* with _emphasis_.

## Features

- Item one
- Item two

```php
echo "Hello";
```
DJOT;

        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('# Welcome', $result);
        $this->assertStringContainsString('**paragraph**', $result);
        $this->assertStringContainsString('*emphasis*', $result);
        $this->assertStringContainsString('## Features', $result);
        $this->assertStringContainsString('- Item one', $result);
        $this->assertStringContainsString('```php', $result);
    }

    public function testEventReplaceContent(): void
    {
        $this->renderer->on('render.symbol', function (RenderEvent $event): void {
            $symbol = $event->getNode();
            if ($symbol instanceof Symbol) {
                $emoji = match ($symbol->getName()) {
                    'heart' => ':heart_emoji:',
                    'star' => ':star_emoji:',
                    default => ':' . $symbol->getName() . ':',
                };
                $event->setHtml($emoji);
            }
        });

        $djot = 'I :heart: Djot!';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString(':heart_emoji:', $result);
    }

    public function testEventWildcard(): void
    {
        $nodeTypes = [];
        $this->renderer->on('render.*', function (RenderEvent $event) use (&$nodeTypes): void {
            $nodeTypes[] = $event->getNode()->getType();
        });

        $djot = "# Hello\n\nWorld";
        $document = $this->converter->parse($djot);
        $this->renderer->render($document);

        $this->assertContains('heading', $nodeTypes);
        $this->assertContains('paragraph', $nodeTypes);
        $this->assertContains('text', $nodeTypes);
    }

    public function testEventOff(): void
    {
        $called = false;
        $this->renderer->on('render.paragraph', function () use (&$called): void {
            $called = true;
        });

        $this->renderer->off('render.paragraph');
        $djot = 'Test paragraph';
        $document = $this->converter->parse($djot);
        $this->renderer->render($document);

        $this->assertFalse($called);
    }

    public function testEventPreventDefault(): void
    {
        $this->renderer->on('render.heading', function (RenderEvent $event): void {
            $event->setHtml('CUSTOM_HEADING_TEXT');
        });

        $djot = '# Original Title';
        $document = $this->converter->parse($djot);
        $result = $this->renderer->render($document);

        $this->assertStringContainsString('CUSTOM_HEADING_TEXT', $result);
        $this->assertStringNotContainsString('Original Title', $result);
    }

    // ==================== Round-Trip Tests ====================
    // Tests: Djot → MarkdownRenderer → MarkdownToDjot → Djot

    #[DataProvider('roundTripProvider')]
    public function testRoundTrip(string $djot, string $expected, string $description): void
    {
        $markdownToDjot = new MarkdownToDjot();

        // Djot → AST → Markdown
        $document = $this->converter->parse($djot);
        $markdown = $this->renderer->render($document);

        // Markdown → Djot
        $djotBack = $markdownToDjot->convert($markdown);

        $this->assertSame($expected, trim($djotBack), $description);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function roundTripProvider(): array
    {
        return [
            'paragraph' => [
                'Hello world!',
                'Hello world!',
                'Simple paragraph should round-trip',
            ],
            'heading' => [
                '# Heading 1',
                '# Heading 1',
                'Heading should round-trip',
            ],
            'emphasis' => [
                'Text with _emphasis_ here.',
                'Text with _emphasis_ here.',
                'Emphasis should round-trip',
            ],
            'strong' => [
                'Text with *strong* here.',
                'Text with *strong* here.',
                'Strong should round-trip',
            ],
            'link' => [
                '[Example](https://example.com)',
                '[Example](https://example.com)',
                'Link should round-trip',
            ],
            'code_block' => [
                "```php\necho 'hello';\n```",
                "```php\necho 'hello';\n```",
                'Code block should round-trip',
            ],
            'unordered_list' => [
                "- Item 1\n- Item 2",
                "- Item 1\n- Item 2",
                'Unordered list should round-trip',
            ],
            'ordered_list' => [
                "1. First\n2. Second",
                "1. First\n2. Second",
                'Ordered list should round-trip',
            ],
            'blockquote' => [
                '> Quoted text here.',
                '> Quoted text here.',
                'Blockquote should round-trip',
            ],
            'thematic_break_dash' => [
                "Above\n\n---\n\nBelow",
                "Above\n\n---\n\nBelow",
                'Thematic break with dashes should round-trip',
            ],
            'thematic_break_star' => [
                "Above\n\n***\n\nBelow",
                "Above\n\n***\n\nBelow",
                'Thematic break with stars should round-trip',
            ],
        ];
    }

    /**
     * Tests elements that go through HTML but round-trip back to Djot
     */
    public function testRoundTripViaHtml(): void
    {
        $markdownToDjot = new MarkdownToDjot();

        $cases = [
            ['^superscript^', '^superscript^', 'Superscript via <sup>'],
            ['~subscript~', '~subscript~', 'Subscript via <sub>'],
            ['{=highlight=}', '{=highlight=}', 'Highlight via <mark>'],
            ['{+insert+}', '{+insert+}', 'Insert via <ins>'],
            [':smile:', ':smile:', 'Symbol preserved'],
            ['$`x^2`', '$`x^2`', 'Inline math'],
            ['$$`x^2`', '$$`x^2`', 'Display math'],
        ];

        foreach ($cases as [$djot, $expected, $description]) {
            $document = $this->converter->parse($djot);
            $markdown = $this->renderer->render($document);
            $djotBack = trim($markdownToDjot->convert($markdown));

            $this->assertSame($expected, $djotBack, $description);
        }
    }

    /**
     * Documents features that are truly lost in round-trip
     */
    public function testRoundTripLossy(): void
    {
        $markdownToDjot = new MarkdownToDjot();

        // Span attributes are lost - no way to represent in Markdown
        $djot = '[span text]{.class #id}';
        $document = $this->converter->parse($djot);
        $markdown = $this->renderer->render($document);
        $djotBack = trim($markdownToDjot->convert($markdown));

        $this->assertSame('span text', $djotBack, 'Span attributes are lost');
    }

    public function testOrderedListStartOverNineDigitsFallsBackToHtml(): void
    {
        $result = $this->renderer->render($this->converter->parse("1234567890. x\n1234567891. y\n"));

        $this->assertSame("<ol start=\"1234567890\">\n<li>\n\nx\n\n</li>\n<li>\n\ny\n\n</li>\n</ol>\n", $result);
    }

    public function testOrderedListCounterStaysWithinNineDigits(): void
    {
        $result = $this->renderer->render($this->converter->parse("999999999. x\n1000000000. y\n"));

        $this->assertSame("999999999. x\n999999999. y\n", $result);
    }

    public function testNestedListInHtmlListFallbackKeepsBlankLine(): void
    {
        $djot = "1000000000. outer\n\n   - inner\n\n   after\n";
        $result = $this->renderer->render($this->converter->parse($djot));

        $this->assertSame("<ol start=\"1000000000\">\n<li>\n\nouter\n\n- inner\n\nafter\n\n</li>\n</ol>\n", $result);
    }

    public function testFootnoteLabelsThatDifferOnlyInCaseStayDistinct(): void
    {
        $result = $this->renderer->render($this->converter->parse("x[^a] y[^A]\n\n[^a]: one\n\n[^A]: two\n"));

        $this->assertSame("x[^a] y[^A_2]\n\n[^a]: one\n[^A_2]: two\n", $result);
    }

    public function testFootnoteLabelsGfmRejectsAreRenamed(): void
    {
        $djot = "x[^a b] y[^a_b] z[^ä]\n\n[^a b]: one\n\n[^a_b]: two\n\n[^ä]: three\n";
        $result = $this->renderer->render($this->converter->parse($djot));

        $this->assertSame("x[^a_b_2] y[^a_b] z[^fn]\n\n[^a_b_2]: one\n[^a_b]: two\n[^fn]: three\n", $result);
    }

    public function testFootnoteContinuationParagraphStaysInTheNote(): void
    {
        $result = $this->renderer->render($this->converter->parse("x[^n]\n\n[^n]: y\n\n    z\n"));

        $this->assertSame("x[^n]\n\n[^n]: y\n\n    z\n", $result);
    }

    public function testTrailingBackslashInDestinationKeepsTheLink(): void
    {
        $result = $this->renderer->render($this->converter->parse('[a](/u\\\\)'));

        $this->assertSame("[a](</u\\\\>)\n", $result);
    }

    public function testAutolinkWithBackslashKeepsHrefAndText(): void
    {
        $result = $this->renderer->render($this->converter->parse('<https://e.x/a\\\\>'));

        // The href keeps both backslashes; the text is no autolink, which would show the escapes.
        $this->assertSame("[https\\://e.x/a\\\\\\\\](<https://e.x/a\\\\\\\\>)\n", $result);
    }

    public function testTitleIsEscapedAndNeedsADestination(): void
    {
        $result = $this->renderer->render($this->converter->parse('[a](){title="t"} [b](/u){title="a \\"q\\" \\\\"}'));

        $this->assertSame("[a](<> \"t\") [b](</u> \"a \\\"q\\\" \\\\\")\n", $result);
    }

    public function testPipesInGfmTableCellsAreEscaped(): void
    {
        $result = $this->renderer->render($this->converter->parse("| h | i |\n|---|---|\n| a\\|b | `c|d` |\n"));

        $this->assertSame("| h | i |\n| --- | --- |\n| a\\|b | `c\\|d` |\n", $result);
    }

    public function testPipesInTableWithoutHeaderStayAsWritten(): void
    {
        // Without a header row GFM reads no table, so `\|` would show in the code span.
        $result = $this->renderer->render($this->converter->parse("| `c|d` |\n"));

        $this->assertSame("| `c|d` |\n", $result);
    }

    public function testCodeSpanPaddedWithSpacesKeepsThem(): void
    {
        $result = $this->renderer->render($this->converter->parse('` x `'));

        $this->assertSame("`  x  `\n", $result);
    }

    public function testAdjacentCodeSpansDoNotMerge(): void
    {
        $result = $this->renderer->render($this->converter->parse('`a`[`b  c`]{.c}'));

        $this->assertSame("`a`<!-- -->`b  c`\n", $result);
    }

    public function testCodeSpanAfterAnEscapedBacktickStaysACodeSpan(): void
    {
        $this->assertSame("\\``a`\n", $this->renderer->render($this->converter->parse('\\``a`')));
    }

    public function testLineBreakInATitleStaysInTheTitle(): void
    {
        $this->assertSame("[a](</u> \"a&#10;- b\")\n", $this->renderer->render($this->converter->parse("[a](/u){title=\"a\n- b\"}")));
        $this->assertSame("![a](</u> \"a&#10;- b\")\n", $this->renderer->render($this->converter->parse("![a](/u){title=\"a\n- b\"}")));
    }

    public function testCharacterReferencesStayLiteral(): void
    {
        $this->assertSame("[a](</u&amp;copy;> \"Use &amp;copy;\")\n", $this->renderer->render($this->converter->parse('[a](/u&copy;){title="Use &copy;"}')));
        $this->assertSame("[a](</u x&amp;amp;>)\n", $this->renderer->render($this->converter->parse('[a](/u x&amp;)')));
    }

    public function testTableSeparatorHasOneCellPerHeaderCell(): void
    {
        $this->assertSame("| `a\\|b` |\n| --- |\n", $this->renderer->render($this->converter->parse("| `a|b` |\n|---|")));
        $this->assertSame("| `a\\|b` |\n| :---: |\n", $this->renderer->render($this->converter->parse("| `a|b` |\n|:-:|")));
        $this->assertSame(
            "| a | b |\n| --- | --- |\n| `x\\|y` |\n",
            $this->renderer->render($this->converter->parse("| a | b |\n|---|---|\n| `x|y` |")),
        );
        $this->assertSame(
            "| a |  |\n| --- | --- |\n| `x\\|y` | z |\n",
            $this->renderer->render($this->converter->parse("| a |\n|---|\n| `x|y` | z |")),
        );
    }

    public function testAdjacentEmphasisDoesNotMergeIntoOneRun(): void
    {
        $this->assertSame("<em>x</em><em>y</em>\n", $this->renderer->render($this->converter->parse('_x__y_')));
        $this->assertSame("<strong>x</strong><em>y</em>\n", $this->renderer->render($this->converter->parse('*x*_y_')));
        $this->assertSame("<del>a</del><del>b</del>\n", $this->renderer->render($this->converter->parse('{-a-}{-b-}')));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lineStartMarkerProvider(): array
    {
        return [
            'plus in a span' => ['[+]{.c} a', "\\+ a\n"],
            'plus after a soft break' => ["a\n+ b", "a\n\\+ b\n"],
            'dash after a soft break' => ["a\n- b", "a\n\\- b\n"],
            'ordered after a soft break' => ["a\n1. b", "a\n1\\. b\n"],
            'paren ordered after a soft break' => ["a\n1) b", "a\n1\\) b\n"],
            'quote after a soft break' => ["a\n> b", "a\n\\> b\n"],
            'setext underline' => ["a\n===", "a\n\\===\n"],
            'plus after a hard break' => ["a\\\n+ b", "a  \n\\+ b\n"],
            'dash inside a list item' => ['- [- x]{.c}', "- \\- x\n"],
        ];
    }

    #[DataProvider('lineStartMarkerProvider')]
    public function testBlockMarkerAtLineStartIsEscaped(string $djot, string $expected): void
    {
        $this->assertSame($expected, $this->renderer->render($this->converter->parse($djot)));
    }

    public function testMarkerInsideTheLineIsNotEscaped(): void
    {
        $this->assertSame("a + b - c 1. d\n", $this->renderer->render($this->converter->parse('a + b - c 1. d')));
        $this->assertSame("a\n1.5 x\n", $this->renderer->render($this->converter->parse("a\n1.5 x")));
    }

    public function testConsecutiveOrderedListsStaySeparate(): void
    {
        $this->assertSame("3) a\n\n10. b\n", $this->renderer->render($this->converter->parse("3) a\n\nx) b")));
        $this->assertSame("1. a\n\n1) b\n\n1. c\n", $this->renderer->render($this->converter->parse("1. a\n\na. b\n\n1. c")));
        $this->assertSame("1) a\n\n1. b\n", $this->renderer->render($this->converter->parse("1) a\n\na) b")));
    }

    public function testOrderedListAfterAnHtmlListKeepsItsMarker(): void
    {
        $result = $this->renderer->render($this->converter->parse("1000000000. a\n\na. b"));

        $this->assertSame("<ol start=\"1000000000\">\n<li>\n\na\n\n</li>\n</ol>\n\n1. b\n", $result);
    }

    public function testConsecutiveBulletListsStaySeparate(): void
    {
        $this->assertSame("- a\n\n* [ ] b\n", $this->renderer->render($this->converter->parse("- a\n\n- [ ] b")));
        $this->assertSame("* a\n\n- [ ] b\n", $this->renderer->render($this->converter->parse("* a\n\n* [ ] b")));
    }

    public function testTableKeepsBodyCellsWiderThanTheHeader(): void
    {
        $this->assertSame(
            "| Both |  |\n| --- | --- |\n| left | right |\n",
            $this->renderer->render($this->converter->parse("| Both | < |\n|---|---|\n| left | right |")),
        );
    }

    public function testListsAroundAnUntitledDivStaySeparate(): void
    {
        $this->assertSame("1. a\n\n1) b\n\n3. c\n", $this->renderer->render($this->converter->parse("1. a\n\na. b\n\n::: foo\n\n3) c\n\n:::")));
        $this->assertSame("1) a\n\n1. x\n", $this->renderer->render($this->converter->parse("::: d\n\n1) a\n\n:::\n\na) x")));
        $this->assertSame("1) z\n\n**T**\n\n1) a\n\n1. x\n", $this->renderer->render($this->converter->parse("1) z\n\n{title=T}\n::: d\n\n1) a\n\n:::\n\na) x")));
    }

    public function testAdjacentCodeSpanCheckScalesWithAListenerRegistered(): void
    {
        $this->renderer->on('render.heading', function (RenderEvent $event): void {
        });
        $time = function (int $count): float {
            $document = $this->converter->parse(str_repeat('`x` ', $count));
            $best = INF;
            for ($run = 0; $run < 3; $run++) {
                $start = microtime(true);
                $this->renderer->render($document);
                $best = min($best, microtime(true) - $start);
            }

            return $best;
        };
        $small = $time(3000);
        $large = $time(12000);

        // Linear work grows about 4x; a sibling scan per code span grows about 16x.
        $this->assertLessThan(10.0, $large / max($small, 0.0001));
    }

    public function testEscapedCharacterLaterInTheNextTextDoesNotSplitEmphasis(): void
    {
        $this->assertSame("<em>x!</em>foo\\#\n", $this->renderer->render($this->converter->parse('_x!_foo#')));
    }

    public function testSpanningCellsKeepTheColumnsAfterThem(): void
    {
        $this->assertSame(
            "| A |  | C |\n| --- | --- | --- |\n| x | y | z |\n",
            $this->renderer->render($this->converter->parse("| A | < | C |\n|---|---|---|\n| x | y | z |")),
        );
    }

    public function testSpannedTableOutputStaysLinear(): void
    {
        $djot = "| h | i |\n|---|---|\n| a |" . str_repeat(' < |', 240) . "\n" . str_repeat("| ^ |\n", 240);

        $this->assertLessThan(4 * strlen($djot), strlen($this->renderer->render($this->converter->parse($djot))));
    }

    public function testColspanInTheFirstBodyRowKeepsTheHeaderAlignments(): void
    {
        $result = $this->renderer->render($this->converter->parse("| x | y | z |\n|:--|:--:|--:|\n| a | < | c |\n| d | e | f |"));

        $this->assertSame("| x | y | z |\n| :--- | :---: | ---: |\n| a |  | c |\n| d | e | f |\n", $result);
    }

    public function testAbbreviationTextKeepsACharacterReferenceLiteral(): void
    {
        $result = $this->renderer->render($this->converter->parse("a&copy;b\n\n*[a&copy;b]: Title"));

        $this->assertSame("<abbr title=\"Title\">a&amp;copy;b</abbr>\n", $result);
    }

    public function testNestedRenderFromAListenerKeepsTheOuterState(): void
    {
        $inner = $this->converter->parse('plain');
        $this->renderer->on('render.code', function () use ($inner): void {
            $this->renderer->render($inner);
        });

        $this->assertSame("`a`<!-- -->`b`\n", $this->renderer->render($this->converter->parse('`a`[`b`]{.c}')));
    }

    public function testCodeSpansInSeparateCellsNeedNoSeparator(): void
    {
        $this->assertSame(
            "| `foo` | `bar` |\n| --- | --- |\n| `x` | y |\n",
            $this->renderer->render($this->converter->parse("| `foo` | `bar` |\n|---|---|\n| `x` | y |")),
        );
    }

    public function testRepeatedAttributeTitleOutputStaysBounded(): void
    {
        $size = function (int $count): int {
            $djot = str_repeat('[x][r] ', $count) . "\n\n{title=\"" . str_repeat('t', 20000) . "\"}\n[r]: /u\n";

            return strlen($this->renderer->render($this->converter->parse($djot)));
        };

        // Without a bound every reference repeats the 20 kB title, so 4x the references give about 4x the output.
        $this->assertLessThan(2.0, $size(400) / $size(100));
    }

    public function testAlignmentFallsBackToAShiftedCell(): void
    {
        $result = $this->renderer->render($this->converter->parse("| A | < | C |\n|:--|--:|--:|\n| X | < | Z |"));

        // The spanned column has no cell of its own, so its alignment is not written.
        $this->assertSame("| A |  | C |\n| :--- | --- | ---: |\n| X |  | Z |\n", $result);
    }

    public function testTitleAttributeMatchesCaseInsensitively(): void
    {
        $result = $this->renderer->render($this->converter->parse("[x][r]{TITLE=last}\n\n{title=first}\n[r]: /u"));

        $this->assertSame("[x](</u> \"last\")\n", $result);
    }

    public function testUnresolvedFootnoteLabelStaysLiteral(): void
    {
        $this->assertSame("x[^東京]\n", $this->renderer->render($this->converter->parse('x[^東京]')));
        $this->assertSame(
            "x[^a] y[^A_2]\n\n[^A_2]: one\n",
            $this->renderer->render($this->converter->parse("x[^a] y[^A]\n\n[^A]: one")),
        );
        $this->assertSame(
            "a[^ß] b[^ss_2]\n\n[^ss_2]: one\n",
            $this->renderer->render($this->converter->parse("a[^ß] b[^ss.]\n\n[^ss.]: one")),
        );
    }

    public function testAlignmentComesFromARowThatCoversEveryColumn(): void
    {
        $djot = "| p | q | r | s |\n|:-|:-:|:-|-:|\n| a | < | c | d |\n| ^ | ^ | g | h |\n| x | y | z | w |";
        $lines = explode("\n", $this->renderer->render($this->converter->parse($djot)));

        $this->assertSame('| :--- | :---: | :--- | ---: |', $lines[1]);
    }

    public function testUnresolvedFootnoteInsideALinkKeepsTheLink(): void
    {
        $this->assertSame("[text [^missing]](/u)\n", $this->renderer->render($this->converter->parse('[text [^missing]](/u)')));
    }

    public function testUnresolvedReferenceIsWrittenAsBefore(): void
    {
        $this->assertSame("[x]()\n", $this->renderer->render($this->converter->parse('[x][nope]')));
        $this->assertSame("[x]()\n", $this->renderer->render($this->converter->parse('[x][missing]{href="/real" title="tip"}')));
    }

    public function testRowspanShiftedRowDoesNotSetTheAlignment(): void
    {
        $lines = explode("\n", $this->renderer->render($this->converter->parse("| h | i |\n|:-|---|\n| A |\n| ^ | b | c |\n| x | y |")));

        $this->assertStringStartsWith('| :--- | --- |', $lines[1]);
    }

    public function testListsAroundAnEmptyParagraphStaySeparate(): void
    {
        $result = $this->renderer->render($this->converter->parse("1. a\n\na. b\n\n[]{#anchor}\n\n7) c"));

        $this->assertSame("1. a\n\n1) b\n\n7. c\n", $result);
    }

    public function testBareUrlTextIsWrittenAsOnMaster(): void
    {
        $result = $this->renderer->render($this->converter->parse('[https]{.x}://example.org/a&custom;b'));

        $this->assertSame("https://example.org/a&custom;b\n", $result);
    }

    public function testUnresolvedFootnoteInUrlLinkTextStaysLiteral(): void
    {
        $this->assertSame("[https\\://e.x/a[^foo]](/url)\n", $this->renderer->render($this->converter->parse('[https://e.x/a[^foo]](/url)')));
    }

    public function testFootnoteRightAfterAUrlInLinkTextIsNotTakenIntoAnAutolink(): void
    {
        $result = $this->renderer->render($this->converter->parse("[https://e.x/a[^n]](/u)\n\n[^n]: note"));

        $this->assertSame("[https\\://e.x/a[^n]](/u)\n\n[^n]: note\n", $result);
    }

    public function testTabInATitleIsACharacterReference(): void
    {
        $this->assertSame("[a](</u> \"a&#9;b\")\n", $this->renderer->render($this->converter->parse("[a](/u){title=\"a\tb\"}")));
    }

    public function testUnresolvedLabelIsReservedAsItIsWritten(): void
    {
        $result = $this->renderer->render($this->converter->parse("x[^f\x01n] y[^ä]\n\n[^ä]: hi"));

        $this->assertSame("x[^fn] y[^fn_2]\n\n[^fn_2]: hi\n", $result);
    }

    public function testCharacterReferenceAfterAUrlInLinkTextStaysLiteral(): void
    {
        $this->assertSame("[\\# https://e.x/a&copy;](/u)\n", $this->renderer->render($this->converter->parse('[# https://e.x/a[&copy;]{.c}](/u)')));
        $this->assertSame("[\\# https\\://e.x/ www\\.e.x/a\\&copy;](/u)\n", $this->renderer->render($this->converter->parse('[# https://e.x/ www.e.x/a&copy;](/u)')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function whitespaceLabelProvider(): array
    {
        return [
            'trailing nbsp' => ["fn\u{00A0}"],
            'leading em space' => ["\u{2003}fn"],
            'uppercase with trailing nbsp' => ["FN\u{00A0}"],
        ];
    }

    #[DataProvider('whitespaceLabelProvider')]
    public function testUnresolvedLabelIsReservedByGfmMatching(string $label): void
    {
        $result = $this->renderer->render($this->converter->parse('a[^ä]b[^' . $label . "]\n\n[^ä]: test"));

        $this->assertStringStartsWith('a[^fn_2]b[^', $result);
        $this->assertStringContainsString("\n[^fn_2]: test", $result);
    }

    public function testTitledLinkAndImageRoundTripThroughMarkdownToDjot(): void
    {
        $markdown = $this->renderer->render($this->converter->parse('[x](/u){title="Tip"} ![a](/i.png){title="Tip"}'));

        $this->assertSame("[x](</u> \"Tip\") ![a](</i.png> \"Tip\")\n", $markdown);
        $this->assertSame(
            "[x](/u){title=\"Tip\"} ![a](/i.png){title=\"Tip\"}\n",
            (new MarkdownToDjot())->convert($markdown),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lineStartProvider(): array
    {
        return [
            'plus before an email' => ["a\n+team@example.org", "a\n+team@example.org\n"],
            'hyphen before a word' => ["a\n-x", "a\n-x\n"],
            'plus bullet' => ["a\n+ x", "a\n\\+ x\n"],
            'setext underline' => ["a\n==", "a\n\\==\n"],
            'thematic break with spaces' => ["a\n- - -", "a\n\\- - -\n"],
            'block quote' => ["a\n>x", "a\n\\>x\n"],
            'plus in a span before an email' => ['[+]{.c}team@example.org', "+team@example.org\n"],
            'ordered marker split by a span' => ['[1]{.c}. foo', "1\\. foo\n"],
            'bullet split by a span' => ["a\n[-]{.c} x", "a\n\\- x\n"],
        ];
    }

    #[DataProvider('lineStartProvider')]
    public function testLineStartEscapesOnlyRealBlockMarkers(string $djot, string $expected): void
    {
        $this->assertSame($expected, $this->renderer->render($this->converter->parse($djot)));
    }

    public function testPlaceholderInAnUnresolvedLabelIsReservedAsANoBreakSpace(): void
    {
        $document = $this->converter->parse("x[^q] y[^ä]\n\n[^ä]: test");
        $paragraph = $document->getChildren()[0];
        $paragraph->replaceChild(1, new FootnoteRef('fn' . StringUtil::NBSP_PLACEHOLDER));
        $result = $this->renderer->render($document);

        $this->assertSame("x[^fn\u{00A0}] y[^fn_2]\n\n[^fn_2]: test\n", $result);
    }

    public function testCaretAtTheStartOfAltOrLinkTextIsEscaped(): void
    {
        $result = $this->renderer->render($this->converter->parse("x[^ä] ![^fn](/img) [\\^b](/u)\n\n[^ä]: t"));

        $this->assertSame("x[^fn] ![\\^fn](/img) [\\^b](/u)\n\n[^fn]: t\n", $result);
    }

    public function testCaretIsEscapedInAnUnresolvedReferenceLink(): void
    {
        $result = $this->renderer->render($this->converter->parse("x[^ä] [{%c%}^fn][missing]\n\n[^ä]: t"));

        $this->assertSame("x[^fn] [\\^fn]()\n\n[^fn]: t\n", $result);
    }

    public function testRowspanLeavesAnEmptyCellSoLaterCellsKeepTheirColumn(): void
    {
        $result = $this->renderer->render($this->converter->parse("| h | i | j |\n|---|---|---|\n| a | < | b |\n| ^ | ^ | c |\n| d | ^ | e |\n"));

        $this->assertStringContainsString("| a |  | b |\n|  |  | c |\n", $result);
    }

    public function testWideRowspanAddsNoCellsToRowsWithoutACellBehindIt(): void
    {
        $result = $this->renderer->render($this->converter->parse("| h |\n|---|\n| a |" . str_repeat(' < |', 50) . "\n" . str_repeat("| ^ |\n", 20)));

        $this->assertStringEndsWith(str_repeat("\n|  |", 20) . "\n", rtrim($result) . "\n");
    }

    public function testUrlInLinkTextWithAnEscapeIsNotAutolinked(): void
    {
        $result = $this->renderer->render($this->converter->parse('[www.e.x/a\\*b](/u) [https://e.x/a_b](/u) [www.e.x/a](/u)'));

        $this->assertSame("[www\\.e.x/a\\*b](/u) [https\\://e.x/a\\_b](/u) [www.e.x/a](/u)\n", $result);
    }

    public function testUrlEscapeAppliesToPlainLinkTextOrAUrlRunningIntoAnEscape(): void
    {
        $cases = [
            '[# https://e.x/a[&copy;]{.c}](/u)' => '[\\# https://e.x/a&copy;](/u)',
            '[# https://e.x/a![h](/img)](/u)' => '[\\# https\\://e.x/a![h](/img)](/u)',
            '[www.e.x/a_&copy;](/u)' => '[www\\.e.x/a\\_\\&copy;](/u)',
            '[https://e.x/a<b_c](/u)' => '[https\\://e.x/a\\<b\\_c](/u)',
        ];
        foreach ($cases as $djot => $markdown) {
            $this->assertSame($markdown . "\n", $this->renderer->render($this->converter->parse($djot)));
        }
    }

    /**
     * Pandoc autolinks a URL in link text up to the next space or `<`, so an escape or
     * markup in that run would show. Markup elsewhere in the link text does not matter.
     *
     * @return array<string, array{string, string}>
     */
    public static function urlNextToMarkupInLinkTextProvider(): array
    {
        return [
            'emphasis' => ['[_see_ https://e.x/a_b](/u)', '[*see* https\\://e.x/a\\_b](/u)'],
            'strong' => ['[*see* https://e.x/a_b](/u)', '[**see** https\\://e.x/a\\_b](/u)'],
            'code' => ['[`c` https://e.x/a*b](/u)', '[`c` https\\://e.x/a\\*b](/u)'],
            'mark' => ['[{=m=} https://e.x/a~b](/u)', '[<mark>m</mark> https\\://e.x/a\\~b](/u)'],
            'subscript' => ['[H~2~O https://e.x/a_b](/u)', '[H<sub>2</sub>O https\\://e.x/a\\_b](/u)'],
            'superscript' => ['[x^2^ https://e.x/a_b](/u)', '[x<sup>2</sup> https\\://e.x/a\\_b](/u)'],
            'span' => ['[[s]{.c} https://e.x/a_b](/u)', '[s https\\://e.x/a\\_b](/u)'],
            'insert' => ['[{+i+} https://e.x/a_b](/u)', '[<ins>i</ins> https\\://e.x/a\\_b](/u)'],
            'delete, backtick in a www URL' => ['[{-d-} www.e.x/a\\`b](/u)', '[~~d~~ www\\.e.x/a\\`b](/u)'],
            'emphasis inside the URL' => ['[x https://e.x/_a_](/u)', '[x https\\://e.x/*a*](/u)'],
            'code inside the URL' => ['[x https://e.x/a`b`](/u)', '[x https\\://e.x/a`b`](/u)'],
            'image after the URL' => ['[x https://e.x/a![i](/i)](/u)', '[x https\\://e.x/a![i](/i)](/u)'],
            'URL inside emphasis' => ['[x _https://e.x/a_b_](/u)', '[x *https\\://e.x/a*b\\_](/u)'],
            'hard break' => ["[*x*\\\nhttps://e.x/a_b](/u)", "[**x**  \nhttps\\://e.x/a\\_b](/u)"],
            'abbreviation' => ["[HTML https://e.x/a_b](/u)\n\n*[HTML]: Hyper Text", '[<abbr title="Hyper Text">HTML</abbr> https\\://e.x/a\\_b](/u)'],
            'no escape' => ['[*see* https://e.x/a](/u)', '[**see** https://e.x/a](/u)'],
            'escape apart from the URL' => ['[*x_y* https://e.x/a](/u)', '[**x\\_y** https://e.x/a](/u)'],
            'URL ends with the emphasis' => ['[*https://e.x/a* x_y](/u)', '[**https://e.x/a** x\\_y](/u)'],
            'URL ends at an HTML tag' => ['[x https://e.x/a^s^ y_z](/u)', '[x https://e.x/a<sup>s</sup> y\\_z](/u)'],
        ];
    }

    #[DataProvider('urlNextToMarkupInLinkTextProvider')]
    public function testUrlNextToMarkupInLinkTextShowsNoEscape(string $djot, string $markdown): void
    {
        $this->assertSame($markdown . "\n", $this->renderer->render($this->converter->parse($djot)));
    }

    /**
     * The URL escape follows the URL across text nodes, spaces of any kind and nodes that write nothing.
     *
     * @return array<string, array{string, string}>
     */
    public static function urlAcrossNodesInLinkTextProvider(): array
    {
        return [
            'scheme in a span' => ['[[https]{.x}://e.x/a_b](/u)', '[https\\://e.x/a\\_b](/u)'],
            'www in a span' => ['[[www]{.x}.e.x/a_b](/u)', '[www\\.e.x/a\\_b](/u)'],
            'character reference after a split www' => ['[[www]{.x}.e.x/a&copy;b_c](/u)', '[www\\.e.x/a\\&copy;b\\_c](/u)'],
            'escaped space' => ['[*see*\\ https://e.x/a_b](/u)', "[**see**\u{00A0}https\\://e.x/a\\_b](/u)"],
            'em space' => ["[*see*\u{2003}https://e.x/a_b](/u)", "[**see**\u{2003}https\\://e.x/a\\_b](/u)"],
            'omitted raw inline' => ['[`x`{=tex}https://e.x/a_b](/u)', '[https\\://e.x/a\\_b](/u)'],
            'omitted raw inline after markup' => ['[*see* `x`{=tex}https://e.x/a_b](/u)', '[**see** https\\://e.x/a\\_b](/u)'],
            'scheme in a symbol' => ['[see:https://e.x/a_b](/u)', '[see:https\\://e.x/a\\_b](/u)'],
            'after punctuation' => ['[*see*/https://e.x/a_b](/u)', '[**see**/https\\://e.x/a\\_b](/u)'],
            'after an escaped space in text' => ['[_s_ x\\ https://e.x/a_b](/u)', "[*s* x\u{00A0}https\\://e.x/a\\_b](/u)"],
            'symbol after the URL' => ['[*x* https://e.x/a:y:](/u)', '[**x** https://e.x/a:y:](/u)'],
            'raw HTML ends the URL' => ['[https://e.x/a`<br>`{=html} b_c](/u)', '[https://e.x/a<br> b\\_c](/u)'],
        ];
    }

    #[DataProvider('urlAcrossNodesInLinkTextProvider')]
    public function testUrlAcrossNodesInLinkTextShowsNoEscape(string $djot, string $markdown): void
    {
        $this->assertSame($markdown . "\n", $this->renderer->render($this->converter->parse($djot)));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function longUrlProvider(): array
    {
        return ['16k' => [16000], '64k' => [64000]];
    }

    #[DataProvider('longUrlProvider')]
    public function testLongUrlNextToMarkupInLinkTextShowsNoEscape(int $length): void
    {
        $path = str_repeat('a', $length);
        $result = $this->renderer->render($this->converter->parse('[*see* https://e.x/' . $path . '_b](/u)'));

        $this->assertSame('[**see** https\\://e.x/' . $path . "\\_b](/u)\n", $result);
    }

    /**
     * Many URLs in one link text take about linear time: eight times the URLs take
     * about eight times as long, while quadratic work takes about 64 times as long.
     */
    public function testManyUrlsInLinkTextScaleLinearly(): void
    {
        $time = function (string $unit, int $count): float {
            $document = $this->converter->parse('[*x* ' . str_repeat($unit, $count) . '](/u)');
            $best = INF;
            for ($run = 0; $run < 4; $run++) {
                $start = hrtime(true);
                $this->renderer->render($document);
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };
        foreach (['www.a\\* ', '(www.a', '[https]{.x}://a_ '] as $unit) {
            $this->assertLessThan(24.0, $time($unit, 8000) / max($time($unit, 1000), 0.0001), $unit);
        }
    }

    public function testLinkTextUsesAnOverriddenEscapeText(): void
    {
        $renderer = new class extends MarkdownRenderer {
            protected function escapeText(string $text): string
            {
                return strtoupper(parent::escapeText($text));
            }
        };

        $this->assertSame("[HTTPS\\://E.X/A\\_B](/u)\n", $renderer->render($this->converter->parse('[https://e.x/a_b](/u)')));
    }

    public function testLabelInsideAnUnresolvedLabelIsReserved(): void
    {
        $result = $this->renderer->render($this->converter->parse("a[^ä] b[^see [^fn]\n\n[^ä]: t"));

        $this->assertSame("a[^fn_2] b[^see [^fn]\n\n[^fn_2]: t\n", $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockStructureCases(): array
    {
        return [
            'loose list' => ["- a\n\n- b\n", "- a\n\n- b\n"],
            'tight list' => ["- a\n- b\n", "- a\n- b\n"],
            'loose ordered list' => ["1. a\n\n2. b\n", "1. a\n\n2. b\n"],
            'loose task list' => ["- [x] a\n\n- [ ] b\n", "- [x] a\n\n- [ ] b\n"],
            'loose nested list' => ["- a\n\n  - b\n\n  - c\n", "- a\n\n  - b\n\n  - c\n"],
            'loose list in a quote' => ["> - a\n>\n> - b\n", "> - a\n> \n> - b\n"],
            'paragraph after a nested list' => ["- a\n\n  - b\n\n  c\n", "- a\n\n  - b\n\n  c\n"],
            'quote after a nested list' => ["- - a\n\n  > b\n- c\n", "- - a\n  > b\n- c\n"],
            'heading over two lines' => ["# a\nb\n", "# a b\n"],
            'heading with a hard break' => ["# a\\\nb\n", "# a<br>b\n"],
            'heading with code over two lines' => ["# `a\nb`\n", "# `a b`\n"],
            'final hard break' => ["a\\\n", "a<br>\n"],
            'two hard breaks' => ["a\\\n\\\nb\n", "a  \n<br>b\n"],
            'first hard break' => ["\\\na\n", "<br>a\n"],
            'raw HTML that starts with a blank line' => ["`  \n<span>ok</span>`{=html}\n", "<span>ok</span>\n"],
            'raw HTML with spaces before a line end' => ["a `<b>x  \ny</b>`{=html}\n", "a <b>x  \ny</b>\n"],
            'vertical tab before a comment' => ["a \v \n{%c%}\n", "a\n"],
            'spaces before raw HTML that is a line end' => ["a  `\n`{=html}\n", "a\n"],
            'spaces in a raw HTML attribute' => ["`<span title=\"x  \ny\">z</span>`{=html}\n", "<span title=\"x  \ny\">z</span>\n"],
            'backslash before a line end in raw HTML' => ["`<b>x\\ \ny</b>`{=html}\n", "<b>x\\ \ny</b>\n"],
            'hard break after an underline' => ["a\n===\\\nb\n", "a\n\\===  \nb\n"],
            'raw HTML line end in emphasis' => ["x _`\n<span>ok</span>`{=html}_ y\n", "x \n*<span>ok</span>* y\n"],
            'raw HTML line end after an underline' => ["a\n===`\n<span>ok</span>`{=html}\n", "a\n\\===\n<span>ok</span>\n"],
            'hard break before a raw HTML line end' => ["a\\\n`\n`{=html}\n", "a<br>\n"],
            'raw HTML that ends with a line end' => ["a `<b>x</b>  \n`{=html}\n", "a <b>x</b>\n"],
            'two header rows' => ["|a|\n|-|\n|b|\n|-|\n|c|\n", "| a |\n| --- |\n| b |\n| c |\n"],
        ];
    }

    #[DataProvider('blockStructureCases')]
    public function testBlockStructureSurvives(string $djot, string $markdown): void
    {
        $this->assertSame($markdown, $this->renderer->render($this->converter->parse($djot)));
    }

    public function testTableCaptionBecomesParagraph(): void
    {
        $document = (new DjotConverter())->parse("| A |\n|---|\n| B |\n^ *Totals*\n\nafter");

        $this->assertSame("| A |\n| --- |\n| B |\n\n**Totals**\n\nafter\n", (new MarkdownRenderer())->render($document));
    }

    public function testCaptionLikeABlockStaysText(): void
    {
        $render = static fn (string $djot): string => (new MarkdownRenderer())->render((new DjotConverter())->parse($djot));

        $this->assertSame("| A |\n\n1\\. First\n", $render("| A |\n^ 1. First"));
        $this->assertSame("| A |\n\n\\- item\n", $render("| A |\n^ - item"));
        $this->assertSame("> q\n\n\\- item\n", $render("> q\n^ - item"));
    }

    public function testNoSpaceInUrlWithoutHost(): void
    {
        $render = static fn (string $djot): string => trim((new MarkdownRenderer())->render((new DjotConverter())->parse($djot)));

        $this->assertSame('https://&lt;host>/docs and www.&lt;name>.org', $render('https://<host>/docs and www.<name>.org'));
        $this->assertSame('https://a.org \<b>', $render('https://a.org<b>'));
        $this->assertSame('https://&lt;host>:&lt;port>/api', $render('https://<host>:<port>/api'));
        // Pandoc can take the code into the URL.
        $this->assertSame('https:// `a[b](c)<b>`', $render('https://`a[b](c)<b>`'));
    }

    public function testRepeatedUrlPrefixesStayLinear(): void
    {
        $time = static function (int $times): float {
            $document = (new DjotConverter())->parse(str_repeat('www.', $times) . ' <b>');
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                (new MarkdownRenderer())->render($document);
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };

        // Eight times the input: quadratic work takes 64 times as long.
        $this->assertLessThan(32, $time(16000) / max(0.002, $time(2000)));
    }

    #[DataProvider('invisibleLineProvider')]
    public function testLinesThatPrintNothing(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new MarkdownRenderer())->render((new DjotConverter())->parse($djot)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invisibleLineProvider(): array
    {
        return [
            'hard break' => ["a\n[ ]{.b}\\\nb", "a\n<br>b\n"],
            'before a delimiter row' => ["a|b\n{% x %}\n-|-\n1|2", "a|b\n\\-|-\n1|2\n"],
            'before a delimiter row like a list item' => ["a|b\n{% x %}\n- | -\n1|2", "a|b\n\\- | -\n1|2\n"],
            'deleted hard break inside a line' => ["x{-\\\n-}y", "x<del><br></del>y\n"],
        ];
    }

    public function testBlankLineInCodeKeepsItsSpaces(): void
    {
        $paragraph = new Paragraph();
        $paragraph->appendChild(new Code("a\n\nb"));
        $document = new Document();
        $document->appendChild($paragraph);

        $this->assertSame("`a  b`\n", (new MarkdownRenderer())->render($document));
    }

    #[DataProvider('firstLineProvider')]
    public function testNoTagAloneOnTheFirstLine(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new MarkdownRenderer())->render((new DjotConverter())->parse($djot)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function firstLineProvider(): array
    {
        return [
            'deletion' => ["{-\n-}\n<b>", "<del></del>\n\\<b>\n"],
            'deletion with a hard break' => ["{-\\\n-}\n<b>", "<del><br></del>\n\\<b>\n"],
            'no-break space between hard breaks' => ["\\\n\\ \\\na\n<b>", "<br>\u{A0}<br>a\n\\<b>\n"],
            'line break after an empty line' => ["\x07\n\\\n\x07\n`a`\n<b>", "<br>`a`\n\\<b>\n"],
        ];
    }

    public function testLongRunOfNoBreakSpacesKeepsTheTagInItsLine(): void
    {
        $djot = "\\\n" . str_repeat('\\ ', 20000) . "\n<b>";
        $markdown = (new MarkdownRenderer())->render((new DjotConverter())->parse($djot));

        $this->assertStringStartsWith("<br>\u{A0}", $markdown);
        $this->assertStringEndsWith("<br>\\<b>\n", $markdown);
    }

    /**
     * In its own process, since a pattern stays compiled with JIT once another test used it.
     */
    #[RunInSeparateProcess]
    public function testLongRunOfSpacesKeepsTheHardBreakWithoutJit(): void
    {
        ini_set('pcre.jit', '0');
        $document = (new DjotConverter())->parse('{% a %}' . str_repeat(' ', 400000) . "{% b %}\\\nx");

        $this->assertSame("<br>x\n", (new MarkdownRenderer())->render($document));
    }

    #[DataProvider('emptyLineProvider')]
    public function testNoBlankLineInsideAParagraph(string $empty): void
    {
        $markdown = (new MarkdownRenderer())->render((new DjotConverter())->parse("{+a\n$empty\n+}\n<b>"));

        $this->assertSame("<ins>a\n</ins>\n\\<b>\n", $markdown);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyLineProvider(): array
    {
        return [
            'control character' => ["\x07"],
            'comment' => ['{% x %}'],
            'empty span' => ['[]{.b}'],
        ];
    }
}
