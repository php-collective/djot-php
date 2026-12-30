<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use Djot\Node\Block\RawBlock;
use Djot\Node\Block\Table;
use Djot\Node\Inline\RawInline;
use Djot\Node\Node;
use PHPUnit\Framework\TestCase;

final class MarkdownImportFidelityTest extends TestCase
{
    public function testRawHtmlAndCharacterReferencesKeepTheirMeaning(): void
    {
        $source = (new MarkdownToDjot(trustedRawHtml: true))->convert('<span>x</span> &amp; y');

        self::assertSame('<p><span>x</span> &amp; y</p>' . "\n", (new DjotConverter())->convert($source));
    }

    public function testRawHtmlStaysInertByDefault(): void
    {
        $source = (new MarkdownToDjot())->convert('<script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', (new DjotConverter())->convert($source));
    }

    public function testFullAndImageReferencesAreNotRewrittenAsShortcuts(): void
    {
        $source = (new MarkdownToDjot())->convert("[text][r] ![r]\n\n[r]: /u");
        $html = (new DjotConverter())->convert($source);

        self::assertStringContainsString('<a href="/u">text</a>', $html);
        self::assertStringContainsString('<img alt="r" src="/u">', $html);
        self::assertStringNotContainsString('[]', $html);
    }

    public function testCodeFenceDefinitionDoesNotCreateAShortcutReference(): void
    {
        $source = (new MarkdownToDjot())->convert("```\n[r]: /u\n```\n\n[r]");

        self::assertStringNotContainsString('<a ', (new DjotConverter())->convert($source));
    }

    public function testDefinedShortcutReferenceRemainsALink(): void
    {
        $source = (new MarkdownToDjot())->convert("[r]\n\n[r]: /u");

        self::assertStringContainsString('<a href="/u">r</a>', (new DjotConverter())->convert($source));
    }

    public function testPointyDestinationLosesOnlyItsWrapper(): void
    {
        $source = (new MarkdownToDjot())->convert('[x](</u v>)');

        self::assertSame('<p><a href="/u%20v">x</a></p>' . "\n", (new DjotConverter())->convert($source));
    }

    public function testPointyDestinationKeepsAParenAndTitle(): void
    {
        $source = (new MarkdownToDjot())->convert('[x](<a(b)c> "title")');

        self::assertSame(
            '<p><a href="a%28b%29c" title="title">x</a></p>' . "\n",
            (new DjotConverter())->convert($source),
        );
    }

    public function testRawFenceInsideListItemStaysInert(): void
    {
        $this->assertNoRawHtml("- a\n\n  ```=html\n  <script>x</script>\n  ```\n");
    }

    public function testRawFenceInsideBlockquoteStaysInert(): void
    {
        $this->assertNoRawHtml("> ```=html\n> <script>x</script>\n> ```\n");
    }

    public function testRawInlineSuffixStaysLiteralText(): void
    {
        $source = (new MarkdownToDjot())->convert('`<script>x</script>`{=html}');

        self::assertSame(
            '<p><code>&lt;script&gt;x&lt;/script&gt;</code>{=html}</p>' . "\n",
            (new DjotConverter())->convert($source),
        );
    }

    public function testRawInlineSuffixWithBraceOnNextLineStaysLiteralText(): void
    {
        $this->assertNoRawHtml("`<script>x</script>`{=html\n} and `<script>y</script>`{=html}\n");
        $this->assertNoRawHtml("> `<script>x</script>`{=html\n> }\n");
        $this->assertNoRawHtml("`<b>a</b>`{=html}\r`<b>b</b>`{=html\r}");
    }

    public function testRawInlineInTableCaptionStaysLiteralText(): void
    {
        $this->assertNoRawHtml("| a |\n|---|\n\n^ `<script>x</script>`{=html}\n");
    }

    public function testNeutralizedFormatSuffixKeepsItsHyphensLiteral(): void
    {
        $converter = new DjotConverter();

        self::assertSame(
            '<p><code>x</code>{=en--us}</p>' . "\n",
            $converter->convert((new MarkdownToDjot())->convert('`x`{=en--us}')),
        );
        self::assertSame(
            '<p><del><code>x</code>{=html-} tail</del></p>' . "\n",
            $converter->convert((new MarkdownToDjot())->convert('~~`x`{=html-} tail~~')),
        );
    }

    public function testTrustedRawHtmlPlaceholderBytesInCodeStayText(): void
    {
        $source = (new MarkdownToDjot(trustedRawHtml: true))->convert("<span>x</span>\n\n```\n\x00RAWHTML0\x00\n```\n");

        self::assertStringContainsString("```\n\u{FFFD}RAWHTML0\u{FFFD}\n```", $source);
    }

    public function testHighlightAfterCodeSpanIsNotARawCandidate(): void
    {
        $source = (new MarkdownToDjot())->convert('`x`==hi==');

        self::assertSame('<p><code>x</code><mark>hi</mark></p>' . "\n", (new DjotConverter())->convert($source));
    }

    public function testNeutralizedSuffixKeepsAFollowingInsertTogether(): void
    {
        $source = (new MarkdownToDjot())->convert("`x`{=tex} {+example\n^ line\n+}");

        self::assertStringContainsString('<ins>', (new DjotConverter())->convert($source));
    }

