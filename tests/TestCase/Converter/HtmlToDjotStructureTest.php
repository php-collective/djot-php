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
}
