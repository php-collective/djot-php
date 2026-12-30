<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Extension\CitationsExtension;
use Djot\Node\Block\Div;
use Djot\Node\Block\Paragraph;
use Djot\Node\Document;
use Djot\Node\Inline\Span;
use Djot\Parser\Utility\AttributeParser;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only an escaped space (`\ `) renders as a no-break space. A private-use
 * character the author wrote, such as U+E000, passes through like djot.js keeps it.
 */
class EscapedSpacePlaceholderTest extends TestCase
{
    #[DataProvider('htmlProvider')]
    public function testHtml(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function htmlProvider(): array
    {
        return [
            'text' => ["a\u{E000}b\n", "<p>a\u{E000}b</p>\n"],
            'beside an escaped space' => ["a\u{E000}\\ b\n", "<p>a\u{E000}&nbsp;b</p>\n"],
            'code span' => ["`a\u{E000}b`\n", "<p><code>a\u{E000}b</code></p>\n"],
            'code block' => ["```\na\u{E000}b\n```\n", "<pre><code>a\u{E000}b\n</code></pre>\n"],
            'heading id' => ["# a\u{E000}b\n", "<section id=\"a\u{E000}b\">\n<h1>a\u{E000}b</h1>\n</section>\n"],
            'link destination' => ["[x](/u\u{E000}v)\n", "<p><a href=\"/u\u{E000}v\">x</a></p>\n"],
            'image alt' => ["![a\u{E000}b](/i)\n", "<p><img alt=\"a\u{E000}b\" src=\"/i\"></p>\n"],
            'attribute value' => ["{title=\"a\u{E000}\"}\nx\n", "<p title=\"a\u{E000}\">x</p>\n"],
            'noncharacter placeholder in the source' => ["a\u{FDD0}b\n", "<p>a\u{FFFD}b</p>\n"],
        ];
    }

    public function testTextRenderersKeepTheSourceCharacter(): void
    {
        $djot = "a\u{E000}b\\ c\n";

        $this->assertSame("a\u{E000}b\u{00A0}c\n", DjotConverter::markdown()->convert($djot));
        $this->assertSame("a\u{E000}b c\n", DjotConverter::plainText()->convert($djot));
        $this->assertSame("a\u{E000}b c\n", DjotConverter::ansi()->convert($djot));
    }

    public function testFragmentParsersScrubTheSourcePlaceholder(): void
    {
        $converter = new DjotConverter();
        $renderer = new HtmlRenderer();

        $paragraph = new Paragraph();
        $converter->getParser()->getInlineParser()->parse($paragraph, "a\u{FDD0}b");
        $document = new Document();
        $document->appendChild($paragraph);
        $this->assertSame("<p>a\u{FFFD}b</p>\n", $renderer->render($document));

        $div = new Div();
        $converter->getParser()->parseBlockContent($div, ["a\u{FDD0}b"]);
        $document = new Document();
        $document->appendChild($div);
        $this->assertSame("<div>\n<p>a\u{FFFD}b</p>\n</div>\n", $renderer->render($document));
    }

    public function testCitationOutputScrubsTheSourcePlaceholder(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CitationsExtension(
            resolver: static function (array $groups): array {
                $resolved = [];
                foreach ($groups as $group) {
                    $resolved[$group->id] = "a\u{FDD0}b\\ c";
                }

                return $resolved;
            },
        ));

        $html = $converter->convert('See [@kuhn1962].');

        $this->assertStringContainsString(">a\u{FFFD}b&nbsp;c</span>", $html);
    }

    public function testCitationTextWithoutAParserScrubsTheSourcePlaceholder(): void
    {
        $extension = new class extends CitationsExtension {
            public function fill(Span $span, string $rendered): void
            {
                $this->replaceSpanContents($span, $rendered);
            }
        };
        $span = new Span();
        $extension->fill($span, "a\u{FDD0}b");
        $document = new Document();
        $paragraph = new Paragraph();
        $paragraph->appendChild($span);
        $document->appendChild($paragraph);

        $this->assertSame("<p><span>a\u{FFFD}b</span></p>\n", (new HtmlRenderer())->render($document));
    }

    public function testAttributeParseScrubsTheSourcePlaceholder(): void
    {
        $this->assertSame(['title' => "a\u{FFFD}b"], AttributeParser::parse("title=\"a\u{FDD0}b\""));
    }

    public function testAttributeParseOrderedScrubsTheSourcePlaceholder(): void
    {
        $this->assertSame(['title' => "a\u{FFFD}b"], AttributeParser::parseOrdered("title=\"a\u{FDD0}b\""));
    }

    public function testAttributeApplyToNodeScrubsTheSourcePlaceholder(): void
    {
        $paragraph = new Paragraph();
        AttributeParser::applyToNode($paragraph, "title=\"a\u{FDD0}b\"");
        $document = new Document();
        $document->appendChild($paragraph);
        $this->assertSame("<p title=\"a\u{FFFD}b\"></p>\n", (new HtmlRenderer())->render($document));
    }
}
