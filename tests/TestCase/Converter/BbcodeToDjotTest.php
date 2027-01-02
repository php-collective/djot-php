<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\BbcodeToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BbcodeToDjotTest extends TestCase
{
    protected BbcodeToDjot $converter;

    protected function setUp(): void
    {
        $this->converter = new BbcodeToDjot();
    }

    // ==================== Basic Formatting ====================

    public function testBold(): void
    {
        $this->assertSame("*bold text*\n", $this->converter->convert('[b]bold text[/b]'));
    }

    public function testItalic(): void
    {
        $this->assertSame("_italic text_\n", $this->converter->convert('[i]italic text[/i]'));
    }

    public function testUnderline(): void
    {
        $this->assertSame("{+underlined+}\n", $this->converter->convert('[u]underlined[/u]'));
    }

    public function testStrikethrough(): void
    {
        $this->assertSame("{-deleted-}\n", $this->converter->convert('[s]deleted[/s]'));
    }

    public function testSuperscript(): void
    {
        $this->assertSame("E=mc^2^\n", $this->converter->convert('E=mc[sup]2[/sup]'));
    }

    public function testSubscript(): void
    {
        $this->assertSame("H~2~O\n", $this->converter->convert('H[sub]2[/sub]O'));
    }

    public function testNestedFormatting(): void
    {
        $this->assertSame("*_bold italic_*\n", $this->converter->convert('[b][i]bold italic[/i][/b]'));
    }

    public function testSizeStripped(): void
    {
        $this->assertSame("large text\n", $this->converter->convert('[size=20]large text[/size]'));
    }

    public function testColorStripped(): void
    {
        $this->assertSame("red text\n", $this->converter->convert('[color=red]red text[/color]'));
    }

    // ==================== Links ====================

    public function testLinkWithText(): void
    {
        $this->assertSame(
            "[Example](https://example.com)\n",
            $this->converter->convert('[url=https://example.com]Example[/url]'),
        );
    }

    public function testLinkWithoutText(): void
    {
        $this->assertSame(
            "<https://example.com>\n",
            $this->converter->convert('[url]https://example.com[/url]'),
        );
    }

    public function testEmail(): void
    {
        $this->assertSame(
            "<mailto:test@example.com>\n",
            $this->converter->convert('[email]test@example.com[/email]'),
        );
    }

    // ==================== Images ====================

    public function testImage(): void
    {
        $this->assertSame(
            "![](https://example.com/image.jpg)\n",
            $this->converter->convert('[img]https://example.com/image.jpg[/img]'),
        );
    }

    public function testImageWithSize(): void
    {
        $this->assertSame(
            "![](https://example.com/image.jpg)\n",
            $this->converter->convert('[img=100x100]https://example.com/image.jpg[/img]'),
        );
    }

    // ==================== Code ====================

    public function testCodeBlock(): void
    {
        $result = $this->converter->convert("[code]echo 'hello';[/code]");
        $this->assertStringContainsString("```\n", $result);
        $this->assertStringContainsString("echo 'hello';", $result);
    }

    public function testCodeBlockWithLanguage(): void
    {
        $result = $this->converter->convert("[code=php]echo 'hello';[/code]");
        $this->assertStringContainsString("```php\n", $result);
        $this->assertStringContainsString("echo 'hello';", $result);
    }

    public function testInlineCode(): void
    {
        $this->assertSame(
            "Use `print()` function\n",
            $this->converter->convert('Use [c]print()[/c] function'),
        );
    }

    // ==================== Quotes ====================

    public function testQuote(): void
    {
        $result = $this->converter->convert('[quote]This is quoted[/quote]');
        $this->assertStringContainsString('> This is quoted', $result);
    }

    public function testQuoteWithAuthor(): void
    {
        $result = $this->converter->convert('[quote=John]This is quoted[/quote]');
        $this->assertStringContainsString('> This is quoted', $result);
        $this->assertStringContainsString('^ John', $result);
    }

    public function testNestedQuotes(): void
    {
        $bbcode = '[quote=Outer]First level[quote=Inner]Second level[/quote][/quote]';
        $result = $this->converter->convert($bbcode);

        // Both quote authors should be present
        $this->assertStringContainsString('^ Outer', $result);
        $this->assertStringContainsString('^ Inner', $result);
        $this->assertStringContainsString('First level', $result);
        $this->assertStringContainsString('Second level', $result);
        // No unprocessed BBCode tags should remain
        $this->assertStringNotContainsString('[quote', $result);
        $this->assertStringNotContainsString('[/quote]', $result);
    }

    public function testDeeplyNestedQuotes(): void
    {
        $bbcode = '[quote=A]Level 1[quote=B]Level 2[quote=C]Level 3[/quote][/quote][/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ A', $result);
        $this->assertStringContainsString('^ B', $result);
        $this->assertStringContainsString('^ C', $result);
        $this->assertStringContainsString('Level 1', $result);
        $this->assertStringContainsString('Level 2', $result);
        $this->assertStringContainsString('Level 3', $result);
        $this->assertStringNotContainsString('[quote', $result);
        $this->assertStringNotContainsString('[/quote]', $result);
    }

    public function testNestedQuotesWithoutAuthor(): void
    {
        $bbcode = '[quote]Outer[quote]Inner[/quote][/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('> Outer', $result);
        $this->assertStringContainsString('> Inner', $result);
        $this->assertStringNotContainsString('[quote', $result);
        $this->assertStringNotContainsString('[/quote]', $result);
    }

    public function testNestedQuotesWithTextBetween(): void
    {
        $bbcode = 'Before [quote=User]Quote content[/quote] After';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('Before', $result);
        $this->assertStringContainsString('After', $result);
        $this->assertStringContainsString('^ User', $result);
        $this->assertStringContainsString('Quote content', $result);
    }

    public function testMultipleQuotesAtSameLevel(): void
    {
        $bbcode = '[quote=A]First[/quote] text [quote=B]Second[/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ A', $result);
        $this->assertStringContainsString('^ B', $result);
        $this->assertStringContainsString('First', $result);
        $this->assertStringContainsString('Second', $result);
        $this->assertStringContainsString('text', $result);
    }

    public function testQuoteWithComplexAttributes(): void
    {
        // Forum-style quote with date attribute
        $bbcode = '[quote=username date="2024-01-01"]Content[/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ username (2024-01-01)', $result);
        $this->assertStringContainsString('Content', $result);

        // With date and time as separate attributes
        $bbcode = '[quote=username date="2024-01-01" time="12:30"]Content[/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ username (2024-01-01 12:30)', $result);

        // Full forum format with ID, name, and datetime
        $bbcode = '[quote="9" name="superadmin" date="2025-12-06 18:35:26"]Content[/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ superadmin (2025-12-06 18:35:26) #9', $result);

        // With id= attribute instead of bare value
        $bbcode = '[quote id="42" name="admin" date="2024-01-01"]Content[/quote]';
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('^ admin (2024-01-01) #42', $result);
    }

    // ==================== Lists ====================

    public function testUnorderedList(): void
    {
        $bbcode = "[list]\n[*]Item 1\n[*]Item 2\n[/list]";
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('- Item 1', $result);
        $this->assertStringContainsString('- Item 2', $result);
    }

    public function testOrderedList(): void
    {
        $bbcode = "[list=1]\n[*]First\n[*]Second\n[/list]";
        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('1. First', $result);
        $this->assertStringContainsString('2. Second', $result);
    }

    // ==================== Tables ====================

    public function testTable(): void
    {
        $bbcode = <<<'BBCODE'
[table]
[tr][th]Name[/th][th]Age[/th][/tr]
[tr][td]Alice[/td][td]30[/td][/tr]
[/table]
BBCODE;

        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('| Name | Age |', $result);
        $this->assertStringContainsString('|---|---|', $result);
        $this->assertStringContainsString('| Alice | 30 |', $result);
    }

    // ==================== Other Elements ====================

    public function testHorizontalRule(): void
    {
        $this->assertStringContainsString('---', $this->converter->convert('text[hr]more'));
    }

    public function testSpoiler(): void
    {
        $result = $this->converter->convert('[spoiler]Hidden content[/spoiler]');
        $this->assertStringContainsString('::: spoiler', $result);
        $this->assertStringContainsString('Hidden content', $result);
        $this->assertStringContainsString(':::', $result);
    }

    public function testSpoilerWithTitle(): void
    {
        $result = $this->converter->convert('[spoiler=Click to reveal]Hidden[/spoiler]');
        $this->assertStringContainsString('{title="Click to reveal"}', $result);
        $this->assertStringContainsString('::: spoiler', $result);
        $this->assertStringContainsString('Hidden', $result);
    }

    public function testYoutube(): void
    {
        $this->assertSame(
            "![YouTube Video](https://www.youtube.com/watch?v=dQw4w9WgXcQ)\n",
            $this->converter->convert('[youtube]dQw4w9WgXcQ[/youtube]'),
        );
    }

    // ==================== Complex Examples ====================

    public function testComplexPost(): void
    {
        $bbcode = <<<'BBCODE'
[b]Welcome to the Forum![/b]

Here's some [i]important[/i] information:

[list]
[*]Read the rules
[*]Be respectful
[/list]

[quote=Admin]Please follow the guidelines[/quote]

Check out [url=https://example.com]our website[/url].
BBCODE;

        $result = $this->converter->convert($bbcode);

        $this->assertStringContainsString('*Welcome to the Forum!*', $result);
        $this->assertStringContainsString('_important_', $result);
        $this->assertStringContainsString('- Read the rules', $result);
        $this->assertStringContainsString('^ Admin', $result);
        $this->assertStringContainsString('[our website](https://example.com)', $result);
    }

    public function testCaseInsensitive(): void
    {
        $this->assertSame("*BOLD*\n", $this->converter->convert('[B]BOLD[/B]'));
    }

    public function testUnknownTagsPreserved(): void
    {
        // Unknown tags without closing are preserved (safer than stripping everything)
        // Closing tags are stripped
        $this->assertSame("[unknown]content\n", $this->converter->convert('[unknown]content[/unknown]'));
    }

    // ==================== Block Separation ====================

    public function testListHasBlankLineBefore(): void
    {
        // Lists should have blank line before them for proper Djot block separation
        $result = $this->converter->convert('Some text[list][*]item 1[*]item 2[/list]');
        $this->assertStringContainsString("Some text\n\n- item 1", $result);
    }

    public function testOrderedListHasBlankLineBefore(): void
    {
        $result = $this->converter->convert('Intro[list=1][*]First[*]Second[/list]');
        $this->assertStringContainsString("Intro\n\n1. First", $result);
    }

    public function testCodeBlockHasBlankLinesBefore(): void
    {
        $result = $this->converter->convert('Some text[code]echo hello;[/code]More text');
        $this->assertStringContainsString("Some text\n\n```\n", $result);
        $this->assertStringContainsString("```\n\nMore text", $result);
    }

    public function testQuoteHasBlankLineBefore(): void
    {
        $result = $this->converter->convert('Some text[quote]A quote[/quote]More text');
        $this->assertStringContainsString("Some text\n\n> A quote", $result);
    }

    public function testTableHasBlankLineBefore(): void
    {
        $result = $this->converter->convert('Some text[table][tr][td]Cell[/td][/tr][/table]More text');
        $this->assertStringContainsString("Some text\n\n| Cell |", $result);
    }

    public function testCodeLangCannotMintRawHtmlBlock(): void
    {
        // An untrusted [code=..] language of `=html` must NOT become a
        // raw-HTML block; it stays an inert, escaped code block.
        foreach (['[code= =html]<script>alert(1)</script>[/code]', '[code==html]<script>x</script>[/code]'] as $bb) {
            $out = $this->converter->convert($bb);
            $html = (new DjotConverter())->convert($out);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    public function testDeeplyNestedQuotesAreLinearAndCorrect(): void
    {
        // Regression: deeply nested [quote] was O(n^2) (a converter DoS). This
        // completes near-instantly and nesting is preserved.
        $n = 4000;
        $bb = str_repeat('[quote]', $n) . 'x' . str_repeat('[/quote]', $n);
        $out = $this->converter->convert($bb);
        $this->assertStringContainsString('x', $out);
        // A small nested case keeps its structure.
        $small = $this->converter->convert('[quote]a[quote]b[/quote]c[/quote]');
        $this->assertStringContainsString('> > b', $small);
    }

    #[DataProvider('contentProvider')]
    public function testKeepsContentAndStructure(string $bbcode, string $djot): void
    {
        $this->assertSame($djot . "\n", $this->converter->convert($bbcode));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contentProvider(): array
    {
        return [
            'tags in a code block' => ['[code][b]abc[/b][/code]', "```\n[b]abc[/b]\n```"],
            'closing tag in a code block' => ['[code]a[/b] [size=1][/code]', "```\na[/b] [size=1]\n```"],
            'fence and blank lines in a code block' => ["[code]\n  ```\n\n\n  x[/code]", "````\n  ```\n\n\n  x\n````"],
            'tags in inline code' => ['[c]a[b]x_y[/b][/c]', '`a[b]x_y[/b]`'],
            'backtick in inline code' => ['[icode]a`b[/icode]', '``a`b``'],
            'link text that is a tag name' => ['[url=/u]i[/url] and [i]x[/i]', '[i](/u) and _x_'],
            'open code tag before a closed one' => ['[code]a [c]b[/c]', '[code]a `b`'],
            'table header' => ['[table][tr][th]a[/th][td]b[/td][/tr][tr][td]1[/td][td]2[/td][/tr][/table]', "| a | b |\n|---|---|\n| 1 | 2 |"],
            'address with text' => ['[email=a@b.c]m[/email]', '[m](mailto:a@b.c)'],
            'underscores and stars' => ['snake_case_name 2*3*4', 'snake\_case\_name 2\*3\*4'],
            'backticks' => ['`a_b`', '\`a\_b\`'],
            'underscores in URLs' => ['[url=http://a_b_c]x_y[/url] http://a_b_c', '[x\_y](http://a_b_c) <http://a_b_c>'],
            'assignment as link text' => ['[url=/u]a=b[/url]', '[a=b](/u)'],
            'space inside a tag' => ['[b] a [/b]x', '{* a *}x'],
            'pipe in a cell' => ['[table][tr][td]B|C[/td][/tr][/table]', "| B\\|C |\n|---|"],
            'nested list' => ['[list][*]a[list=1][*]b[*]c[/list][*]d[/list]', "- a\n\n  1. b\n  2. c\n- d"],
            'letters' => ['[list=a][*]x[*]y[/list]', "a. x\nb. y"],
            'roman numbers' => ['[list=I][*]x[*]y[/list]', "I. x\nII. y"],
            'list in a quote' => ['[quote][list][*]a[*]b[/list][/quote]', "> - a\n> - b"],
            'quote in a list' => ["[list][*]a[*][quote]q\nr[/quote][/list]", "- a\n- > q\n  > r"],
            'code in a list in a quote' => ["[quote][list][*]a[code]x\ny[/code][/list][/quote]", "> - a\n> \n>   ```\n>   x\n>   y\n>   ```"],
        ];
    }

    #[DataProvider('longProvider')]
    public function testLongInputStaysFast(string $tag, int $times): void
    {
        $seconds = function (int $times) use ($tag): float {
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                $this->converter->convert(str_repeat($tag, $times));
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };

        // Eight times the input: linear work takes about eight times as long, quadratic 64.
        $this->assertLessThan(32, $seconds(8 * $times) / max(0.005, $seconds($times)));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function longProvider(): array
    {
        return [
            // Fewer, since every line is written with up to 100 quote markers.
            'open quotes' => ["[quote]a\n", 500],
            'open spoilers' => ['[spoiler]', 2000],
            'open code' => ['[code=x]', 2000],
            'addresses' => ['[email]a', 2000],
            'URLs' => ['http://a_b', 2000],
        ];
    }

    public function testBareUrlKeepsParenthesesInPairs(): void
    {
        $this->assertSame(
            "<https://en.wikipedia.org/wiki/Foo_(film)>\n",
            $this->converter->convert('https://en.wikipedia.org/wiki/Foo_(film)'),
        );
        $this->assertSame(
            "(see <https://e.x/a_b>), <https://e.x/a_(b_(c))>.\n",
            $this->converter->convert('(see https://e.x/a_b), https://e.x/a_(b_(c)).'),
        );
    }

    public function testSpoilerTitleWithQuotes(): void
    {
        $djot = $this->converter->convert('[spoiler=He said "a_b" \ c]x[/spoiler]');

        $this->assertStringContainsString('<div class="spoiler" title="He said &quot;a_b&quot; \ c">', (new DjotConverter())->convert($djot));
        $this->assertStringContainsString('{title="My title"}', $this->converter->convert('[spoiler="My title"]x[/spoiler]'));
    }

    public function testTextInATableOutsideItsCellsIsKept(): void
    {
        $this->assertSame(
            "intro\n\nfoo\n\n> q\n\n| a | b |\n|---|---|\n",
            $this->converter->convert('[table]intro[tr]foo[td]a[/td][td]b[/td][/tr][quote]q[/quote][/table]'),
        );
        $this->assertSame("a\n", $this->converter->convert('[table][tr][td]a[/td][/table]'));
    }

    public function testTextLikeAPlaceholderStaysText(): void
    {
        $this->assertSame("a \x02L0\x02 `x`\n", $this->converter->convert("a \x02L0\x02 [c]x[/c]"));
    }

    #[DataProvider('keptContentProvider')]
    public function testKeepsContentAndContainers(string $bbcode, string $html): void
    {
        $rendered = (new DjotConverter())->convert($this->converter->convert($bbcode));

        $this->assertSame($html, str_replace("\n", '', $rendered));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function keptContentProvider(): array
    {
        return [
            'cells that look like merge markers' => [
                '[table][tr][td]Name[/td][td]Op[/td][/tr][tr][td]Less[/td][td]<[/td][/tr][tr][td]Power[/td][td][align=center]^[/align][/td][/tr][/table]',
                '<table><tr><th>Name</th><th>Op</th></tr><tr><td>Less</td><td>&lt;</td></tr><tr><td>Power</td><td>^</td></tr></table>',
            ],
            'brackets and markup beside a lone marker' => [
                '[table][tr][td]a[/td][/tr][tr][td][1] <[/td][/tr][tr][td][sub]<[/sub][/td][/tr][/table]',
                '<table><tr><th>a</th></tr><tr><td>[1] &lt;</td></tr><tr><td><sub>&lt;</sub></td></tr></table>',
            ],
            'rule at the start of an item' => ['[list][*][hr]b[*]c[/list]', '<ul><li><hr><p>b</p></li><li><p>c</p></li></ul>'],
            'placeholder' => ['Hello {name}, [b]{x}[/b]!', '<p>Hello {name}, <strong>{x}</strong>!</p>'],
            'brace markup of Djot' => ['{-a-} [s]a-} b[/s]', '<p>{-a-} <del>a-} b</del></p>'],
            'placeholder in a spoiler title' => ['[spoiler={t}]a[/spoiler]', '<div class="spoiler" title="{t}"><p>a</p></div>'],
            'parenthesis in a link' => ['[url=https://example.org/a)b]Store[/url]', '<p><a href="https://example.org/a)b">Store</a></p>'],
            'parenthesis in an image' => ['[img]https://example.org/a)b.jpg[/img]', '<p><img alt="" src="https://example.org/a)b.jpg"></p>'],
            'parentheses in pairs' => ['[url=https://example.org/a_(b)]Store[/url]', '<p><a href="https://example.org/a_(b)">Store</a></p>'],
            'rule in a quote' => ['[quote]first[hr]second[/quote]', '<blockquote><p>first</p><hr><p>second</p></blockquote>'],
            'rule in text' => ['first[hr]second', '<p>first</p><hr><p>second</p>'],
            'spoilers in a list' => [
                '[list][*]a[*][spoiler]b[/spoiler][*][spoiler=T]c[/spoiler][/list]',
                '<ul><li>a</li><li><div class="spoiler"><p>b</p></div></li><li><div class="spoiler" title="T"><p>c</p></div></li></ul>',
            ],
            'table in a quote' => [
                '[quote][table][tr][td]Name[/td][/tr][tr][td]Sam[/td][/tr][/table][/quote]',
                '<blockquote><table><tr><th>Name</th></tr><tr><td>Sam</td></tr></table></blockquote>',
            ],
            'quote and list in a spoiler' => [
                '[spoiler][quote]q[/quote][list][*]1[*]2[/list][/spoiler]',
                '<div class="spoiler"><blockquote><p>q</p></blockquote><ul><li>1</li><li>2</li></ul></div>',
            ],
        ];
    }
}
