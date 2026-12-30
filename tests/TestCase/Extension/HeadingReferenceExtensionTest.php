<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Extension;

use Closure;
use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Extension\CodeGroupExtension;
use Djot\Extension\DefaultAttributesExtension;
use Djot\Extension\HeadingPermalinksExtension;
use Djot\Extension\HeadingReferenceExtension;
use Djot\Extension\InlineFootnotesExtension;
use Djot\Extension\SmartQuotesExtension;
use Djot\Extension\TabsExtension;
use Djot\Extension\WikilinksExtension;
use Djot\Node\Inline\Link;
use Djot\Profile;
use Djot\Renderer\AnsiRenderer;
use Djot\Renderer\MarkdownRenderer;
use Djot\Renderer\PlainTextRenderer;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WeakReference;

class HeadingReferenceExtensionTest extends TestCase
{
    public function testBasicHeadingReference(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Getting Started]].

# Getting Started
DJOT);

        $this->assertStringContainsString('href="#Getting-Started"', $html);
        $this->assertStringContainsString('class="heading-ref"', $html);
        $this->assertStringNotContainsString('data-heading-ref=', $html);
    }

    public function testReferenceUsesExplicitHeadingId(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Installation]].

{#install}
## Installation
DJOT);

        $this->assertStringContainsString('href="#install"', $html);
    }

    public function testCustomDisplayText(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Getting Started|the introduction]] for details.

# Getting Started
DJOT);

        $this->assertStringContainsString('href="#Getting-Started"', $html);
        $this->assertStringContainsString('>the introduction</a>', $html);
        $this->assertStringNotContainsString('data-heading-ref=', $html);
    }

    public function testCustomDisplayTextFallbackOnMissing(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert('See [[Missing|click here]].');

        // Falls back to literal syntax including display text
        $this->assertStringContainsString('[[Missing|click here]]', $html);
    }

    public function testDuplicateHeadingFallsBackToLiteralText(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Installation]].

## Installation

## Installation
DJOT);

        $this->assertStringContainsString('[[Installation]]', $html);
        $this->assertStringNotContainsString('data-heading-ref="Installation"', $html);
    }

    public function testMissingHeadingFallsBackToLiteralText(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert('See [[Missing Heading]].');

        $this->assertStringContainsString('[[Missing Heading]]', $html);
        $this->assertStringNotContainsString('data-heading-ref="Missing Heading"', $html);
    }

    public function testHashSyntaxIsNotConsumed(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert('See [[#installation]].');

        $this->assertStringContainsString('[[#installation]]', $html);
        $this->assertStringNotContainsString('href="#installation"', $html);
    }

    public function testWorksWithHeadingPermalinks(): void
    {
        $converter = new DjotConverter();
        $converter
            ->addExtension(new HeadingReferenceExtension())
            ->addExtension(new HeadingPermalinksExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Summary]].

## Summary
DJOT);

        $this->assertStringContainsString('href="#Summary"', $html);
        $this->assertStringContainsString('class="permalink"', $html);
    }

    public function testParseThenRenderAppliesOutputTransformer(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $document = $converter->parse(<<<'DJOT'
See [[Getting Started]].

# Getting Started
DJOT);

        $html = $converter->render($document);

        $this->assertStringContainsString('href="#Getting-Started"', $html);
        $this->assertStringNotContainsString('__djot_heading_ref_', $html);
    }

    public function testOlderParsedDocumentStillResolvesAfterParsingNewerDocument(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $first = $converter->parse(<<<'DJOT'
See [[One]].

# One
DJOT);

        $converter->parse(<<<'DJOT'
See [[Two]].

# Two
DJOT);

        $html = $converter->render($first);

        $this->assertStringContainsString('href="#One"', $html);
        $this->assertStringNotContainsString('__djot_heading_ref_', $html);
    }

    public function testHeadingWithSmartQuotesMatchesStraightQuoteReference(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        // The parser converts straight quotes to smart quotes in heading text,
        // but reference targets keep straight quotes. The id is derived from the
        // ASCII source (smart punctuation is reversed before slugging, matching
        // the djot.js reference), so both sides resolve to the same glyph-free id.
        $html = $converter->convert(<<<'DJOT'
See [[Say "Hello"]].

# Say "Hello"
DJOT);

        $this->assertStringContainsString('href="#Say-Hello"', $html);
        $this->assertStringNotContainsString('[[Say "Hello"]]', $html);
    }

    public function testHeadingWithFormattingMatchesPlainTextReference(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Say Hello]].

