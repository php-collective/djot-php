<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Generated quote runs around `:`, `(`, `[`, spans and line ends, with the HTML djot.js renders for them.
 */
class SmartQuoteDjotJsDifferentialTest extends TestCase
{
    #[DataProvider('differentialProvider')]
    public function testMatchesDjotJs(string $source, string $html): void
    {
        foreach ([new DjotConverter(), new DjotConverter(parser: new BlockParser())] as $converter) {
            self::assertSame($this->normalize($html), $this->normalize($converter->convert($source)));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function differentialProvider(): array
    {
        $json = file_get_contents(dirname(__DIR__, 2) . '/Fixture/Parser/smart-quotes-after-colon.json');
        self::assertNotFalse($json);
        /** @var list<array{id:string, source:string, html:string}> $fixtures */
        $fixtures = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($fixtures as $fixture) {
            $cases[$fixture['id']] = [$fixture['source'], $fixture['html']];
        }

        return $cases;
    }

    private function normalize(string $html): string
    {
        return trim(preg_replace('/>\s+</', '><', $html) ?? $html);
    }
}
