<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A multi-line `{%` comment block ends at its first `}`, as in djot.js. Expected output is djot.js output.
 */
class CommentBlockClosingBraceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'bare brace before a later comment' => [
                "{% first\n  end}\n  visible\n  {% second %}\n",
                "<p>visible\n</p>\n",
            ],
            'bare brace ends the comment' => [
                "{% a\n  b}\nx\n",
                "<p>x</p>\n",
            ],
            'brace inside quotes in the comment' => [
                "{% a\n  \"b}\" %}\nx\n",
                "<p>x</p>\n",
            ],
            'percent brace closer' => [
                "{% a\n  b %}\nx\n",
                "<p>x</p>\n",
            ],
        ];
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $source, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($source));
    }
}
