<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Extension;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use Djot\Extension\CodeGroupExtension;
use Djot\Extension\TableOfContentsExtension;
use Djot\Profile;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\TestCase;

class CodeGroupExtensionTest extends TestCase
{
    public function testBasicCodeGroup(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
echo "Hello";
```

``` javascript
console.log("Hello");
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="code-group"', $html);
        $this->assertStringContainsString('class="code-group-radio"', $html);
        $this->assertStringContainsString('class="code-group-label"', $html);
        $this->assertStringContainsString('class="code-group-panel"', $html);
        $this->assertStringContainsString('>php</label>', $html);
        $this->assertStringContainsString('>javascript</label>', $html);
        $this->assertStringContainsString('language-php', $html);
        $this->assertStringContainsString('language-javascript', $html);
    }

    public function testLabeledFenceKeepsLeadingBlankContentLine(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());
        $input = "::: code-group\n``` php [Install]\n\ncomposer require x\n```\n:::\n";
        $html = $converter->convert($input);

        self::assertStringContainsString('>Install</label>', $html);
        self::assertStringContainsString("<code class=\"language-php\">\ncomposer require x\n</code>", $html);
    }

    public function testCustomLabels(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php [Installation]
composer require example/pkg
```

``` bash [NPM Alternative]
npm install example-pkg
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Installation</label>', $html);
        $this->assertStringContainsString('>NPM Alternative</label>', $html);
        $this->assertStringContainsString('language-php', $html);
        $this->assertStringContainsString('language-bash', $html);
    }

    public function testLabelsBesideLineNumbers(): void
    {
        $languages = [];
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension(
            highlighter: function (string $code, ?string $language) use (&$languages): string {
                $languages[] = $language;

                return $code;
            },
        ));
        $html = $converter->convert("::: code-group\n``` php # [a.php]\nx\n```\n\n``` js #=5 [b.js]\ny\n```\n\n``` css #\nz\n```\n:::\n");

        preg_match_all('/<label[^>]*>([^<]*)</', $html, $labels);
        $this->assertSame(['a.php', 'b.js', 'css'], $labels[1]);
        $this->assertSame(['php #', 'js #=5', 'css #'], $languages);
    }

    public function testFirstTabSelectedByDefault(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
first
```

``` javascript
second
```
:::
DJOT;

        $html = $converter->convert($djot);

        // First radio should be checked
        $this->assertMatchesRegularExpression(
            '/id="codegroup-1-tab-1"[^>]*checked/',
            $html,
        );

        // Second should not be checked
        $this->assertStringNotContainsString('id="codegroup-1-tab-2" checked', $html);
        $this->assertStringNotContainsString('id="codegroup-1-tab-2" class="code-group-radio" checked', $html);
    }

    public function testGeneratedIdsAvoidExplicitIds(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
{#codegroup-1}
Reserved.

::: code-group
``` php
echo "Hello";
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('name="codegroup-1-1"', $html);
        $this->assertStringContainsString('id="codegroup-1-1-tab-1"', $html);
        $this->assertStringContainsString('for="codegroup-1-1-tab-1"', $html);
    }

    public function testLabelOnlyNoLanguage(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` [Custom Label]
plain text
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Custom Label</label>', $html);
        // Should not have language class when no language specified
        $this->assertStringContainsString('<code>', $html);
        $this->assertStringNotContainsString('language-', $html);
    }

    public function testFallbackToCodeN(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
```
first block
```

```
second block
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>Code 1</label>', $html);
        $this->assertStringContainsString('>Code 2</label>', $html);
    }

    public function testNonCodeGroupDivUnchanged(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: custom
``` php
code here
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Should be a normal div, not a code-group
        $this->assertStringContainsString('<div class="custom">', $html);
        $this->assertStringNotContainsString('code-group', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    public function testEmptyCodeGroupIgnored(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
Just some text, no code blocks.
:::
DJOT;

        $html = $converter->convert($djot);

        // Should render as normal div since no code blocks found
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    public function testCustomClasses(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension(
            wrapperClass: 'vp-code-group',
            panelClass: 'vp-panel',
            labelClass: 'vp-tab',
            radioClass: 'vp-radio',
        ));

        $djot = <<<'DJOT'
::: code-group
``` php
code
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="vp-code-group"', $html);
        $this->assertStringContainsString('class="vp-panel"', $html);
        $this->assertStringContainsString('class="vp-tab"', $html);
        $this->assertStringContainsString('class="vp-radio"', $html);
    }

    public function testCustomIdPrefix(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension(
            idPrefix: 'myprefix',
        ));

        $djot = <<<'DJOT'
