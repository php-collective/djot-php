<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Extension;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Extension\AdmonitionExtension;
use Djot\Extension\AsciiHeadingIdsExtension;
use Djot\Extension\AutolinkExtension;
use Djot\Extension\CitationsExtension;
use Djot\Extension\CodeGroupExtension;
use Djot\Extension\DefaultAttributesExtension;
use Djot\Extension\ExternalLinksExtension;
use Djot\Extension\FigureGroupExtension;
use Djot\Extension\FrontmatterExtension;
use Djot\Extension\HeadingLevelShiftExtension;
use Djot\Extension\HeadingPermalinksExtension;
use Djot\Extension\HeadingReferenceExtension;
use Djot\Extension\InlineFootnotesExtension;
use Djot\Extension\LineBlockDivExtension;
use Djot\Extension\MentionsExtension;
use Djot\Extension\MermaidExtension;
use Djot\Extension\SemanticSpanExtension;
use Djot\Extension\SmartQuotesExtension;
use Djot\Extension\TableOfContentsExtension;
use Djot\Extension\TabsExtension;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Profile;
use Djot\Renderer\HtmlRenderer;
use Djot\SafeMode;
use Djot\Transform\TransformerInterface;
use Djot\Util\DivSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

class TabsExtensionTest extends TestCase
{
    public function testBasicCssModeTabs(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        // Note: Outer div uses 4 colons, inner divs use 3 colons for proper nesting
        $djot = <<<'DJOT'
:::: tabs
::: tab
### First Tab

Content one.
:::

::: tab
### Second Tab

Content two.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="tabs"', $html);
        $this->assertStringContainsString('type="radio"', $html);
        $this->assertStringContainsString('class="tabs-radio"', $html);
        $this->assertStringContainsString('class="tabs-label"', $html);
        $this->assertStringContainsString('>First Tab</label>', $html);
        $this->assertStringContainsString('>Second Tab</label>', $html);
        $this->assertStringContainsString('class="tabs-panel"', $html);
        $this->assertStringContainsString('Content one.', $html);
        $this->assertStringContainsString('Content two.', $html);
    }

    public function testFirstTabSelectedByDefault(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab 1

Content.
:::
::: tab
### Tab 2

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // First radio should be checked
        $this->assertMatchesRegularExpression('/id="tabset-1-tab-1"[^>]*checked/', $html);
        // Second should not be checked
        $this->assertStringNotContainsString('id="tabset-1-tab-2" class="tabs-radio" checked', $html);
    }

    public function testGeneratedCssIdsAvoidExplicitIds(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
{#tabset-1}
Reserved.

:::: tabs
::: tab
### First

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('name="tabset-1-1"', $html);
        $this->assertStringContainsString('id="tabset-1-1-tab-1"', $html);
        $this->assertStringContainsString('for="tabset-1-1-tab-1"', $html);
    }

    public function testExplicitSelectedTab(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab 1

Content.
:::

{selected}
::: tab
### Tab 2
Selected content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Second tab should be checked, first should not
        $this->assertStringNotContainsString('id="tabset-1-tab-1" class="tabs-radio" checked', $html);
        $this->assertMatchesRegularExpression('/id="tabset-1-tab-2"[^>]*checked/', $html);
    }

    public function testLabelFromAttribute(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
{label="Custom Label"}
::: tab
Content without heading.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Custom Label</label>', $html);
        $this->assertStringContainsString('Content without heading.', $html);
    }

    public function testLabelAttributeTakesPrecedence(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
{label="Attribute Label"}
::: tab
### Heading Label

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Attribute Label</label>', $html);
        // Heading should remain in content when label attribute is used
        $this->assertStringContainsString('Heading Label', $html);
    }

    public function testHeadingRemovedFromContent(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab Title

Content here.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Tab Title</label>', $html);
        // Heading should not appear twice (once in label, once in content)
        $this->assertEquals(1, substr_count($html, 'Tab Title'));
    }

    public function testTabsPreserveFootnotesOutsideTabContent(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
Text[^a]

[^a]: Outside footnote.

:::: tabs
::: tab
Inside tab.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('id="fnref1"', $html);
        $this->assertStringContainsString('<li id="fn1">', $html);
        $this->assertStringContainsString('Outside footnote.', $html);
    }

    public function testTabsDoNotResetHeadingTrackingForFollowingHeadings(): void
    {
        $converter = new DjotConverter();
        $toc = new TableOfContentsExtension();
        $converter->addExtension($toc);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
# Before

:::: tabs
::: tab
### Inner

Body
:::
::::

## After
DJOT;

        $html = $converter->convert($djot);
        $tocHtml = $toc->getTocHtml();

        $this->assertStringContainsString('id="Before"', $html);
        $this->assertStringContainsString('id="After"', $html);
        $this->assertStringContainsString('href="#Before"', $tocHtml);
        $this->assertStringContainsString('href="#After"', $tocHtml);
    }

    public function testAriaMode(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(mode: 'aria'));

        $djot = <<<'DJOT'
:::: tabs
::: tab
### First
Content 1.
:::
::: tab
### Second
Content 2.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('role="tablist"', $html);
        $this->assertStringContainsString('role="tab"', $html);
        $this->assertStringContainsString('role="tabpanel"', $html);
        $this->assertStringContainsString('aria-selected="true"', $html);
        $this->assertStringContainsString('aria-selected="false"', $html);
        $this->assertStringContainsString('aria-controls=', $html);
        $this->assertStringContainsString('aria-labelledby=', $html);
        $this->assertStringContainsString('<button', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    public function testGeneratedAriaIdsAvoidExplicitIdsAndKeepPairsAligned(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(mode: 'aria'));

        $djot = <<<'DJOT'
{#tabset-1}
Reserved.

:::: tabs
::: tab
### First

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString(
            'id="tabset-1-1-tab-1" aria-selected="true" aria-controls="tabset-1-1-panel-1"',
            $html,
        );
        $this->assertStringContainsString(
            'id="tabset-1-1-panel-1" aria-labelledby="tabset-1-1-tab-1"',
            $html,
        );
    }

    public function testAriaHiddenAttribute(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(mode: 'aria'));

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab 1

Content.
:::
::: tab
### Tab 2

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // First panel should not be hidden
        $this->assertMatchesRegularExpression('/id="tabset-1-panel-1"[^>]*>/', $html);
        $this->assertStringNotContainsString('id="tabset-1-panel-1" hidden', $html);
        // Second panel should be hidden
        $this->assertMatchesRegularExpression('/id="tabset-1-panel-2"[^>]*hidden/', $html);
    }

    public function testAriaTabindex(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(mode: 'aria'));

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab 1

Content.
:::
::: tab
### Tab 2

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Selected tab should not have tabindex="-1"
        $this->assertMatchesRegularExpression('/aria-selected="true"[^>]*>Tab 1/', $html);
        // Non-selected tabs should have tabindex="-1"
        $this->assertMatchesRegularExpression('/tabindex="-1"[^>]*>Tab 2/', $html);
    }

