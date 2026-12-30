<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Quotes inside attributes, autolinks, link destinations and reference labels, and a dd attribute
 * line at the nesting limit. Expected output is djot.js output.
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
