<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use Djot\Extension\AdmonitionExtension;
use Djot\Extension\HeadingReferenceExtension;
use Djot\Extension\MentionsExtension;
use Djot\Extension\SemanticSpanExtension;
use Djot\Test\HtmlDomTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text and attributes of HTML that nobody vouches for stay text in Djot.
 */
class HtmlToDjotUntrustedTest extends TestCase
{
    use HtmlDomTrait;

    /**
     * @return array<string, array{string}>
     */
    public static function places(): array
    {
        $note = '<section role="doc-endnotes"><hr><ol><li id="%s"%s><p>n</p></li></ol></section>';

        return [
            'text' => ['<p>@@</p>'],
            'line block' => ['<div class="line-block">a<br>@@</div>'],
            'unordered marker' => ['<ul data-marker="@@"><li>x</li></ul>'],
            'ordered marker' => ['<ol data-marker="@@"><li>x</li></ol>'],
            'marker of the next list' => ['<ul><li>x</li></ul><ul data-marker="@@"><li>x</li></ul>'],
            'code language' => ['<pre><code class="language-@@">&lt;u&gt;x&lt;/u&gt;</code></pre>'],
            'raw word as code language' => ['<pre><code class="language-=html">&lt;u&gt;x&lt;/u&gt;</code></pre>'],
            'raw word as code class' => ['<pre><code class="=html">&lt;u&gt;x&lt;/u&gt;</code></pre>'],
            'backtick in the code language' => ['<pre><code class="language-a`">@@</code></pre>'],
            'admonition type' => ['<div data-djot-admonition-type="@@"><p>x</p></div>'],
            'details type' => ['<details data-djot-admonition-type="@@"><summary>s</summary><p>x</p></details>'],
            'admonition title' => ['<div data-djot-admonition-type="note" data-djot-admonition-title="@@"><p>x</p></div>'],
            'heading reference' => ['<a href="#a" data-djot-heading-ref="@@">x</a>'],
            'heading reference text' => ['<a href="#a" data-djot-heading-ref="a" data-djot-heading-ref-display="@@">x</a>'],
            'footnote label' => ['<a href="#fn1" data-djot-footnote-label="@@">1</a>'],
            'footnote link' => ['<a href="#fn@@" role="doc-noteref">1</a>'],
            'footnote definition label' => [sprintf($note, 'fn1', ' data-djot-footnote-label="@@"')],
            'footnote definition id' => [sprintf($note, 'fn@@', '')],
            'inline footnote class' => ['<a role="doc-noteref" data-djot-inline-footnote-html="x" data-djot-inline-footnote-class="@@">1</a>'],
            'autolink' => ['<a href="@@" data-djot-autolink="1">x</a>'],
            'autolink with a scheme' => ['<a href="http://x/@@" data-djot-autolink="1">x</a>'],
            'email autolink' => ['<a href="mailto:@@" data-djot-autolink="1">x</a>'],
            'reference label' => ['<a href="u" data-djot-ref="@@">x</a>'],
            'reference URL' => ['<a href="@@" data-djot-ref="r">x</a>'],
            'reference URL with a blank label' => ['<a href="@@" data-djot-ref=" ">x</a>'],
            'reference URL with a footnote label' => ['<a href="@@" data-djot-ref="^r">x</a>'],
            'image reference label' => ['<img src="u" alt="x" data-djot-ref="@@">'],
            'image reference URL' => ['<img src="@@" alt="x" data-djot-ref="r">'],
            'tag link' => ['<a href="u" data-tag="@@">#@@</a>'],
            'tag span' => ['<span data-tag="@@">#@@</span>'],
            'mention' => ['<a href="u" data-username="@@">@@@</a>'],
            'abbreviations' => ['<template data-djot-abbreviations>@@</template><p>K</p>'],
            'abbreviation' => ['<template data-djot-abbreviations>*[K]: @@</template><p>K</p>'],
            'escaped character' => ['<span data-djot-escaped>@@</span>'],
            'raw span' => ['<span data-djot-raw="html">@@</span>'],
            'source' => ['<div data-djot-src="@@">x</div>'],
            'math' => ['<math>@@</math>'],
            'math before code' => ['<math>a``b`</math><code>`` ` @@</code>'],
            'math text attribute' => ['<math alttext="@@"></math>'],
        ];
    }