# Say _Hello_
DJOT);

        $this->assertStringContainsString('href="#Say-Hello"', $html);
    }

    public function testHeadingWithApostropheResolvesCorrectly(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Bob's Guide]].

# Bob's Guide
DJOT);

        $this->assertStringContainsString('href="#Bob-s-Guide"', $html);
        $this->assertStringNotContainsString('data-heading-ref=', $html);
        $this->assertStringNotContainsString('[[Bob\'s Guide]]', $html);
    }

    public function testCustomCssClassWithMultipleSpaces(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension('foo  bar'));

        $html = $converter->convert(<<<'DJOT'
See [[Test]].

# Test
DJOT);

        // Multiple spaces should be handled, empty parts filtered out
        $this->assertStringContainsString('class="foo bar"', $html);
    }

    public function testHeadingWithNoTextIsIgnored(): void
    {
        // Headings with no plain text (like image-only headings) are skipped
        // and don't cause errors
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(<<<'DJOT'
See [[Real Heading]].

# ![image](logo.png)

# Real Heading
DJOT);

        // Reference resolves to the text heading, image heading is ignored
        $this->assertStringContainsString('href="#Real-Heading"', $html);
    }

    public function testUserAuthoredLinkWithMatchingPlaceholderIsNotRewritten(): void
    {
        $extension = new class ('heading-ref') extends HeadingReferenceExtension {
            protected function generatePlaceholderPrefix(): string
            {
                return 'collision-placeholder-';
            }
        };

        $converter = new DjotConverter();
        $converter->addExtension($extension);

        $html = $converter->convert(<<<'DJOT'
[outside](collision-placeholder-0__)

See [[Test]].

# Test
DJOT);

        $this->assertStringContainsString('<a href="collision-placeholder-0__">outside</a>', $html);
        $this->assertStringContainsString('href="#Test"', $html);
    }

    public function testConflictsWithWikilinksWhenAddedAfter(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new WikilinksExtension());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('HeadingReferenceExtension cannot be used together with WikilinksExtension');

        $converter->addExtension(new HeadingReferenceExtension());
    }

    public function testConflictsWithWikilinksWhenAddedBefore(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('HeadingReferenceExtension cannot be used together with WikilinksExtension');

        $converter->addExtension(new WikilinksExtension());
    }

    public function testSchemeLikeTargetDoesNotLeakThePlaceholder(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert('[[javascript:x]] and [[data:y|shown]]');

        $this->assertSame("<p>[[javascript:x]] and [[data:y|shown]]</p>\n", $html);
    }

    public function testSchemeLikeTargetResolvesToItsHeading(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert("# javascript:x\n\n[[javascript:x]]");

        $this->assertStringContainsString('<a href="#javascript-x" class="heading-ref">javascript:x</a>', $html);
        $this->assertStringNotContainsString('__djot_heading_ref_', $html);
    }

    public function testNoLinkInsideLinkText(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertStringContainsString(
            '<p><a href="u">a Intro b label</a></p>',
            $converter->convert("# Intro\n\n[a [[Intro]] b [[Intro|label]]](u)"),
        );
    }

    public function testReferenceInTableCaption(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertStringContainsString(
            '<caption>See <a href="#Intro" class="heading-ref">Intro</a></caption>',
            $converter->convert("# Intro\n\n| A |\n^ See [[Intro]]"),
        );
    }

    public function testUnresolvedReferenceKeepsDollarAmounts(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertSame("<p>[[Budget $10]] [[Free|$0]]</p>\n", $converter->convert('[[Budget $10]] [[Free|$0]]'));
    }

    public function testReferenceWithLocaleQuotes(): void
    {
        foreach (['de' => '„Hello“', 'fr' => "«\u{A0}Hello\u{A0}»", 'sv' => '”Hello”'] as $locale => $heading) {
            $converter = new DjotConverter();
            $converter->addExtension(new SmartQuotesExtension($locale));
            $converter->addExtension(new HeadingReferenceExtension());

            $html = $converter->convert("# \"Hello\"\n\n[[\"Hello\"]]");
            $this->assertStringContainsString("<h1>$heading</h1>", $html);
            $this->assertStringContainsString('" class="heading-ref">"Hello"</a>', $html);
        }
    }

    public function testDocumentsRenderedAgainAndOutOfOrder(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $first = $converter->parse("# A\n\n[[A]]");
        $second = $converter->parse("# B\n\n[[B]]");
        $html = $converter->render($first);

        $this->assertStringContainsString('<a href="#A" class="heading-ref">A</a>', $html);
        $this->assertStringContainsString('<a href="#B" class="heading-ref">B</a>', $converter->render($second));
        $this->assertSame($html, $converter->render($first));
    }

    public function testRoundTripInsideTabs(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n### A\n\n[[Head]] and [[Head|x]]\n:::\n::::\n\n# Head");

        $this->assertStringNotContainsString('__djot_heading_ref_', $html);
        $this->assertStringContainsString("[[Head]] and [[Head|x]]\n:::", (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    public function testAuthoredLinkWithTheMarkerPrefixIsUntouched(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert("# Intro\n\n[doc](__djot_heading_ref_manual){data-heading-ref=Intro} [doc](__djot_heading_ref_manual) [[Intro]]");

        $this->assertStringContainsString('<a href="__djot_heading_ref_manual" data-heading-ref="Intro">doc</a> <a href="__djot_heading_ref_manual">doc</a>', $html);
        $this->assertStringContainsString('<a href="#Intro" class="heading-ref">Intro</a>', $html);
    }

    public function testInvalidUtf8KeepsTheDocument(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert("# h\n\n[[h]]{k=\"\xE9\"} `<b>\xE9</b>`{=html} [[h|\xE9]]");

        $this->assertStringContainsString('<a href="#h" class="heading-ref">h</a>', $html);
        $this->assertStringContainsString("<b>\xE9</b>", $html);
        $this->assertStringContainsString("<a href=\"#h\" class=\"heading-ref\">\u{FFFD}</a>", $html);
    }

    public function testReferencesToALongIdAreLimited(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert('{#' . str_repeat('u', 200000) . "}\n# h\n\n" . str_repeat('[[h]] ', 100));

        $this->assertSame(50, substr_count($html, 'href="#u'));
        $this->assertSame(50, substr_count($html, '[[h]]'));
    }

    public function testDocumentOfAnotherConverterIsResolved(): void
    {
        $parser = new DjotConverter();
        $parser->addExtension(new HeadingReferenceExtension());
        $renderer = new DjotConverter();
        $renderer->addExtension(new HeadingReferenceExtension());

        $html = $renderer->render($parser->parse("# Intro\n\n[[Intro]] [doc](__djot_heading_ref_manual){data-heading-ref=Intro}"));

        $this->assertStringContainsString('<a href="#Intro" class="heading-ref">Intro</a>', $html);
        $this->assertStringContainsString('<a href="__djot_heading_ref_manual" data-heading-ref="Intro">doc</a>', $html);
    }

    #[DataProvider('listenerProvider')]
    public function testHtmlOfAListenerIsResolved(Closure $listener, string $link): void
    {
        $converter = new DjotConverter();
        $converter->on('render.link', $listener);
        $converter->addExtension(new HeadingReferenceExtension());
        $late = new DjotConverter();
        $late->addExtension(new HeadingReferenceExtension());
        $late->on('render.link', $listener);

        foreach ([$converter, $late] as $each) {
            $this->assertStringContainsString("<p>$link [[No]]</p>", $each->convert("{id=\"a'b\"}\n# T\n\n[[T]] [[No]]"));
        }
    }

    /**
     * @return array<string, array{\Closure, string}>
     */
    public static function listenerProvider(): array
    {
        return [
            'data-href' => [
                static fn (RenderEvent $event) => $event->getNode()->setAttribute('data-href', 'other'),
                '<a href="#a\'b" class="heading-ref" data-href="other">T</a>',
            ],
            'title' => [
                static fn (RenderEvent $event) => $event->getNode()->setAttribute('title', 'x > "y"'),
                '<a href="#a\'b" class="heading-ref" title="x &gt; &quot;y&quot;">T</a>',
            ],
            'attributes before and after' => [
                static fn (RenderEvent $event) => $event->setHtml(
                    '<a data-href="x" title="a>b" href="' . $event->getNode()->getDestination() . '" rel="c>d"><b>T</b></a>',
                ),
                '<a data-href="x" title="a>b" href="#a\'b" rel="c>d"><b>T</b></a>',
            ],
            'single quotes' => [
                static fn (RenderEvent $event) => $event->setHtml("<a href='" . $event->getNode()->getDestination() . "'>T</a>"),
                "<a href='#a&apos;b'>T</a>",
            ],
        ];
    }

    public function testListenerCanSetItsOwnUrl(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());
        $converter->on('render.link', static fn (RenderEvent $event) => $event->getNode()->setDestination('/own'));

        $this->assertSame("<p><a href=\"/own\" class=\"heading-ref\">No</a></p>\n", $converter->convert('[[No]]'));
    }

    public function testConverterWithoutTheExtensionShowsNoPlaceholder(): void
    {
        $parser = new DjotConverter();
        $parser->addExtension(new HeadingReferenceExtension());
        $document = $parser->parse("# T\n\n[[T]]");
        $parser->render($document);

        $this->assertStringContainsString('<a href="#" class="heading-ref">T</a>', (new DjotConverter())->render($document));
        $this->assertSame("# T\n\n[T](#)\n", (new DjotConverter(renderer: new MarkdownRenderer()))->render($document));
    }

    public function testReferenceInARebuiltGroupOfAnotherConverter(): void
    {
        $parser = new DjotConverter();
        $parser->addExtension(new HeadingReferenceExtension());
        $renderer = new DjotConverter();
        $renderer->getHtmlRenderer()->setRoundTripMode(true);
        $renderer->addExtension(new CodeGroupExtension());
        $renderer->addExtension(new TabsExtension());
        $renderer->addExtension(new HeadingReferenceExtension());

        $html = $renderer->render($parser->parse(
            "# Title\n\n::: code-group\n[[Title]] [a][d]\n\n```\nx\n```\n:::\n\n"
            . ":::: tabs\n::: tab\n### [[Title]]\n\n[[Title|x]] [a][d]\n:::\n::::\n\n[d]: /url",
        ));
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringNotContainsString('__djot_heading_ref_', $html);
        $this->assertStringContainsString("::: code-group\n[[Title]] [a](/url)", $djot);
        $this->assertStringContainsString("### [[Title]]\n\n[[Title|x]] [a](/url)", $djot);
    }

    public function testRoundTripKeepsPunctuationInTheReference(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertStringContainsString(
            '[[a "b"_*]]',
            (new HtmlToDjot(trustedRoundTrip: true))->convert($converter->convert("# a \"b\"_*\n\n[[a \"b\"_*]]")),
        );
    }

    public function testLabelComesFromTheCurrentChildren(): void
    {
        $profile = Profile::full()->setMaxNesting(1)->onDisallowed(Profile::ACTION_STRIP);
        foreach (['[[Missing|removed]]', '[[removed]]', "# T\n\n[[T|removed]]"] as $djot) {
            $converter = new DjotConverter(profile: $profile);
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new HeadingReferenceExtension());

            $this->assertStringNotContainsString('removed', $converter->convert($djot));
        }

        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new HeadingReferenceExtension());
        $document = $converter->parse("# T\n\n[[T|old]] [[No|old]]");
        foreach ($document->getChildren()[1]->getChildren() as $node) {
            if ($node instanceof Link) {
                $node->getChildren()[0]->setContent('new');
            }
        }
        $html = $converter->render($document);

        $this->assertStringContainsString('>new</a> [[No|new]]', $html);
        $this->assertStringNotContainsString('old', $html);
        $this->assertStringContainsString('[[T|new]]', (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    public function testReferenceInInlineFootnoteRoundTrip(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new InlineFootnotesExtension());
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert("# T\n\nx[see [[T]] y[^1] [[No's|\"q\"]]]{.fn}\n\n[^1]: note");

        $this->assertStringNotContainsString('__djot', $html);
        $this->assertStringContainsString('see <a href="#T" class="heading-ref"', $html);
        $this->assertStringNotContainsString('fnref2-2', $html);
        $this->assertStringContainsString('x[see [[T]] y[^1] \[\[No\\\'s|\"q\"\]\]]{.fn}', (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    public function testListenerCanPutTheHtmlIntoAnAttribute(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());
        $converter->on('render.strong', static fn (RenderEvent $event) => $event->setHtml(
            '<b data-html="' . htmlspecialchars($event->getChildrenHtml()) . '" title="' . strip_tags($event->getChildrenHtml()) . '">x</b>',
        ));

        $this->assertStringContainsString(
            '<b data-html="&lt;a href=&quot;#T&quot; class=&quot;heading-ref&quot;&gt;T&lt;/a&gt; [[No]]" title="T No">x</b>',
            $converter->convert("# T\n\n*[[T]] [[No]]*"),
        );
    }

    public function testHeadingTextIsNoUrlInTheRoundTrip(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new HeadingReferenceExtension());
        $djot = "# Data: Types\n\n[[Data: Types]] [[Data: Types|File: x]]";

        $this->assertStringContainsString(
            '[[Data: Types]] [[Data: Types|File: x]]',
            (new HtmlToDjot(trustedRoundTrip: true))->convert($converter->convert($djot)),
        );
    }

    public function testRendererOfAnotherTypeSeesNoState(): void
    {
        $parser = new DjotConverter();
        $parser->addExtension(new HeadingReferenceExtension());
        $document = $parser->parse("# T\n\n[[T]]");

        foreach ([new MarkdownRenderer(), new PlainTextRenderer(), new AnsiRenderer()] as $renderer) {
            $plain = (new DjotConverter(renderer: $renderer))->render($document);
            $converter = new DjotConverter(renderer: $renderer);
            $converter->addExtension(new HeadingReferenceExtension());

            $this->assertSame($plain, $converter->render($document));
            $this->assertStringNotContainsString('__djot', $plain);
        }
    }

    public function testFailedRenderLeavesTheDocumentUnchanged(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());
        $fail = true;
        $converter->on('render.strong', static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('stop');
            }
        });
        $document = $converter->parse("# T\n\n[[T]] *x*");
        $before = serialize($document);
        try {
            $converter->render($document);
            $this->fail('The listener did not throw');
        } catch (RuntimeException) {
        }

        $this->assertSame($before, serialize($document));
        $this->assertStringContainsString('<a href="#" class="heading-ref">T</a>', (new DjotConverter())->render($document));
        $fail = false;
        $this->assertStringContainsString('<a href="#T" class="heading-ref">T</a>', $converter->render($document));
        $this->assertSame($before, serialize($document));
    }

    #[DataProvider('escapingListenerProvider')]
    public function testHtmlInAttributesStaysEscaped(Closure $escape, string $raw): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());
        $converter->on('render.strong', static fn (RenderEvent $event) => $event->setHtml('[' . $escape($event->getChildrenHtml()) . ']'));

        foreach (["*[[T|Bob's]]*", "*[[No\"<'|Bob's <b> & \"q\"]]*"] as $strong) {
            $html = $converter->convert("{id=\"a'<\"}\n# T\n\n" . $strong);

            $this->assertSame(1, preg_match('/<p>\[(.*)\]<\/p>/', $html, $match));
            $this->assertStringNotContainsString('__djot', $html);
            $this->assertDoesNotMatchRegularExpression($raw, $match[1]);
        }
    }

    /**
     * @return array<string, array{\Closure(string): string, string}>
     */
    public static function escapingListenerProvider(): array
    {
        return [
            'both quotes' => [static fn (string $html): string => htmlspecialchars($html, ENT_QUOTES), '/[<"\']/'],
            'double quotes' => [static fn (string $html): string => htmlspecialchars($html, ENT_COMPAT), '/[<"]/'],
            'no quotes' => [static fn (string $html): string => htmlspecialchars($html, ENT_NOQUOTES), '/</'],
            'twice' => [static fn (string $html): string => htmlspecialchars(htmlspecialchars($html)), '/[<"\']/'],
        ];
    }

    public function testApostropheStaysInsideASingleQuotedAttribute(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new HeadingReferenceExtension());
        $converter->on('render.strong', static fn (RenderEvent $event) => $event->setHtml(
            "<b title='" . htmlspecialchars($event->getChildrenHtml()) . "'>x</b>",
        ));

        $this->assertStringContainsString(
            "<b title='&lt;a href=&quot;#T&quot; class=&quot;heading-ref&quot;&gt;Bob&#039;s&lt;/a&gt; [[It&apos;s]]'>x</b>",
            $converter->convert("# T\n\n*[[T|Bob's]] [[It's]]*"),
        );
    }

    public function testUnresolvedReferenceKeepsItsLineBreak(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertSame(
            "<p>[[Hello\nWorld]] [[Hello\nWorld|a\nb]]</p>\n",
            $converter->convert("[[Hello\nWorld]] [[Hello\nWorld|a\nb]]"),
        );
    }

    public function testRenderReleasesTheDocument(): void
    {
        foreach ([false, true] as $fail) {
            $converter = new DjotConverter();
            $converter->addExtension(new HeadingReferenceExtension());
            $converter->addExtension(new InlineFootnotesExtension());
            $parser = new DjotConverter();
            $parser->addExtension(new HeadingReferenceExtension());
            $document = $parser->parse("# T\n\n[[T]] x[^1] y[z]{.fn} *s*\n\n[^1]: note");
            $parser->parse('');
            if ($fail) {
                $converter->on('render.strong', static fn () => throw new RuntimeException('stop'));
            }
            try {
                $converter->render($document);
                $this->assertFalse($fail);
            } catch (RuntimeException) {
                $this->assertTrue($fail);
            }

            $reference = WeakReference::create($document);
            unset($document);
            gc_collect_cycles();
            $this->assertNull($reference->get());
        }
    }

    public function testRoundTripPageIsTheSameInEveryRender(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new InlineFootnotesExtension());
        $converter->addExtension(new CodeGroupExtension());
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new HeadingReferenceExtension());
        $converter->addExtension(new DefaultAttributesExtension(['strong' => ['class' => 'important']]));
        $document = $converter->parse(
            "x[see *this*]{.fn}\n\n::: code-group\n*b* [a][d]\n\n```\nx\n```\n:::\n\n"
            . ":::: tabs\n*c*\n\n::: tab\n### *L*\n\n*d* [a][d]\n:::\n::::\n\n[d]: /u",
        );

        $html = $converter->render($document);
        $this->assertStringContainsString("data-djot-src=\"::: code-group\n*b* [a](/u)\n", $html);
        $this->assertStringContainsString("\n\n*d* [a](/u)\n", $html);
        // The second source may hold what a listener left on the nodes.
        $page = static fn (string $html): string => (string)preg_replace('/ data-djot-src="[^"]*"/', '', $html);
        $this->assertSame($page($html), $page($converter->render($document)));
    }

    public function testInlineFootnotesShareTheAbbreviationBudget(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new InlineFootnotesExtension());
        $long = str_repeat('long ', 20000);

        $html = $converter->convert(str_repeat("a[b ABC]{.fn}\n\n", 200) . '*[ABC]: ' . $long);
        $plain = $converter->convert(str_repeat("a[b ABC]{.fn}\n\n", 5) . '*[ABC]: ' . $long);

        $this->assertStringContainsString('title=&quot;long', $plain);
        $this->assertLessThan(200, substr_count($html, 'title=&quot;long'));
    }

    public function testWrittenLabelIsKept(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new HeadingReferenceExtension());

        $this->assertSame("<p>[[Hello World|Hello  World]]</p>\n", $converter->convert('[[Hello World|Hello  World]]'));
        $html = $converter->convert("# Hello World\n\n[[Hello World|Hello  World]]");
        $this->assertStringContainsString('>Hello  World</a>', $html);
        $this->assertStringContainsString('[[Hello World|Hello  World]]', (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }
}
