<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Node\Block\BlockQuote;
use Djot\Node\Block\Heading;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\Paragraph;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlocksInterruptParagraphsOptionTest extends TestCase
{
    public function testConstructorParameter(): void
    {
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $this->assertTrue($parser->getBlocksInterruptParagraphs());
        $this->assertFalse($parser->getNestedBlocksInLists());
        // Deprecated getter returns the interruption bit (pure rename).
        $this->assertTrue($parser->getSignificantNewlines());
    }

    public function testSetterAndGetter(): void
    {
        $parser = new BlockParser();
        $result = $parser->setBlocksInterruptParagraphs(true);
        $this->assertSame($parser, $result);
        $this->assertTrue($parser->getBlocksInterruptParagraphs());
        $this->assertFalse($parser->getNestedBlocksInLists());
    }

    public function testTopLevelParagraphInterruptionEnabled(): void
    {
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("Here:\n- one\n- two");

        $children = $doc->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);
    }

    public function testTabSeparatedBulletInterruptsParagraph(): void
    {
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("Here:\n-\tone\n-\ttwo");

        $children = $doc->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);
    }

    public function testInvalidMarkerAttributesDoNotInterruptParagraph(): void
    {
        $parser = new BlockParser(blocksInterruptParagraphs: true);

        foreach (["Here:\n-{1} one", "Here:\n-{1}\tone", "Here:\n1.{1} one", "Here:\n1){a<b} one"] as $input) {
            $children = $parser->parse($input)->getChildren();
            $this->assertCount(1, $children, $input);
            $this->assertInstanceOf(Paragraph::class, $children[0]);
        }
    }

    public function testParagraphNotInterruptedWhenDisabled(): void
    {
        // Default: blocksInterruptParagraphs is off, so a list after prose
        // (no blank line) stays inside the paragraph.
        $parser = new BlockParser();
        $doc = $parser->parse("Here:\n- one\n- two");

        $children = $doc->getChildren();
        $this->assertCount(1, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
    }

    public function testInterruptionNestsSublist(): void
    {
        // A marker interrupts at every level, so blocksInterruptParagraphs nests
        // an indented sublist inside a list item ("- a\n  - b" => two lists).
        // nestedListsWithoutBlankLine remains the smaller subset (sublists only,
        // no other-block interruption).
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- a\n  - b");

        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $item = $list->getChildren()[0];
        $hasSublist = false;
        foreach ($item->getChildren() as $child) {
            if ($child instanceof ListBlock) {
                $hasSublist = true;
            }
        }
        $this->assertTrue($hasSublist);
    }

    public function testWrappedMarkerInterrupts(): void
    {
        // Opt-in aggressive mode: a line-leading marker interrupts the paragraph,
        // so a wrapped "x = 5\n- 3 + 17" is read as a list (the bargain for
        // keeping genuine single-line and lazily-wrapped lists).
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("x = 5\n- 3 + 17");

        $children = $doc->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);
    }

    public function testSignificantNewlinesEnablesBothLevers(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $this->assertTrue($parser->getBlocksInterruptParagraphs());
        $this->assertTrue($parser->getNestedListsWithoutBlankLine());
        $this->assertFalse($parser->getNestedBlocksInLists());
    }

    public function testSetSignificantNewlinesFalseDisablesBoth(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $parser->setSignificantNewlines(false);
        $this->assertFalse($parser->getBlocksInterruptParagraphs());
        $this->assertFalse($parser->getNestedListsWithoutBlankLine());
    }

    public function testGetSignificantNewlinesReflectsInterruptionBit(): void
    {
        // BC: significantNewlines then turning nesting off must keep the
        // deprecated getter returning true (it tracks the interruption bit).
        $parser = new BlockParser(significantNewlines: true);
        $parser->setNestedBlocksInLists(false);
        $this->assertTrue($parser->getSignificantNewlines());
        $this->assertFalse($parser->getNestedBlocksInLists());
    }

    public function testConverterConstructorParameter(): void
    {
        $converter = new DjotConverter(blocksInterruptParagraphs: true);
        $result = $converter->convert("Here:\n- one\n- two");

        $this->assertStringContainsString('<p>Here:</p>', $result);
        $this->assertStringContainsString('<ul>', $result);
    }

    public function testConverterFactory(): void
    {
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert("Here:\n- one\n- two");

        $this->assertStringContainsString('<ul>', $result);
    }

    public function testConverterFactoryNestsSublist(): void
    {
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert("- a\n  - b");

        // A marker interrupts at every level, so the sublist nests: two <ul>.
        $this->assertSame(2, substr_count($result, '<ul>'));
    }

    public function testWithSignificantNewlinesStillEnablesBoth(): void
    {
        $converter = DjotConverter::withSignificantNewlines();
        $result = $converter->convert("- a\n  - b");

        // significantNewlines still nests: two <ul>.
        $this->assertSame(2, substr_count($result, '<ul>'));
    }

    public function testBlockquoteNestsInListItem(): void
    {
        // Semantic expansion: a real (multi-line) blockquote interrupts the
        // item's lead paragraph and nests, the same as at top level.
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  > a\n  > b");

        $item = $doc->getChildren()[0]->getChildren()[0];
        $children = $item->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(BlockQuote::class, $children[1]);
    }

    public function testSingleLineBlockquoteNestsInListItem(): void
    {
        // A marker interrupts at every level, so even a single-line quote nests
        // inside a list item (consistent with top-level interruption).
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  > quoted");

        $item = $doc->getChildren()[0]->getChildren()[0];
        $hasQuote = false;
        foreach ($item->getChildren() as $child) {
            if ($child instanceof BlockQuote) {
                $hasQuote = true;
            }
        }
        $this->assertTrue($hasQuote);
    }

    public function testHeadingNestsInListItem(): void
    {
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  # Head");

        $item = $doc->getChildren()[0]->getChildren()[0];
        $children = $item->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(Heading::class, $children[1]);
    }

    public function testMultiItemSublistNestsInListItem(): void
    {
        // A list is a block, so a real (multi-item) sublist interrupts the
        // item's lead paragraph and nests, the same as at top level.
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  - a\n  - b");

        $item = $doc->getChildren()[0]->getChildren()[0];
        $children = $item->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);
    }

    public function testLoneSublistItemNestsInListItem(): void
    {
        // A marker interrupts at every level, so even a single-item sublist nests
        // inside a list item (consistent with top-level interruption).
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  - sub");

        $item = $doc->getChildren()[0]->getChildren()[0];
        $hasSublist = false;
        foreach ($item->getChildren() as $child) {
            if ($child instanceof ListBlock) {
                $hasSublist = true;
            }
        }
        $this->assertTrue($hasSublist);
    }

    public function testSublistMarkerSetMatchesTopLevelInterruption(): void
    {
        // Interruption deliberately recognizes the same list openers as the
        // top-level path: bullets and 1./1) ordered (the CommonMark guard that
        // keeps "2. apples" or "(1) note" prose). A "2." sublist therefore stays
        // literal under interruption alone, exactly as it would at top level,
        // keeping behavior identical across nesting levels.
        $parser = new BlockParser(blocksInterruptParagraphs: true);
        $doc = $parser->parse("- Item\n  2. a\n  3. b");

        $item = $doc->getChildren()[0]->getChildren()[0];
        foreach ($item->getChildren() as $child) {
            $this->assertNotInstanceOf(ListBlock::class, $child);
        }
    }

    public function testNestedListsOptionIsSmallerSubset(): void
    {
        // nestedListsWithoutBlankLine is the smaller subset: it nests a sublist
        // in a list item but, unlike blocksInterruptParagraphs, does NOT let a
        // non-list block (here a blockquote) interrupt the item's paragraph.
        $parser = new BlockParser(nestedListsWithoutBlankLine: true);
        $hasSublist = false;
        foreach ($parser->parse("- Item\n  - sub")->getChildren()[0]->getChildren()[0]->getChildren() as $child) {
            $hasSublist = $hasSublist || $child instanceof ListBlock;
        }
        $hasQuote = false;
        foreach ($parser->parse("- Item\n  > quote")->getChildren()[0]->getChildren()[0]->getChildren() as $child) {
            $hasQuote = $hasQuote || $child instanceof BlockQuote;
        }
        $this->assertTrue($hasSublist);
        $this->assertFalse($hasQuote);
    }

    /**
     * An empty list item (a marker followed only by whitespace) cannot interrupt
     * a paragraph; it folds into the paragraph instead of opening a stray empty
     * <li> (matches the canonical djot.js reference).
     */
    #[DataProvider('emptyMarkerProvider')]
    public function testEmptyMarkerDoesNotInterruptParagraph(string $djot, string $expected): void
    {
        $converter = DjotConverter::withBlocksInterruptParagraphs();

        $this->assertSame($expected, $converter->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptyMarkerProvider(): array
    {
        return [
            'dash + space' => ["intro\n- ", "<p>intro\n-</p>\n"],
            'dash + many spaces' => ["intro\n-   ", "<p>intro\n-</p>\n"],
            'plus + space' => ["intro\n+ ", "<p>intro\n+</p>\n"],
            'star + space' => ["intro\n* ", "<p>intro\n*</p>\n"],
            'ordered dot empty' => ["intro\n1. ", "<p>intro\n1.</p>\n"],
            'ordered paren empty' => ["intro\n1) ", "<p>intro\n1)</p>\n"],
        ];
    }

    public function testMarkerWithContentStillInterrupts(): void
    {
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert("intro\n- x");

        $this->assertStringContainsString('<p>intro</p>', $result);
        $this->assertStringContainsString('<li>', $result);
    }

    public function testThematicBreakStillInterrupts(): void
    {
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert("intro\n- - -");

        $this->assertStringContainsString('<p>intro</p>', $result);
        $this->assertStringContainsString('<hr>', $result);
    }

    public function testStandaloneEmptyMarkerStillParsesAsList(): void
    {
        // Not interrupting a paragraph here, so a bare empty marker is still a
        // (empty) list, exactly as the reference renders it.
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert('- ');

        $this->assertStringContainsString('<ul>', $result);
        $this->assertStringContainsString('<li>', $result);
    }

    public function testEmptyMarkerStillEndsHeadingAndStartsList(): void
    {
        // The "empty item cannot interrupt" rule is paragraph-only. After a
        // heading (not a paragraph), an empty marker must still end the heading
        // and open a list, not fold into the heading text.
        $converter = DjotConverter::withBlocksInterruptParagraphs();
        $result = $converter->convert("# h\n- ");

        $this->assertStringContainsString('<h1>h</h1>', $result);
        $this->assertStringContainsString('<ul>', $result);
    }

    public function testItemThatStartsWithABlockTakesTheNextLinesOfIt(): void
    {
        $cases = [
            "- > a\n  > b" => "<blockquote>\n<p>a\nb</p>\n</blockquote>\n",
            "- | a |\n  |---|\n  | b |" => "<table>\n<tr>\n<th>a</th>\n</tr>\n<tr>\n<td>b</td>\n</tr>\n</table>\n",
            "- # a\n  # b" => "<h1 id=\"a-b\">a\nb</h1>\n",
            "- - a\n  - b" => "<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n",
        ];
        foreach ($cases as $djot => $html) {
            foreach ([[], ['blocksInterruptParagraphs' => true], ['nestedBlocksInLists' => true], ['significantNewlines' => true], ['nestedListsWithoutBlankLine' => true]] as $options) {
                $this->assertSame("<ul>\n<li>\n$html</li>\n</ul>\n", (new DjotConverter(...$options))->convert($djot), $djot . ' ' . key($options));
            }
        }
    }

    public function testSublistAfterParagraphBelowSublist(): void
    {
        $this->assertSame(
            "<ul>\n<li>\n<ul>\n<li>\na\n</li>\n</ul>\n^ x\n<ul>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n",
            (new DjotConverter(nestedListsWithoutBlankLine: true))->convert("- - a\n  ^ x\n  - b"),
        );
    }

    public function testTildeFenceInterrupts(): void
    {
        $code = "<pre><code class=\"language-php\">x\n</code></pre>\n";
        foreach (['blocksInterruptParagraphs', 'significantNewlines'] as $option) {
            $converter = new DjotConverter(...[$option => true]);

            $this->assertSame("<p>Demo</p>\n" . $code, $converter->convert("Demo\n~~~php\nx\n~~~"));
            $this->assertSame("<ul>\n<li>\nDemo\n$code</li>\n</ul>\n", $converter->convert("- Demo\n  ~~~php\n  x\n  ~~~"));
            $this->assertSame("<p>a\n~~b</p>\n", $converter->convert("a\n~~b"));
        }
    }

    public function testLineThatIsNoFenceDoesNotInterrupt(): void
    {
        foreach (['~~~not a fence', '```not a fence'] as $line) {
            $plain = (new DjotConverter())->convert("text\n$line\nmore");
            $this->assertSame(1, substr_count($plain, '<p>'));
            $item = (new DjotConverter())->convert("- text\n  $line\n  more");

            foreach (['blocksInterruptParagraphs', 'significantNewlines', 'nestedBlocksInLists'] as $option) {
                $converter = new DjotConverter(...[$option => true]);
                $this->assertSame($plain, $converter->convert("text\n$line\nmore"), $option);
                $this->assertSame($item, $converter->convert("- text\n  $line\n  more"), $option);
            }
        }
    }

    public function testDivClosesAfterAFenceInAnInterruptingBlock(): void
    {
        $blocks = [
            "- ``` js\n  a\n  ```",
            "1. ~~~ js\n   a\n   ~~~",
            "- x\n\n  ``` js\n  a\n  ```",
            "> ``` js\n> a\n> ```",
            "***\n``` js\n:::\n```",
            "- ``` js\n  :::\n  ```",
        ];
        foreach ($blocks as $block) {
            foreach (['blocksInterruptParagraphs', 'significantNewlines'] as $option) {
                $converter = new DjotConverter(...[$option => true, 'warnings' => true]);
                $inside = $converter->convert("text\n$block");

                $this->assertSame(
                    "<div class=\"note\">\n$inside</div>\n<p>after</p>\n",
                    $converter->convert("::: note\ntext\n$block\n:::\n\nafter"),
                    $block,
                );
                $this->assertSame([], $converter->getWarnings(), $block);
            }
        }
    }

    public function testCodeOnTheMarkerLineHidesTheDivFence(): void
    {
        $blocks = [
            "- ``` js\n  :::\n  ```",
            "- a\n- ~~~ js\n  :::\n  ~~~\n- b",
            "- - ``` js\n    :::\n    ```\n  - b",
            "1. ```\n   a\n\n   :::\n   ```",
        ];
        foreach ($blocks as $block) {
            foreach ([[], ['blocksInterruptParagraphs' => true]] as $options) {
                $converter = new DjotConverter(...$options);

                $this->assertSame(
                    "<div class=\"note\">\n" . $converter->convert($block) . "</div>\n<p>after</p>\n",
                    $converter->convert("::: note\n$block\n:::\n\nafter"),
                    $block,
                );
            }
        }
    }

    public function testIndentedMarkerInADivStaysText(): void
    {
        $body = "text\n  - x\n\n    ~~~\n:::\n    ~~~";
        $converter = new DjotConverter(blocksInterruptParagraphs: true);

        $this->assertSame(
            "<div class=\"note\">\n" . $converter->convert($body) . "</div>\n<p>after</p>\n",
            $converter->convert("::: note\n$body\n:::\n\nafter"),
        );
    }

    public function testMarkerThatContinuesAnItemOpensNoCode(): void
    {
        foreach (["1. foo\n  - ~~~\n    :::", ": foo\n  - ~~~\n    :::"] as $body) {
            $html = (new DjotConverter(blocksInterruptParagraphs: true))->convert("::: note\n$body\n\nafter");

            $this->assertStringEndsWith("</div>\n<p>after</p>\n", $html, $body);
        }
    }
}
