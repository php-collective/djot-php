<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\HtmlToDjot;
use Djot\DjotConverter;

/**
 * HTML -> Djot -> HTML must give back the input, up to insignificant whitespace.
 */
trait HtmlRoundTripTrait
{
    protected function assertHtmlRoundTrip(string $html, ?string $expectedDjot = null): void
    {
        $djot = (new HtmlToDjot())->convert($html);
        if ($expectedDjot !== null) {
            $this->assertSame($expectedDjot, $djot);
        }

        $this->assertSame(
            $this->normalizeHtml($html),
            $this->normalizeHtml((new DjotConverter())->convert($djot)),
            'Round trip changed the HTML. Intermediate Djot: ' . $djot,
        );
    }

    /**
     * Collapses whitespace in text outside `<pre>`; tags, attributes and preformatted
     * content stay byte-exact. Whitespace next to a block tag is dropped.
     */
    protected function normalizeHtml(string $html): string
    {
        $parts = preg_split('/(<pre\b.*?<\/pre>|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $block = '/^<\/?(?:p|ul|ol|li|dl|dt|dd|div|blockquote|pre|table|thead|tbody|tr|td|th|section|hr|br)\b/i';
        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $out .= $part;

                continue;
            }
            $part = preg_replace('/\s+/', ' ', $part) ?? $part;
            if ($i === 0 || preg_match($block, $parts[$i - 1]) === 1) {
                $part = ltrim($part);
            }
            if (!isset($parts[$i + 1]) || preg_match($block, $parts[$i + 1]) === 1) {
                $part = rtrim($part);
            }
            $out .= $part;
        }

        return $out;
    }
}
