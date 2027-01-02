<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlToDjotStructureTest extends TestCase
{
    #[DataProvider('provider')]
    public function testKeepsContentAndStructure(string $html, string $djot, string $contained): void
    {
        $result = (new HtmlToDjot())->convert($html);

        $this->assertSame($djot, rtrim($result, "\n"));
        $this->assertStringContainsString($contained, str_replace("\n", '', (new DjotConverter())->convert($result)));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provider(): array
    {
        return [
            'list right inside a list' => [
                '<ul><li>a</li><ul><li>b</li></ul><li>c</li></ul>',
                "- a\n\n  - b\n- c",
                '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>',
            ],
            'list first inside a list' => ['<ul><ul><li>b</li></ul></ul>', "- \n\n  - b", '<ul><li><ul><li>b</li></ul></li></ul>'],
            'text and blocks right inside a list' => [
                '<ul>t <b>u</b><li>a</li><blockquote>q</blockquote></ul>',
                "- t *u*\n- a\n- \n  > q",
                '<ul><li>t <strong>u</strong></li><li>a</li><li><blockquote><p>q</p></blockquote></li></ul>',
            ],
            'link around blocks' => [
                '<a href="u" id="i"><h2>T</h2><p>p <b>q</b></p></a>',
                "## [T](u){#i}\n\n[p *q*](u)",
                '<p><a href="u">p <strong>q</strong></a></p>',
            ],
            'text in a table outside its cells' => ['<table>x<tr><td>a</td><p>y</p></tr></table>', "x\n\ny\n\n| a |", '<p>x</p><p>y</p><table><tr><td>a</td></tr></table>'],
            'form around rows' => ['<table><form><tr><td>a</td></tr></form></table>', '| a |', '<table><tr><td>a</td></tr></table>'],
            'groups in a definition list' => [
                '<dl><div><dt>a</dt><dd>b</dd></div><div><dt>c</dt><dd>d</dd></div></dl>',
                ": a\n\n  b\n\n: c\n\n  d",
                '<dl><dt>a</dt><dd><p>b</p></dd><dt>c</dt><dd><p>d</p></dd></dl>',
            ],
            'list in a term, and text outside it' => [
                '<dl><dt>a<ul><li>x</li></ul></dt>y</dl>',
                ": a\n\n  - x\n\n  y",
                '<dl><dt>a</dt><dd><ul><li>x</li></ul><p>y</p></dd></dl>',
            ],
            'NUL in a tag' => ["<p>a</p><p title=\"x\0y\">b</p><p>c</p>", "a\n\n{title=xy}\nb\n\nc", '<p>a</p><p title="xy">b</p><p>c</p>'],
            'noncharacter in a tag' => ["<p title=\"x\u{FFFF}y\">b</p><p>c</p>", "{title=xy}\nb\n\nc", '<p title="xy">b</p><p>c</p>'],
            'empty element in a definition list' => ['<dl><dt>a</dt><dd>b</dd><p></p><dt>c</dt><dd>d</dd></dl>', ": a\n\n  b\n\n: c\n\n  d", '<dl><dt>a</dt><dd><p>b</p></dd><dt>c</dt><dd><p>d</p></dd></dl>'],
            'declared charset' => ["<meta charset=\"iso-8859-1\"><p>\xE9</p>", "\u{E9}", "<p>\u{E9}</p>"],
            'declared charset of a text in UTF-8' => ["<meta charset=\"iso-8859-1\"><p>\u{E9}</p>", "\u{E9}", "<p>\u{E9}</p>"],
            'unknown declared charset' => ["<meta charset=\"x-none\"><p>\xE9</p>", "\u{E9}", "<p>\u{E9}</p>"],
            'charset in a textarea' => [
                "<p>\u{E9}</p><textarea><meta charset=windows-1252></textarea>",
                "\u{E9}\n\n\\<meta charset=windows-1252>",
                "<p>\u{E9}</p><p>&lt;meta charset=windows-1252&gt;</p>",
            ],
            'escape byte in a text in UTF-8' => ["<meta charset=iso-8859-1><!-- \x1B --><p>\u{E9}</p>", "\u{E9}", "<p>\u{E9}</p>"],
            'declared Latin-1 with bytes that look like UTF-8' => [
                "<meta charset=iso-8859-1><p>CAF\xC9\xA1 caf\xE9</p>",
                "CAF\u{C9}\u{A1} caf\u{E9}",
                "<p>CAF\u{C9}\u{A1} caf\u{E9}</p>",
            ],
            'invalid byte in a tag' => ["<p>\u{E9}</p><p \xE9>b\xE9</p>", "\u{E9}\n\nb\u{E9}", "<p>\u{E9}</p><p>b\u{E9}</p>"],
            'link around blocks in a paragraph' => [
                '<p><a href="u"><h2>T</h2><p>x</p></a></p>',
                "## [T](u)\n\n[x](u)",
                '<p><a href="u">x</a></p>',
            ],
            'link around a div and an empty element' => ['<a href="u"><span></span><div>x</div></a>', '[x](u)', '<p><a href="u">x</a></p>'],
            'bold around divs' => ['<b><div>a</div><div>b</div></b>', "*a*\n\n*b*", '<p><strong>a</strong></p><p><strong>b</strong></p>'],
            'div after an inline element' => [
                '<a href="u">a</a><div class="x">y</div>',
                "[a](u)\n\n::: x\ny\n:::",
                '<p><a href="u">a</a></p><div class="x"><p>y</p></div>',
            ],
            'block after a list in a definition' => [
                "<dl>\n<dt>T</dt>\n<dd>\n<ul>\n<li>l</li>\n</ul>\n<p>p</p>\n</dd>\n</dl>",
                ": T\n\n  - l\n\n  p",
                '<dd><ul><li>l</li></ul><p>p</p></dd>',
            ],
            'type of a nested list' => ['<ol><li>x<ol type="a"><li>y</li></ol></li></ol>', "1. x\n\n  a. y", '<ol><li>x<ol type="a"><li>y</li></ol></li></ol>'],
            'class of a nested list' => ['<ul><li>x<ul class="k"><li>y</li></ul></li></ul>', "- x\n\n  {.k}\n  - y", '<ul class="k">'],
            'number in parentheses' => ['<ol data-marker="()"><li>a</li><li>b</li></ol>', "(1) a\n(2) b", '<ol><li>a</li><li>b</li></ol>'],
            'attributes of a rule' => ['<hr class="x">', "{.x}\n---", '<hr class="x">'],
            'block in a tight list' => [
                '<ul><li>a</li><li><blockquote>q</blockquote></li></ul>',
                "- a\n- \n  > q",
                '<ul><li>a</li><li><blockquote><p>q</p></blockquote></li></ul>',
            ],
            'checked box in a paragraph' => [
                '<ul class="task-list"><li><p><input type="checkbox" checked> Done</p></li></ul>',
                "- [x] Done\n\n      {}",
                'checked=""',
            ],
            'attributes of a figure' => [
                '<figure id="pic"><img src="a" alt="A"><figcaption>Title</figcaption></figure>',
                "![A](a){#pic}\n^ Title",
                '<figure id="pic">',
            ],
            'attributes of a figure and its quote' => [
                '<figure id="f" class="a"><blockquote class="b">q</blockquote><figcaption>T</figcaption></figure>',
                "{#f .a}\n{.b}\n> q\n^ T",
                '<figure id="f" class="a b">',
            ],
        ];
    }

    public function testTrustedSourceIsDecodedOnce(): void
    {
        $djot = "``` html\n&amp;\n```\n";
        $html = (new DjotConverter(roundTripMode: true))->convert($djot);

        $this->assertSame($djot, (new HtmlToDjot(trustedRoundTrip: true))->convert($html));
    }

    #[DataProvider('deepProvider')]
    public function testDeepNestingKeepsText(string $open): void
    {
        foreach ([60, 130, 1000] as $depth) {
            $djot = (new HtmlToDjot())->convert(str_repeat($open, $depth) . 'inner<p>after</p>');

            $this->assertStringContainsString('inner', $djot);
            $this->assertStringContainsString('after', $djot);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deepProvider(): array
    {
        return [
            'lists' => ['<ul><li>'],
            'tables' => ['<table><tr><td>'],
            'tables with a body' => ['<table><tbody><tr><td>'],
            'tables without cells' => ['<table>'],
            'descriptions' => ['<dl><dd>'],
            'terms' => ['<dl><dt>'],
        ];
    }

    public function testDropsAttributesPastTheLimit(): void
    {
        $html = '<p';
        for ($i = 0; $i < 3000; $i++) {
            $html .= ' a' . $i . '="x>"';
        }
        $djot = (new HtmlToDjot())->convert($html . '>b</p><p>c</p>');

        $this->assertStringContainsString('a999=', $djot);
        $this->assertStringNotContainsString('a1000=', $djot);
        $this->assertStringEndsWith("b\n\nc\n", $djot);
    }

    public function testLinkAroundCodeKeepsItsDestination(): void
    {
        $converter = new HtmlToDjot();

        $this->assertSame("```\nabc\n```\n\n[/docs](/docs)\n", $converter->convert('<a href="/docs"><pre>abc</pre></a>'));
        $this->assertSame("[x ](/docs)\n\n```\nabc\n```\n", $converter->convert('<a href="/docs">x <pre>abc</pre></a>'));
    }

    public function testSpacesBetweenStrayInlineElementsOfAList(): void
    {
        $converter = new HtmlToDjot();

        $this->assertSame("- first last\n", $converter->convert('<ul><span>first</span> <span>last</span></ul>'));
        $this->assertSame("- a\n- _b_ *c*\n- d\n", $converter->convert('<ul><li>a</li> <i>b</i> <b>c</b> <li>d</li></ul>'));
    }

    public function testCharactersThatHoldTheByteOfALineBreak(): void
    {
        $converter = new HtmlToDjot();

        // U+2205 and U+00C5 end in the byte 0x85.
        $this->assertSame("$`A = \u{2205}`\n", $converter->convert("<span class=\"math inline\">\\(A = \u{2205}\\)</span>"));
        $this->assertSame("- \u{2205} a\n\n  \u{C5} b\n", $converter->convert("<ul><li>\u{2205} a<p>\u{C5} b</p></li></ul>"));
        $this->assertSame("| a |\n^ \u{2205} x\n", $converter->convert("<table><caption>\u{2205} x</caption><tr><td>a</td></tr></table>"));
    }

    public function testListStartAtTheIntegerLimit(): void
    {
        $djot = (new HtmlToDjot())->convert('<ol start="' . PHP_INT_MAX . '"><li>a</li><li>b</li></ol>');

        $this->assertSame((PHP_INT_MAX - 1) . ". a\n" . PHP_INT_MAX . ". b\n", $djot);
        $this->assertSame(PHP_INT_MAX . ". a\n", (new HtmlToDjot())->convert('<ol start="' . PHP_INT_MAX . '"><li>a</li></ol>'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mathProvider(): array
    {
        return [
            'inline' => ['a $`x^2` b'],
            'display' => ['$$`x < y`'],
            'class and attributes' => ['$`x`{#b .a k=v}'],
            'the class again' => ['$`x`{.math .inline}'],
            'backtick' => ['$``a`b``'],
            'backticks at the ends' => ['$`` `x` ``'],
            'delimiter inside' => ['$`a\)b`'],
            'after a dollar sign' => ['c ${}$`x`'],
            'before code' => ['$`x`{}`y`'],
            'in emphasis' => ['*$`x`*'],
            'in a table' => ["| \$`a|b` | c |\n|---|---|\n| \$\$`d` | e |"],
        ];
    }

    #[DataProvider('mathProvider')]
    public function testRenderedMathStaysMath(string $djot): void
    {
        $this->assertSame($djot . "\n", (new HtmlToDjot())->convert((new DjotConverter())->convert($djot)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noMathProvider(): array
    {
        return [
            'delimiters of the other kind' => ['<span class="math inline">\[x\]</span>'],
            'no delimiters' => ['<span class="math display">x</span>'],
            'text after the delimiter' => ['<span class="math inline">\(x\) y</span>'],
            'markup inside' => ['<span class="math inline">\(<em>x</em>\)</span>'],
            'empty' => ['<span class="math inline">\(\)</span>'],
            'other class first' => ['<span class="big math inline">\(x\)</span>'],
            'class alone' => ['<span class="math">\(x\)</span>'],
        ];
    }

    #[DataProvider('noMathProvider')]
    public function testOtherSpansDoNotBecomeMath(string $span): void
    {
        $djot = (new HtmlToDjot())->convert('<p>' . $span . '</p>');

        $this->assertStringNotContainsString('$', $djot);
        $this->assertSame('<p>' . $span . "</p>\n", (new DjotConverter())->convert($djot));
    }

    public function testBackticksAtTheEndsOfMath(): void
    {
        $this->assertSame("\$`` `x` ``\n", (new HtmlToDjot())->convert('<span class="math inline">\(`x`\)</span>'));
        $this->assertSame("\$\$`a b`\n", (new HtmlToDjot())->convert("<span class=\"math display\">\\[a\nb\\]</span>"));
    }

    #[DataProvider('charsetProvider')]
    public function testDecodesDeclaredCharset(string $html, string $djot, string $result): void
    {
        if (!function_exists('iconv')) {
            $this->markTestSkipped('Needs ext-iconv.');
        }

        $this->testKeepsContentAndStructure($html, $djot, $result);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function charsetProvider(): array
    {
        return [
            'declared charset in http-equiv' => [
                "<meta http-equiv=\"Content-Type\" content=\"text/html; charset=windows-1252\"><p>\x80 \xE9</p>",
                "\u{20AC} \u{E9}",
                "<p>\u{20AC} \u{E9}</p>",
            ],
            'declared multibyte charset' => ["<meta charset=\"shift_jis\"><p>\x82\xA0</p>", "\u{3042}", "<p>\u{3042}</p>"],
            'declared 7-bit charset' => ["<meta charset=\"iso-2022-jp\"><p>\x1B\$B\$\"\x1B(B</p>", "\u{3042}", "<p>\u{3042}</p>"],
            'charset in a comment' => [
                "<!-- <meta charset=shift_jis> --><meta charset=windows-1252><p>\x80</p>",
                "\u{20AC}",
                "<p>\u{20AC}</p>",
            ],
            'charset beside other attributes' => [
                "<meta data-charset=iso-8859-1 title=\"a < b\" charset=windows-1252><p>\x80</p>",
                "\u{20AC}",
                "<p>\u{20AC}</p>",
            ],
            'quoted charset in http-equiv' => [
                "<meta http-equiv=\"Content-Type\" content='text/html; charset=\"windows-1252\"'><p>\x80</p>",
                "\u{20AC}",
                "<p>\u{20AC}</p>",
            ],
            'quotes inside the charset' => ["<meta charset=\" 'windows-1252' \"><p>\x80</p>", "\u{20AC}", "<p>\u{20AC}</p>"],
            'character reference in the charset' => ["<meta charset=\"windows&#45;1252\"><p>\x80</p>", "\u{20AC}", "<p>\u{20AC}</p>"],
            'alias of a 7-bit charset' => ["<meta charset=csISO2022JP><p>\x1B\$B\$\"\x1B(B</p>", "\u{3042}", "<p>\u{3042}</p>"],
        ];
    }

    public function testColonsInCodeDoNotLengthenDivFences(): void
    {
        $html = str_repeat('<div class="a">', 3) . '<pre><code>:::::::</code></pre>' . str_repeat('</div>', 3);

        $this->assertSame(
            "::::: a\n:::: a\n::: a\n```\n:::::::\n```\n:::\n::::\n:::::\n",
            (new HtmlToDjot())->convert($html),
        );
    }

    public function testKeepsCheckboxesInOrderedLists(): void
    {
        $convert = static fn (string $html): string => (new HtmlToDjot())->convert($html);

        $this->assertSame("1. \\[x\\] Pack\n2. \\[ \\] Ship\n3. x\n", $convert('<ol><li><input type="checkbox" checked>Pack</li><li><input type="checkbox"> Ship</li><li>x</li></ol>'));
        $this->assertSame("1. \\[x\\] Pack\n\n   more\n", $convert('<ol><li><p><input type="checkbox" checked> Pack</p><p>more</p></li></ol>'));
        $this->assertSame("1. \\[x\\]\n\n   ```\n   x\n   ```\n", $convert('<ol><li><input type="checkbox" checked><pre><code>x</code></pre></li></ol>'));
        $this->assertStringStartsWith("1. \\[ \\]\n", $convert('<ol><li><input type="checkbox"><ul><li>n</li></ul><p>after</p></li></ol>'));
        $this->assertSame("1. \\[ \\]\n\n  - n\n", $convert('<ol><li><input type="checkbox"><ul><li>n</li></ul></li></ol>'));
    }

    public function testKeepsTheIdsOfASectionAndItsHeading(): void
    {
        foreach (['intro', 'Intro'] as $id) {
            $djot = (new HtmlToDjot())->convert("<section id=\"$id\"><h2 id=\"start\" class=\"k\">Intro</h2><p>a</p></section><p>b</p>");

            $this->assertSame(
                "<div id=\"$id\">\n<h2 id=\"start\" class=\"k\">Intro</h2>\n<p>a</p>\n</div>\n<p>b</p>\n",
                (new DjotConverter())->convert($djot),
            );
        }
        $this->assertStringNotContainsString(':::', (new HtmlToDjot())->convert('<section id="a"><h2 id="a">Intro</h2></section>'));
    }

    public function testKeepsTheErrorSettingOfLibxml(): void
    {
        $previous = libxml_use_internal_errors(false);
        try {
            foreach ([false, true] as $setting) {
                libxml_use_internal_errors($setting);
                (new HtmlToDjot())->convert('<p>Hello</b></p>');

                $this->assertSame($setting, libxml_use_internal_errors());
            }
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    public function testLongInlineContentTakesLinearTime(): void
    {
        $seconds = static function (int $count): float {
            $html = '<div>' . str_repeat('<b>Station 12</b> Wind from the north at 10 km/h, pressure 1014 hPa, air temperature 18 degrees.<br>', $count) . '</div>';
            $converter = new HtmlToDjot();
            $before = getrusage();
            $converter->convert($html);
            $after = getrusage();

            return $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'] + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6;
        };
        $seconds(100);

        // Sixteen times the input: linear work takes about 16 times as long, copies of the text about 60.
        $this->assertLessThan(32, $seconds(16000) / max(0.001, $seconds(1000)));
    }
}
