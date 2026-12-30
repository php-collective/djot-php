<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Quotes inside attributes, autolinks, link destinations and reference labels, a tab before a
 * block attribute line, and a dd attribute line at the nesting limit. Expected output is djot.js output.
 */
class AttributeQuoteAndDepthTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'quote in an inline attribute' => [
                "foo{title=\"t\"} _12\"_ x\n",
                "<p><span title=\"t\">foo</span> <em>12“</em> x</p>\n",
            ],
            'quote in an autolink' => [
                "a <http://x.com/\"q> _12\"_ x\n",
                "<p>a <a href=\"http://x.com/&quot;q\">http://x.com/\"q</a> <em>12“</em> x</p>\n",
            ],
            'quote in a link destination' => [
                "[a](http://x\"y) _12\"_ x\n",
                "<p><a href=\"http://x&quot;y\">a</a> <em>12“</em> x</p>\n",
            ],
            'quote in a reference label' => [
                "[a][b\"c] _12\"_ x\n\n[b\"c]: /u\n",
                "<p><a href=\"/u\">a</a> <em>12“</em> x</p>\n",
            ],
            'quote opener inside a finished link' => [
                "[12\"](u){title=\"size\"} _14\"_\n",
                "<p><a href=\"u\" title=\"size\">12“</a> <em>14“</em></p>\n",
            ],
            'stray link closer is no link' => [
                "foo ]({+text+})\n",
                "<p>foo ](<ins>text</ins>)</p>\n",
            ],
            'escaped bracket in a reference label' => [
                "[a][b\"c\\]d\"e] _12\"_ x\n",
                "<p><a>a</a> <em>12“</em> x</p>\n",
            ],
            'closing quote after a link' => [
                "The \"See [docs](file):\" label.\n",
                "<p>The “See <a href=\"file\">docs</a>:” label.</p>\n",
            ],
            'closing quote after an autolink' => [
                "The \"See <http://x>:\" label.\n",
                "<p>The “See <a href=\"http://x\">http://x</a>:” label.</p>\n",
            ],
            'rejected attributes stay text' => [
                "foo{ hidden title=\"{+x+}\" }\n",
                "<p>foo{ hidden title=“<ins>x</ins>” }</p>\n",
            ],
            'tab before a block attribute line' => [
                "\t{.c}\n- a\n",
                "<ul class=\"c\">\n<li>\na\n</li>\n</ul>\n",
            ],
            'tab before a block attribute line on a paragraph' => [
                "\t{.c}\npara\n",
                "<p class=\"c\">para</p>\n",
            ],
            'attached link attributes with a colon key' => [
                "[12\"](u){:title=\"t\"} _12\"_ x\n",
                "<p><a href=\"u\" :title=\"t\">12“</a> <em>12“</em> x</p>\n",
            ],
            'tab before an attribute line after a heading in a definition' => [
                ": t\n\n  # h\n  \t{.c}\n  ~~~\n  x\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"h\">h</h1>\n<pre class=\"c\"><code>x\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'consecutive attributes after a word' => [
                "x{title=\"v\"}{:title=\"t\"} _a\"_\n",
                "<p><span title=\"v\" :title=\"t\">x</span> <em>a“</em></p>\n",
            ],
            'explicit quote braces still pair' => [
                "{\"a\"} _12\"_ x\n",
                "<p>“a” <em>12“</em> x</p>\n",
            ],
        ];
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $source, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($source));
    }

    public function testQuoteBeforeNestedLinksAndTabAttributeLinesScale(): void
    {
        $converter = new DjotConverter();
        $start = microtime(true);
        $converter->convert('_a_ " ' . str_repeat('[', 4000) . 'x' . str_repeat('](u)', 4000));
        $converter->convert(str_repeat("\t{#d}\na\n\n", 4000));

        $this->assertLessThan(4.0, microtime(true) - $start);
    }

    public function testDefinitionAttributeLineAtNestingLimit(): void
    {
        $prefix = str_repeat('> ', 199);
        $source = implode("\n", array_map(
            static fn (string $line): string => $prefix . $line,
            [': t', '', '  body', '  {#d}'],
        )) . "\n";

        $this->assertStringContainsString("<dd id=\"d\">\n<p>body</p>\n</dd>", (new DjotConverter())->convert($source));
    }
}
