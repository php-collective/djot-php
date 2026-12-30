<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Node\Block\BlockQuote;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\Div;
use Djot\Node\Block\Heading;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\Table;
use Djot\Node\Block\ThematicBreak;
use Djot\Node\Document;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\TestCase;
use function str_contains;

class BlockParserTest extends TestCase
{
    protected BlockParser $parser;

    protected function setUp(): void
    {
        $this->parser = new BlockParser();
    }

    public function testRepeatedAttributeLinesKeepClassesAndOverwriteKeys(): void
    {
        $doc = $this->parser->parse("{.a k=old}\n{.b q=x}\n{.a k=new}\ntext\n");
        $attrs = $doc->getChildren()[0]->getAttributes();
        self::assertSame('new', $attrs['k']);
        self::assertSame('x', $attrs['q']);
        self::assertSame('a b a', $attrs['class']);
    }

    public function testMultilineCommentEndsAtItsFirstClosingBrace(): void
    {
        $converter = new DjotConverter();
        $input = "{%\n  TODO: fix {x} later\n  more\n  %}\n\npara\n";
        // As in djot.js, the `}` of `{x}` ends the comment and the lines after it are text.
        self::assertSame("<p>more\n%}</p>\n<p>para</p>\n", $converter->convert($input));
    }

    public function testUnindentedCommentLinesRemainVisibleInQuote(): void
    {
        $converter = new DjotConverter();
        self::assertSame(
            "<blockquote>\n<p>{%\nc\n%}</p>\n</blockquote>\n",
            $converter->convert("> {%\n> c\n> %}"),
        );
    }

    public function testBlankLineRejectsMultilineComment(): void
    {
        $converter = new DjotConverter();
        self::assertSame("<p>{%</p>\n<p>c</p>\n", $converter->convert("{%\n\nc"));
    }

    public function testRejectedCommentUsesNormalInlineParsing(): void
    {
        $converter = new DjotConverter();
        self::assertSame("<p>{%\n<strong>x</strong> * y</p>\n", $converter->convert("{%\n*x* \\* y"));
    }

    public function testUnclosedMultilineCommentRemainsVisible(): void
    {
        $converter = new DjotConverter();
        self::assertSame("<p>{% unclosed</p>\n", $converter->convert('{% unclosed'));
        self::assertSame("<p>{%\nx</p>\n", $converter->convert("{%\n  x"));
    }

    public function testParseParagraph(): void
    {
        $doc = $this->parser->parse('Hello world');

        $this->assertInstanceOf(Document::class, $doc);
        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(Paragraph::class, $doc->getChildren()[0]);
    }

    public function testParseMultipleParagraphs(): void
    {
        $doc = $this->parser->parse("First paragraph\n\nSecond paragraph");

        $this->assertCount(2, $doc->getChildren());
        $this->assertInstanceOf(Paragraph::class, $doc->getChildren()[0]);
        $this->assertInstanceOf(Paragraph::class, $doc->getChildren()[1]);
    }

    public function testBlankAfterFootnoteLoosensList(): void
    {
        $converter = new DjotConverter();
        self::assertStringContainsString("<li>\n<p>c</p>\n</li>", $converter->convert("- [^n]: a\n\n- c"));
        self::assertStringContainsString("<li>\n<p>b</p>\n</li>", $converter->convert("- [^n]: a\n\n  b"));
    }

    public function testBlankBeforeAttachedCaptionKeepsListTight(): void
    {
        $converter = new DjotConverter();
        self::assertStringContainsString('<caption>cap</caption>', $converter->convert("- | a |\n\n  ^ cap\n- c"));
        self::assertStringContainsString("<li>\nc\n</li>", $converter->convert("- | a |\n\n  ^ cap\n- c"));
        self::assertStringContainsString("<li>\n<p>c</p>\n</li>", $converter->convert("- a\n\n  ^ cap\n- c"));
    }

    public function testParseHeading(): void
    {
        $doc = $this->parser->parse('# Heading 1');

        $this->assertCount(1, $doc->getChildren());
        $heading = $doc->getChildren()[0];
        $this->assertInstanceOf(Heading::class, $heading);
        $this->assertSame(1, $heading->getLevel());
    }

