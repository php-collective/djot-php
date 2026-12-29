<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Round-trip stability for the DEFAULT DjotConverter output (no round-trip
 * annotations), i.e. the path a WYSIWYG/HTML-serializing tool exercises:
 *
 *   Djot -> HTML (pass 1) -> Djot -> HTML (pass 2)
 *
 * HTML stability (pass 1 === pass 2) is the meaningful fidelity signal: the
 * intermediate Djot text is allowed to be normalized as long as it renders to
 * the same HTML.
 */
class HtmlToDjotDefaultRoundTripTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function stableCases(): array
    {
        return [
            'image in link' => ['[![alt](/i.png)](https://x.com)'],
            'non-ASCII image alt' => ['![Ångström … ą](/u)'],
            'symbols, dashes and quotes in image alt' => ['![12\\:30\\:45 –— \\"q\\" a...b](/u)'],
            'escaped punctuation and code in image alt' => ['![a\\`b \\*c\\* `d_e` \\{f\\}](/u)'],
            'literal bracket in link label' => ['[a]b](https://x.com)'],
            'footnote' => ["Text[^1]\n\n[^1]: note"],
            'footnote in list' => ["- item[^1]\n\n[^1]: note"],
            'loose unordered list' => ["- one\n\n- two"],
            'loose ordered list' => ["1. one\n\n2. two"],
            'tight list' => ["- one\n- two"],
            'explicit heading id' => ["{#myid}\n# Heading"],
            'explicit id on punctuation heading' => ["{#custom}\n# !!!"],
            'auto heading id' => ['# Heading'],
            'letter list marker as text' => ['A\\. Smith'],
            'roman list marker as text' => ['iv\\. x'],
            'parenthesized list marker as text' => ['\\(1) x'],
            'letter list marker in a term' => [": A\\. Smith\n\n  w"],
            'leading pipe in a term' => [": \\|x|\n\n  w"],
            'transliterated heading id' => ['# Über café'],
        ];
    }

    #[DataProvider('stableCases')]
    public function testDefaultRoundTripIsHtmlStable(string $djot): void
    {
        $toHtml = new DjotConverter(xhtml: true);
        $toDjot = new HtmlToDjot();

        $html1 = $toHtml->convert($djot);
        $djot2 = $toDjot->convert($html1);
        $html2 = (new DjotConverter(xhtml: true))->convert($djot2);

        $this->assertSame($html1, $html2, 'Round-trip changed the rendered HTML. Intermediate Djot: ' . $djot2);
    }

    public function testNewlineInImageAltBecomesSpace(): void
    {
        $this->assertSame("- ![a b](/u)\n", (new HtmlToDjot())->convert("<ul><li><img alt=\"a\nb\" src=\"/u\"></li></ul>"));
    }

    /**
     * A collapsed reference image keeps its earlier output (its label is the alt;
     * keeping it a reference with such an alt is a separate problem), except that
     * an alt with a backtick is escaped and its label written out. An explicit label is separate from
     * the alt, which is escaped as for inline images.
     *
     * @return array<string, array{string, string}>
     */
    public static function referenceImageCases(): array
    {
        return [
            'collapsed' => ['<p><img alt="logo" src="/a)b" data-djot-ref=""></p>', "![logo][]\n\n[logo]: /a)b\n"],
            'collapsed with a title' => ['<p><img alt="a_b" src="/u" title="T" data-djot-ref=""></p>', "![a_b][]\n\n[a_b]: /u\n"],
            'collapsed with smart punctuation and a symbol' => ['<p><img alt="a...b :smile:" src="/u" data-djot-ref=""></p>', "![a...b :smile:][]\n\n[a...b :smile:]: /u\n"],
            'unsafe collapsed label' => ['<p><img alt="a]b" src="/a b" title="T" data-djot-ref=""></p>', "![a\\]b](/a b \"T\")\n"],
            'two labels' => ['<p><img alt="a.b" src="/one" data-djot-ref=""> <img alt="a\\.b" src="/two" data-djot-ref=""></p>', "![a.b][] ![a\\\\.b](/two)\n\n[a.b]: /one\n"],
            'explicit' => ['<p><img alt="a`b" src="/u" data-djot-ref="x"></p>', "![a\\`b][x]\n\n[x]: /u\n"],
            'unsafe explicit label without a title' => ['<p><img alt="a_b" src="/u" data-djot-ref="x]y"></p>', "![a\\_b](/u)\n"],
            'unsafe explicit label' => ['<p><img alt="a_b" src="/u)" title="T" data-djot-ref="x]y"></p>', "![a\\_b](/u) \"T\")\n"],
            'collapsed with a backtick' => ['<p><img alt="a`b" src="/u" title="T" data-djot-ref=""></p>', "![a\\`b][a\\`b]\n\n[a\\`b]: /u\n"],
            'collapsed with a backtick and emphasis' => [
                '<p><img alt="a`b _x_" src="/a)b" data-djot-ref=""> <img alt="a`b _x_" src="/other" data-djot-ref=""></p>',
                "![a\\`b \\_x\\_][a\\`b _x_] ![a\\`b \\_x\\_][a\\`b _x_]\n\n[a\\`b _x_]: /a)b\n",
            ],
        ];
    }

    #[DataProvider('referenceImageCases')]
    public function testReferenceImageOutput(string $html, string $expected): void
    {
        $this->assertSame($expected, (new HtmlToDjot())->convert($html));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function referenceImagesWithBacktickCases(): array
    {
        return [
            'explicit labels' => ["![a\\`b][x] and ![c\\`d][y]\n\n[x]: /a\n[y]: /b\n"],
            'collapsed labels' => ["![a\\`b][] and ![c\\`d][]\n\n[a`b]: /a\n[c`d]: /b\n"],
            'labels written out' => ["![a\\`b][a\\`b] and ![c\\`d][c\\`d]\n\n[a\\`b]: /a\n[c\\`d]: /b\n"],
        ];
    }

    #[DataProvider('referenceImagesWithBacktickCases')]
    public function testReferenceImagesWithBacktickStaySeparate(string $djot): void
    {
        $html = (new DjotConverter(roundTripMode: true))->convert($djot);
        $rendered = (new DjotConverter())->convert((new HtmlToDjot())->convert($html));

        $this->assertSame(2, substr_count($rendered, '<img'));
        $this->assertStringContainsString('alt="a`b"', $rendered);
        $this->assertStringContainsString('alt="c`d"', $rendered);
    }

    public function testCollapsedImageWithBacktickKeepsItsSource(): void
    {
        $html = '<p><img alt="a`b" src="/a)b" data-djot-ref=""> and <img alt="c`d" src="/c" data-djot-ref=""></p>';

        $this->assertSame(
            "<p><img alt=\"a`b\" src=\"/a)b\"> and <img alt=\"c`d\" src=\"/c\"></p>\n",
            (new DjotConverter())->convert((new HtmlToDjot())->convert($html)),
        );
    }

    public function testEmptyLinkUsesEscapedHrefAsLabel(): void
    {
        $this->assertSame("[/a\\[b\\]](/a[b])\n", (new HtmlToDjot())->convert('<p><a href="/a[b]"></a></p>'));
    }
}
