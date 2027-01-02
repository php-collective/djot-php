<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A div fence takes at most one class name after its colons; anything else
 * leaves the line as paragraph text, as in djot.js.
 */
class DivFenceOpenerTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testDivFenceOpener(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    public function testInvalidOpenerDoesNotInterruptParagraph(): void
    {
        $converter = new DjotConverter(blocksInterruptParagraphs: true);

        $this->assertSame(
            "<p>before\n::: warning extra\nafter</p>\n",
            $converter->convert("before\n::: warning extra\nafter"),
        );
        $this->assertSame(
            "<p>before</p>\n<div class=\"warning\">\n<p>after</p>\n</div>\n",
            $converter->convert("before\n::: warning\nafter"),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'two words' => [
                "::: warning extra\ntext\n:::",
                "<p>::: warning extra\ntext\n:::</p>\n",
            ],
            'star' => [
                "::: *\ntext\n:::",
                "<p>::: *\ntext\n:::</p>\n",
            ],
            'angle bracket glued' => [
                ":::>\ntext\n:::",
                "<p>:::&gt;\ntext\n:::</p>\n",
            ],
            'paren glued' => [
                ":::(\ntext\n:::",
                "<p>:::(\ntext\n:::</p>\n",
            ],
            'non-ASCII word' => [
                "::: é\ntext\n:::",
                "<p>::: é\ntext\n:::</p>\n",
            ],
            'in block quote' => [
                "> ::: a b\n> text",
                "<blockquote>\n<p>::: a b\ntext</p>\n</blockquote>\n",
            ],
            'single class' => [
                "::: warning\ntext\n:::",
                "<div class=\"warning\">\n<p>text</p>\n</div>\n",
            ],
            'glued class with dash and underscore' => [
                ":::a_b-c\ntext\n:::",
                "<div class=\"a_b-c\">\n<p>text</p>\n</div>\n",
            ],
            'trailing whitespace' => [
                "::: warning \ntext\n:::",
                "<div class=\"warning\">\n<p>text</p>\n</div>\n",
            ],
            'attribute block extension still opens a div' => [
                "::: {.x}\ntext\n:::",
                "<div class=\"x\">\n<p>text</p>\n</div>\n",
            ],
        ];
    }

    public function testCodeInAFootnoteHidesTheDivFence(): void
    {
        $notes = [
            "[^a]: ~~~\n  :::\n  ~~~",
            "[^a]:\n  ~~~\n  :::\n  ~~~",
            "[^a]: - ~~~\n        :::\n        ~~~",
            "[^a]: text\n\n  ``` js\n  :::\n  ```",
            "  [^a]: ~~~\n    :::\n    ~~~",
            "[^a]: ~~~\n\n  :::\n  ~~~\n[^b]: ~~~\n  :::\n  ~~~",
        ];
        $converter = new DjotConverter();
        foreach ($notes as $note) {
            $expected = str_replace("<p>AFTER</p>\n", "<div class=\"note\">\n<p>After</p>\n</div>\n", $converter->convert("See[^a][^b].\n\nAFTER\n\n$note"));

            $this->assertSame($expected, $converter->convert("See[^a][^b].\n\n::: note\n$note\n\nAfter\n:::"), $note);
        }
    }

    public function testOpenCodeInAFootnoteEndsWithTheFootnote(): void
    {
        $html = (new DjotConverter())->convert("See[^a].\n\n::: note\n[^a]: ~~~\n  x\nAfter\n:::\n\nEnd");

        $this->assertStringContainsString("<div class=\"note\">\n<p>After</p>\n</div>\n<p>End</p>\n", $html);
    }

    public function testFootnoteMarkerInAnOpenParagraphOpensNoCode(): void
    {
        $this->assertSame(
            "<div class=\"note\">\n<p>text\n[^a]: ~~~</p>\n</div>\n<p>End</p>\n",
            str_replace('<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>', '[^a]', explode('<section', (new DjotConverter())->convert("::: note\ntext\n[^a]: ~~~\n:::\n\nEnd"))[0]),
        );
    }

    #[DataProvider('markerProvider')]
    public function testFenceBehindMarkersFollowsTheBlockParser(string $body, string $inside, string $after): void
    {
        $html = explode('<section role', (new DjotConverter())->convert("::: note\n$body"))[0];

        $this->assertStringEndsWith("$inside</div>\n$after", $html);
    }

    public function testTextBelowAReferenceInAnUnevenQuote(): void
    {
        $this->assertSame(
            "<blockquote>\n<div class=\"note\">\n<p>more\n~~~</p>\n</div>\n<p>Out</p>\n</blockquote>\n",
            (new DjotConverter())->convert("> ::: note\n > [r]: /x\n>  more\n> ~~~\n> :::\n>\n> Out"),
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function markerProvider(): array
    {
        return [
            'heading in a footnote after a quote' => ["> text\n[^a]: # H\n  ~~~\n  :::\n  ~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'heading in an item' => ["- # H\n  ~~~\n  :::\n  ~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'empty footnote in an item' => ["- [^a]:\n    ~~~\n  :::\n\nOut", "</ul>\n", "<p>Out</p>\n"],
            'footnote marker in a term' => [": [^a]: ~~~\n    :::\n\nOut", "</dl>\n", "<p>Out</p>\n"],
            'footnote marker in a heading' => ["# H\n[^a]: ~~~ php\n  :::\n\nOut", "</h1>\n", "<p>Out</p>\n"],
            'attributes in a term' => [": {#term}\n  ~~~\n  :::\n\nOut", "</dl>\n", "<p>Out</p>\n"],
            'text after a heading in an item' => ["- # H\n  ^ caption\n  ~~~\n  :::\n\nOut", "</ul>\n", "<p>Out</p>\n"],
            'seven number signs in an item' => ["- ####### H\n  ~~~\n  :::\n\nOut", "</ul>\n", "<p>Out</p>\n"],
            'text like a quote in a nested item' => ["- - text\n  >5 items\n    ~~~\n    :::\n\nOut", "</ul>\n", "<p>Out</p>\n"],
            'reference after a heading' => ["# H\n[r]: /url\n~~~\n:::\n~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'reference on two lines' => ["[r]: /url\n  more\n~~~\n:::\n~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'reference in an item' => ["- [r]:\n  ~~~\n  :::\n  ~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'text like a reference' => ["[r]: a b\n~~~\n:::\n\nOut", "~~~</p>\n", "<p>Out</p>\n"],
            'attributes on two lines after a heading' => ["# H\n{.foo\n #id}\n~~~\n:::\n~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'attributes on two lines in an item' => ["- a\n\n  {.foo\n   title=\"a\n   b\"}\n  ~~~\n  :::\n  ~~~\n\nIn\n:::", "<code>:::\n</code></pre>\n</li>\n</ul>\n<p>In</p>\n", ''],
            'attributes without a value on two lines' => ["{.foo\n disabled}\n~~~\n:::\n~~~\n\nIn\n:::", "<p>In</p>\n", ''],
            'invalid attributes on two lines' => ["{.foo\n #}\n~~~\n:::\n\nOut", "~~~</p>\n", "<p>Out</p>\n"],
            'attributes on two lines behind a marker' => ["- {.foo\n   #a}\n  ~~~\n  :::\n\nOut", "</ul>\n", "<p>Out</p>\n"],
            'attributes that never end after an item' => ["- text\n{.a\n~~~\n:::\n\nOut", "~~~</p>\n", "<p>Out</p>\n"],
            'attributes that never end' => ["{.foo\ntext\n~~~\n:::\n\nOut", "~~~</p>\n", "<p>Out</p>\n"],
            'heading in an item takes the next line' => ["- # H\nx\n[^a]: ~~~\n  :::\n  ~~~\n\nIn\n:::", "<p>In</p>\n", ''],
        ];
    }
}