    public function testParseHeadingLevels(): void
    {
        $doc = $this->parser->parse("# H1\n\n## H2\n\n### H3\n\n#### H4\n\n##### H5\n\n###### H6");

        $children = $doc->getChildren();
        $this->assertCount(6, $children);

        for ($i = 0; $i < 6; $i++) {
            $this->assertInstanceOf(Heading::class, $children[$i]);
            $this->assertSame($i + 1, $children[$i]->getLevel());
        }
    }

    public function testParseCodeBlock(): void
    {
        $doc = $this->parser->parse("```php\necho 'hello';\n```");

        $this->assertCount(1, $doc->getChildren());
        $codeBlock = $doc->getChildren()[0];
        $this->assertInstanceOf(CodeBlock::class, $codeBlock);
        $this->assertSame('php', $codeBlock->getLanguage());
        // The payload keeps its own line terminator (djot.js parity).
        $this->assertSame("echo 'hello';\n", $codeBlock->getContent());
    }

    public function testBacktickInFenceLanguageKeepsLineInline(): void
    {
        $converter = new DjotConverter();
        $this->assertSame("<p><code>x`</code></p>\n", $converter->convert('```x`'));
    }

    public function testParseCodeBlockWithTildes(): void
    {
        $doc = $this->parser->parse("~~~\ncode\n~~~");

        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(CodeBlock::class, $doc->getChildren()[0]);
    }

    public function testParseBlockQuote(): void
    {
        $doc = $this->parser->parse('> Quoted text');

        $this->assertCount(1, $doc->getChildren());
        $blockquote = $doc->getChildren()[0];
        $this->assertInstanceOf(BlockQuote::class, $blockquote);
    }

    public function testParseNestedBlockQuote(): void
    {
        $doc = $this->parser->parse("> Level 1\n>\n> > Level 2");

        $this->assertCount(1, $doc->getChildren());
        $outer = $doc->getChildren()[0];
        $this->assertInstanceOf(BlockQuote::class, $outer);

        // Should have nested blockquote
        $hasNestedQuote = false;
        foreach ($outer->getChildren() as $child) {
            if ($child instanceof BlockQuote) {
                $hasNestedQuote = true;

                break;
            }
        }
        $this->assertTrue($hasNestedQuote);
    }

    public function testParseUnorderedList(): void
    {
        $doc = $this->parser->parse("- Item 1\n- Item 2\n- Item 3");

        $this->assertCount(1, $doc->getChildren());
        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame('list', $list->getType());
        $this->assertCount(3, $list->getChildren());
    }

    public function testParseOrderedList(): void
    {
        $doc = $this->parser->parse("1. First\n2. Second\n3. Third");

        $this->assertCount(1, $doc->getChildren());
        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame('list', $list->getType());
    }

    public function testParseTaskList(): void
    {
        $doc = $this->parser->parse("- [ ] Unchecked\n- [x] Checked");

        $this->assertCount(1, $doc->getChildren());
        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame('list', $list->getType());
    }

    public function testParseDefinitionList(): void
    {
        $doc = $this->parser->parse(": Term\n\n    Definition");

        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(DefinitionList::class, $doc->getChildren()[0]);
    }

    public function testParseDefinitionListDdAttributeAfterContent(): void
    {
        // DD attribute must come AFTER content (consistent with list items)
        $djot = ": Term\n\n  Definition content\n  {.highlight}";
        $doc = $this->parser->parse($djot);

        $this->assertCount(1, $doc->getChildren());
        $dl = $doc->getChildren()[0];
        $this->assertInstanceOf(DefinitionList::class, $dl);

        // Get the definition_description (dd)
        $children = $dl->getChildren();
        $dd = null;
        foreach ($children as $child) {
            if ($child->getType() === 'definition_description') {
                $dd = $child;

                break;
            }
        }
        $this->assertNotNull($dd);
        $this->assertSame('highlight', $dd->getAttribute('class'));
    }

