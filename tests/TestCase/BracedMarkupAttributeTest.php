<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Parser\Utility\AttributeParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Deletions and emphasis whose content reads as an attribute keep their text. djot.js drops it.
 */
class BracedMarkupAttributeTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testOutput(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
        $this->assertSame($expected, (new DjotConverter(warnings: true))->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'deletion alone' => ['{-debug=true-}', "<p><del>debug=true</del></p>\n"],
            'emphasis alone' => ['{_a=b_}', "<p><em>a=b</em></p>\n"],
            'above text' => ["{-a=b-}\nx", "<p><del>a=b</del>\nx</p>\n"],
            'with a class inside' => ["{-a=b .c-}\nx", "<p><del>a=b .c</del>\nx</p>\n"],
            'with a quoted value inside' => ["{-a=\"b\" c=d-}\n\nx", "<p><del>a=“b” c=d</del></p>\n<p>x</p>\n"],
            'below real attributes' => ["{.c}\n{-a=b-}\nx", "<p class=\"c\"><del>a=b</del>\nx</p>\n"],
            'above real attributes' => ["{-a=b-}\n\n{.c}\nx", "<p><del>a=b</del></p>\n<p class=\"c\">x</p>\n"],
            'over two lines' => ["{-a=b\n c=d-}\n\nx", "<p><del>a=b\nc=d</del></p>\n<p>x</p>\n"],
            'over two lines, bare word last' => ["{_a=b\n c_}\nx", "<p><em>a=b\nc</em>\nx</p>\n"],
            'over two lines in a quote with a lazy line' => [
                "> {-a=b\n>  c=d-}\nx",
                "<blockquote>\n<p><del>a=b\nc=d</del>\nx</p>\n</blockquote>\n",
            ],
            'lazy line of a quote' => ["> a\n{_a=b_}", "<blockquote>\n<p>a\n<em>a=b</em></p>\n</blockquote>\n"],
            'lazy line of a list item' => ["- a\n{_a=b_}", "<ul>\n<li>\na\n<em>a=b</em>\n</li>\n</ul>\n"],
            'list item' => ['- {_a=b_}', "<ul>\n<li>\n<em>a=b</em>\n</li>\n</ul>\n"],
            'last line of a list item' => ["- x\n  {_a=b_}", "<ul>\n<li>\nx\n<em>a=b</em>\n</li>\n</ul>\n"],
            'right after a list marker' => ['-{-a=b-} x', "<p>-<del>a=b</del> x</p>\n"],
            'div' => ["::: x\n{-a=b-}\n:::", "<div class=\"x\">\n<p><del>a=b</del></p>\n</div>\n"],
            'definition term' => [
                ": t\n{-a=b-}\n\n  d",
                "<dl>\n<dt>t\n<del>a=b</del></dt>\n<dd>\n<p>d</p>\n</dd>\n</dl>\n",
            ],
            'definition body' => [
                ": t\n\n  d\n\n  {-a=b-}",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>d</p>\n<p><del>a=b</del></p>\n</dd>\n</dl>\n",
            ],
            'after an inline element' => ['*x*{_a=b_}', "<p><strong>x</strong><em>a=b</em></p>\n"],
            'after a link' => ['[x](u){-a=b-}', "<p><a href=\"u\">x</a><del>a=b</del></p>\n"],
            'attributes starting with a hyphen' => ["{-a=b}\nx", "<p -a=\"b\">x</p>\n"],
            'attributes starting with an underscore' => ["{_a=b}\nx", "<p _a=\"b\">x</p>\n"],
            'attributes starting with a colon' => ["{:a=b:}\nx", "<p :a=\"b:\">x</p>\n"],
            'quoted value ending in the character' => ["{-a=\"b-\"}\nx", "<p -a=\"b-\">x</p>\n"],
            'space before the brace' => ["{_a=b_ }\nx", "<p _a=\"b_\">x</p>\n"],
            'attributes over two lines' => ["{-a=b\n c=d}\nx", "<p -a=\"b\" c=\"d\">x</p>\n"],
        ];
    }

    public function testIsBracedMarkup(): void
    {
        $this->assertTrue(AttributeParser::isBracedMarkup('-a=b-'));
        $this->assertTrue(AttributeParser::isBracedMarkup('_a=b_'));
        $this->assertFalse(AttributeParser::isBracedMarkup('-a=b_'));
        $this->assertFalse(AttributeParser::isBracedMarkup(':a=b:'));
        $this->assertFalse(AttributeParser::isBracedMarkup('-'));
        $this->assertFalse(AttributeParser::isBracedMarkup(''));
    }
}
