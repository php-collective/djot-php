<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Exception\ParseException;
use Djot\Node\Document;
use Djot\Parser\BlockParser;
use Djot\Parser\Utility\AttributeParser;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A line without the quote marker continues a block quote only while the quote leaves a
 * paragraph or heading open (djot.js `isLazy`), and a line opening an attribute block ends a
 * heading, list item or quote. Expected output is djot.js output.
 */
class QuoteHeadingLazyLineTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'fence after heading in indented quote (#408)' => [
                "  > # h\n  > ~~~\noutside\n",
                "<blockquote>\n<h1 id=\"h\">h</h1>\n<pre><code></code></pre>\n</blockquote>\n<p>outside</p>\n",
            ],
            'attribute line between heading and fence (#446)' => [
                "> # h\n> {.c}\n> ~~~\noutside\n",
                "<blockquote>\n<h1 id=\"h\">h</h1>\n<pre class=\"c\"><code></code></pre>\n</blockquote>\n<p>outside</p>\n",
            ],
            'comment line between heading and fence (#446)' => [
                "> # h\n> {%}\n> ~~~\noutside\n",
                "<blockquote>\n<h1 id=\"h\">h</h1>\n<pre><code></code></pre>\n</blockquote>\n<p>outside</p>\n",
            ],
            'fence after list item in quote (#422)' => [
                "> - b\n> ~~~\nlazy\n",
                "<blockquote>\n<ul>\n<li>\nb\n</li>\n</ul>\n<pre><code></code></pre>\n</blockquote>\n<p>lazy</p>\n",
            ],
            'fence after indented list item in quote (#422)' => [
                ">   2) y\n>   ~~~\nz\n",
                "<blockquote>\n<ol start=\"2\">\n<li>\ny\n</li>\n</ol>\n<pre><code></code></pre>\n</blockquote>\n<p>z</p>\n",
            ],
            'lazy %%% under space-indented quote (#443)' => [
                " > hi\n %%%\ntail\n",
                "<blockquote>\n<p>hi\n%%%\ntail</p>\n</blockquote>\n",
            ],
            'unclosed brace line after heading (#420)' => [
                "# h\n{.c\nx\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>{.c\nx</p>\n</section>\n",
            ],
            'unclosed brace line after list item (#420)' => [
                "- a\n{.c\nx\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>{.c\nx</p>\n",
            ],
            'unclosed brace line after quote (#420)' => [
                "> q\n{.c\nx\n",
                "<blockquote>\n<p>q</p>\n</blockquote>\n<p>{.c\nx</p>\n",
            ],
            'open quoted value after heading (#420)' => [
                "# h\n{a=\"x\nx\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>{a=“x\nx</p>\n</section>\n",
            ],
            'failed brace line stays lazy after heading' => [
                "# h\n{not\nx\n",
                "<section id=\"h-not-x\">\n<h1>h\n{not\nx</h1>\n</section>\n",
            ],
            'multi-line comment after heading (#424)' => [
                "# h\n{%x\n y%}\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'lazy lines between quoted lines' => [
                "> a\nb\n> c\nd\n",
                "<blockquote>\n<p>a\nb\nc\nd</p>\n</blockquote>\n",
            ],
            'many lazy lines in a nested quote' => [
                "> > a\nb\n> > c\nd\n> > e\nf\n> > g\nh\n> > i\nj\n",
                "<blockquote>\n<blockquote>\n<p>a\nb\nc\nd\ne\nf\ng\nh\ni\nj</p>\n</blockquote>\n</blockquote>\n",
            ],
            'blank line after a lazy line' => [
                "> a\nb\n\nc\n",
                "<blockquote>\n<p>a\nb</p>\n</blockquote>\n<p>c</p>\n",
            ],
            'heading after a lazy line' => [
                "> a\nb\n# h\n",
                "<blockquote>\n<p>a\nb</p>\n</blockquote>\n<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'lazy line after a fence line inside a paragraph' => [
                "> > a\n> > ~~~\nb\n> > c\nd\n",
                "<blockquote>\n<blockquote>\n<p>a\n~~~\nb\nc\nd</p>\n</blockquote>\n</blockquote>\n",
            ],
            'lazy line after a nested quote closed by its fence' => [
                "> > ~~~\n> x\nlazy\n",
                "<blockquote>\n<blockquote>\n<pre><code></code></pre>\n</blockquote>\n<p>x\nlazy</p>\n</blockquote>\n",
            ],
            'lazy line continues a quoted heading' => [
                "> # h\nlazy\n",
                "<blockquote>\n<h1 id=\"h-lazy\">h\nlazy</h1>\n</blockquote>\n",
            ],
            'lazy line after a bare heading marker line' => [
                "> # h\n> #\nlazy\n",
                "<blockquote>\n<h1 id=\"h-lazy\">h\nlazy</h1>\n</blockquote>\n",
            ],
            'lazy line continues a quoted definition term' => [
                "> : term\nlazy\n",
                "<blockquote>\n<dl>\n<dt>term\nlazy</dt>\n<dd>\n</dd>\n</dl>\n</blockquote>\n",
            ],
            'lazy line continues an abbreviation-shaped list item' => [
                "> - *[A]: abbr\n y%}\n",
                "<blockquote>\n<ul>\n<li>\n*[A]: abbr\ny%}\n</li>\n</ul>\n</blockquote>\n",
            ],
        ];
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    public function testLazyLineDeepInNestedQuotes(): void
    {
        $html = (new DjotConverter())->convert(str_repeat('> ', 20) . "deep\nlazy\n");

        $this->assertSame(20, substr_count($html, '<blockquote>'));
        $this->assertStringContainsString("<p>deep\nlazy</p>", $html);
    }

    public function testStrictModeIgnoresFencesCutByACheck(): void
    {
        // Lines are checked in growing prefixes; one of them ends inside the closed fence.
        $djot = "> a\nb\n> c\nd\n> e\nf\n> g\nh\n>\n> ~~~\n> x\n> x\n> ~~~\n> y\nz\n";

        $html = (new DjotConverter(strict: true))->convert($djot);

        $this->assertStringContainsString("<pre><code>x\nx\n</code></pre>\n<p>y\nz</p>", $html);
    }

    public function testStrictModeStillReportsAnUnclosedFence(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unclosed code fence');

        (new DjotConverter(strict: true))->convert("> # h\n> ~~~\nlazy\n");
    }

    public function testBlockContentWithoutSourceLines(): void
    {
        $lines = ['> # h', '> ~~~', 'outside', '> a', 'b'];
        $document = new Document();
        (new BlockParser())->parseBlockContent($document, $lines);

        $this->assertSame(
            (new DjotConverter())->convert(implode("\n", $lines)),
            (new HtmlRenderer())->render($document),
        );
    }

    public function testWarningsOfLazyLinesAreKeptOnce(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("> a [x][]\nb [y][]\n> c\nd\n");

        $this->assertCount(2, $converter->getWarnings());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function attributeOpeners(): array
    {
        return [
            'class' => ['{.c', true],
            'id' => ['{#a .b', true],
            'bare value' => ['{a=b', true],
            'open quoted value' => ['{a="x', true],
            'escape in quoted value' => ['{a="x\\', true],
            'comment' => ['{%x', true],
            'brace alone' => ['{', true],
            'bare key' => ['{not', false],
            'key without value' => ['{a=', false],
            'bad character' => ['{!', false],
            'bad id character' => ['{#a!', false],
            'bad class character' => ['{.c!', false],
            'bad value' => ['{a=!', false],
            'closed' => ['{.c}', false],
            'closed comment' => ['{%x}', false],
            'closed with text' => ['{.c} x', false],
            'not a brace' => ['x', false],
        ];
    }

    #[DataProvider('attributeOpeners')]
    public function testOpensUnclosedBlock(string $line, bool $opens): void
    {
        $this->assertSame($opens, AttributeParser::opensUnclosedBlock($line));
    }
}
