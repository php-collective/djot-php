<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A definition body line needs only to be indented past the `:` marker
 * (matches djot.js).
 */
class DefinitionBodyIndentTest extends TestCase
{
    #[DataProvider('casesProvider')]
    public function testDefinitionBody(string $djot, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($djot));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function casesProvider(): array
    {
        return [
            'one-space body' => [
                ": t\n\n x",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n</dd>\n</dl>\n",
            ],
            'one-space continuation' => [
                ": t\n\n  para\n more",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>para\nmore</p>\n</dd>\n</dl>\n",
            ],
            'indented block line stays in the body' => [
                ": t\n\n  para\n [r]: /u",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>para\n[r]: /u</p>\n</dd>\n</dl>\n",
            ],
            'unindented attribute line ends the list' => [
                ": t\n\n  > q\n{#x}\ntail",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>q</p>\n</blockquote>\n</dd>\n</dl>\n<p id=\"x\">tail</p>\n",
            ],
            'lazy line after nested list and thematic break' => [
                ": t\n\n  - a\n  ---\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line after nested list and mixed break' => [
                ": t\n\n  - a\n  -*-\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line after nested list and spaced mixed break' => [
                ": t\n\n  - a\n  * - *\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line after nested list and code fence' => [
                ": t\n\n  - a\n  ~~~\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code></code></pre>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line after nested list item and break' => [
                ": t\n\n  - a\n\n    - b\n   ---\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n<ul>\n<li>\nb\n</li>\n</ul>\n<hr>\n</li>\n</ul>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line after quote and thematic break' => [
                ": t\n\n  > a\n  ---\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>a</p>\n</blockquote>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'break deeper in the item stays paragraph text' => [
                ": t\n\n  - a\n    ---\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n—\noutside\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'unindented mixed break ends the list' => [
                ": t\n\n  a\n-*-\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>a</p>\n</dd>\n</dl>\n<hr>\n<p>outside</p>\n",
            ],
            'tab-indented sibling item' => [
                ": t\n\n  - a\n\t- b",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'tab-indented body' => [
                ": t\n\n\tpara\n\n\t- x",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>para</p>\n<ul>\n<li>\nx\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open fence in div' => [
                ": t\n\n  ::: example\n  ~~~ json\n  {\"a\":1}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div class=\"example\">\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</div>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open fence' => [
                ": t\n\n  ~~~ json\n  {\"a\":1}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'space and tab before a sibling item' => [
                ": t\n\n  - x\n\n \t- y\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>x</p>\n</li>\n<li>\n<p>y</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'indented raw fence as term' => [
                ":  ```=html\n  <b>ok</b>\n  ```\n",
                "<dl>\n<dt></dt>\n<dd>\n<b>ok</b>\n</dd>\n</dl>\n",
            ],
            'raw block under a one-space body line' => [
                ": t\n\n x\n\n  ```=html\n  <b>ok</b>\n  ```\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n<b>ok</b>\n</dd>\n</dl>\n",
            ],
            'unclosed fence ends with its continuation description' => [
                ": t\n\n  ~~~ json\n  {\"a\":1}\n: +\n\n  second\n  {.a}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</dd>\n<dd class=\"a\">\n<p>second</p>\n</dd>\n</dl>\n",
            ],
            'fence in a list item ends with the item' => [
                ": t\n\n  - ~~~\n    body\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\n<pre><code>body\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'attribute line keeps working under mixed indent' => [
                ": t\n\n  intro\n tail\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>intro\ntail</p>\n</dd>\n</dl>\n",
            ],
            'line block under a one-space body line' => [
                ": t\n\n a\n\n  | text\n  | hi\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>a</p>\n<div class=\"line-block\">\n<p>text<br>\nhi</p>\n</div>\n</dd>\n</dl>\n",
            ],
            'comment interrupts under mixed indent' => [
                ": t\n\n  intro\n  %%%\n  private\n  %%%\n\n tail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro</p>\n<p>tail</p>\n</dd>\n</dl>\n",
            ],
            'caption under mixed indent' => [
                ": t\n\n  ![i](x.png)\n  ^ cap\n\n tail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<figure>\n<img alt=\"i\" src=\"x.png\"><figcaption>cap</figcaption>\n</figure>\n<p>tail</p>\n</dd>\n</dl>\n",
            ],
            'nested brace line is inline text' => [
                ": t\n\n  intro\n    {+added+}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro\n<ins>added</ins></p>\n</dd>\n</dl>\n",
            ],
            'nested item keeps its attribute' => [
                ": t\n\n  - item\n    {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li id=\"d\">\nitem\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'comment in a list item ends with the item' => [
                ": t\n\n  - %%%\n    body\n\n  second\n  {.active}\n",
                "<dl>\n<dt>t</dt>\n<dd class=\"active\">\n<ul>\n<li>\n</li>\n</ul>\n<p>second</p>\n</dd>\n</dl>\n",
            ],
            'line block under differing indents' => [
                ": t\n\n | first\n  | second\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div class=\"line-block\">\n<p>first<br>\nsecond</p>\n</div>\n</dd>\n</dl>\n",
            ],
            'quote marker without space is text' => [
                ": t\n\n  - item\n  >---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n&gt;—\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'tab-indented paragraph after a blank line' => [
                ": t\n\n  d\n\n\te\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>d</p>\n<p>e</p>\n</dd>\n</dl>\n",
            ],
            'code keeps the indent of a caption-like line under mixed indent' => [
                ": t\n\n x\n\n  ~~~\n   ^ here\n   other\n  ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n<pre><code> ^ here\n other\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'indented comment marker stays quote text' => [
                ": t\n\n  > a\n   %%%\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>a\n%%%\ntail</p>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'unclosed fence keeps trailing blank lines before a continuation' => [
                ": t\n\n  ~~~\n  x\n\n: +\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>x\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'tab-indented attribute line' => [
                ": t\n\n\tbody\n\t{#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>body</p>\n</dd>\n</dl>\n",
            ],
            'comment interrupting a paragraph keeps the attribute line' => [
                ": t\n\n  foo\n  %%%\n  note\n\n  %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>foo</p>\n</dd>\n</dl>\n",
            ],
            'comment marker in a quote under a one-space line' => [
                ": t\n\n x\n\n  > q\n   %%%\ntail\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n<blockquote>\n<p>q\n%%%\ntail</p>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'caption-like code line in a list item fence' => [
                ": t\n\n x\n\n  - ~~~\n     ^ here\n     other\n    ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>x</p>\n<ul>\n<li>\n<pre><code> ^ here\n other\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'under-indented list leaves an earlier comment alone' => [
                ": t\n\n  intro\n  %%%\n  private\n  %%%\n\n - item\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro</p>\n<ul>\n<li>\nitem\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'fence in an item after a quoted list ends with the item' => [
                ": t\n\n  - > - q\n\n    ~~~\n    body\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\n<blockquote>\n<ul>\n<li>\nq\n</li>\n</ul>\n</blockquote>\n<pre><code>body\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'list-like line in code keeps the code indent' => [
                ": t\n\n  ~~~\n - a\n  hi\n  ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>- a\nhi\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'heading after an outdented sibling ends the list' => [
                ": t\n\n  - a\n - b\n  # h\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n<li>\nb\n</li>\n</ul>\n<h1 id=\"h\">h</h1>\n</dd>\n</dl>\n",
            ],
            'raw fence before a later under-indented list' => [
                ": t\n\n  - item\n  ```=html\n  <b>ok</b>\n  ```\n\n - other\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<b>ok</b>\n<ul>\n<li>\nother\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'break after a heading that follows a closed item fence' => [
                ": t\n\n  - ~~~\n    code\n  # H\n  ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code>code\n</code></pre>\n</li>\n</ul>\n<h1 id=\"H\">H</h1>\n<hr>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'lazy line continues a heading' => [
                ": t\n\n  # H\n  more\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<h1 id=\"H-more-outside\">H\nmore\noutside</h1>\n</dd>\n</dl>\n",
            ],
            'quote marker without space keeps the paragraph' => [
                ": t\n\n  >5 units\n  ---\ncontinued\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>&gt;5 units\n—\ncontinued</p>\n</dd>\n</dl>\n",
            ],
            'fence after a line block closes before the attribute line' => [
                ": t\n\n  | first\n  | second\n  ~~~\n  x\n\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<div class=\"line-block\">\n<p>first<br>\nsecond</p>\n</div>\n<pre><code>x\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'lazy line after a line block' => [
                ": t\n\n  | a\n  | b\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div class=\"line-block\">\n<p>a<br>\nb</p>\n</div>\n<p>lazy</p>\n</dd>\n</dl>\n",
            ],
            'pipe lines inside a paragraph stay prose' => [
                ": t\n\n  intro\n  | a\n  | b\n  ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro\n| a\n| b\n—\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'fence after a quoted list is not the list item fence' => [
                ": t\n\n  > - a\n\n     ~~~\n  hi\n  ~~~\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<ul>\n<li>\na\n</li>\n</ul>\n</blockquote>\n<pre><code>hi\n</code></pre>\n</dd>\n</dl>\n<p>lazy</p>\n",
            ],
            'quoted break after a closed item fence' => [
                ": t\n\n  - ~~~\n    code\n\n  > # Header\n  > ---\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code>code\n\n</code></pre>\n</li>\n</ul>\n<blockquote>\n<h1 id=\"Header\">Header</h1>\n<hr>\n</blockquote>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'footnote after a quote opens its own body' => [
                ": t\n\n  > q[^n]\n  [^n]: body\n    ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>q<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n</blockquote>\n</dd>\n</dl>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>body\n—\nlazy<a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'fence after a line block keeps the attribute line' => [
                ": t\n\n  | first\n  | second\n  ~~~\n  x\n\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<div class=\"line-block\">\n<p>first<br>\nsecond</p>\n</div>\n<pre><code>x\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open comment' => [
                ": t\n\n  %%%\n  {.a}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
        ];
    }
}
