<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Parser\BlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Where the lazy-line tracker ends a list item or definition body: a thematic break ends the
 * item before it, a fence ends with the list item it opened in, and a reference definition's
 * continuation lines open no fence (matches djot.js).
 */
class LazyLineTrackerTest extends TestCase
{
    #[DataProvider('containerEndProvider')]
    public function testContainerEnd(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function containerEndProvider(): array
    {
        return [
            'thematic break after a nested list ends the item' => [
                "- x\n\n  - a\n  ---\noutside\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'definition: thematic break after a list ends the item' => [
                ": t\n\n  - item\n  ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: fence in a closed list item leaves the next item open' => [
                ": t\n\n  - first\n\n    ~~~\n    body\n  - next\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: fence line continues a reference definition' => [
                ": t\n\n  [r]: url\n    ~~~\n  [r][]\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p><a href=\"url~~~\">r</a>\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'mixed thematic break in a nested item keeps master output' => [
                "1. x\n\n  -\n    -*-\ntail\n",
                "<ol>\n<li>\nx\n<ul>\n<li>\n-*-\n</li>\n</ul>\n</li>\n</ol>\n<p>tail</p>\n",
            ],
            'caption after a fence in a list item keeps master output' => [
                ": t\n\n  - ~~~\n  ^ first\nmore\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<p>^ first</p>\n</dd>\n</dl>\n<p>more</p>\n",
            ],
            'definition: one-space line keeps the flat tracker' => [
                ": t\n\n - first\n\n    ~~~\n    body\n  - next\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>first</p>\n<pre><code>body\n</code></pre>\n</li>\n<li>\n<p>next</p>\n</li>\n</ul>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: list after a reference definition' => [
                ": t\n\n  [r]: url\n    - item\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: marker in a paragraph opens no item' => [
                ": t\n\n  - a\n    - b\n\n      ~~~\n    - c\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>a\n- b</p>\n<pre><code>- c\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'thematic break on a shifted column keeps master output' => [
                "- x\n\n     {#x}\n   * c\n 1. d\n     -*-\n     ```\ntail\n",
                "<ul>\n<li>\n<p>x</p>\n<ul id=\"x\">\n<li>\nc\n</li>\n</ul>\n<ol>\n<li>\nd\n-*-\n<code>\ntail</code>\n</li>\n</ol>\n</li>\n</ul>\n",
            ],
            'definition: outer marker closes the item holding the paragraph' => [
                ": t\n\n      * c\n  1. d\n  x\n      -*-\n    ```\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nc\n</li>\n</ul>\n<ol>\n<li>\nd\nx\n-*-\n<code>\nlazy</code>\n</li>\n</ol>\n</dd>\n</dl>\n",
            ],
            'definition: line left of a fenced item hands over to the flat tracker' => [
                ": t\n\n         - ~~~\n   [r]: url\n         y\n         1. d\n     ~~~\n     ~~~\n         ~~~\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<ol>\n<li>\nd\n</li>\n</ol>\n<pre><code></code></pre>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>tail</p>\n",
            ],
            'definition: attribute line left of a fenced item keeps master output' => [
                ": t\n\n       ---\n       * c\n     - - -\n     - ~~~\n   {#x}\n      * c\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<hr>\n<ul>\n<li>\nc\n</li>\n</ul>\n<hr>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<ul id=\"x\">\n<li>\nc\ntail\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: comment line left of an item keeps master output' => [
                ": t\n\n      - a\n\n     * * *\n    - ~~~\n    - a\n\n     * c\n  {% c %}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\na\n<ul>\n<li>\nc\n</li>\n</ul>\n</li>\n</ul>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: starred thematic break opens no item' => [
                ": t\n\n      * * *\n\n        y\n    {#x}\n  * * *\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<hr>\n<p>y\n\n* * *\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'definition: blank line ends a reference definition URL' => [
                ": t\n\n  [r]: url\n\n    text\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>text\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'definition: tab after the body indent hands over to the flat tracker' => [
                ": t\n\n  - item\n  \t---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n—\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: fence left of a sibling paragraph ends the item' => [
                ": t\n\n  - ~~~\n  - b\n  ~~~\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\nb\n</li>\n</ul>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>tail</p>\n",
            ],
            'definition: nested markers on one line hand over to the flat tracker' => [
                ": t\n\n  - ~~~\n  - - a\n    ---\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n</dd>\n</dl>\n<p>tail</p>\n",
            ],
            'definition: sibling marker shaped like a break keeps master output' => [
                ": t\n\n  - item\n  - --\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n<li>\n–\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: dedented reference definition keeps master output' => [
                ": t\n\n  - item\n  [r]: url\n  [r][]\n  ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<p><a href=\"url\">r</a>\n—\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'definition: heading on a marker line keeps master output' => [
                ": t\n\n  - ~~~\n  - # Head\n    ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\n<h1 id=\"Head\">Head</h1>\n<hr>\n</li>\n</ul>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: reference definition on a marker line keeps master output' => [
                ": t\n\n  - ~~~\n  - [r]: url\n     extra\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n<li>\n</li>\n</ul>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: quote after a reference definition keeps master output' => [
                ": t\n\n  [r]: url\n    ~~~\n  > q\n  ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>q</p>\n</blockquote>\n<hr>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'definition: heading hands over to the flat tracker' => [
                ": t\n\n      - a\n  # h\n      - ~~~\n      # h\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<h1 id=\"h\">h</h1>\n<ul>\n<li>\n<pre><code></code></pre>\n</li>\n</ul>\n<h1 id=\"h-lazy\">h\nlazy</h1>\n</dd>\n</dl>\n",
            ],
        ];
    }

    public function testDefinitionBodyTrackingScalesLinearly(): void
    {
        $parser = new BlockParser();
        $track = new ReflectionMethod($parser, 'trackDefinitionBodyLine');
        $newScope = new ReflectionMethod($parser, 'newDefinitionScope');
        $run = function (int $lines) use ($parser, $track, $newScope): float {
            $state = [
                'inFence' => false,
                'fenceChar' => '',
                'fenceLength' => 0,
                'inComment' => false,
                'commentLength' => 0,
                'paragraphOpen' => false,
                'headingOpen' => false,
            ];
            $divFences = [];
            $quoteDepth = 0;
            $scope = $newScope->invoke(null);
            $start = hrtime(true);
            for ($i = 0; $i < $lines; $i++) {
                $track->invokeArgs($parser, ['  ::: a', &$state, &$divFences, &$quoteDepth, &$scope]);
            }

            return (float)(hrtime(true) - $start);
        };
        $run(2000);
        // Four times the lines: linear work takes about four times as long, quadratic sixteen.
        $this->assertLessThan(8.0, $run(32000) / $run(8000));
    }
}