    public function testNonTabsDivUnchanged(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert("::: custom\nContent.\n:::");

        $this->assertStringContainsString('<div class="custom">', $html);
        $this->assertStringNotContainsString('tabs-radio', $html);
        $this->assertStringNotContainsString('tabs-label', $html);
    }

    public function testEmptyTabsWrapper(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert("::: tabs\nJust content, no tab divs.\n:::");

        // Should render as normal div when no tab children
        $this->assertStringContainsString('<div class="tabs">', $html);
        $this->assertStringNotContainsString('tabs-radio', $html);
    }

    public function testMultipleTabSets(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Set 1 Tab 1

Content.
:::
::::

:::: tabs
::: tab
### Set 2 Tab 1

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Should have different IDs for each set
        $this->assertStringContainsString('name="tabset-1"', $html);
        $this->assertStringContainsString('name="tabset-2"', $html);
    }

    public function testTabCountersResetBetweenConversions(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
Body
:::
::::
DJOT;

        $first = $converter->convert($djot);
        $second = $converter->convert($djot);

        $this->assertSame($first, $second);
        $this->assertStringContainsString('name="tabset-1"', $first);
        $this->assertStringContainsString('>Tab 1</label>', $first);
    }

    public function testCustomClasses(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(
            wrapperClass: 'my-tabs',
            tabClass: 'my-panel',
            labelClass: 'my-label',
            radioClass: 'my-radio',
        ));

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="my-tabs"', $html);
        $this->assertStringContainsString('class="my-panel"', $html);
        $this->assertStringContainsString('class="my-label"', $html);
        $this->assertStringContainsString('class="my-radio"', $html);
    }

    public function testCustomIdPrefix(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(idPrefix: 'mytabs'));

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('name="mytabs-1"', $html);
        $this->assertStringContainsString('id="mytabs-1-tab-1"', $html);
    }

    public function testNestedContent(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Code Example

Here is some code:

``` php
echo "Hello";
```

And a list:

- Item 1
- Item 2
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="tabs"', $html);
        $this->assertStringContainsString('echo "Hello"', $html);
        $this->assertStringContainsString('<li>', $html);
    }

    public function testAdditionalWrapperClasses(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
{.extra-class #my-tabs}
::: tabs
::: tab
### Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('id="my-tabs"', $html);
        // Note: due to parser behavior, extra-class may replace tabs class
        // This test documents current behavior
    }

    public function testCustomTabId(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
::: tabs
{#my-custom-tab}
::: tab
### Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('id="my-custom-tab"', $html);
    }

    public function testHtmlEscaping(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
::: tabs
{label="<script>alert('xss')</script>"}
::: tab
Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testSingleTab(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Only Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Single tab should still render as tabs (user's choice)
        $this->assertStringContainsString('class="tabs"', $html);
        $this->assertStringContainsString('type="radio"', $html);
    }

    public function testFallbackLabel(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
Content without heading or label.
:::
::: tab
Another tab without label.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Should generate fallback labels
        $this->assertStringContainsString('>Tab ', $html);
    }

    public function testMixedTabChildren(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
::::: tabs
Some intro text that's not a tab.

::: tab
### Tab 1

Content.
:::

A paragraph between tabs.

:::: tab
### Tab 2

Content.
::::
:::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Tab 1</label>', $html);
        $this->assertStringContainsString('>Tab 2</label>', $html);
        $this->assertStringContainsString('intro text', $html);
        $this->assertStringContainsString('A paragraph between tabs.', $html);
    }

    public function testClassMergingWithAttributes(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        // When an attribute block specifies a class before a tabs div,
        // both the 'tabs' class and the custom class should be present
        $djot = <<<'DJOT'
{.custom-style #my-tabs}
:::: tabs
::: tab
### Tab 1

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Should have both the tabs class and custom class
        $this->assertStringContainsString('class="tabs custom-style"', $html);
        $this->assertStringContainsString('id="my-tabs"', $html);
    }

    public function testClassMergingMultipleClasses(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
{.extra-class .another-class}
:::: tabs
::: tab
### Tab 1

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        // Should have all classes merged
        $this->assertStringContainsString('class="tabs extra-class another-class"', $html);
    }

    /**
     * Test that TabsExtension works correctly with TableOfContentsExtension.
     *
     * This is a regression test for https://github.com/php-collective/djot-php/issues/139
     * The bug was that TabsExtension called $converter->render() for nested content,
     * which triggered clear() on all extensions including TOC, wiping collected headings.
     */
    public function testCompatibilityWithTableOfContents(): void
    {
        $converter = new DjotConverter();
        $toc = new TableOfContentsExtension(minLevel: 2, maxLevel: 4, position: 'top');
        $converter->addExtension($toc);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
# Main Title

## Heading Before Tabs

Content before tabs.

## Tabs Section

:::: tabs
::: tab
### Tab One
Content one.
:::
::: tab
### Tab Two
Content two.
:::
::::

## Heading After Tabs

Content after tabs.
DJOT;

        $html = $converter->convert($djot);
        $tocData = $toc->getToc();

        // All H2 headings should be captured in TOC (minLevel=2)
        $this->assertCount(3, $tocData, 'TOC should capture all 3 H2 headings');

        $headingTexts = array_column($tocData, 'text');
        $this->assertContains('Heading Before Tabs', $headingTexts);
        $this->assertContains('Tabs Section', $headingTexts);
        $this->assertContains('Heading After Tabs', $headingTexts);

        // Verify TOC HTML is present and contains all headings
        $this->assertStringContainsString('Heading Before Tabs', $html);
        $this->assertStringContainsString('Tabs Section', $html);
        $this->assertStringContainsString('Heading After Tabs', $html);
    }

    /**
     * Test that headings inside tabs are also captured by TOC.
     */
    public function testTocCapturesHeadingsInsideTabs(): void
    {
        $converter = new DjotConverter();
        $toc = new TableOfContentsExtension(minLevel: 2, maxLevel: 4, position: 'top');
        $converter->addExtension($toc);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
## Before Tabs

:::: tabs
::: tab
### Tab Heading One
Content.
:::
::: tab
### Tab Heading Two
Content.
:::
::::

## After Tabs
DJOT;

        $converter->convert($djot);
        $tocData = $toc->getToc();

        $headingTexts = array_column($tocData, 'text');

        // Both H2 headings should be captured
        $this->assertContains('Before Tabs', $headingTexts);
        $this->assertContains('After Tabs', $headingTexts);

        // Note: Tab headings (H3) that become labels are intentionally not
        // included in the rendered content, so they won't be in TOC.
        // This is expected behavior - the heading is used as tab label instead.
    }

    /**
     * Test TOC with tabs when using label attributes (headings remain in content).
     */
    public function testTocWithTabsUsingLabelAttribute(): void
    {
        $converter = new DjotConverter();
        $toc = new TableOfContentsExtension(minLevel: 2, maxLevel: 4, position: 'top');
        $converter->addExtension($toc);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
## Main Section

:::: tabs
{label="Custom Label"}
::: tab
### Heading Inside Tab

This heading should be in both content and TOC since we're using label attribute.
:::
::::

## Another Section
DJOT;

        $converter->convert($djot);
        $tocData = $toc->getToc();

        $headingTexts = array_column($tocData, 'text');

        $this->assertContains('Main Section', $headingTexts);
        $this->assertContains('Another Section', $headingTexts);
        // When label attribute is used, the heading inside tab remains in content
        // and should be captured by TOC
        $this->assertContains('Heading Inside Tab', $headingTexts);
    }

    public function testRoundTripModeAddsDjotSrc(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### First Tab

Content one.
:::

::: tab
### Second Tab

Content two.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-djot-src="', $html);
        $this->assertStringContainsString(':::: tabs', $html);
    }

    public function testNonRoundTripModeNoDjotSrc(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### First Tab

Content.
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringNotContainsString('data-djot-src=', $html);
    }

    public function testRoundTripWithCodeBlock(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Code Example

``` php
echo "Hello";
```
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-djot-src="', $html);
        // The reconstructed djot should contain the code fence
        $this->assertStringContainsString('``` php', $html);
    }

    public function testRoundTripWithTable(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new TabsExtension());

        $djot = <<<'DJOT'
:::: tabs
::: tab
### Table Example

| Header 1 | Header 2 |
|----------|----------|
| Cell 1   | Cell 2   |
:::
::::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-djot-src="', $html);
        // The reconstructed djot should contain the table
        $this->assertStringContainsString('| Header 1 | Header 2 |', $html);
    }

    public function testContentBesideTheTabsIsKept(): void
    {
        $djot = ":::: tabs\nIntro\n\n::: tab\n### A\n\na\n:::\n\nBetween\n\n::: tab\n### B\n\nb\n:::\n\nAfter\n::::";

        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());
        $html = $converter->convert($djot);
        $this->assertStringStartsWith("<div class=\"tabs\">\n<p>Intro</p>\n<input", $html);
        $this->assertStringEndsWith("<p>b</p>\n</div>\n<p>Between</p>\n<p>After</p>\n</div>\n", $html);

        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension(mode: TabsExtension::MODE_ARIA));
        $html = $converter->convert($djot);
        $this->assertStringStartsWith("<div class=\"tabs\" role=\"tablist\">\n<p>Intro</p>\n<button", $html);
        $this->assertStringEndsWith("<p>b</p>\n</div>\n<p>Between</p>\n<p>After</p>\n</div>\n", $html);
    }

    public function testRoundTripKeepsContentBesideTheTabs(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\nIntro\n\n::: tab\n### A\n\na\n:::\n\nAfter\n::::");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertSame(":::: tabs\n\nIntro\n\n::: tab\n### A\n\na\n:::\nAfter\n::::\n", $djot);
    }

    public function testRoundTripKeepsLabelHeadingBelowText(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\ntext\n\n### Title\n:::\n::::");

        $this->assertStringContainsString('### Title', (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    public function testLabelKeepsCodeAndMath(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n### Use `npm` $`x` :a: ![i](u) \\*now\n\ntext\n:::\n::::");

        $this->assertStringContainsString('>Use npm x :a: i *now</label>', $html);
    }

    public function testRoundTripKeepsTableCaption(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n### A\n\n| a |\n|---|\n| b |\n^ Cap *c*\n:::\n::::");

        $this->assertStringContainsString("| b |\n^ Cap *c*\n", (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    public function testLeftoverCloserAddsNoEmptyDiv(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n### A\n::: b\nx\n:::\n:::\n::::");

        $this->assertStringContainsString("<div class=\"b\">\n<p>x</p>\n</div>", $html);
        $this->assertStringNotContainsString('<div>', $html);
    }

    public function testRoundTripCountsHeadingsOnce(): void
    {
        $toc = new TableOfContentsExtension();
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension($toc);
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new HeadingReferenceExtension());

        $html = $converter->convert(":::: tabs\n# Intro\n\n[[Intro]]\n\n::: tab\n### A\n\n## In\n\n[[In]]\n:::\n::::");

        $this->assertSame(['Intro', 'In'], array_column($toc->getToc(), 'text'));
        $this->assertStringContainsString('<a href="#Intro" class="heading-ref"', $html);
        $this->assertStringContainsString('<a href="#In" class="heading-ref"', $html);
    }

    public function testRoundTripKeepsMarkupOfTheLabel(): void
    {
        $label = '### Run `*literal*` {*b*} a\\*b\\* [l](u)';
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n$label\n\nx\n:::\n::::");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringContainsString('class="tabs-label">Run *literal* b a*b* l</label>', $html);
        $this->assertStringContainsString($label . "\n", $djot);
        $this->assertSame($html, $converter->convert($djot));
    }

    public function testRoundTripFencesAreLongerThanTheOnesInside(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert("::::: tabs\n:::: tab\n### A\n\n::: note\nn\n:::\n\ny\n::::\n\n:::: tab\n### B\n\nz\n::::\n:::::");
        $this->assertSame(2, substr_count($html, 'tabs-panel'));

        $this->assertSame($html, $converter->convert((new HtmlToDjot(trustedRoundTrip: true))->convert($html)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function roundTripLabelProvider(): array
    {
        $end = "\n\nx[^b] [y][d]\n:::\n::::\n\n[^a]: A\n\n[^b]: B\n\n[d]: https://example.com";
        // Without the last fence the source is rebuilt.
        $open = "\n\nx[^b]\n:::\n\n[^a]: A\n\n[^b]: B";

        return [
            'footnote' => ['### Label[^a]' . $end, 'Label'],
            'footnote, rebuilt' => ['### Label[^a]' . $open, 'Label'],
            'reference' => ['### [Docs][d]' . $end, 'Docs'],
            'math' => ['### Run $`x^2`' . $end, 'Run x^2'],
            'math, rebuilt' => ['### Run $`x^2`' . $open, 'Run x^2'],
            'kept markup, rebuilt' => ['### _a_ *b* `c*` [d](u)' . $open, 'a b c* d'],
            'plain text, rebuilt' => ['### {=h=} \\*x\\* :s: a:b -- "q"... \\-\\-' . $open, "h *x* :s: a:b \u{2013} \u{201C}q\u{201D}\u{2026} --"],
        ];
    }

    #[DataProvider('roundTripLabelProvider')]
    public function testRoundTripModeDoesNotChangeThePage(string $tab, string $label): void
    {
        $page = static function (string $djot, bool $roundTrip, string $mode): string {
            $converter = new DjotConverter(roundTripMode: $roundTrip);
            $converter->addExtension(new TabsExtension(mode: $mode));

            return $converter->convert($djot);
        };
        $visible = static fn (string $html): string => (string)preg_replace('/ data-djot-[a-z-]+="[^"]*"/', '', $html);

        foreach ([TabsExtension::MODE_CSS, TabsExtension::MODE_ARIA] as $mode) {
            $djot = ":::: tabs\n::: tab\n" . $tab;
            $plain = $page($djot, false, $mode);
            $html = $page($djot, true, $mode);
            $this->assertStringContainsString('>' . $label . '</', $plain);
            $this->assertSame($plain, $visible($html));
            $this->assertStringContainsString('href="#fnref1"', $html);

            $back = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);
            $this->assertSame($plain, $visible($page($back, true, $mode)));
        }
    }

    public function testRebuiltSourceKeepsTablesAndDefinitionLists(): void
    {
        $converter = new DjotConverter(roundTripMode: true);
        $converter->addExtension(new TabsExtension());

        $html = $converter->convert(":::: tabs\n::: tab\n### L\n\n: Term\n\n  Desc\n\n| [a][d] | b |\n|:--|--:|\n| c | d |\n^ cap [e][d]\n:::\n::::\n\n[d]: https://example.com");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringContainsString('<dt>Term</dt>', $html);
        $this->assertStringContainsString('| [a](https://example.com) |', $djot);
        $this->assertSame(
            preg_replace('/ data-djot-[a-z-]+="[^"]*"/', '', $html),
            preg_replace('/ data-djot-[a-z-]+="[^"]*"/', '', $converter->convert($djot)),
        );
    }

    public function testSafeModeKeepsRawHtmlOutOfTheSource(): void
    {
        $converter = new DjotConverter(roundTripMode: true, safeMode: true);
        $converter->addExtension(new TabsExtension());

        $this->assertStringNotContainsString('{=html}', $converter->convert(":::: tabs\n::: tab\n### L\n\n`<b>`{=html}\n:::\n::::"));
    }

    #[DataProvider('referenceSourceProvider')]
    public function testSourceNeedsNoDefinitionsFromOutside(string $body, string $outside, string $expected, ?string $codeGroup = null): void
    {
        foreach ([[":::: tabs\n::: tab\n### A\n\n", "\n:::\n::::", $expected], ["::: code-group\n", "\n\n```\nx\n```\n:::", $codeGroup ?? $expected]] as [$open, $close, $expected]) {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new TabsExtension());
            $converter->addExtension(new CodeGroupExtension());

            $html = $converter->convert($open . $body . $close . "\n\n" . $outside);
            $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

            $this->assertStringContainsString($expected, $djot);
            preg_match_all('/<a href="[^"]*"/', $html, $links);
            preg_match_all('/<a href="[^"]*"/', $converter->convert($djot), $again);
            $this->assertSame($links[0], $again[0]);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function referenceSourceProvider(): array
    {
        return [
            'definition inside' => ["[a][d]\n\n[d]: /url", '', '[a](/url)', "[a][d]\n\n[d]: /url"],
            'collapsed reference' => ["[abc][]\n\n[abc]: /url", '', '[abc](/url)', "[abc][]\n\n[abc]: /url"],
            'quoted definition' => ["> [a][d]\n>\n> [d]: /url", '', '> [a](/url)', "> [a][d]\n>\n> [d]: /url"],
            'definition outside' => ['[a][d]', '[d]: /url', '[a](/url)'],
            'definition in a code example' => ["[a][d]\n\n```\n[d]: /url\n```", '[d]: /url', '[a](/url)'],
            'later definition outside' => ["[a][d]\n\n[d]: /one", '[d]: /two', '[a](/two)'],
            'footnote inside' => ["x[^n]\n\n[^n]: [a][d]\n\n[d]: /url", '', "x[^n]\n", "x[^n]\n\n[^n]: [a][d]\n\n[d]: /url"],
            'footnote inside with a definition outside' => ["x[^n] [b][e]\n\n[e]: /e\n\n[^n]: [a][d]", '[d]: /url', "x[^n] [b](/e)\n"],
            'abbreviation outside' => ["ABC [a][d]\n\n[d]: /url", '*[ABC]: Alpha', 'ABC [a](/url)'],
            'reference to a heading' => ["[H][] [b][e]\n\n[e]: /e", '# H', '[H](#H) [b](/e)'],
        ];
    }

    public function testFilteredFootnoteStaysOutOfTheSource(): void
    {
        foreach (["[^a]: *removed*\n:::\n::::", "[^a]: *removed*\n:::\n::::\n\n[^a]: *x* kept"] as $end) {
            $converter = new DjotConverter(
                profile: Profile::full()->denyInline(['strong'])->onDisallowed(Profile::ACTION_STRIP),
            );
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new TabsExtension());

            $html = $converter->convert(":::: tabs\n::: tab\n### A\n\nx[^a]\n\n" . $end);

            $this->assertStringContainsString('data-djot-src=', $html);
            $this->assertStringNotContainsString('removed', $html);
        }
    }

    public function testUrlPolicyAppliesToRebuiltLabelsAndContent(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true)->setSafeMode((new SafeMode())->setAllowedSchemes(['https']));
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert(
            ":::: tabs\n::: tab\n### [Docs](http://example.org)\n\n[Docs](http://example.org)\n:::\n::::\n\n"
            . "::: code-group\n[Docs](http://example.org)\n\n```\nx\n```\n\n{onclick=\"x()\"}\n> q\n:::",
        );

        $this->assertStringContainsString("### [Docs]()\n\n[Docs]()", $html);
        $this->assertStringContainsString("::: code-group\n[Docs]()", $html);
        $this->assertStringNotContainsString('http://example.org', $html);
        $this->assertStringNotContainsString('onclick', $html);
    }

    public function testDangerousUrlStaysOutOfTheSource(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new CodeGroupExtension());

        $this->assertStringNotContainsString(
            'javascript:',
            $converter->convert("::: code-group\n[a](javascript:x)\n\n```\nx\n```\n:::"),
        );
    }

    public function testTransformedDocumentGetsANewSource(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new CodeGroupExtension());
        $document = $converter->transform(
            $converter->parse("::: code-group\nsecret\n\n```\nx\n```\n:::"),
            new class implements TransformerInterface {
                public function transform(Document $document): Document
                {
                    $group = $document->getChildren()[0];
                    $group->removeChild($group->getChildren()[0]);

                    return $document;
                }
            },
        );

        $this->assertStringNotContainsString('secret', $converter->render($document));
    }

    public function testAutolinkWithoutAllowedUrlKeepsItsText(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true)->setSafeMode((new SafeMode())->setAllowedSchemes(['https']));
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert("::: code-group\n<http://example.org> <https://example.org>\n\n```\nx\n```\n:::\n\n<http://example.org>");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringContainsString("::: code-group\n[http://example.org]() <https://example.org>", $djot);
        $this->assertStringEndsWith("\n[http://example.org]()\n", $djot);
    }

    public function testRebuiltSourceHoldsNothingOfOtherExtensions(): void
    {
        $content = "## Title\n\n*b* [k]{kbd} [e](https://example.org) [a][out] x[n _e_]{.fn} [[Head]] y[^1]\n\n"
            . "::: note\n### In\n\np *q*\n:::\n\n- i\n\n| h |\n|---|\n| c |\n^ cap";
        $djot = "# Head\n\n:::: code-group\n$content\n\n```php\nx\n```\n::::\n\n"
            . "::::: tabs\n$content\n\n:::: tab\n### L *l*\n\n$content\n::::\n:::::\n\n[out]: /u\n\n[^1]: note *n*";
        $groups = [new TabsExtension(), new CodeGroupExtension()];
        $others = [
            new DefaultAttributesExtension(array_fill_keys(
                ['strong', 'emphasis', 'heading', 'paragraph', 'link', 'table', 'list', 'list_item', 'span'],
                ['class' => 'added', 'data-added' => '1'],
            )),
            new AdmonitionExtension(),
            new AsciiHeadingIdsExtension(),
            new AutolinkExtension(),
            new CitationsExtension(),
            new ExternalLinksExtension(),
            new FigureGroupExtension(),
            new FrontmatterExtension(),
            new HeadingLevelShiftExtension(),
            new HeadingPermalinksExtension(),
            new InlineFootnotesExtension(),
            new LineBlockDivExtension(),
            new MentionsExtension(),
            new MermaidExtension(),
            new SemanticSpanExtension(),
            new SmartQuotesExtension('en'),
            new TableOfContentsExtension(position: 'top'),
        ];
        $sources = static function (string $html): array {
            preg_match_all('/<div class="(?:tabs|code-group)[^>]*data-djot-src="([^"]*)"/', $html, $matches);

            return $matches[1];
        };

        $results = [];
        foreach ([$groups, [...$groups, ...$others], [...$others, ...$groups]] as $extensions) {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new HeadingReferenceExtension());
            foreach ($extensions as $extension) {
                $converter->addExtension($extension);
            }
            $document = $converter->parse($djot);
            $html = $converter->render($document);
            $page = static fn (string $html): string => (string)preg_replace('/ data-djot-src="[^"]*"/', '', $html);
            $this->assertSame($page($html), $page($converter->render($document)));
            $results[] = $sources($html);
        }

        $this->assertCount(2, $results[0]);
        $this->assertStringContainsString("## Title\n\n*b* [k]{kbd} [e](https://example.org) [a](/u)", $results[0][0]);
        $this->assertSame($results[0], $results[1]);
        $this->assertSame($results[0], $results[2]);
    }

    public function testPermalinkStaysOutOfTheRebuiltSource(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new CodeGroupExtension());
        $converter->addExtension(new HeadingPermalinksExtension());

        $html = $converter->convert(
            "::: code-group\n## Title\n\n[a][out]\n\n```php\nx\n```\n:::\n\n"
            . ":::: tabs\n::: tab\n### L\n\n## Title\n\n## Title\n\n[a][out]\n:::\n::::\n\n[out]: /u",
        );
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringContainsString("::: code-group\n## Title\n\n[a](/u)", $djot);
        $this->assertStringContainsString("### L\n\n## Title\n\n## Title\n\n[a](/u)", $djot);
        foreach (['Title', 'Title-1', 'Title-2'] as $id) {
            $this->assertStringContainsString('<h2 id="' . $id . '"', $html);
            $this->assertStringContainsString('<a href="#' . $id . '" class="permalink"', $html);
        }
    }

    public function testHeadingIdAskedForByAnEarlierListenerIsKept(): void
    {
        foreach (["::: code-group\n## Title\n\n[a][out]\n\n```php\nx\n```\n:::", ":::: tabs\n::: tab\n### L\n\n## Title\n\n[a][out]\n:::\n::::"] as $group) {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->on('render.div', function (RenderEvent $event) use ($converter): void {
                $ask = function (Node $node) use (&$ask, $converter): void {
                    if ($node instanceof Heading) {
                        $converter->getHeadingIdTracker()->getIdForHeading($node);
                    }
                    array_map($ask, $node->getChildren());
                };
                $ask($event->getNode());
            });
            $converter->addExtension(new CodeGroupExtension());
            $converter->addExtension(new TabsExtension());

            $html = $converter->convert($group . "\n\n[Title][]\n\n[out]: /u");
            $this->assertStringContainsString('<h2 id="Title">', $html);
            $this->assertStringContainsString('<a href="#Title"', $html);
        }
    }

    public function testNestedGroupsAreCopiedOnce(): void
    {
        $words = '[a][out] ' . str_repeat('_word_ ', 3000);
        $codeGroups = $tabs = $end = $tabsEnd = '';
        for ($depth = 35; $depth > 0; $depth--) {
            $fence = str_repeat(':', 2 * $depth + 2);
            $codeGroups .= $fence . " code-group\n```php\nx\n```\n\n";
            $end = $fence . "\n" . $end;
            $tabs .= $fence . " tabs\n" . substr($fence, 1) . " tab\n### L\n\n";
            $tabsEnd = substr($fence, 1) . "\n" . $fence . "\n" . $tabsEnd;
        }
        $sources = [
            str_repeat("```php\nx\n```\n\n", 35) . $words . "\n\n[out]: /u",
            $codeGroups . $words . "\n\n" . $end . "\n[out]: /u",
            $tabs . $words . "\n\n" . $tabsEnd . "\n[out]: /u",
        ];

        $peaks = [];
        foreach ($sources as $source) {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new CodeGroupExtension());
            $converter->addExtension(new TabsExtension());
            $document = $converter->parse($source);
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $converter->render($document);
            $peaks[] = memory_get_peak_usage() - $before;
        }

        // One deep copy per level needs far more than this.
        $this->assertLessThan($peaks[0] + 20_000_000, $peaks[1]);
        $this->assertLessThan($peaks[0] + 20_000_000, $peaks[2]);
    }

    public function testNestedGroupsKeepTheirSource(): void
    {
        $inner = "::: code-group\n``` js\ny\n```\n\n[a](/u) *b* &lt;\n:::";
        $tabs = ":::: tabs\n::: tab\n### L\n\n- [b](/u)\n:::\n::::";
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new CodeGroupExtension());
        $converter->addExtension(new TabsExtension());
        $html = $converter->convert(
            "::::: code-group\n``` php\nx\n```\n\n" . str_replace(['](/u)', ':::'], ['][out]', '::::'], $inner)
            . "\n\n> " . str_replace(["\n", '](/u)'], ["\n> ", '][out]'], $tabs) . "\n:::::\n\n[out]: /u",
        );

        $this->assertSame(
            ":::: code-group\n``` php\nx\n```\n\n" . $inner . "\n\n> " . str_replace(["\n> \n", "\n"], ["\n>\n", "\n> "], $tabs) . "\n::::\n",
            preg_replace('/^> *$/m', '> ', (new HtmlToDjot(trustedRoundTrip: true))->convert($html)),
        );
    }

    #[DataProvider('enclosingFenceProvider')]
    public function testFenceIsLongerThanThoseOfNestedGroups(string $djot): void
    {
        $convert = static function (string $djot, bool $roundTrip): string {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode($roundTrip);
            $converter->addExtension(new CodeGroupExtension());
            $converter->addExtension(new TabsExtension());

            return $converter->convert($djot);
        };
        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($convert($djot, true));

        $this->assertSame($convert($djot, false), $convert($result, false));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function enclosingFenceProvider(): array
    {
        $group = "::: code-group\n```php\nx\n```\n:::";
        $panel = ":::: tab\n### One\n\n$group\n\nafter [a][out]\n::::";
        $code = "\n\n```js\ny\n```\n";
        $deep = "::::: code-group\n:::: note\n$group\n\nafter one [a][out]\n::::\n\nafter two$code:::::";

        return [
            'code group in tabs in a code group' => [":::::: code-group\n::::: tabs\n$panel\n:::::$code::::::\n\n[out]: /u"],
            'code group in tabs' => ["::::: tabs\n$panel\n:::::\n\n[out]: /u"],
            'three deep' => ["::::::: code-group\n:::::: note\n$deep\n\nafter three\n::::::\n\nafter four$code:::::::\n\n[out]: /u"],
            'three deep in tabs' => ["::::::: tabs\n:::::: tab\n### One\n\n$deep\n\nafter three\n::::::\n:::::::\n\n[out]: /u"],
        ];
    }

    public function testRendererOfARebuiltSourceIsFreedAtOnce(): void
    {
        $renderer = (new DivSource())->renderer(new HtmlRenderer());
        $reference = WeakReference::create($renderer);
        unset($renderer);

        $this->assertNull($reference->get());
    }

    public function testTabsWithoutPanelAreNotCopied(): void
    {
        $peaks = [];
        foreach (['note', 'tabs'] as $class) {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode(true);
            $converter->addExtension(new TabsExtension());
            $document = $converter->parse("::: $class\n[a][out] " . str_repeat('_word_ ', 10000) . "\n:::\n\n[out]: /u");
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $converter->render($document);
            $peaks[] = memory_get_peak_usage() - $before;
        }

        $this->assertLessThan($peaks[0] + 1_000_000, $peaks[1]);
    }

    public function testSourceFollowsEditedNodes(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $document = $converter->parse(":::: tabs\n::: tab\n### One\n\nbefore\n:::\n::::");
        $edit = function (Node $node) use (&$edit): void {
            if ($node instanceof Text && $node->getContent() === 'before') {
                $node->setContent('after');
            }
            array_map($edit, $node->getChildren());
        };
        $edit($document);
        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($converter->render($document));

        $this->assertStringContainsString("\nafter\n", $result);
        $this->assertStringNotContainsString('before', $result);
    }

    public function testDefinitionsInsideATabAreWrittenOnce(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $html = $converter->convert(":::: tabs\n::: tab\n### One\n\nABC x[^a]\n\n[^a]: note\n\n*[ABC]: Alpha\n:::\n::::");
        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertSame(1, substr_count($result, '[^a]:'));
        $this->assertSame(1, substr_count($result, '*[ABC]:'));
        $this->assertSame($html, $converter->convert($result));
    }

    public function testCodeGroupInsideATab(): void
    {
        $group = "::: code-group\n{% note %}\n\n```php [L]\nx\n```\n:::";
        foreach ([$group => false, '> ' . str_replace("\n", "\n> ", $group) => true] as $body => $original) {
            foreach ([false, true] as $safeMode) {
                $converter = new DjotConverter(safeMode: $safeMode);
                $converter->getHtmlRenderer()->setRoundTripMode(true);
                $converter->addExtension(new TabsExtension());
                $converter->addExtension(new CodeGroupExtension());
                $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($converter->convert("::::: tabs\n:::: tab\n### T\n\n$body\n::::\n:::::"));

                $this->assertSame($original && !$safeMode, str_contains($result, '{% note %}'));
                $this->assertMatchesRegularExpression('/``` ?php \[L\]/', $result);
            }
        }
    }

    public function testBlockedClassKeepsTheStructure(): void
    {
        $safeMode = new SafeMode();
        $safeMode->setBlockedAttributes(['class', 'data-x']);
        $converter = new DjotConverter(safeMode: $safeMode);
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new CodeGroupExtension());

        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($converter->convert(
            "{.own data-x=1}\n::::: tabs\n{.own}\n:::: tab\n### One\n\n{.own}\n::: code-group\n[s]{.own}\n\n```\nx\n```\n:::\n\nb\n::::\n:::::",
        ));

        $this->assertSame(
            "::::: tabs\n\n:::: tab\n### One\n\n::: code-group\ns\n\n```\nx\n```\n:::\n\nb\n::::\n:::::\n",
            $result,
        );
    }

    public function testAttributesOfAGroupAreNotReadAsMarkup(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new TabsExtension());
        $converter->addExtension(new CodeGroupExtension());
        $converter->addExtension(new MermaidExtension());
        $html = $converter->convert(
            "{_a=\"b_\"}\n:::: tabs\n{_a=\"b_\"}\n::: tab\n### One\n\nx\n:::\n::::\n\n{_a=\"b_\"}\n::: code-group\n[a][d]\n\n{_a=\"b_\"}\n```\nx\n```\n:::\n\n{_a=\"b_\"}\n``` mermaid\nx\n```\n\n[d]: /u",
        );
        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertSame(5, substr_count($result, '{_a=b_ }'));
        $page = static fn (string $html): string => (string)preg_replace('/ data-djot-[a-z-]+="[^"]*"/', '', $html);
        $this->assertSame($page($html), $page($converter->convert($result)));
    }

    #[DataProvider('attributeProvider')]
    public function testAttributesSurviveTheRoundTrip(string $djot): void
    {
        $convert = static function (string $djot, bool $isRoundTrip): string {
            $converter = new DjotConverter();
            $converter->getHtmlRenderer()->setRoundTripMode($isRoundTrip);

            return $converter->addExtension(new TabsExtension())->convert($djot);
        };
        $result = (new HtmlToDjot(trustedRoundTrip: true))->convert($convert($djot, true));

        $this->assertSame($convert($djot, false), $convert($result, false), $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function attributeProvider(): array
    {
        return [
            'dot in the label' => [":::: tabs\n{label=\"Node.js\"}\n::: tab\nx\n:::\n::::"],
            'dot in the id' => [":::: tabs\n{id=\"a.b\"}\n::: tab\n### A\n\nx\n:::\n::::"],
            'percent sign in the id' => [":::: tabs\n{id=\"node%20v1.2\" label=\"L\"}\n::: tab\nx\n:::\n::::"],
            'space in the id' => [":::: tabs\n{id=\"a .b\" label=\"L\"}\n::: tab\nx\n:::\n::::"],
            'letters in the id' => [":::: tabs\n{#é}\n::: tab\n### A\n\nx\n:::\n::::"],
            'dot in a class' => [":::: tabs\n{class=\"a.b c\"}\n::: tab\n### A\n\nx\n:::\n::::"],
            'code block' => [":::: tabs\n::: tab\n### A\n\n{_a=\"b_\"}\n```php\nx\n```\n:::\n::::"],
        ];
    }
}
