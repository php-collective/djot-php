<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task box needs exactly one space after the bullet, as in djot.js.
 * The fixture holds generated cases with the djot.js output.
 */
class TaskBoxSpacingTest extends TestCase
{
    #[DataProvider('spacingProvider')]
    public function testTaskBoxSpacing(string $source, string $html): void
    {
        foreach ([new DjotConverter(), new DjotConverter(parser: new BlockParser())] as $converter) {
            self::assertSame($html, $converter->convert($source));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function spacingProvider(): array
    {
        $cases = [
            'one space' => ['- [x] y', "<ul class=\"task-list\">\n<li>\n<input disabled=\"\" type=\"checkbox\" checked=\"\"/>\ny\n</li>\n</ul>\n"],
            'two spaces' => ['-  [x] y', "<ul>\n<li>\n[x] y\n</li>\n</ul>\n"],
            'three spaces unchecked' => ['*   [ ] Open', "<ul>\n<li>\n[ ] Open\n</li>\n</ul>\n"],
            'two spaces in a blockquote' => ['> -  [x] y', "<blockquote>\n<ul>\n<li>\n[x] y\n</li>\n</ul>\n</blockquote>\n"],
            'two spaces before a link' => ['-  [link](u)', "<ul>\n<li>\n<a href=\"u\">link</a>\n</li>\n</ul>\n"],
        ];

        $json = file_get_contents(dirname(__DIR__, 2) . '/Fixture/Parser/task-box-spacing.json');
        self::assertNotFalse($json);
        /** @var list<array{id:string, source:string, html:string}> $fixtures */
        $fixtures = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $fixture) {
            $cases[$fixture['id']] = [$fixture['source'], $fixture['html']];
        }

        return $cases;
    }
}
