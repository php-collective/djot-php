<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CodeBlockHeaderTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function codeHeaders(): array
    {
        return [
            'language' => ['php'],
            'line numbers' => ['php #'],
            'line numbers from 5' => ['php #=5'],
            'label' => ['php [a b.php]'],
            'line numbers and label' => ['php # [a.php]'],
            'line numbers from 5 and label' => ['php #=5 [a.php]'],
            'number sign without language' => ['#'],
        ];
    }

    #[DataProvider('codeHeaders')]
    public function testHeaderOpensACodeBlock(string $header): void
    {
        $code = '<pre><code class="language-' . $header . "\">x\n</code></pre>\n";

        foreach (['```', '~~~'] as $fence) {
            $source = "$fence $header\nx\n$fence\n";
            $this->assertSame($code, (new DjotConverter())->convert($source));
            $this->assertSame("<blockquote>\n$code</blockquote>\n", (new DjotConverter())->convert('> ' . str_replace("\nx\n", "\n> x\n> ", $source)));
            $this->assertSame("<ul>\n<li>\n$code</li>\n</ul>\n", (new DjotConverter())->convert('- ' . str_replace("\n", "\n  ", $source)));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherHeaders(): array
    {
        return [
            'two words' => ['php title=x'],
            'line range' => ['php {1,3}'],
            'text after the number sign' => ['php # b'],
            'start that is no number' => ['php #=x'],
            'glued text' => ['php #b'],
            'text after the label' => ['php # [a.php] b'],
        ];
    }

    #[DataProvider('otherHeaders')]
    public function testOtherHeaderIsInlineCode(string $header): void
    {
        $this->assertSame("<p><code> $header\nx\n</code></p>\n", (new DjotConverter())->convert("``` $header\nx\n```\n"));
    }
}
