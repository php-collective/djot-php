<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Renderer;

use Djot\DjotConverter;
use Djot\Renderer\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text and code of a Djot document stay text and code for a Markdown reader.
 */
class MarkdownLiteralTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'span after the angle' => ['<[img]{.a} src=x>', '\<img src=x>'],
            'comment after the angle' => ['<{% x %}img src=x>', '\<img src=x>'],
            'empty span after the angle' => ['<[]{.a}/b>', '\</b>'],
            'control character after the angle' => ["<\x01img src=x>", '\<img src=x>'],
            'C1 control after the angle' => ["<\u{85}!-- x", '\<!– x'],
            'autolink' => ["<\x7Fjavascript:x>", '\<javascript:x>'],
            'email autolink' => ['<{% x %}1@b.co>', '\<1@b.co>'],
            'heading' => ['# <{% x %}b>', '# \<b>'],
            'table cell' => ["| <{% x %}b> |\n|---|", "| \\<b> |\n| --- |"],
            'definition term' => [": <{% x %}b>\n\n  d", "**\\<b>**\n: d"],
            'title of a div' => ["{title=\"<\x01b>\"}\n::: x\ny\n:::", "**\\<b>**\n\ny"],
            'unused label' => ['x[^<i id=z>]', 'x[^\<i id=z>]'],
            'unused label with a backtick' => ['x[^`] `<b>`', 'x[^\`] `<b>`'],
            'reference before a parenthesis' => ['x[^y](javascript:x)', 'x[^y]\(javascript:x)'],
            'reference before a colon' => ['[^y]{.a}: javascript:x', '[^y]\: javascript:x'],
            'note that reads as a link definition' => ["x[^a]\n\n[^a]: javascript:x", "x[^a]\n\n[^a]: javascript:x <!-- -->"],
            'code over lines' => ["`a\n<script>`", '`a <script>`'],
            'code with a fence' => ["`a\n~~~\nb`", "`a ~~~\nb`"],
            'code whose fence would start a line' => ["```a``b\n```", '```a``b ```'],
            'code that would start as a code block' => ["x\n```\na\n ``b`` <b>\n```", "x\n``` a ``b`` <b> ```"],
            'code over lines with a definition' => ["`a\n: <b>`", '`a : <b>`'],
            'code before code over lines' => ["`a\n2. b` `<b>`", '`a 2. b` `<b>`'],
            'code block with a split fence' => ["```\n``\x01`\n<b>\n```", "````\n```\n<b>\n````"],
            'code in a heading' => ["# `a\n# b`", '# `a b`'],
            'title in a link around a link' => ['[[x](u)](v){title="<b>`"}', '[[x](u)](<&#118;> "\<b>\`")'],
            'destination in a link around a link' => ['[[x](u)](b onclick=x)', '[[x](u)](<&#98; onclick=x>)'],
            'link syntax in a title' => ['[a](/u){title="x](javascript:y)"}', '[a](</u> "x\](javascript:y)")'],
            'text after a bare URL' => ['http://a.b<script>', 'http://a.b \<script>'],
            'open tag after a bare URL' => ['https://example.org<Hello there', 'https://example.org \<Hello there'],
            'less-than sign after a bare URL' => ['https://example.org<3', 'https://example.org<3'],
            'escaped text after a bare URL' => ['www.a.b\<script>', 'www.a.b \<script>'],
            'code after a bare URL' => ['http://a.b`<b>`', 'http://a.b `<b>`'],
            'plain code after a bare URL' => ['www.a.b/c`foo`', 'www.a.b/c`foo`'],
            'code after a bare URL from two nodes' => ['[http]{.a}://a.b`<b>`', 'http://a.b `<b>`'],
            'code after code with a URL' => ['`http://a.b`x`c d`', '`http://a.b`x`c d`'],
            'code after a link with markup' => ['[*x*](http://a.b)`c d`', '[**x**](http://a.b)`c d`'],
            'code after an image' => ['![x](http://a.b)`c d`', '![x](http://a.b)`c d`'],
            'code after raw HTML' => ['`<i id="http://x">`{=html}`c d`', '<i id="http://x">`c d`'],
            'code after a link around a link' => ['[[x](u)](http://a.b)`<b>`', '[[x](u)](http://a.b) `<b>`'],
            'text and code after a bare URL' => ['http://a.b<i>`<b>`', 'http://a.b \<i>`<b>`'],
            'tag in text further on' => ['http://a.b`c d` `http://e`<i>', 'http://a.b `c d` `http://e`\<i>'],
            'code of a control character' => ["`\x01`c`<b>`", 'c`<b>`'],
            'link with code after a bare URL' => ['https://example.org[`<b>`](url)', 'https://example.org [`<b>`](url)'],
            'code with a URL after a bare URL' => ['https://a.org`https://b.org`x`<b>`', 'https://a.org `https://b.org`x`<b>`'],
            'marker characters in text' => ["\x03\x03`a`\x05 http://a.b`c` \x08\x04![\x08b\x05](/u\x04) :a:\x07", '`a` http://a.b`c` ![b](/u) :a:'],
            'marker characters in a title and a label' => ["[x](/u){title=\"\x08a\x03\x03\"} y[^\x08a]", '[x](</u> "a") y[^a]'],
            'tag in code further on' => ['http://a.b`c d` e `<b>`', 'http://a.b `c d` e `<b>`'],
            'link in code after a bare URL' => ['http://a.b`c [y](javascript:x)`', 'http://a.b `c [y](javascript:x)`'],
            'code after a link' => ['<http://a.b>`<b>`', '[http://a.b](http://a.b)`<b>`'],
            'line that makes a table' => ["`a | <b>`\n:- | -:", "`a | <b>`\n\\:- | -:"],
            'code in a term and in its description' => [": www.a.b`x y`\n\n  `<b>`", "**www.a.b `x y`**\n: `<b>`"],
            'insert that starts with empty lines' => ["{+\\\n\x01\n`<b>`+}", '<br><ins>`<b>`</ins>'],
            'highlight that starts with a line break' => ["{=\n`<b>`=}", '<mark>`<b>`</mark>'],
        ];
    }

    #[DataProvider('documents')]
    public function testTextStaysText(string $djot, string $markdown): void
    {
        $this->assertSame($markdown . "\n", DjotConverter::markdown()->convert($djot));
    }

    public function testLongCodeNeedsLittleMemory(): void
    {
        $document = (new DjotConverter())->parse('`<b> http://a' . str_repeat(' ', 1000000) . '`');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        (new MarkdownRenderer())->render($document);

        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unchangedDocuments(): array
    {
        return [
            'comparison' => ['a < b, a <5 and a<= c'],
            'arrow' => ['a <- b'],
            'reference' => ["x[^1] (y)\n\n[^1]: note: z"],
            'code over lines' => ["`a\nb`"],
            'code with an arrow and a number' => ["`a\n->b()\n2024\n2. c\n[e]\n: f`"],
            'code over lines with backticks' => ["x ````a\n```b``` c````"],
            'code without content' => ['a ``'],
            'plain code after a bare URL' => ['https://example.org/a&copy;x`a+b`'],
            'plain code with a space after a bare URL' => ['https://example.org`a b`'],
            'line of dashes that is no delimiter row' => ["x `<b>`\n| - a |"],
            'URL before a space' => ['http://a.b < c `d e`'],
            'title' => ['[a](</u> "b & c")'],
            'delimiter-like line without code' => ["a | b\n:- | -:"],
        ];
    }

    #[DataProvider('unchangedDocuments')]
    public function testHarmlessTextIsWrittenAsItIs(string $text): void
    {
        $djot = str_replace('[a](</u> "b & c")', '[a](/u){title="b & c"}', $text);

        $this->assertSame($text . "\n", DjotConverter::markdown()->convert($djot));
    }

    public function testLongRunsOfTextStayFast(): void
    {
        $start = hrtime(true);
        foreach (['<', 'www.', 'http://a<', "`\n`", '<@', '[^a]'] as $part) {
            DjotConverter::markdown()->convert(str_repeat($part, 20000));
        }

        $this->assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }
}
