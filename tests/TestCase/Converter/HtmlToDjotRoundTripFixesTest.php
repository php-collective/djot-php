<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlToDjotRoundTripFixesTest extends TestCase
{
    use HtmlRoundTripTrait;

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function roundTripCases(): array
    {
        return [
            'line break in a definition term' => ['<dl><dt>a<br>b</dt><dd><p>d</p></dd></dl>', ": a\\\n  b\n\n  d\n"],
            'line break in a term before another term' => [
                '<dl><dt>a<br>b</dt><dd><p>d</p></dd><dt>c</dt><dd><p>e</p></dd></dl>',
                null,
            ],
            'two line breaks in a term' => ['<dl><dt>a<br>b<br>c</dt><dd><p>d</p></dd></dl>', null],
            'line break in a term with an id' => ['<dl><dt id="t">a<br>b</dt><dd><p>d</p></dd></dl>', null],
        ];
    }

    #[DataProvider('roundTripCases')]
    public function testRoundTrip(string $html, ?string $expectedDjot): void
    {
        $this->assertHtmlRoundTrip($html, $expectedDjot);
    }

    public function testNormalizeKeepsPreformattedWhitespaceAndAttributes(): void
    {
        $this->assertNotSame(
            $this->normalizeHtml("<pre><code>a\n\n\nb\n</code></pre>"),
            $this->normalizeHtml("<pre><code>a\n\nb\n</code></pre>"),
        );
        $this->assertNotSame(
            $this->normalizeHtml('<p title="x > a  b">t</p>'),
            $this->normalizeHtml('<p title="x > a b">t</p>'),
        );
        $this->assertSame('<p>a b</p>', $this->normalizeHtml("<p>\n a\n  b </p>\n"));
    }
}
