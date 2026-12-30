<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * At the block nesting limit a definition body still gives its trailing attribute line to the dd.
 */
class DefinitionAttributeAtDepthLimitTest extends TestCase
{
    public function testDefinitionAttributeLineAtNestingLimit(): void
    {
        $prefix = str_repeat('> ', 199);
        $source = implode("\n", array_map(
            static fn (string $line): string => $prefix . $line,
            [': t', '', '  body', '  {#d}'],
        )) . "\n";

        $this->assertStringContainsString("<dd id=\"d\">\n<p>body</p>\n</dd>", (new DjotConverter())->convert($source));
    }

    public function testAttributeShapedLineInUnclosedFenceStaysContentAtNestingLimit(): void
    {
        $prefix = str_repeat('> ', 199);
        $source = implode("\n", array_map(
            static fn (string $line): string => rtrim($prefix . $line),
            [': t', '', '  ```', '  data', '  {#d}'],
        )) . "\n";
        $html = (new DjotConverter())->convert($source);

        $this->assertStringContainsString('{#d}', $html);
        $this->assertStringNotContainsString('<dd id="d">', $html);
    }

    public function testAttributeShapedLineAfterOpenCommentStaysOutOfDdAtNestingLimit(): void
    {
        $prefix = str_repeat('> ', 199);
        $source = implode("\n", array_map(
            static fn (string $line): string => rtrim($prefix . $line),
            [': t', '', '  {% note', '  {#d}'],
        )) . "\n";

        $this->assertStringNotContainsString('<dd id="d">', (new DjotConverter())->convert($source));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function containerOpenerProvider(): array
    {
        return [
            'comment fence' => ['  %%%'],
            'div fence' => ['  ::: foo'],
            'inline comment' => ['  body {% note'],
            'inline code' => ['  body `x'],
        ];
    }

    #[DataProvider('containerOpenerProvider')]
    public function testAttributeShapedLineAfterOpenContainerStaysOutOfDdAtNestingLimit(string $opener): void
    {
        $prefix = str_repeat('> ', 199);
        $source = implode("\n", array_map(
            static fn (string $line): string => rtrim($prefix . $line),
            [': t', '', $opener, '  {#d}'],
        )) . "\n";

        $this->assertStringNotContainsString('<dd id="d">', (new DjotConverter())->convert($source));
    }
}
