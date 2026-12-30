<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Extension;

use Djot\DjotConverter;
use Djot\Extension\AdmonitionExtension;
use Djot\Extension\CitationsExtension;
use Djot\Extension\CodeGroupExtension;
use Djot\Extension\ExtensionInterface;
use Djot\Extension\ExternalLinksExtension;
use Djot\Extension\FigureGroupExtension;
use Djot\Extension\HeadingPermalinksExtension;
use Djot\Extension\HeadingReferenceExtension;
use Djot\Extension\InlineFootnotesExtension;
use Djot\Extension\LineBlockDivExtension;
use Djot\Extension\MentionsExtension;
use Djot\Extension\MermaidExtension;
use Djot\Extension\SemanticSpanExtension;
use Djot\Extension\TableOfContentsExtension;
use Djot\Extension\TabsExtension;
use Djot\Extension\WikilinksExtension;
use Djot\SafeMode;
use Djot\Test\HtmlDomTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Attributes an extension writes pass the same filter as the attributes of the core renderer.
 */
class ExtensionAttributeFilterTest extends TestCase
{
    use HtmlDomTrait;

    /**
     * @var string
     */
    private const ATTRIBUTES = '{onclick="a()" ONMOUSEOVER="a()" srcdoc="x" FormAction="/x" href="java	script:a()" SRC="data:text/html,x" style="background:url(/x)" data-keep="1" .keep}';

    /**
     * @return array<string, array{\Djot\Extension\ExtensionInterface, string}>
     */
    public static function documents(): array
    {
        $block = self::ATTRIBUTES . "\n";
        $tabs = $block . ":::: tabs\n\n" . $block . "::: tab\n### One\nx\n:::\n::::";

        return [
            'admonition' => [new AdmonitionExtension(), $block . "::: note\nx\n:::"],
            'collapsible admonition' => [new AdmonitionExtension(), "{collapsible=open}\n" . $block . "::: note\nx\n:::"],
            'code group' => [new CodeGroupExtension(), $block . "::: code-group\n" . $block . "``` php\nx\n```\n:::"],
            'mermaid' => [new MermaidExtension(), $block . "``` mermaid\na\n```"],
            'mermaid figure' => [new MermaidExtension(wrapInFigure: true), $block . "``` mermaid\na\n```"],
            'tabs' => [new TabsExtension(), $tabs],
            'aria tabs' => [new TabsExtension(mode: TabsExtension::MODE_ARIA), $tabs],
            'semantic span' => [new SemanticSpanExtension(), '[x]{kbd}' . self::ATTRIBUTES],
            'semantic span with title' => [new SemanticSpanExtension(), '[x]{abbr="y" dfn="z"}' . self::ATTRIBUTES],
            'figure group' => [new FigureGroupExtension(), $block . "::: figure\n![a](b)\n^ c\n:::"],
            'line block' => [new LineBlockDivExtension(), $block . "::: |\nx\n:::"],
            'inline footnote' => [new InlineFootnotesExtension(), 'x[y [z]' . self::ATTRIBUTES . ']{.fn}' . self::ATTRIBUTES . ' [k]' . self::ATTRIBUTES],
            'permalinks' => [new HeadingPermalinksExtension(), $block . '# x'],
            'table of contents' => [new TableOfContentsExtension(position: 'top'), $block . '# x'],
            'heading reference' => [new HeadingReferenceExtension(), $block . "# x\n\n[[x]]" . self::ATTRIBUTES],
            'external link' => [new ExternalLinksExtension(), '[x](https://example.org)' . self::ATTRIBUTES],
            'wikilink' => [new WikilinksExtension(), '[[x]] [y]' . self::ATTRIBUTES],
            'mention' => [new MentionsExtension(), '@x' . self::ATTRIBUTES . ' [y]' . self::ATTRIBUTES],
            'citation' => [new CitationsExtension(), '[@x]' . self::ATTRIBUTES . ' [y]' . self::ATTRIBUTES],
        ];
    }

    #[DataProvider('documents')]
    public function testAttributesAreFiltered(ExtensionInterface $extension, string $djot): void
    {
        foreach ([null, SafeMode::defaults(), SafeMode::strict()] as $safeMode) {
            foreach ([false, true] as $roundTrip) {
                $converter = new DjotConverter(safeMode: $safeMode, roundTripMode: $roundTrip);
                $converter->addExtension($extension);
                $html = $converter->convert($djot);

                $this->assertSame([], $this->activeAttributes($html), $html);
                $kept = array_filter($this->elements($html), static fn ($element): bool => $element->getAttribute('data-keep') === '1');
                $this->assertNotSame([], $kept, $html);
            }
        }
    }

