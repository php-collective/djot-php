<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a list item or definition body ends: a line it does not hold continues it only as
 * lazy paragraph text, and a list keeps its first item's column (matches djot.js).
 */
class LazyLineContainerEndTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testContainerEnd(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'thematic break ends a nested list item and its lazy line' => [
                "- x\n\n  - a\n  ---\noutside\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'lazy line continues the nested item paragraph' => [
                "- x\n\n  - a\nlazy\n",
                "<ul>\n<li>\nx\n<ul>\n<li>\na\nlazy\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'closed fence in an item leaves no lazy paragraph' => [
                "- x\n\n  ~~~\n  a\n  ~~~\noutside\n",
                "<ul>\n<li>\n<p>x</p>\n<pre><code>a\n</code></pre>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'lazy line continues a quote in an item' => [
                "- x\n\n  > a\nlazy\n",
                "<ul>\n<li>\n<p>x</p>\n<blockquote>\n<p>a\nlazy</p>\n</blockquote>\n</li>\n</ul>\n",
            ],
            'outdented sibling ends at a line at the first item column' => [
                " - a\n- b\n ---\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<hr>\n",
            ],
            'outdented sibling keeps lazy text' => [
                " - a\n- b\n text\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\ntext\n</li>\n</ul>\n",
            ],
            'marker at the first item column nests under an outdented sibling' => [
                " - a\n- b\n\n - c\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n<ul>\n<li>\nc\n</li>\n</ul>\n</li>\n</ul>\n",
            ],
            'text at the first item column after a blank line leaves the list' => [
                " - a\n- b\n\n text\n",
                "<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<p>text</p>\n",
            ],
            'definition: thematic break after a nested list' => [
                ": t\n\n  - a\n  ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: star break after a nested list' => [
                ": t\n\n  - a\n  -*-\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: backtick fence after a nested list' => [
                ": t\n\n  - a\n  ```\n  x\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code>x\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: tilde fence with info after a nested list' => [
                ": t\n\n  - a\n  ~~~ json\n  {\"a\":1}\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'definition: lazy line continues a nested list item' => [
                ": t\n\n  - a\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: one-space sibling keeps relative columns' => [
                ": t\n\n  - a\n - b\n\n  - c\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n<ul>\n<li>\nc\n</li>\n</ul>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: heading after a one-space sibling leaves the list' => [
                ": t\n\n  - a\n - b\n  # h\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n",
            ],
            'definition: one-space item holds a deeper paragraph' => [
                ": t\n\n - a\n\n  text\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>a</p>\n<p>text</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'definition: lazy cut before a continuation description' => [
                ": t\n\n  - a\n  ---\noutside\n: +\n\n  x\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside\n: +</p>\n<p>x</p>\n",
            ],
            'item fence then sibling then lazy line' => [
                "- a\n  - ~~~\n    body\n  - b\nlazy\n",
                "<ul>\n<li>\na\n- ~~~\nbody\n- b\nlazy\n</li>\n</ul>\n",
            ],
            'quoted list item then a break then a lazy line' => [
                "  > - a\n\n     text\n  ---\nlazy\n",
                "<blockquote>\n<ul>\n<li>\na\n</li>\n</ul>\n</blockquote>\n<p>text\n—\nlazy</p>\n",
            ],
        ];
    }
}
