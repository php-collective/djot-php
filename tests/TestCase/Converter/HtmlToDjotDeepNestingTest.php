<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlToDjotDeepNestingTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function deepDocuments(): array
    {
        return [
            'divs past the libxml limit' => [
                '<p>before</p>' . str_repeat('<div>', 300) . '<p>deep</p>' . str_repeat('</div>', 300) . '<p>after</p>',
            ],
            'divs far past the libxml limit' => [
                '<p>before</p>' . str_repeat('<div>', 5000) . '<p>deep</p>' . str_repeat('</div>', 5000) . '<p>after</p>',
            ],
            'inline emphasis past the libxml limit' => [
                '<p>before</p><p>x ' . str_repeat('<em>', 300) . 'deep' . str_repeat('</em>', 300) . ' y</p><p>after</p>',
            ],
            'unclosed nesting past the libxml limit' => [
                '<p>before</p>' . str_repeat('<blockquote>', 400) . '<p>deep</p><p>after</p>',
            ],
        ];
    }

    #[DataProvider('deepDocuments')]
    public function testContentAfterDeepNestingIsKept(string $html): void
    {
        $djot = (new HtmlToDjot())->convert($html);

        $this->assertStringContainsString('before', $djot);
        $this->assertMatchesRegularExpression('/(?<![a-z])deep(?![a-z])/', $djot);
        $this->assertMatchesRegularExpression('/(?<![a-z])after(?![a-z])/', $djot);
    }

    public function testShallowElementsKeepTheirMarkupNextToDeepNesting(): void
    {
        $html = '<p><strong>before</strong></p>' . str_repeat('<div>', 300) . 'deep' . str_repeat('</div>', 300) . '<p><em>after</em></p>';

        $djot = (new HtmlToDjot())->convert($html);

        $this->assertStringStartsWith("*before*\n\n", $djot);
        $this->assertStringEndsWith("_after_\n", $djot);
    }

    public function testEveryTopLevelElementIsConverted(): void
    {
        $this->assertSame("a\n\nb\n\nc\n", (new HtmlToDjot())->convert('<p>a</p><div>b</div><p>c</p>'));
    }

    public function testPlainDivKeepsItsBlockBoundary(): void
    {
        $this->assertSame("a\n\nb\n", (new HtmlToDjot())->convert('<section><div>a</div><p>b</p></section>'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function textareas(): array
    {
        return [
            'script' => ['<p>a <textarea><script>keep &amp; me</script></textarea> b</p>', "a \\<script>keep & me\\</script> b\n"],
            'bold' => ['<p><textarea>a <b>x</b></textarea></p>', "a \\<b>x\\</b>\n"],
            'attribute with an angle bracket' => ['<p><textarea title="a>b"><i>x</i></textarea></p>', "\\<i>x\\</i>\n"],
            'attribute with a less-than sign' => ['<p><textarea title="a < b"><i>x</i></textarea></p>', "\\<i>x\\</i>\n"],
            'attribute that ends with a slash' => ['<p><textarea title=/a/><i>x</i></textarea></p>', "\\<i>x\\</i>\n"],
            'opening tag as text' => ['<p><textarea><script>a</script><textarea>b</textarea></p>', "\\<script>a\\</script>\\<textarea>b\n"],
            'custom element' => ['<p><textarea-widget><b>x</b></textarea-widget></p>', "*x*\n"],
            'inside an attribute' => ['<p><a href="/u" title="<textarea>">a</a> <b>x</b> <a href="/v" title="</textarea>">b</a></p>', "[a](/u){title=\"<textarea>\"} *x* [b](/v){title=\"</textarea>\"}\n"],
            'after an empty title with an attribute' => ['<p><svg><title a/></svg></p><p><textarea><script>x</script></textarea></p>', "\\<script>x\\</script>\n"],
            'without an end tag' => ['<p>a</p><textarea>b', "a\n\nb\n"],
            'without an end tag, deep' => [str_repeat('<section>', 300) . '<textarea>b', "b\n"],
            'after an empty SVG title' => ['<p><svg><title/></svg></p><p><textarea><script>x</script></textarea></p>', "\\<script>x\\</script>\n"],
            'inside a comment' => ['<p>a<!-- <textarea> --><b>x</b></p><p><textarea>y</textarea></p>', "a*x*\n\ny\n"],
            'inside a script' => ['<script>"<textarea>"</script><p><b>x</b></p><p><textarea>y</textarea></p>', "*x*\n\ny\n"],
        ];
    }

    #[DataProvider('textareas')]
    public function testMarkupInATextareaIsText(string $html, string $djot): void
    {
        $this->assertSame($djot, (new HtmlToDjot())->convert($html));
    }

    public function testTextareaTagInAnIframeOpensNothing(): void
    {
        $html = '<iframe src="/x"><textarea></iframe><p><b>x</b></p><p><textarea>y</textarea></p>';

        $this->assertStringEndsWith("*x*\n\ny\n", (new HtmlToDjot())->convert($html));
    }

    public function testFlattenedRawTextStaysText(): void
    {
        $inner = '<p><textarea><script>keep &amp; me</script></textarea></p>';
        $converter = new HtmlToDjot();

        $shallow = $converter->convert($inner);
        $deep = $converter->convert(str_repeat('<div>', 300) . $inner . str_repeat('</div>', 300));

        $this->assertSame($shallow, $deep);
        $this->assertStringContainsString('keep & me', $deep);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ignoredElements(): array
    {
        return [
            'noscript' => ['<p>a</p><noscript><p>secret</p></noscript><p>b</p>'],
            'unclosed script' => ['<p>a</p><p>b</p><script>secret()'],
            'unclosed style' => ['<p>a</p><p>b</p><style>secret{}'],
        ];
    }

    #[DataProvider('ignoredElements')]
    public function testIgnoredElementsStayIgnoredWhenFlattened(string $html): void
    {
        $deep = (new HtmlToDjot())->convert(str_repeat('<div>', 300) . $html . str_repeat('</div>', 300));

        $this->assertStringNotContainsString('secret', $deep);
        $this->assertMatchesRegularExpression('/(?<![a-z])a(?![a-z]).*(?<![a-z])b(?![a-z])/s', $deep);
    }
}