    #[DataProvider('documents')]
    public function testStrictModeDropsStyleInAnySpelling(ExtensionInterface $extension, string $djot): void
    {
        $converter = new DjotConverter(safeMode: SafeMode::strict());
        $converter->addExtension($extension);
        $html = $converter->convert(str_replace('style="background:url(/x)"', 'STYLE="color:red"', $djot));

        foreach ($this->elements($html) as $element) {
            $this->assertFalse($element->hasAttribute('style'), $html);
        }
    }

    #[DataProvider('documents')]
    public function testCustomBlockedAttributesApply(ExtensionInterface $extension, string $djot): void
    {
        $safeMode = SafeMode::defaults()->setBlockedAttributes(['Data-Keep', 'class', 'title', 'id']);
        $converter = new DjotConverter(safeMode: $safeMode);
        $converter->addExtension($extension);
        $html = $converter->convert($djot);

        foreach ($this->elements($html) as $element) {
            $this->assertFalse($element->hasAttribute('data-keep'), $html);
            $this->assertStringNotContainsString('keep', $element->getAttribute('class'), $html);
        }
    }

    public function testBlockedTitleAndIdAreNotWrittenByExtensions(): void
    {
        $safeMode = SafeMode::defaults()->setBlockedAttributes(['title', 'ID']);
        $converter = new DjotConverter(safeMode: $safeMode);
        $converter->addExtension(new SemanticSpanExtension())->addExtension(new TabsExtension());

        $this->assertSame("<p><dfn>x</dfn></p>\n", $converter->convert('[x]{abbr=a dfn=b}'));
        $this->assertStringNotContainsString('id="own"', $converter->convert(":::: tabs\n\n{#own}\n::: tab\n### One\nx\n:::\n::::"));
    }

    public function testCustomSchemesApplyToUrlAttributes(): void
    {
        $safeMode = SafeMode::defaults()->setAllowedSchemes(['https']);
        $converter = new DjotConverter(safeMode: $safeMode);
        $converter->addExtension(new AdmonitionExtension());

        $html = $converter->convert("{cite=\"ftp://a\" note=\"a: b\"}\n::: note\n![x](y){srcset=\"https://a 1x, ftp://b 2x\"} ![x](y){srcset=\"https://a 1x, /b 2x\"}\n:::");

        $this->assertStringContainsString('role="note" cite="" note="a: b">', $html);
        $this->assertStringContainsString('srcset=""', $html);
        $this->assertStringContainsString('srcset="https://a 1x, /b 2x"', $html);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function urlLists(): array
    {
        return [
            'comma and colon in a URL' => ['srcset', 'https://res.cloudinary.com/demo/image/upload/c_fill,ar_16:9/photo.jpg 2x', true],
            'two candidates' => ['srcset', 'https://a/x,y:z 1x, https://b 2x', true],
            'comma after a URL' => ['srcset', 'https://a, ftp://b', false],
            'commas in front' => ['srcset', ' ,, ftp://b', false],
            'no space after the descriptor' => ['srcset', 'https://a 1x,ftp://b', false],
            'tab and newline' => ['srcset', "https://a\t1x,\nftp://b", false],
            'parentheses' => ['srcset', 'https://a (,) 1x, ftp://b', false],
            'comma in parentheses' => ['srcset', 'https://a (x, ftp://b', true],
            'vertical tab' => ['srcset', "https://a 1x, \x0bftp://b", false],
            'ping with a comma' => ['ping', 'https://a/x,y:z https://b', true],
            'second ping' => ['ping', "https://a\tftp://b", false],
        ];
    }

    #[DataProvider('urlLists')]
    public function testEachUrlOfAListIsChecked(string $name, string $value, bool $isKept): void
    {
        $converter = new DjotConverter(safeMode: SafeMode::defaults()->setAllowedSchemes(['https']));
        $html = $converter->convert('![x](y){' . $name . '="' . $value . '"}');

        $this->assertSame(!$isKept, str_contains($html, $name . '=""'), $html);
    }

    public function testAdmonitionReadsTitleInAnySpelling(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new AdmonitionExtension());

        $this->assertStringContainsString('<summary>Own</summary>', $converter->convert("{TITLE=Own Collapsible}\n::: note\nx\n:::"));
    }

    public function testHarmlessAttributesKeepTheirPlace(): void
    {
        $converter = new DjotConverter(safeMode: true);
        $converter->addExtension(new AdmonitionExtension());

        $this->assertSame(
            "<div class=\"admonition note big\" role=\"note\" id=\"a\" style=\"color:red\" data-x=\"1\">\n<p class=\"admonition-title\">Note</p>\n<p>x</p>\n</div>\n",
            $converter->convert("{#a .big style=\"color:red\" data-x=1}\n::: note\nx\n:::"),
        );
    }
}