    public function testParseDefinitionListDdAttributeBeforeContentNotParsed(): void
    {
        // Attribute BEFORE content should NOT be parsed as dd attribute
        // (this is the old syntax that we've changed)
        $djot = ": Term\n\n  {.highlight}\n  Definition content";
        $doc = $this->parser->parse($djot);

        $dl = $doc->getChildren()[0];
        $this->assertInstanceOf(DefinitionList::class, $dl);

        // Get the definition_description (dd)
        $children = $dl->getChildren();
        $dd = null;
        foreach ($children as $child) {
            if ($child->getType() === 'definition_description') {
                $dd = $child;

                break;
            }
        }
        $this->assertNotNull($dd);
        // The attribute should NOT be on the dd - it's just content now
        $this->assertNull($dd->getAttribute('class'));
    }

    public function testParseDefinitionListBlankLineKeepsSameDd(): void
    {
        // Blank lines within definition content create paragraphs in same dd (spec behavior)
        $djot = ": Term\n\n  First paragraph\n\n  Second paragraph";
        $doc = $this->parser->parse($djot);

        $dl = $doc->getChildren()[0];
        $this->assertInstanceOf(DefinitionList::class, $dl);

        // Should have: dt + dd = 2 children (one dd with multiple paragraphs)
        $children = $dl->getChildren();
        $dds = array_filter($children, fn ($c) => $c->getType() === 'definition_description');
        $this->assertCount(1, $dds);
    }

    public function testParseDefinitionListContinuationMarker(): void
    {
        // `: +` marker creates additional dd for same term
        $djot = ": Term\n\n  First definition\n\n: +\n\n  Second definition";
        $doc = $this->parser->parse($djot);

        $dl = $doc->getChildren()[0];
        $this->assertInstanceOf(DefinitionList::class, $dl);

        // Should have: dt + dd + dd = 3 children
        $children = $dl->getChildren();
        $dds = array_filter($children, fn ($c) => $c->getType() === 'definition_description');
        $this->assertCount(2, $dds);
    }

    public function testParseDefinitionListEmptyDd(): void
    {
        // Term with no definition content should still create empty dd
        $djot = ': Term';
        $doc = $this->parser->parse($djot);

        $dl = $doc->getChildren()[0];
        $this->assertInstanceOf(DefinitionList::class, $dl);

        $children = $dl->getChildren();
        $dds = array_filter($children, fn ($c) => $c->getType() === 'definition_description');
        $this->assertCount(1, $dds);
    }

    public function testParseThematicBreak(): void
    {
        $doc = $this->parser->parse('---');

        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(ThematicBreak::class, $doc->getChildren()[0]);
    }

    public function testParseThematicBreakVariants(): void
    {
        // Note: Spaced variants like "- - -" may be parsed as lists
        $variants = ['---', '***'];

        foreach ($variants as $variant) {
            $doc = $this->parser->parse($variant);
            $this->assertInstanceOf(
                ThematicBreak::class,
                $doc->getChildren()[0],
                "Failed for variant: $variant",
            );
        }
    }

    public function testParseFencedDiv(): void
    {
        $doc = $this->parser->parse(":::\nContent\n:::");

        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(Div::class, $doc->getChildren()[0]);
    }

