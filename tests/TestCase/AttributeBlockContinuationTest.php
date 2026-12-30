<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Block attributes that span lines, and quotes inside inline attributes. Expected output is djot.js output.
 */
class AttributeBlockContinuationTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'unindented continuation line' => [
                "{#a\n.c}\nx\n",
                "<p>{#a\n.c}\nx</p>\n",
            ],
            'unindented closing brace' => [
                "{#a\n .b\n}\nx\n",
                "<p>{#a\n.b\n}\nx</p>\n",
            ],
            'indented continuation line' => [
                "{#a\n .c}\nx\n",
                "<p id=\"a\" class=\"c\">x</p>\n",
            ],
            'unindented comment closer' => [
                "{ \n%}\nx\n",
                "<p>{ \n%}\nx</p>\n",
            ],
            'indented comment closer' => [
                "{ \n %}\nx\n",
                "<p>x</p>\n",
            ],
            'comment before an attribute on a continuation line' => [
                "{\n %c% #i}\nx\n",
                "<p id=\"i\">x</p>\n",
            ],
            'quoted value continued on an indented line' => [
                "{title=\"abc\n def\"}\nx\n",
                "<p title=\"abc def\">x</p>\n",
            ],
            'rejecting line that would open a heading' => [
                "{#a\n .b\n# h\n",
                "<p>{#a\n.b\n# h</p>\n",
            ],
            'rejected attribute in a block quote' => [
                "> {#a\n> .c}\n> x\n",
                "<blockquote>\n<p>{#a\n.c}\nx</p>\n</blockquote>\n",
            ],
            'indented attribute with a continuation past its brace' => [
                "  {#a\n   .c}\nx\n",
                "<p id=\"a\" class=\"c\">x</p>\n",
            ],
            'rejecting line in a definition body is no dd attribute' => [
                ": t\n\n  {.a\n   .b\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{.a\n.b\n</p>\n</dd>\n</dl>\n",
            ],
            'definition attribute continued past its brace' => [
                ": t\n\n  {.a\n   .b}\n  x\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p class=\"a b\">x</p>\n</dd>\n</dl>\n",
            ],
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
