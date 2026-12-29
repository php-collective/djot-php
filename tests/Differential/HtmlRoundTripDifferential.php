<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;
use Djot\Extension\SemanticSpanExtension;
use Djot\Test\TestCase\Converter\HtmlRoundTripTrait;

/**
 * Generated HTML -> Djot -> HTML must give back the input (HtmlRoundTripTrait
 * normalization). The Djot side renders with SemanticSpanExtension, which is the
 * reader HtmlToDjot writes `abbr`/`kbd` spans for. `<q>` has no Djot form:
 * HtmlToDjot writes typographic quotes, so the expected HTML has them too.
 */
class HtmlRoundTripDifferential
{
    use HtmlRoundTripTrait;

    /**
     * @var int
     */
    public const SEED = 398;

    /**
     * @var int
     */
    public const COUNT = 3000;

    /**
     * @var string
     */
    public const BASELINE = 'html-roundtrip-baseline.jsonl';

    /**
     * @return array<string, string>
     */
    public static function cases(): array
    {
        return (new HtmlCaseGenerator(self::SEED))->generate(self::COUNT);
    }

    /**
     * @return array<string, array{html: string, djot: string, expected: string, actual: string}>
     */
    public function failures(): array
    {
        $failures = [];
        foreach (self::cases() as $id => $html) {
            $djot = (new HtmlToDjot())->convert($html);
            $converter = new DjotConverter();
            $converter->addExtension(new SemanticSpanExtension());
            $expected = $this->normalizeHtml((string)preg_replace('#<q>(.*?)</q>#s', "\u{201C}$1\u{201D}", $html));
            $actual = $this->normalizeHtml($converter->convert($djot));
            if ($expected !== $actual) {
                $failures[$id] = ['html' => $html, 'djot' => $djot, 'expected' => $expected, 'actual' => $actual];
            }
        }

        return $failures;
    }
}
