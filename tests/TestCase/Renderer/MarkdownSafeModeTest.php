<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Renderer;

use Djot\DjotConverter;
use Djot\Renderer\MarkdownRenderer;
use Djot\Renderer\PlainTextRenderer;
use Djot\SafeMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownSafeModeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function documents(): array
    {
        return [
            'raw inline' => ['a `<b onclick=x>`{=html} c', 'a <b onclick=x> c', 'a `<b onclick=x>` c', 'a  c'],
            'raw inline over lines' => ["`a\n<b>`{=html}", "a\n<b>", '`a <b>`', ''],
            'raw inline next to code' => ['`a`{% x %}`<b>`{=html}', '`a`<b>', '`a`<!-- -->`<b>`', '`a`'],
            'raw block' => ["``` =html\n<b>\n```\n\nx", "<b>\n\nx", "```html\n<b>\n```\n\nx", 'x'],
            'raw block in a quote' => ["> ``` =html\n> <b>\n> ```", '> <b>', "> ```html\n> <b>\n> ```", '>'],
            'raw block of another format' => ["``` =latex\n<b>\n```\n\nx", 'x', 'x', 'x'],
            'math' => ['$`a<b`', '$a<b$', '$`a<b`$', '$`a<b`$'],
            'display math' => ['$$`a<b`', '$$a<b$$', '$`a<b`$', '$`a<b`$'],
            'display math with a backtick' => ['$$``a`b``', '$$a`b$$', '$``a`b``$', '$``a`b``$'],
            'raw inline after a bare URL' => ['https://example.org`foo`{=html}', 'https://example.orgfoo', 'https://example.org`foo`', 'https://example.org'],
            'raw tag after a bare URL' => ['https://example.org`<b>`{=html}', 'https://example.org<b>', 'https://example.org `<b>`', 'https://example.org'],
            'math after a bare URL' => ['https://example.org$`a<b`', 'https://example.org$a<b$', 'https://example.org $`a<b`$', 'https://example.org $`a<b`$'],
            'math with a control character' => ["$`x\x08y`", '$xy$', '$xy$', '$xy$'],
            'math with text' => ['$`\text{a<b}`', '$\text{a<b}$', '$`\text{a<b}`$', '$`\text{a<b}`$'],
            'math with a URL' => ['$`[a] (https://example.com)`', '$[a] (https://example.com)$', '$`[a] (https://example.com)`$', '$`[a] (https://example.com)`$'],
            'display math without markup' => ["\$\$`a <\nb_1 = [c]`", "\$\$a <\nb_1 = [c]\$\$", "\$\$a <\nb_1 = [c]\$\$", "\$\$a <\nb_1 = [c]\$\$"],
            'math without markup' => ['$`a < b_1`', '$a < b_1$', '$a < b_1$', '$a < b_1$'],
            'math with a link' => ['$`[a](javascript:x)`', '$[a](javascript:x)$', '$`[a](javascript:x)`$', '$`[a](javascript:x)`$'],
        ];
    }

    #[DataProvider('documents')]
    public function testRawHtmlFollowsSafeMode(string $djot, string $off, string $safe, string $strict): void
    {
        $converter = DjotConverter::markdown();
        foreach ([[false, $off], [true, $safe], [SafeMode::strict(), $strict], [null, $off]] as [$mode, $expected]) {
            $this->assertSame($expected, rtrim($converter->setSafeMode($mode)->convert($djot), "\n"));
        }
        $allow = SafeMode::defaults()->setRawHtmlMode(SafeMode::RAW_HTML_ALLOW);
        $this->assertSame(str_contains($off, '$') ? $safe : $off, rtrim($converter->setSafeMode($allow)->convert($djot), "\n"));
    }

    public function testCustomSchemesApply(): void
    {
        $converter = DjotConverter::markdown()->setSafeMode(SafeMode::defaults()->setAllowedSchemes(['https']));

        $this->assertSame("[a]() ![b]() [c](https://x) [d](/y)\n", $converter->convert('[a](ftp://x) ![b](http://x) [c](https://x) [d](/y)'));
    }

    public function testConstructorAppliesSafeModeToAGivenRenderer(): void
    {
        $converter = new DjotConverter(safeMode: true, renderer: new MarkdownRenderer());
        $this->assertSame("`<b>`\n", $converter->convert('`<b>`{=html}'));

        $renderer = (new MarkdownRenderer())->setSafeMode(SafeMode::strict());
        $converter = new DjotConverter(renderer: $renderer);
        $this->assertSame("\n", $converter->convert('`<b>`{=html}'));
        $this->assertSame(SafeMode::RAW_HTML_STRIP, $renderer->getSafeMode()?->getRawHtmlMode());
    }

    public function testPlainTextAndAnsiWriteNoRawInlineHtml(): void
    {
        $this->assertSame("a\n", (new DjotConverter(safeMode: true, renderer: new PlainTextRenderer()))->convert('a`<b>`{=html}'));
        $this->assertStringNotContainsString('<b>', DjotConverter::ansi()->setSafeMode(true)->convert('a`<b>`{=html}'));
    }
}