    public function testParseFencedDivWithClass(): void
    {
        $doc = $this->parser->parse("::: warning\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);
        $class = $div->getAttribute('class') ?? '';
        $this->assertTrue(str_contains($class, 'warning'));
    }

    public function testParseFencedDivMergesAttributeBlockWithFenceClass(): void
    {
        // When an attribute block specifies classes before a fenced div,
        // both the fence class and attribute classes should be merged
        $doc = $this->parser->parse("{.custom-style #my-div}\n::: info\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);

        // Should have both the fence class and the attribute class
        $class = $div->getAttribute('class') ?? '';
        $this->assertStringContainsString('info', $class);
        $this->assertStringContainsString('custom-style', $class);

        // ID should also be preserved
        $this->assertSame('my-div', $div->getAttribute('id'));
    }

    public function testParseFencedDivMergesMultipleClasses(): void
    {
        $doc = $this->parser->parse("{.extra .another}\n::: note\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);

        $class = $div->getAttribute('class') ?? '';
        $this->assertStringContainsString('note', $class);
        $this->assertStringContainsString('extra', $class);
        $this->assertStringContainsString('another', $class);
    }

    public function testNestedFencedDivsWithAttributeBlocks(): void
    {
        // When nested divs have attribute blocks, each div should merge
        // its own attribute classes with its fence class
        $djot = <<<'DJOT'
:::: info

Outer

{.custom-nested}
::: warning
Nested
:::

::::
DJOT;

        $doc = $this->parser->parse($djot);

        // Outer div should have only 'info' class
        $outerDiv = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $outerDiv);
        $this->assertSame('info', $outerDiv->getAttribute('class'));

        // Find nested div
        $children = $outerDiv->getChildren();
        $nestedDiv = null;
        foreach ($children as $child) {
            if ($child instanceof Div) {
                $nestedDiv = $child;

                break;
            }
        }

        $this->assertNotNull($nestedDiv, 'Nested div should exist');
        $nestedClass = $nestedDiv->getAttribute('class') ?? '';

        // Nested div should have both 'warning' and 'custom-nested' merged
        $this->assertStringContainsString('warning', $nestedClass);
        $this->assertStringContainsString('custom-nested', $nestedClass);
    }

    public function testParseFencedDivWithAttributeBlockOnOpener(): void
    {
        // ::: {.foo} on the opener line should be parsed as attributes,
        // not as a literal class name "{.foo}"
        $doc = $this->parser->parse("::: {.note}\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);
        $this->assertSame('note', $div->getAttribute('class'));
    }

    public function testParseFencedDivWithIdAndClassOnOpener(): void
    {
        $doc = $this->parser->parse("::: {#warn .alert .red}\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);
        $this->assertSame('warn', $div->getAttribute('id'));
        $class = $div->getAttribute('class') ?? '';
        $this->assertStringContainsString('alert', $class);
        $this->assertStringContainsString('red', $class);
    }

    public function testParseFencedDivWithKeyValueOnOpener(): void
    {
        $doc = $this->parser->parse("::: {.foo data-x=\"1\"}\nContent\n:::");

        $div = $doc->getChildren()[0];
        $this->assertInstanceOf(Div::class, $div);
        $this->assertSame('foo', $div->getAttribute('class'));
        $this->assertSame('1', $div->getAttribute('data-x'));
    }

    public function testReferenceDefinitionRequiresWhitespaceAfterColon(): void
    {
        // [foo]:bar (no whitespace) should NOT define a reference -
        // it should be rendered as a paragraph instead.
        $converter = new DjotConverter();
        $html = $converter->convert("[foo]:bar\n\n[link][foo]");

        $this->assertStringNotContainsString('href="bar"', $html);
        $this->assertStringContainsString('[foo]:bar', $html);
    }

    public function testReferenceDefinitionAcceptsWhitespaceAfterColon(): void
    {
        $converter = new DjotConverter();
        $html = $converter->convert("[foo]: bar\n\n[link][foo]");

        $this->assertStringContainsString('href="bar"', $html);
    }

    public function testFootnoteDefinitionRequiresWhitespaceAfterColon(): void
    {
        // [^a]:content (no whitespace) should NOT define a footnote.
        $converter = new DjotConverter();
        $html = $converter->convert("Text[^a]\n\n[^a]:content");

        // Without whitespace the line is not consumed as a footnote definition.
        $this->assertStringNotContainsString('<p>content', $html);
    }

    public function testReferenceDefinitionRejectsTrailingTitle(): void
    {
        // Markdown-style trailing `"Title"` makes the line invalid as a djot
        // reference definition (matches djot.js behavior). Previously the
        // entire tail leaked into the URL.
        $converter = new DjotConverter();
        $html = $converter->convert("[bar]: http://x.com \"Title\"\n\n[link][bar]");

        $this->assertStringNotContainsString('&quot;', $html);
        $this->assertStringNotContainsString('href="http://x.com', $html);
        $this->assertStringContainsString('[bar]: http://x.com', $html);
    }

    public function testReferenceDefinitionRejectsUrlWithInternalWhitespace(): void
    {
        // URL containing inline whitespace is not a valid reference definition.
        $converter = new DjotConverter();
        $html = $converter->convert("[bar]: http://x.com extra-stuff\n\n[link][bar]");

        $this->assertStringNotContainsString('href="http://x.com', $html);
    }

    public function testAbbreviationDefinitionRequiresWhitespaceAfterColon(): void
    {
        $converter = new DjotConverter();
        $html = $converter->convert("Use ABBR here.\n\n*[ABBR]:no-space-here");

        $this->assertStringNotContainsString('<abbr', $html);
        $this->assertStringContainsString('*[ABBR]:no-space-here', $html);
    }

    public function testParseTable(): void
    {
        $doc = $this->parser->parse("| A | B |\n|---|---|\n| 1 | 2 |");

        $this->assertCount(1, $doc->getChildren());
        $this->assertInstanceOf(Table::class, $doc->getChildren()[0]);
    }

    public function testParseBlockAttributes(): void
    {
        $doc = $this->parser->parse("{.highlight}\n# Heading");

        $heading = $doc->getChildren()[0];
        $this->assertInstanceOf(Heading::class, $heading);
        $class = $heading->getAttribute('class') ?? '';
        $this->assertTrue(str_contains($class, 'highlight'));
    }

    public function testParseBlockAttributeWithId(): void
    {
        $doc = $this->parser->parse("{#intro}\nParagraph text");

        $para = $doc->getChildren()[0];
        $this->assertInstanceOf(Paragraph::class, $para);
        $this->assertSame('intro', $para->getAttribute('id'));
    }

    public function testParseBooleanAttribute(): void
    {
        // {reversed} should create a boolean attribute with empty value
        $doc = $this->parser->parse("{reversed}\n1. First\n2. Second");

        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame('', $list->getAttribute('reversed'));
    }

    public function testParseBooleanAttributeWithOthers(): void
    {
        // Boolean attr combined with class, id
        $doc = $this->parser->parse("{#mylist .fancy reversed}\n1. First\n2. Second");

        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame('mylist', $list->getAttribute('id'));
        $this->assertSame('fancy', $list->getAttribute('class'));
        $this->assertSame('', $list->getAttribute('reversed'));
    }

    public function testParseMultipleBooleanAttributes(): void
    {
        // Multiple boolean attrs
        $doc = $this->parser->parse("{hidden inert}\nParagraph");

        $para = $doc->getChildren()[0];
        $this->assertInstanceOf(Paragraph::class, $para);
        $this->assertSame('', $para->getAttribute('hidden'));
        $this->assertSame('', $para->getAttribute('inert'));
    }

    public function testParseReferenceDefinition(): void
    {
        $doc = $this->parser->parse("[example]: https://example.com\n\n[example][]");

        $ref = $this->parser->getReference('example');
        $this->assertNotNull($ref);
        $this->assertSame('https://example.com', $ref->url);
    }

    public function testParseFootnoteDefinition(): void
    {
        $doc = $this->parser->parse("[^note]: Footnote content\n\nText[^note]");

        $this->assertTrue($this->parser->hasFootnote('note'));
    }

    public function testEmptyInput(): void
    {
        $doc = $this->parser->parse('');

        $this->assertInstanceOf(Document::class, $doc);
        $this->assertCount(0, $doc->getChildren());
    }

    public function testWhitespaceOnlyInput(): void
    {
        $doc = $this->parser->parse("   \n\n   \n");

        $this->assertInstanceOf(Document::class, $doc);
        $this->assertCount(0, $doc->getChildren());
    }

    public function testSignificantNewlinesDisabledByDefault(): void
    {
        // Without blank line, sublist syntax is treated as text
        $doc = $this->parser->parse("- Item\n  - Not a sublist");

        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertCount(1, $list->getChildren());
    }

    public function testSignificantNewlinesNestedLists(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("- Fruits\n  - Apples\n  - Bananas\n- Vegetables");

        $list = $doc->getChildren()[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertCount(2, $list->getChildren()); // Fruits, Vegetables

        // Check first item has a sublist
        $firstItem = $list->getChildren()[0];
        $children = $firstItem->getChildren();

        // Should have paragraph and sublist
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);

        // Sublist should have 2 items
        $sublist = $children[1];
        $this->assertCount(2, $sublist->getChildren());
    }

    public function testSignificantNewlinesThreeLevels(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("- L1\n  - L2\n    - L3");

        $list = $doc->getChildren()[0];
        $l1Item = $list->getChildren()[0];
        $l2List = $l1Item->getChildren()[1];
        $l2Item = $l2List->getChildren()[0];
        $l3List = $l2Item->getChildren()[1];

        $this->assertInstanceOf(ListBlock::class, $l3List);
        $this->assertCount(1, $l3List->getChildren());
    }

    public function testSignificantNewlinesMixedListTypes(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("- Unordered\n  1. Ordered\n  2. Second");

        $list = $doc->getChildren()[0];
        $this->assertSame(ListBlock::TYPE_BULLET, $list->getListType());

        $item = $list->getChildren()[0];
        $sublist = $item->getChildren()[1];
        $this->assertInstanceOf(ListBlock::class, $sublist);
        $this->assertSame(ListBlock::TYPE_ORDERED, $sublist->getListType());
    }

    public function testSignificantNewlinesBlockquoteInList(): void
    {
        // A real (multi-line) blockquote nests in a list item under
        // significantNewlines. A lone single-line "> ..." stays literal via the
        // shared lone-marker lookahead (consistent with top-level interruption).
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("- Item\n  > a\n  > b");

        $list = $doc->getChildren()[0];
        $item = $list->getChildren()[0];
        $children = $item->getChildren();

        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(BlockQuote::class, $children[1]);
    }

    public function testSignificantNewlinesListInterruptsParagraph(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("Here is a list:\n- item one\n- item two");

        $children = $doc->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(ListBlock::class, $children[1]);
    }

    public function testSignificantNewlinesBlockquoteInterruptsParagraph(): void
    {
        $parser = new BlockParser(significantNewlines: true);
        $doc = $parser->parse("They said:\n> This is important\n> Pay attention");

        $children = $doc->getChildren();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
        $this->assertInstanceOf(BlockQuote::class, $children[1]);
    }

    public function testSignificantNewlinesSetterMethod(): void
    {
        $parser = new BlockParser();
        $this->assertFalse($parser->getSignificantNewlines());

        $parser->setSignificantNewlines(true);
        $this->assertTrue($parser->getSignificantNewlines());

        // Test chaining
        $result = $parser->setSignificantNewlines(false);
        $this->assertSame($parser, $result);
    }

    public function testStandardModeBlockquoteDoesNotInterrupt(): void
    {
        // Standard djot: blockquote doesn't interrupt paragraph
        $doc = $this->parser->parse("They said:\n> This is important");

        $children = $doc->getChildren();
        $this->assertCount(1, $children);
        $this->assertInstanceOf(Paragraph::class, $children[0]);
    }

    public function testCodeBlockKeepsLeadingAndTrailingBlankLines(): void
    {
        // A blank line inside the fence is CONTENT, not padding. This asserted
        // the opposite until the trim was removed, and the trim disagreed with
        // djot.js: the reference renders this document as
        // `<pre><code>\nbin/cake linter\n\n</code></pre>`, and the trimmed form
        // rendered `<pre><code>bin/cake linter\n</code></pre>` instead.
        $doc = $this->parser->parse("```\n\nbin/cake linter\n\n```");

        $children = $doc->getChildren();
        $this->assertCount(1, $children);
        $this->assertInstanceOf(CodeBlock::class, $children[0]);
        $this->assertSame("\nbin/cake linter\n\n", $children[0]->getContent());
    }

    public function testAnAllBlankCodeBlockIsNotAnEmptyOne(): void
    {
        // The two collapsed to the same "" under the trim, so one blank line and
        // no lines at all became the same document. djot.js renders them as
        // `<pre><code>\n</code></pre>` and `<pre><code></code></pre>`.
        $blank = $this->parser->parse("```\n\n```")->getChildren()[0];
        $empty = $this->parser->parse("```\n```")->getChildren()[0];

        $this->assertInstanceOf(CodeBlock::class, $blank);
        $this->assertInstanceOf(CodeBlock::class, $empty);
        $this->assertSame("\n", $blank->getContent());
        $this->assertSame('', $empty->getContent());
    }

    public function testCodeBlockPreservesInternalBlankLines(): void
    {
        // Blank lines in the middle of content should be preserved
        $doc = $this->parser->parse("```\nline1\n\nline2\n```");

        $children = $doc->getChildren();
        $this->assertInstanceOf(CodeBlock::class, $children[0]);
        $this->assertSame("line1\n\nline2\n", $children[0]->getContent());
    }

    public function testRawBlockTrimsLeadingAndTrailingBlankLines(): void
    {
        // Leading and trailing blank lines inside raw block should be trimmed
        $doc = $this->parser->parse("``` =html\n\n<b>bold</b>\n\n```");

        $children = $doc->getChildren();
        $this->assertCount(1, $children);
        $this->assertSame('<b>bold</b>', $children[0]->getContent());
    }

    public function testNulByteIsReplacedWithReplacementCharacter(): void
    {
        // A raw NUL (U+0000) must never reach rendered output: it is normalized
        // to the U+FFFD replacement character at the parse entry (WHATWG-style,
        // decided cross-impl behavior).
        $converter = new DjotConverter();
        $html = $converter->convert("a\0b");

        $this->assertStringNotContainsString("\0", $html, 'A raw NUL byte must not reach output');
        $this->assertStringContainsString("\u{FFFD}", $html, 'NUL must be normalized to U+FFFD');
        $this->assertStringContainsString("a\u{FFFD}b", $html);
    }

    public function testNulByteInLinkSchemeDoesNotProduceExecutableHref(): void
    {
        // A `java\x00script:` evasion arrives as `java\u{FFFD}script:` after NUL
        // normalization. SafeMode also strips U+FFFD from a scheme, so the
        // evasion is still detected and blocked (empty href), and no raw NUL or
        // executable javascript: scheme may reach output.
        $converter = new DjotConverter(safeMode: true);
        $html = $converter->convert("[x](java\0script:alert(1))");

        $this->assertStringNotContainsString("\0", $html, 'A raw NUL byte must not reach output');
        $this->assertStringNotContainsString('javascript:', $html, 'No executable javascript: scheme');
        $this->assertStringContainsString('href=""', $html, 'NUL-evasion javascript: scheme is blocked');
    }

    public function testLetterThatIsAlsoARomanNumeralStartsAnAlphabeticList(): void
    {
        $cases = ["d. a\n   b\ne. c", "  d. a\n  e. c", "d. a\nlazy\ne. c", "d. a\n\n   - x\n\ne. c", "d. a\ne. c", "(d) a\n    b\n(e) c", "c. a\n   b\nd. x\ne. y"];
        foreach ($cases as $djot) {
            $children = $this->parser->parse($djot)->getChildren();
            $this->assertCount(1, $children, $djot);
            $this->assertInstanceOf(ListBlock::class, $children[0]);
            $this->assertSame('a', $children[0]->getStyle(), $djot);
            $this->assertSame($djot[0] === 'c' ? 3 : 4, $children[0]->getStart(), $djot);
        }

        foreach (["i. a\n   b\nii. c", "c. a\n   b\nd. c"] as $djot) {
            $children = $this->parser->parse($djot)->getChildren();
            $this->assertCount(1, $children, $djot);
            $this->assertInstanceOf(ListBlock::class, $children[0]);
            $this->assertSame('i', $children[0]->getStyle(), $djot);
        }

        // `ii.` settles the numeral, so `j.` starts another list.
        $this->assertCount(2, $this->parser->parse("i. a\nii. b\nj. c")->getChildren());
    }
}
