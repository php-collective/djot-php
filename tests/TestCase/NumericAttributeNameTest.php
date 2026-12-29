<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Extension\AdmonitionExtension;
use Djot\Extension\CodeGroupExtension;
use Djot\Extension\DefaultAttributesExtension;
use Djot\Extension\ExtensionInterface;
use Djot\Extension\MermaidExtension;
use Djot\Extension\SemanticSpanExtension;
use Djot\Extension\TabsExtension;
use Djot\Renderer\AnsiRenderer;
use Djot\Renderer\MarkdownRenderer;
use Djot\Renderer\PlainTextRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP stores a numeric attribute name such as `1` as an int array key.
 */
class NumericAttributeNameTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function htmlProvider(): array
    {
        return [
            'paragraph' => ["{#x 1=foo}\nhello\n", "<p id=\"x\" 1=\"foo\">hello</p>\n"],
            'definition description' => [
                ": t\n\n  {#x 1=foo}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"x\" 1=\"foo\">\n</dd>\n</dl>\n",
            ],
            'list item marker' => ["-{#x 1=foo} item\n", "<ul>\n<li id=\"x\" 1=\"foo\">\nitem\n</li>\n</ul>\n"],
            'span' => ["[x]{1=foo}\n", "<p><span 1=\"foo\">x</span></p>\n"],
            'image' => ["![a](b.png){1=foo}\n", "<p><img alt=\"a\" src=\"b.png\" 1=\"foo\"></p>\n"],
            'quote with a caption' => [
                "{#x 1=foo}\n> hello\n\n^ cap\n",
                "<figure id=\"x\" 1=\"foo\">\n<blockquote>\n<p>hello</p>\n</blockquote>\n<figcaption>cap</figcaption>\n</figure>\n",
            ],
            'image with a caption' => [
                "![a](b.png){1=foo}\n\n^ cap\n",
                "<figure 1=\"foo\">\n<img alt=\"a\" src=\"b.png\"><figcaption>cap</figcaption>\n</figure>\n",
            ],
            'reference with block attributes' => [
                "[a][b]{1=foo}\n\n{.test}\n[b]: /bar\n",
                "<p><a href=\"/bar\" class=\"test\" 1=\"foo\">a</a></p>\n",
            ],
            'heading' => ["{#x 1=foo}\n# H\n", "<section id=\"x\">\n<h1 1=\"foo\">H</h1>\n</section>\n"],
        ];
    }

    #[DataProvider('htmlProvider')]
    public function testNumericNameRendersAsAnAttribute(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{\Djot\Extension\ExtensionInterface, string, string}>
     */
    public static function extensionProvider(): array
    {
        return [
            'admonition' => [new AdmonitionExtension(), "{#x 1=foo}\n::: note\nbody\n:::\n", ' 1="foo"'],
            'tabs' => [new TabsExtension(), "{#x 1=foo}\n:::: tabs\n::: tab A\nbody\n:::\n::::\n", ' 1="foo"'],
            'code group' => [new CodeGroupExtension(), "{#x 1=foo}\n:::: code-group\n``` php [A]\nx\n```\n::::\n", ' 1="foo"'],
            'mermaid' => [new MermaidExtension(), "{#x 1=foo}\n``` mermaid\ngraph TD\n```\n", ' 1="foo"'],
            'semantic span' => [new SemanticSpanExtension(), "[x]{kbd 1=foo}\n", ' 1="foo"'],
        ];
    }

    #[DataProvider('extensionProvider')]
    public function testNumericNameRendersInExtensions(ExtensionInterface $extension, string $djot, string $expected): void
    {
        $converter = new DjotConverter();
        $converter->addExtension($extension);

        $this->assertStringContainsString($expected, $converter->convert($djot));
    }

    public function testNumericNameInDefaultAttributes(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new DefaultAttributesExtension(['paragraph' => ['1' => 'foo']]));

        $this->assertSame("<p 1=\"foo\">hello</p>\n", $converter->convert("hello\n"));
    }

    public function testNumericNameDoesNotBreakOtherRenderers(): void
    {
        $djot = "{#x 1=foo}\nhello [x]{1=foo}\n";
        foreach ([new MarkdownRenderer(), new PlainTextRenderer(), new AnsiRenderer()] as $renderer) {
            $converter = new DjotConverter(renderer: $renderer);
            $this->assertStringContainsString('hello', $converter->convert($djot));
        }
    }
}
