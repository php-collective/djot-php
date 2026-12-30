<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\BbcodeToDjot;
use Djot\Converter\HtmlToDjot;
use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * No importer may write `{-a=b-}`, which Djot reads as attributes.
 */
class AssignmentInDeletionTest extends TestCase
{
    #[DataProvider('provider')]
    public function testDeletionStays(string $format, string $input, string $djot, string $html): void
    {
        $converter = match ($format) {
            'html' => new HtmlToDjot(),
            'bbcode' => new BbcodeToDjot(),
            default => new MarkdownToDjot(),
        };
        $result = $converter->convert($input);

        $this->assertSame($djot, rtrim($result, "\n"));
        $this->assertSame('<p>' . $html . '</p>', trim((new DjotConverter())->convert($result)));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function provider(): array
    {
        return [
            'html' => ['html', '<p><del>debug=true</del></p>', '{-debug\=true-}', '<del>debug=true</del>'],
            'html, two attributes' => ['html', '<p><s>a=b c=d</s></p>', '{-a\=b c=d-}', '<del>a=b c=d</del>'],
            'html, no attributes' => ['html', '<p><del>a=b, c</del></p>', '{-a=b, c-}', '<del>a=b, c</del>'],
            'html, insertion' => ['html', '<p><ins>a=b</ins></p>', '{+a=b+}', '<ins>a=b</ins>'],
            'markdown' => ['markdown', '~~debug=true~~', '{-debug\=true-}', '<del>debug=true</del>'],
            'markdown, tag' => ['markdown', '<del>debug=true</del>', '{-debug\=true-}', '<del>debug=true</del>'],
            'markdown, underscore' => ['markdown', '~~a_b=1~~', '{-a_b\=1-}', '<del>a_b=1</del>'],
            'markdown, Djot deletion' => ['markdown', '{-a=b-}', '{-a\=b-}', '<del>a=b</del>'],
            'markdown, Djot emphasis' => ['markdown', '{_a=b_}', '{_a\=b_}', '<em>a=b</em>'],
            'bbcode' => ['bbcode', '[s]debug=true[/s]', '{-debug\=true-}', '<del>debug=true</del>'],
            'bbcode, tag removed inside' => ['bbcode', '[s]a=b [size=3]c[/size][/s]', '{-a\=b c-}', '<del>a=b c</del>'],
        ];
    }
}
