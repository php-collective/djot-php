<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Quotes inside attributes, autolinks, link destinations and reference labels pair with nothing
 * outside. Expected output is djot.js output.
 */
class QuotePairingPayloadTest extends TestCase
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
            'attached link attributes with a colon key' => [
                "[12\"](u){:title=\"t\"} _12\"_ x\n",
                "<p><a href=\"u\" :title=\"t\">12“</a> <em>12“</em> x</p>\n",
            ],
            'consecutive attributes after a word' => [
                "x{title=\"v\"}{:title=\"t\"} _a\"_\n",
                "<p><span title=\"v\" :title=\"t\">x</span> <em>a“</em></p>\n",
            ],
            'attributes attached to emphasis' => [
                "x{title=\"v\"} _x_{:title=\"t\"} _12\"_ x\n",
                "<p><span title=\"v\">x</span> <em :title=\"t\">x</em> <em>12“</em> x</p>\n",
            ],
            'rejected attributes after an empty block' => [
                "foo{}{ hidden title=\"{+x+}\" }\n",
                "<p>foo{ hidden title=“<ins>x</ins>” }</p>\n",
            ],
            'bracket closed inside emphasis starts no link' => [
                "_[x_]({+a+})\n",
                "<p><em>[x</em>](<ins>a</ins>)</p>\n",
            ],
            'braced closer inside a destination' => [
                "{+x [foo](y+}) z\n",
                "<p><ins>x [foo](y</ins>) z</p>\n",
            ],
            'quote in link text without a closed destination' => [
                "x{title=\"v\"} [a\"b](u _12\"_\n",
                "<p><span title=\"v\">x</span> [a“b](u <em>12“</em></p>\n",
            ],
            'closing quote after code with attributes' => [
                "The \"See `code`{.foo}:\" label.\n",
                "<p>The “See <code class=\"foo\">code</code>:” label.</p>\n",
            ],
            'closing quote after an insertion with attributes' => [
                "The \"See {+code+}{.foo}:\" label.\n",
                "<p>The “See <ins class=\"foo\">code</ins>:” label.</p>\n",
            ],
            'closing quote after a symbol' => [
                "The \"See :foo:\"see\n",
                "<p>The “See :foo:”see</p>\n",
            ],
            'braced closer in the attributes of a link' => [
                "{+x [foo](u){:title=\"a+}b\"} z+}\n",
                "<p><ins>x <a href=\"u\" :title=\"a+}b\">foo</a> z</ins></p>\n",
            ],
            'escaped braced closer in a destination' => [
                "{+foo [a](u\\+}\"a) _12\"_\n",
                "<p>{+foo <a href=\"u+}&quot;a\">a</a> <em>12“</em></p>\n",
            ],
            'underscore in a symbol before a link' => [
                ":foo_bar: [a_b](u\"v) _12\"_\n",
                "<p>:foo_bar: <a href=\"u&quot;v\">a_b</a> <em>12“</em></p>\n",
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

    public function testQuoteBeforeNestedLinksScales(): void
    {
        $converter = new DjotConverter();
        $start = microtime(true);
        $converter->convert('_a_ " ' . str_repeat('[', 4000) . 'x' . str_repeat('](u)', 4000));

        $this->assertLessThan(4.0, microtime(true) - $start);
    }
}