::: code-group
``` php
code
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('name="myprefix-1"', $html);
        $this->assertStringContainsString('id="myprefix-1-tab-1"', $html);
    }

    public function testCustomHighlighter(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension(
            highlighter: fn (string $code, ?string $lang) => '<div class="highlighted" data-lang="' . ($lang ?? 'none') . '">' . htmlspecialchars($code) . '</div>',
        ));

        $djot = <<<'DJOT'
::: code-group
``` php
$test = true;
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('<div class="highlighted" data-lang="php">', $html);
        $this->assertStringContainsString('$test = true;', $html);
    }

    public function testMultipleCodeGroups(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
first group
```
:::

::: code-group
``` javascript
second group
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Each group should have unique IDs
        $this->assertStringContainsString('name="codegroup-1"', $html);
        $this->assertStringContainsString('name="codegroup-2"', $html);
        $this->assertStringContainsString('id="codegroup-1-tab-1"', $html);
        $this->assertStringContainsString('id="codegroup-2-tab-1"', $html);
    }

    public function testIdsResetBetweenConversions(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
echo "Hello";
```

``` javascript
console.log("Hello");
```
:::
DJOT;

        $first = $converter->convert($djot);
        $second = $converter->convert($djot);

        $this->assertStringContainsString('id="codegroup-1-tab-1"', $first);
        $this->assertStringContainsString('id="codegroup-1-tab-1"', $second);
        $this->assertStringNotContainsString('id="codegroup-2-tab-1"', $second);
    }

    public function testPreservesIdAttribute(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
{#my-id}
::: code-group
``` php
code
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('class="code-group"', $html);
        $this->assertStringContainsString('id="my-id"', $html);
    }

    public function testPreservesDataAttributes(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
{data-example="test"}
::: code-group
``` php
code
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-example="test"', $html);
    }

    public function testCodeContentEscaped(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` html
<div class="test">&amp;</div>
```
:::
DJOT;

        $html = $converter->convert($djot);

        // HTML should be escaped
        $this->assertStringContainsString('&lt;div class="test"&gt;', $html);
        $this->assertStringContainsString('&amp;amp;', $html);
    }

    public function testDefaultRenderingMatchesCoreCodeBlockBehavior(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setCodeBlockTabWidth(2);
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
{#snippet selected}
``` php
	foo
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('<pre id="snippet"><code class="language-php">  foo' . "\n" . '</code></pre>', $html);
        $this->assertStringNotContainsString('selected=', $html);
    }

    public function testLanguageWithSpecialChars(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` c++
int main() {}
```

``` c#
class Main {}
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Labels should show the language
        $this->assertStringContainsString('>c++</label>', $html);
        $this->assertStringContainsString('>c#</label>', $html);
        $this->assertStringContainsString('language-c++', $html);
        $this->assertStringContainsString('language-c#', $html);
    }

    public function testLanguageWithSlashAndLabelParsesFully(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` text/html [HTML]
<div>test</div>
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('>HTML</label>', $html);
        $this->assertStringContainsString('language-text/html', $html);
    }

    public function testMixedContentIgnoresNonCodeBlocks(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
Some text here.

``` php
code one
```

More text.

``` javascript
code two
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Should only create tabs for code blocks
        $this->assertStringContainsString('>php</label>', $html);
        $this->assertStringContainsString('>javascript</label>', $html);
        // Should have exactly 2 tabs
        $this->assertEquals(2, substr_count($html, 'class="code-group-label"'));
    }

    public function testLabelWithSpecialChars(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php [Config & Setup]
$config = [];
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Special chars in label should be escaped
        $this->assertStringContainsString('>Config &amp; Setup</label>', $html);
    }

    public function testClassMergingWithAttributes(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        // When an attribute block specifies a class before a code-group div,
        // both the 'code-group' class and the custom class should be present
        $djot = <<<'DJOT'
{.custom-style #my-code}
::: code-group
``` php
test
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Should have both the code-group class and custom class
        $this->assertStringContainsString('class="code-group custom-style"', $html);
        $this->assertStringContainsString('id="my-code"', $html);
    }

    public function testClassMergingMultipleClasses(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
{.extra-class .another-class}
::: code-group
``` php
test
```
:::
DJOT;

        $html = $converter->convert($djot);

        // Should have all classes merged
        $this->assertStringContainsString('class="code-group extra-class another-class"', $html);
    }

    public function testRoundTripModeAddsDjotSrc(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
echo "Hello";
```

``` javascript
console.log("World");
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-djot-src="', $html);
        $this->assertStringContainsString('::: code-group', $html);
    }

    public function testNonRoundTripModeNoDjotSrc(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php
echo "Hello";
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringNotContainsString('data-djot-src=', $html);
    }

    public function testRoundTripWithCustomLabels(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group
``` php [Composer]
composer require djot/djot
```

``` bash [NPM]
npm install djot
```
:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString('data-djot-src="', $html);
        // Labels should be preserved in the reconstructed source
        $this->assertStringContainsString('[Composer]', $html);
        $this->assertStringContainsString('[NPM]', $html);
    }

    public function testRoundTripModePreservesOriginalDjotSrc(): void
    {
        $renderer = new HtmlRenderer();
        $renderer->setRoundTripMode(true);
        $converter = DjotConverter::create(renderer: $renderer);
        $converter->addExtension(new CodeGroupExtension());

        $djot = <<<'DJOT'
::: code-group

```php [From an array]
echo "Hello";
```

```bash [CLI]
bin/cake test
```

:::
DJOT;

        $html = $converter->convert($djot);

        $this->assertStringContainsString(
            "data-djot-src=\"::: code-group\n\n```php [From an array]\necho &quot;Hello&quot;;\n```\n\n```bash [CLI]\nbin/cake test\n```\n\n:::\"",
            $html,
        );
        $this->assertStringNotContainsString('data-djot-src="::: code-group' . "\n" . '``` php', $html);
    }

    public function testContentBesideTheCodeBlocksIsKept(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert("::: code-group\nIntro\n\n```php #\nx\n```\n\nBetween\n\n```js\ny\n```\n\n- After\n:::");

        $this->assertStringStartsWith("<div class=\"code-group\">\n<p>Intro</p>\n<input", $html);
        $this->assertStringEndsWith("</code></pre>\n</div>\n<p>Between</p>\n<ul>\n<li>\nAfter\n</li>\n</ul>\n</div>\n", $html);
    }

    public function testDivAboveTheCodeBlocksDoesNotCountAsPanel(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert(":::: code-group\n::: note\nIntro\n:::\n\n```php\nx\n```\n::::");

        $this->assertStringContainsString("<div class=\"code-group\">\n<section>\n<div class=\"note\">\n<p>Intro</p>\n</div>\n</section>\n<input", $html);
    }

    public function testRoundTripKeepsContentOfUnclosedGroup(): void
    {
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert("::: code-group\nIntro\n\n```php\nx\n```\n\nAfter");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertSame("::: code-group\nIntro\n\n``` php\nx\n```\n\nAfter\n:::\n", $djot);
    }

    public function testRoundTripFenceIsLongerThanTheOnesInside(): void
    {
        $toc = new TableOfContentsExtension();
        $converter = new DjotConverter();
        $converter->getHtmlRenderer()->setRoundTripMode(true);
        $converter->addExtension($toc);
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert(":::: code-group\n# Intro\n\n::: note\nn\n:::\n```php\na\n```");
        $this->assertCount(1, $toc->getToc());

        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);
        $this->assertStringStartsWith(":::: code-group\n", $djot);
        $this->assertStringEndsWith("\n::::\n", $djot);
        $this->assertStringContainsString('code-group-panel', $converter->convert($djot));
        $this->assertStringNotContainsString('</div>\n<pre>', $converter->convert($djot));
    }

    public function testRebuiltSourceKeepsHeadingIdsApart(): void
    {
        $converter = new DjotConverter(roundTripMode: true, profile: Profile::full()->denyInline(['strong']));
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert("::: code-group\n*b*\n\n## Hi\n\n## Hi\n\n{#own}\n## Hi\n\n```php\nx\n```\n:::");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);
        $again = $converter->convert($djot);

        $this->assertStringNotContainsString('{#Hi', $djot);
        foreach ([$html, $again] as $page) {
            $this->assertStringContainsString('<h2 id="Hi">', $page);
            $this->assertStringContainsString('<h2 id="Hi-1">', $page);
            $this->assertStringContainsString('<h2 id="own"', $page);
        }
    }

    public function testReferenceDefinedOutsideKeepsItsTarget(): void
    {
        $converter = new DjotConverter(roundTripMode: true);
        $converter->addExtension(new CodeGroupExtension());

        $html = $converter->convert("::: code-group\n[a][d]\n\n```php\nx\n```\n:::\n\n[d]: https://example.com");
        $djot = (new HtmlToDjot(trustedRoundTrip: true))->convert($html);

        $this->assertStringContainsString('<a href="https://example.com">a</a>', $converter->convert($djot));
    }
}
