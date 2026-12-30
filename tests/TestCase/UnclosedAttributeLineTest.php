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
            'unclosed class after plain paragraph stays lazy' => [
                "p\n{.c\nx\n",
                "<p>p\n{.c\nx</p>\n",
            ],
            'multi-line comment after heading' => [
                "# h\n{%x\n y%}\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'unclosed quoted value after heading' => [
                "# h\n{k=\"v\nx\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>{k=\u{201C}v\nx</p>\n</section>\n",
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
            'comment closed by bare brace after list' => [
                "- a\n{% hidden\n  comment}\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n",
            ],
            'comment closed by bare brace' => [
                "{% hidden\n  comment}\nx\n",
                "<p>x</p>\n",
            ],
            'comment closed by bare brace on a later line' => [
                "{% a\n b\n  c}\n# h\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'unindented closer after heading stays text' => [
                "# h\n{k=\"v\n## Next\"}\nbody\n",
                "<section id=\"h\">\n<h1>h</h1>\n<p>{k=\u{201C}v\n## Next\u{201D}\nbody</p>\n</section>\n",
            ],
            'unindented closer stays text' => [
                "{#a\n.c}\nx\n",
                "<p>{#a\n.c}\nx</p>\n",
            ],
            'unindented closer with text after' => [
                "{#a\n.c} x\n",
                "<p>{#a\n.c} x</p>\n",
            ],
            'unindented comment closer stays text' => [
                "{ \n%}\nx\n",
                "<p>{ \n%}\nx</p>\n",
            ],
            'empty multi-line attribute block after list' => [
                "- a\n{ \n  }\nx\n",
                "<ul>\n<li>\na\n</li>\n</ul>\n<p>x</p>\n",
            ],
            'indented closer is an attribute block' => [
                "{#a\n .c}\nx\n",
                "<p id=\"a\" class=\"c\">x</p>\n",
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
            'open class' => ['{.c', true],
            'open id' => ['{#a', true],
            'id then space' => ['{#a ', true],
            'closed' => ['{.c}', false],
            'closed empty' => ['{ }', false],
            'open comment' => ['{%x', true],
            'comment closed by brace' => ['{%x}', false],
            'comment then class' => ['{%x% .c', true],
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
     * @return array<string, array{array<string>, int|null}>
     */
    public static function commentBlockCases(): array
    {
        return [
            'closed by bare brace' => [['{% a', '  b}'], 2],
            'closed by comment closer and brace' => [['{% a', '  b %}'], 2],
            'unindented continuation' => [['{% a', 'b}'], null],
            'blank continuation' => [['{% a', '  '], null],
            'text after closing brace' => [['{% a', '  b} x'], null],
            'attribute after comment' => [['{% a %.c', '  }'], null],
            'never closed' => [['{% a', '  b'], null],
            'not a brace' => [['x'], null],
        ];
    }

    /**
     * @param array<string> $lines
     * @param int|null $expected
     */
    #[DataProvider('commentBlockCases')]
    public function testCommentBlockLength(array $lines, ?int $expected): void
    {
        $this->assertSame($expected, AttributeParser::commentBlockLength($lines, 0));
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
