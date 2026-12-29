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
     * normalizeHtml() with the whitespace of inline code kept; a line ending in
     * inline code counts as a space, which is how HTML and Djot read it.
     */
    private function normalize(string $html): string
    {
        $html = (string)preg_replace_callback(
            '#(<pre\b.*?</pre>)|<code>(.*?)</code>#s',
            fn (array $m): string => $m[1] !== '' ? $m[1] : '<code>' . strtr($m[2], [' ' => "\u{F8F0}", "\n" => "\u{F8F0}"]) . '</code>',
            $html,
        );

        return str_replace("\u{F8F0}", ' ', $this->normalizeHtml($html));
    }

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
            $expected = $this->normalize((string)preg_replace('#<q>(.*?)</q>#s', "\u{201C}$1\u{201D}", $html));
            $actual = $this->normalize($converter->convert($djot));
            if ($expected !== $actual) {
                $failures[$id] = ['html' => $html, 'djot' => $djot, 'expected' => $expected, 'actual' => $actual];
            }
        }

        return $failures;
    }
}