    public function testRawSyntaxInsideCodeBlockIsKeptVerbatim(): void
    {
        $source = (new MarkdownToDjot())->convert("````\n```=html\n`x`{=html}\n```\n````\n");

        self::assertStringStartsWith(
            "<pre><code>```=html\n`x`{=html}\n```\n",
            (new DjotConverter())->convert($source),
        );
    }

    public function testTrustedRawHtmlSurvivesNextToNeutralizedRawSyntax(): void
    {
        $source = (new MarkdownToDjot(trustedRawHtml: true))->convert("<span>x</span> `y`{=html}\n\n> ```=html\n> <q>z</q>\n> ```\n");
        $html = (new DjotConverter())->convert($source);

        self::assertStringContainsString('<span>x</span> <code>y</code>{=html}', $html);
        self::assertStringNotContainsString('<q>', $html);
    }

    public function testNoContainerOrSpellingMintsARawNode(): void
    {
        $prefixes = [
            'top' => ['', ''],
            'indent1' => ['', ' '],
            'tab' => ['', "\t"],
            'blockquote' => ['', '> '],
            'blockquote-tight' => ['', '>'],
            'nested-blockquote' => ['', '> > '],
            'bullet' => ["- a\n\n", '  '],
            'bullet-star' => ["* a\n\n", '  '],
            'bullet-tab' => ["- a\n\n", "\t"],
            'ordered' => ["1. a\n\n", '   '],
            'ordered-paren' => ["1) a\n\n", '   '],
            'nested-list' => ["- a\n\n  - b\n\n", '    '],
            'list-in-quote' => ["> - a\n>\n", '>   '],
            'quote-in-list' => ["- a\n\n", '  > '],
            'footnote' => ["x[^1]\n\n[^1]: n\n\n", '    '],
            'after-paragraph' => ["para\n", ''],
            'table-caption' => ["| a |\n|---|\n\n^ ", ''],
        ];
        $fences = ['```', '````', '~~~'];
        $infos = ['=html', ' =html', "\t=html", '=html ', '=HTML', '=h_t'];
        $inlines = ['`<script>x</script>`{=html}', '``<script>x</script>``{=html}', 'a `<script>x</script>`{=html} b'];

        $cases = [];
        foreach ($prefixes as $name => [$lead, $prefix]) {
            foreach ($fences as $fence) {
                foreach ($infos as $info) {
                    $body = $fence . $info . "\n" . $prefix . "<script>x</script>\n" . $prefix . $fence . "\n";
                    $cases["{$name} {$fence}{$info}"] = $lead . $prefix . $body;
                }
            }
            foreach ($inlines as $inline) {
                $cases["{$name} {$inline}"] = $lead . $prefix . $inline . "\n";
            }
        }

        foreach ($cases as $name => $markdown) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                $this->assertNoRawHtml(str_replace("\n", $eol, $markdown), $name . ' ' . json_encode($eol));
            }
        }
    }

    protected function assertNoRawHtml(string $markdown, string $message = ''): void
    {
        $source = (new MarkdownToDjot())->convert($markdown);
        for ($mode = 0; $mode < 8; $mode++) {
            $parser = new DjotConverter(
                nestedBlocksInLists: ($mode & 1) !== 0,
                blocksInterruptParagraphs: ($mode & 2) !== 0,
                nestedListsWithoutBlankLine: ($mode & 4) !== 0,
            );
            self::assertFalse($this->containsRawNode($parser->parse($source)), $message . "\n" . $source);
            self::assertStringNotContainsString('<script', $parser->convert($source), $message);
        }
    }

    protected function containsRawNode(Node $node): bool
    {
        if ($node instanceof RawBlock || $node instanceof RawInline) {
            return true;
        }
        $children = $node->getChildren();
        if ($node instanceof Table && $node->getCaption() !== null) {
            $children[] = $node->getCaption();
        }
        foreach ($children as $child) {
            if ($this->containsRawNode($child)) {
                return true;
            }
        }

        return false;
    }

    public function testRawSuffixSplitAcrossHeadingLinesIsNeutralized(): void
    {
        $djot = (new MarkdownToDjot())->convert("# `x`{=html \n# } and `y`{=html}");

        $this->assertStringContainsString('<code>x</code>{=html', (new DjotConverter())->convert($djot));
        $this->assertStringContainsString('<code>y</code>{=html}', (new DjotConverter())->convert($djot));
    }

    public function testRawSuffixSplitAcrossLinesKeepsFollowingMarkup(): void
    {
        $djot = (new MarkdownToDjot())->convert("`x`{=html\n} {+example\n^ line\n+}");

        $this->assertSame("`x`\\{=html\n\\} {+example\n^ line\n+}", $djot);
        $this->assertStringContainsString('<ins>', (new DjotConverter())->convert($djot));
    }

    public function testRawSuffixBeforeAnyTrimmedWhitespaceIsNeutralized(): void
    {
        foreach ([' ', "\t", "\v", "\f", "\0", " \v \t"] as $space) {
            $djot = (new MarkdownToDjot())->convert("# `x`{=html \n# } and `y`{=html{$space}\n# }");

            $this->assertStringContainsString('<code>y</code>{=html', (new DjotConverter())->convert($djot));
        }
    }
}
