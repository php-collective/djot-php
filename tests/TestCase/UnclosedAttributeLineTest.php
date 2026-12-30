<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Parser\Utility\AttributeParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A line that opens an attribute block left open at its end ends a heading, list item or
 * block quote instead of continuing it lazily. Expected output is djot.js output.
 */
class UnclosedAttributeLineTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'unclosed class after heading' => [
                "# h\n{.c\nx\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>{.c\nx</p>\n</section>\n",
            ],
            'unclosed class after list item' => [
                "- a\n{.c\nx\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>{.c\nx</p>\n",
            ],
            'unclosed class after quote' => [
                "> q\n{.c\nx\n",
                "<blockquote>\n<p>q</p>\n</blockquote>\n<p>{.c\nx</p>\n",
            ],
            'unclosed class inside the outer item of a marker-line sublist' => [
                "- - a\n\n  - b\n {.c\n- c\n",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<p>b</p>\n</li>\n</ul>\n{.c\n</li>\n<li>\nc\n</li>\n</ul>\n",
            ],
            'unclosed class after plain paragraph stays lazy' => [
                "p\n{.c\nx\n",
                "<p>p\n{.c\nx</p>\n",
            ],
            'key without value keeps quote lazy' => [
                "> q\n{key\nx\n",
                "<blockquote>\n<p>q\n{key\nx</p>\n</blockquote>\n",
            ],
            'closed attribute in quote keeps lazy text' => [
                "> q\n{.c} x\ny\n",
                "<blockquote>\n<p>q\n x\ny</p>\n</blockquote>\n",
            ],
            'nbsp after id ends id, bare key keeps quote lazy' => [
                "> hi\n{#a\u{00A0}bare\nlazy\n",
                "<blockquote>\n<p>hi\n{#a\u{00A0}bare\nlazy</p>\n</blockquote>\n",
            ],
            'em space after id then class ends quote' => [
                "> hi\n{#a\u{2003}.c\nlazy\n",
                "<blockquote>\n<p>hi</p>\n</blockquote>\n<p>{#a\u{2003}.c\nlazy</p>\n",
            ],
            'form feed between attributes keeps quote lazy' => [
                "> hi\n{ \f.c\nlazy\n",
                "<blockquote>\n<p>hi\n{ \f.c\nlazy</p>\n</blockquote>\n",
            ],
            'nbsp between attributes keeps quote lazy' => [
                "> hi\n{ \u{00A0}.c\nlazy\n",
                "<blockquote>\n<p>hi\n{ \u{00A0}.c\nlazy</p>\n</blockquote>\n",
            ],
            'tab after class ends quote' => [
                "> hi\n{.c\t\nlazy\n",
                "<blockquote>\n<p>hi</p>\n</blockquote>\n<p>{.c\t\nlazy</p>\n",
            ],
            'failed attribute inside list item keeps code span' => [
                "- {.x\n  a `b\n  {.c}\n  d`\n",
                "<ul>\n<li>\n{.x\na <code>b\n{.c}\nd</code>\n</li>\n</ul>\n",
            ],
            'unclosed class after nested list' => [
                "- a\n\n  - b\n{.c\nx\n",
                "<ul>\n<li>\na\n<ul>\n<li>\nb\n</li>\n</ul>\n</li>\n</ul>\n<p>{.c\nx</p>\n",
            ],
            'unclosed class after list on the marker line' => [
                "- - a\n\n  - b\n{.c\nx\n",
                "<ul>\n<li>\n<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<p>b</p>\n</li>\n</ul>\n</li>\n</ul>\n<p>{.c\nx</p>\n",
            ],
            'fence after multi-line attributes of a heading in a list item' => [
                "- # h\n  {.a\n   .b}\n  ```\n  x\ny\n",
                "<ul>\n<li>\n<h1 id=\"h\">h</h1>\n<pre class=\"a b\"><code>x\n</code></pre>\n</li>\n</ul>\n<p>y</p>\n",
            ],
            'empty multi-line attribute block' => [
                "# h\n\n{ \n  }\nx\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>x</p>\n</section>\n",
            ],
            'comment closed by bare brace after list' => [
                "- a\n{% hidden\n  comment}\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n",
            ],
        ];
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($input));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function lineCases(): array
    {
        return [
            'not a brace' => ['x {.c', false],
            'empty' => ['', false],
            'bare brace' => ['{', true],
            'space then comment' => ['{ %x', true],
            'open class' => ['{.c', true],
            'open id' => ['{#a', true],
            'id then space' => ['{#a ', true],
            'closed' => ['{.c}', false],
            'closed empty' => ['{ }', false],
            'open comment' => ['{%x', false],
            'comment closed by brace' => ['{%x}', false],
            'comment then class' => ['{%x% .c', false],
            'key at line end' => ['{key', false],
            'key with equals at line end' => ['{key=', false],
            'bare value' => ['{k=v', true],
            'open quoted value' => ['{k="v', true],
            'escaped quote stays open' => ['{k="v\\"', true],
            'closed quoted value' => ['{k="v" .c', true],
            'invalid start' => ['{!', false],
            'invalid class char' => ['{.c!', false],
            'invalid id char' => ['{#a,', false],
            'invalid value start' => ['{k=!', false],
            'form feed between attributes' => ["{\f.c", false],
            'vertical tab after class' => ["{.c\v.d", true],
            'nbsp between attributes' => ["{\u{00A0}.c", false],
            'nbsp after id' => ["{#a\u{00A0}.c", true],
            'nbsp after id then bare key' => ["{#a\u{00A0}bare", false],
            'em space after class' => ["{.c\u{2003}.d", true],
            'ideographic space after bare value' => ["{k=v\u{3000}.d", true],
            'bom after id' => ["{#a\u{FEFF}.c", true],
            'non-space multibyte in id' => ["{#\u{00E4}", true],
            'non-space multibyte in class' => ["{.\u{00E4}", false],
            'lone lead byte in id' => ["{#a\xC2", true],
        ];
    }

    #[DataProvider('lineCases')]
    public function testOpensUnclosedBlock(string $line, bool $expected): void
    {
        $this->assertSame($expected, AttributeParser::opensUnclosedBlock($line));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function openLineCases(): array
    {
        return [
            'comment after a heading' => [
                "# h\n{.c % note\n  %}\ntext\n",
                '<section id="h"><h1>h</h1><p class="c">text</p></section>',
            ],
            'bare brace after a quote' => [
                "> h\n{\n .c}\ntext\n",
                '<blockquote><p>h</p></blockquote><p class="c">text</p>',
            ],
            'quoted value after a list' => [
                "- h\n{.c x=\"a\n  b\"}\ntext\n",
                '<ul><li>h</li></ul><p class="c" x="a b">text</p>',
            ],
            'later lines of an open value stay text' => [
                "# h\n{k=\"v\n- item\n- v\"}\n",
                '<section id="h"><h1>h</h1><p>{k=“v- item- v”</p></section>',
            ],
            'later lines of an open comment stay text' => [
                "- a\n\n  - b\n{.c % note\n- item\n- %}\n",
                '<ul><li>a<ul><li>b</li></ul></li></ul><p>{.c % note- item- %}</p>',
            ],
            'attributes in the outer item of a marker line sublist' => [
                "- - a\n\n  - b\n {.c\n  .d}\ntail\n",
                '<ul><li><ul><li><p>a</p></li><li><p>b</p></li></ul></li></ul><p>tail</p>',
            ],
        ];
    }

    #[DataProvider('openLineCases')]
    public function testOpenAttributeLineEndsTheBlockAbove(string $djot, string $expected): void
    {
        $html = (new DjotConverter())->convert($djot);

        $this->assertSame($expected, preg_replace('/\s*\n\s*/', '', $html));
    }

    public function testCommentEndedByBareBraceKeepsLaterText(): void
    {
        $html = (new DjotConverter())->convert("# h\n{% first\n  end}\n  visible\n  {% second %}\n");

        $this->assertStringContainsString('visible', $html);
    }

    public function testKeyCharactersIgnoreLocale(): void
    {
        $previous = setlocale(LC_CTYPE, '0');
        if (setlocale(LC_CTYPE, 'en_US.latin1', 'en_US.ISO-8859-1', 'de_DE.ISO-8859-1', 'en_US.ISO8859-1') === false) {
            $this->markTestSkipped('No Latin-1 locale available.');
        }
        try {
            $this->assertFalse(AttributeParser::opensUnclosedBlock("{.\u{00FA}"));
        } finally {
            setlocale(LC_CTYPE, (string)$previous);
        }
    }
}
