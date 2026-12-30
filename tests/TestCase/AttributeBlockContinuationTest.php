<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Node\Block\ThematicBreak;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Block attributes that span lines. Expected output is djot.js output.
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
            'brace in a quoted value on a continuation line' => [
                "{title=\"a\n {x}\n b\"}\nx\n",
                "<p title=\"a {x} b\">x</p>\n",
            ],
            'text after the closing brace of a continuation line' => [
                "{.a\n .b} junk\nx\n",
                "<p class=\"a b\">x</p>\n",
            ],
            'closing brace in a comment, a quote after it' => [
                "{.c %note\n title=\"q}\"}\nx\n",
                "<p class=\"c\">x</p>\n",
            ],
            'unclosed comment on the opening line' => [
                "{.note % comment\n{#d}\nx\n",
                "<p>{.note % comment\n\nx</p>\n",
            ],
            'unclosed comment in a definition body' => [
                ": t\n\n  {.note % comment\n  {#d}\n  y\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{.note % comment\n\ny</p>\n</dd>\n</dl>\n",
            ],
            'quote after a key on a continuation line' => [
                "{#a\n z\"q\"}\nx\n",
                "<p>{#a\nz\u{201C}q\u{201D}\nx</p>\n",
            ],
            'invalid id on the opening line' => [
                "{#a!\n .b}\nx\n",
                "<p>{#a!\n.b}\nx</p>\n",
            ],
            'fence after the line that rejects the attribute' => [
                "{#a\n .bad!}\n# h\n",
                "<p>{#a\n.bad!}\n# h</p>\n",
            ],
            'tab not past an indented brace' => [
                "  {#a\n\t.b}\nx\n",
                "<p>{#a\n.b}\nx</p>\n",
            ],
            'tab past a brace at the line start' => [
                "{#a\n\t.b}\nx\n",
                "<p id=\"a\" class=\"b\">x</p>\n",
            ],
            'attribute in a footnote continued past its brace' => [
                "[^n]:\n {.a\n  .b}\n  x\n\nSee [^n]\n",
                "<p>See <a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p class=\"a b\">x<a href=\"#fnref1\" role=\"doc-backlink\">\u{21A9}\u{FE0E}</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'whitespace-only line indented past the brace' => [
                "{#a\n  \n .b}\nx\n",
                "<p id=\"a\" class=\"b\">x</p>\n",
            ],
            'attribute that fails on its opening line' => [
                "{.a%hi%\n .b}\nx\n",
                "<p>{.a%hi%\n.b}\nx</p>\n",
            ],
            'continuation past the brace behind an indented quote marker' => [
                "> {.a\n > .b}\n> x\n",
                "<blockquote>\n<p class=\"a b\">x</p>\n</blockquote>\n",
            ],
            'continuation level with the brace behind an indented quote marker' => [
                " > {.a\n>  .b}\n> x\n",
                "<blockquote>\n<p>{.a\n.b}\nx</p>\n</blockquote>\n",
            ],
            'tab-indented attribute in a list item' => [
                "- x\n\n\t{.a\n  .b}\n  x\n",
                "<ul>\n<li>\n<p>x</p>\n<p class=\"a b\">x</p>\n</li>\n</ul>\n",
            ],
            'attribute after a footnote label with a non-ASCII letter' => [
                "[^\u{E9}]: {.a\n       .b}\n  x\n\nSee [^\u{E9}]\n",
                "<p>See <a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p class=\"a b\">x<a href=\"#fnref1\" role=\"doc-backlink\">\u{21A9}\u{FE0E}</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'whitespace-only line in a rejected attribute' => [
                "{title=\"one\n  \n# header\"}\nx\n",
                "<p>{title=\u{201C}one\n\n# header\u{201D}\nx</p>\n",
            ],
            'footnote label outside the BMP counts two columns' => [
                "[^\u{1F600}]: {.a\n       .b} t\n  x\n\nSee [^\u{1F600}]\n",
                "<p>See <a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>{.a\n.b} t\nx<a href=\"#fnref1\" role=\"doc-backlink\">\u{21A9}\u{FE0E}</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'comment block opener' => [
                "{% a\n  100% done %}\nx\n",
                "<p>{% a\n100% done %}\nx</p>\n",
            ],
        ];
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $source, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($source));
    }

    /**
     * djot-php also reads a key without `=` and a single-quoted value (djot.js rejects the block).
     *
     * @return array<string, array{string, string}>
     */
    public static function extensionCases(): array
    {
        return [
            'boolean key on a continuation line' => ["{#a\n z\n .b}\nx\n", "<p id=\"a\" z=\"\" class=\"b\">x</p>\n"],
            'boolean key at the end of the opening line' => ["{#a z\n .b}\nx\n", "<p id=\"a\" z=\"\" class=\"b\">x</p>\n"],
            'boolean key before a comment' => ["{#a\n z%c%}\nx\n", "<p id=\"a\" z=\"\">x</p>\n"],
            'single-quoted value on a continuation line' => ["{#id\n data-key='a}b'}\nx\n", "<p id=\"id\" data-key=\"a}b\">x</p>\n"],
            'boolean key closed before a quote keeps the text' => ["{ \n y}\"}\nx\n", "<p>{ \ny}\u{201D}\nx</p>\n"],
        ];
    }

    public function testFenceAfterRejectingLineStillOpens(): void
    {
        $this->assertSame(
            "<p>{#a\n.bad!}</p>\n<p>visible</p>\n",
            (new DjotConverter())->convert("{#a\n .bad!}\n%%%\nhidden\n%%%\nvisible\n"),
        );
    }

    public function testBracesAfterRejectedAttributeKeepTheirDepth(): void
    {
        $this->assertSame(
            "<p>{#a\n.bad!}\n<span title=\"a\n^ example\nb\">word</span></p>\n",
            (new DjotConverter())->convert("{#a\n .bad!}\nword{title=\"a\n^ example\nb\"}\n"),
        );
    }

    public function testWarningColumnAfterRejectedAttribute(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("{title=\"[x][nope]\nno\n");

        $this->assertSame(9, $converter->getWarnings()[0]->toArray()['column']);
    }

    public function testOpenerCacheDoesNotLeakIntoTheNextDocument(): void
    {
        $converter = new DjotConverter();
        $converter->convert("  {#a\n   .b}\nx\n");

        $this->assertSame("<p id=\"abc\" class=\"b\">x</p>\n", $converter->convert("{#abc\n .b}\nx\n"));
    }

    public function testOpenerRejectedOnItsFirstLineKeepsLiteralPunctuation(): void
    {
        $this->assertSame("<p>{#a--!\nabc</p>\n", (new DjotConverter())->convert("{#a--!\nabc\n"));
        $this->assertSame("<p>{#a--! it’s a test\nabc</p>\n", (new DjotConverter())->convert("{#a--! it's a test\nabc\n"));
    }

    public function testClosedBlockWithInvalidAttributeIsParagraph(): void
    {
        $this->assertSame("<p>{#a\nx=“q”y}\nx</p>\n", (new DjotConverter())->convert("{#a\n x=\"q\"y}\nx\n"));
    }

    public function testCustomBlockPatternSeesUnclosedAttributeOpener(): void
    {
        $converter = new DjotConverter();
        $converter->getParser()->addBlockPattern('/^\{widget$/', function ($lines, $start, $parent): int {
            $parent->appendChild(new ThematicBreak());

            return 2;
        });

        $this->assertSame("<hr>\n", $converter->convert("{widget\nbody\n"));
    }

    #[DataProvider('extensionCases')]
    public function testDjotPhpExtensions(string $source, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($source));
    }
}
