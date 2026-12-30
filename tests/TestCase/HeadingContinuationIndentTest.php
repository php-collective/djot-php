<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Indented heading continuation lines and the source lines of heading and term warnings.
 */
class HeadingContinuationIndentTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function headingContinuationProvider(): array
    {
        return [
            'space-indented continuation' => [
                "# H\n  cont\n",
                "<section id=\"H-cont\">\n<h1>H\ncont</h1>\n</section>\n",
            ],
            'tab-indented continuation' => [
                "# H\n\tcont\n",
                "<section id=\"H-cont\">\n<h1>H\ncont</h1>\n</section>\n",
            ],
            'continuation of an empty heading' => [
                "#\n  cont\n",
                "<section id=\"cont\">\n<h1>cont</h1>\n</section>\n",
            ],
            'multi-line comment after a heading' => [
                "# h\n{%x\n y%}\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'indented multi-line comment after a heading' => [
                "# h\n  {%x\n   y\n   z%}\n",
                "<section id=\"h\">\n<h1>h</h1>\n</section>\n",
            ],
            'two multi-line comments after a heading' => [
                "## h\n{%x\n y%}\n{%z\n w%}\n",
                "<section id=\"h\">\n<h2>h</h2>\n</section>\n",
            ],
        ];
    }

    #[DataProvider('headingContinuationProvider')]
    public function testLazyHeadingContinuationDropsItsIndent(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function indentedHeadingMarkerProvider(): array
    {
        return [
            'deeply space-indented sub-heading' => [
                "# H\n    ## Sub\n",
                "<section id=\"H\">\n<h1>H</h1>\n<section id=\"Sub\">\n<h2>Sub</h2>\n</section>\n</section>\n",
            ],
            'deeply space-indented same-level marker continues the heading' => [
                "# H\n    # more\n",
                "<section id=\"H-more\">\n<h1>H\nmore</h1>\n</section>\n",
            ],
        ];
    }

    #[DataProvider('indentedHeadingMarkerProvider')]
    public function testIndentedHeadingMarkerAfterHeading(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    public function testLazyHeadingContinuationWarningKeepsItsColumn(): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert("# H\n   [^m]\n");

        $warning = $converter->getWarnings()[0];
        $this->assertSame([2, 4], [$warning->getLine(), $warning->getColumn()]);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function sourceLineWarningProvider(): array
    {
        return [
            'space-indented bare marker' => ["# H\n #\n   [^m]\n", 3, 4],
            'after a bare marker and a paragraph' => ["x\n\n# H\n#\n  [^m]\n", 5, 3],
            'later definition term' => [": a\n\n  x\n: b [^m]\n", 4, 5],
        ];
    }

    #[DataProvider('sourceLineWarningProvider')]
    public function testWarningKeepsItsSourceLine(string $djot, int $line, int $column): void
    {
        $converter = new DjotConverter(warnings: true);
        $converter->convert($djot);

        $warning = $converter->getWarnings()[0];
        $this->assertSame([$line, $column], [$warning->getLine(), $warning->getColumn()]);
    }
}
