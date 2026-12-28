<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Definition items opening with a block, explicit closers at a failed
 * attribute, and empty footnote labels (match djot.js).
 */
class DjotJsParity362Test extends TestCase
{
    #[DataProvider('definitionProvider')]
    public function testDefinition(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function definitionProvider(): array
    {
        return [
            'empty list item as first block' => [
                ': +',
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'list item as first block' => [
                ": - a\n  - b\n\n  para",
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<p>para</p>\n</dd>\n</dl>\n",
            ],
            'ordered list as first block' => [
                ': 1. x',
                "<dl>\n<dt></dt>\n<dd>\n<ol>\n<li>\nx\n</li>\n</ol>\n</dd>\n</dl>\n",
            ],
            'block quote as first block' => [
                ": > q\nlazy",
                "<dl>\n<dt></dt>\n<dd>\n<blockquote>\n<p>q\nlazy</p>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'heading as first block' => [
                ': # h',
                "<dl>\n<dt></dt>\n<dd>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n",
            ],
            'thematic break as first block' => [
                ': * * *',
                "<dl>\n<dt></dt>\n<dd>\n<hr>\n</dd>\n</dl>\n",
            ],
            'table as first block' => [
                ': | a |',
                "<dl>\n<dt></dt>\n<dd>\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n",
            ],
            'div as first block' => [
                ": ::: d\n  x\n  :::",
                "<dl>\n<dt></dt>\n<dd>\n<div class=\"d\">\n<p>x</p>\n</div>\n</dd>\n</dl>\n",
            ],
            'empty list item before the next term' => [
                ": +\n: b\n\n  d",
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\n</li>\n</ul>\n</dd>\n<dt>b</dt>\n<dd>\n<p>d</p>\n</dd>\n</dl>\n",
            ],
            'list after extra spaces keeps its column' => [
                ':   - a' . "\n" . '    - b',
                "<dl>\n<dt></dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'mixed-case Roman-looking word stays a term' => [
                ': Md. Maryland',
                "<dl>\n<dt>Md. Maryland</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'mixed-case Roman-looking word stays a paragraph' => [
                'Md. Maryland',
                "<p>Md. Maryland</p>\n",
            ],
            'block after a finished item' => [
                ": t\n\n  d\n: - a",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>d</p>\n</dd>\n<dt></dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
        ];
    }

    #[DataProvider('inlineProvider')]
    public function testCloser(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inlineProvider(): array
    {
        return [
            'underscore closer at a failed attribute' => [
                '{ _}_',
                "<p>{ <em>}</em></p>\n",
            ],
            'underscore closer after content at a failed attribute' => [
                '{ _2_}',
                "<p>{ <em>2</em>}</p>\n",
            ],
            'underscore closer after a class at a failed attribute' => [
                '{.c _a_}',
                "<p>{.c <em>a</em>}</p>\n",
            ],
            'underscore closer after a quoted value at a failed attribute' => [
                '{x="y" _b_}',
                "<p>{x=“y” <em>b</em>}</p>\n",
            ],
            'underscore closer after a comment at a failed attribute' => [
                '{ %c% _a_}',
                "<p>{ %c% <em>a</em>}</p>\n",
            ],
            'nested emphasis keeps the failed attribute brace' => [
                '{ __a_}_',
                "<p>{ <em><em>a</em>}</em></p>\n",
            ],
            'brace ends an attribute comment' => [
                '{_Save{% note} 50% today_}',
                "<p><em>Save 50% today</em></p>\n",
            ],
            'brace ends an attribute comment after a backslash' => [
                '{_Save{% note\\} 50% today_}',
                "<p><em>Save 50% today</em></p>\n",
            ],
            'underscore closer after a line break stays literal' => [
                "{x=\"a\nb\" _c_}",
                "<p>{x=“a\nb” _c_}</p>\n",
            ],
            'escaped brace is no attribute' => [
                '\\{ _2_}',
                "<p>{ _2_}</p>\n",
            ],
            'brace in code is no attribute' => [
                '`{ _2_}` { _3_}',
                "<p><code>{ _2_}</code> { <em>3</em>}</p>\n",
            ],
            'escaped line break in a quoted value ends the attribute' => [
                "{x=\"a\\\n\" _c_}",
                "<p>{x=“a<br>\n“ _c_}</p>\n",
            ],
            'underscore closer without an attribute stays literal' => [
                '_a_}',
                "<p>_a_}</p>\n",
            ],
            'other closers at a failed attribute stay literal' => [
                '{ *2*} { ^2^} { ~2~} { =2=} { +2+} { -2-}',
                "<p>{ *2*} { ^2^} { ~2~} { =2=} { +2+} { -2-}</p>\n",
            ],
        ];
    }

    public function testCloserAfterEscapedQuoteInValue(): void
    {
        // djot.js renders the escaped quote differently; only the emphasis is compared here.
        $html = (new DjotConverter())->convert('{x="a\\"b" y=1 _c_}');
        $this->assertStringContainsString(' <em>c</em>}', $html);
    }

    #[DataProvider('footnoteProvider')]
    public function testFootnote(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function footnoteProvider(): array
    {
        return [
            'empty footnote label' => [
                '[^]',
                "<p><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'empty footnote label after code' => [
                '`x`[^]',
                "<p><code>x</code><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'empty footnote label with a definition line' => [
                "[^]\n\n[^]: note",
                "<p><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
        ];
    }
}