    #[DataProvider('places')]
    public function testNoRawHtmlOrAttributesComeFromText(string $template): void
    {
        $span = '`<u>x</u>`{=html}';
        $values = [
            $span,
            '[x]{onclick=a}',
            "\n\n``` =html\n<u>x</u>\n```\n\n",
            "a\n``` =html\n<u>x</u>\n```",
            "a\r\r``` =html\r<u>x</u>\r```\r",
            "x\n```\n\n``` =html\n<u>x</u>\n```\n",
            '` ' . $span,
            '```` ' . $span,
            '](x)' . $span . '[',
            '}' . $span . '{',
            '"}' . $span . '{x="',
            '>' . $span . '<',
            '\\' . $span,
            "\n:::\n\n" . $span,
        ];
        $converters = [new DjotConverter(), new DjotConverter()];
        $converters[1]->addExtension(new AdmonitionExtension())
            ->addExtension(new HeadingReferenceExtension())
            ->addExtension(new MentionsExtension())
            ->addExtension(new SemanticSpanExtension());

        foreach ($values as $value) {
            $djot = (new HtmlToDjot())->convert(str_replace('@@', htmlspecialchars($value, ENT_QUOTES), $template));
            foreach ($converters as $converter) {
                $html = $converter->convert($djot);
                $this->assertSame([], $this->elements($html, 'u'), $djot . "\n" . $html);
                $this->assertSame([], $this->activeAttributes($html), $djot . "\n" . $html);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function roundTrips(): array
    {
        return [
            'line block' => ['<div class="line-block">a_b <b>c</b><br>d</div>', "| a\\_b *c*\n| d\n"],
            'markers' => ['<ul data-marker="+"><li>x</li></ul><ol data-marker=")"><li>x</li></ol>', "+ x\n\n1) x\n"],
            'admonition' => ['<div class="admonition note" data-djot-admonition-type="note"><p>x</p></div>', "::: note\nx\n:::\n"],
            'admonition in another language' => ['<div data-djot-admonition-type="größe"><p>x</p></div>', "::: größe\nx\n:::\n"],
            'heading reference' => ['<a href="#a-b" data-djot-heading-ref="A b">A b</a>', "[[A b]]\n"],
            'references' => ['<a href="u" data-djot-ref="My ref">x</a>', "[x][My ref]\n\n[My ref]: u\n"],
            'autolinks' => ['<a href="https://a.b/?c=d" data-djot-autolink="1">x</a> <a href="mailto:a@b.co" data-djot-autolink="1">x</a>', "<https://a.b/?c=d> <a@b.co>\n"],
            'tag' => ['<a href="u" data-tag="a-b">#a-b</a>', "#a-b\n"],
            'escaped character' => ['<span data-djot-escaped>*</span>', "\\*\n"],
            'abbreviation' => ['<template data-djot-abbreviations>*[K]: Kilo</template><p>K</p>', "*[K]: Kilo\n\nK\n"],
            'footnote label that cannot be written' => [
                '<p>a<a data-djot-footnote-label="n`]">1</a></p><section role="doc-endnotes"><ol><li data-djot-footnote-label="n`]"><p>b</p></li></ol></section>',
                "a[^n-]\n\n[^n-]: b\n",
            ],
            'math' => ["<math>a\n\\frac b</math>", "$`a\n\\frac b`\n"],
        ];
    }

    #[DataProvider('roundTrips')]
    public function testValidValuesAreKept(string $html, string $djot): void
    {
        $this->assertSame($djot, (new HtmlToDjot())->convert($html));
    }

    public function testFootnotesWithSimilarLabelsStayApart(): void
    {
        $converter = new HtmlToDjot();
        $html = (new DjotConverter(roundTripMode: true))->convert("x[^a<b] y[^a-b] z[^a>b] w[^a-b-2] v[^a<b]\n\n[^a<b]: one\n\n[^a-b]: two\n\n[^a>b]: three\n\n[^a-b-2]: four\n");
        $djot = $converter->convert($html);

        $this->assertStringContainsString('x[^a-b-3] y[^a-b] z[^a-b-4] w[^a-b-2] v[^a-b-3]', $djot);
        foreach (['a-b-3' => 'one', 'a-b' => 'two', 'a-b-4' => 'three', 'a-b-2' => 'four'] as $label => $note) {
            $this->assertStringContainsString("[^$label]: $note\n", $djot);
        }
        $this->assertSame($djot, $converter->convert($html));
    }

    public function testRuleKeepsOnlyARealMarker(): void
    {
        $converter = new HtmlToDjot();

        $this->assertSame("***\n", $converter->convert('<hr data-char="*">'));
        $this->assertSame("---\n", $converter->convert('<hr data-char="`&lt;b>`{=html}">'));
    }

    public function testSuffixSkipsALabelThatIsNormalized(): void
    {
        $html = '';
        foreach (['a&lt;b' => 'one', 'a&gt;b' => 'two', ' a-b-2 ' => 'three'] as $label => $note) {
            $html .= "<p>$note<a data-djot-footnote-label=\"$label\" href=\"#fn1\">1</a></p>";
        }

        $this->assertSame("one[^a-b]\n\ntwo[^a-b-3]\n\nthree[^ a-b-2 ]\n", (new HtmlToDjot())->convert($html));
    }

    public function testTrustedInputKeepsItsSource(): void
    {
        $converter = new HtmlToDjot(trustedRoundTrip: true);

        $this->assertSame("`<b></b>`{=html}\n", $converter->convert('<span data-djot-raw="html"><b></b></span>'));
        $this->assertSame("[[A `b`]]\n", $converter->convert('<a href="#a" data-djot-heading-ref="A `b`" data-djot-heading-ref-display="A `b`">x</a>'));
    }
}
