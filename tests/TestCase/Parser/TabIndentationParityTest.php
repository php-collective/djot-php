<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Generated inputs with tab and space indentation, with the HTML djot.js renders for them.
 */
class TabIndentationParityTest extends TestCase
{
    #[DataProvider('parityProvider')]
    public function testMatchesDjotJs(string $source, string $html): void
    {
        self::assertSame($html, (new DjotConverter())->convert($source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function parityProvider(): array
    {
        $json = file_get_contents(dirname(__DIR__, 2) . '/Fixture/Parser/tab-indentation-djotjs.json');
        self::assertNotFalse($json);
        /** @var list<array{id:string, source:string, html:string}> $fixtures */
        $fixtures = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($fixtures as $fixture) {
            $cases[$fixture['id']] = [$fixture['source'], $fixture['html']];
        }

        return $cases;
    }
}
