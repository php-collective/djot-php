<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Exception\ParseException;
use Djot\Extension\FrontmatterExtension;
use Djot\Node\Block\Paragraph;
use Djot\Node\Inline\Text;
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
            'fence under a marker indented by one space' => [
                " : t\n\n  ~~~\n   x\n  ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence on a one-space body line' => [
                ": t\n\n ~~~\n  x\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after a paragraph on a one-space line' => [
                ": t\n\n  para\n\n ~~~\n  x\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>para</p>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence under a marker indented by two spaces' => [
                "  : t\n\n   ~~~\n    x\n   ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence on the marker line keeps relative indent' => [
                ": ```\n   ok\n  ```\n",
                "<dl>\n<dt></dt>\n<dd>\n<pre><code> ok\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence-shaped paragraph text keeps the attribute line' => [
                ": t\n\n  text\n ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>text\n~~~</p>\n</dd>\n</dl>\n",
            ],
            'one-space fence after an attribute line' => [
                ": t\n\n  {#s}\n ~~~\n  x\n\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre id=\"s\"><code> x\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'list item before a fence keeps the attribute line' => [
                ": t\n\n  - item\n  ~~~\n  x\n\n ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\nitem\n</li>\n</ul>\n<pre><code>x\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'one-space fence in a continuation description' => [
                ": t\n\n ~~~\n  x\n ~~~\n: +\n\n ~~~\n  y\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n</dd>\n<dd>\n<pre><code> y\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'one-space fence after a link paragraph' => [
                ": t\n\n  [link](url)\n\n ~~~\n  x\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p><a href=\"url\">link</a></p>\n<pre><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'id in an unclosed comment is no dd attribute line' => [
                ": t\n\n  %%%\n  {#café}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'non-ASCII id after a list holding a fence goes to the dd' => [
                ": t\n\n  - ~~~\n    body\n  {#café}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"café\">\n<ul>\n<li>\n<pre><code>body\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'empty attribute block ends a description before an unindented line' => [
                ": t\n\n  { }\noutside\n",
                "<dl>\n<dt>t</dt>\n<dd>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'empty attribute block ends a list item before an unindented line' => [
                "- {}\noutside\n",
                "<ul>\n<li>\n</li>\n</ul>\n<p>outside</p>\n",
            ],
            'non-ASCII class is a term attribute line' => [
                ": t\n{.café}\n\n  body\n",
                "<dl>\n<dt class=\"café\">t</dt>\n<dd>\n<p>body</p>\n</dd>\n</dl>\n",
            ],
            'quote marker glued to text keeps a lazy line after a multi-line attribute' => [
                ": t\n\n  >---\n  {.foo\n   .bar}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>&gt;—\n\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'brace lines continuing a reference definition keep a lazy line' => [
                ": t\n\n  [link]: /a\n   {.foo\n  .bar}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>.bar}\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'brace lines continuing an indented reference definition keep a lazy line' => [
                ": t\n\n   [link]: /a\n    {.foo\n   .bar}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>.bar}\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'whitespace-only line ends a multi-line attribute lookahead' => [
                ": t\n\n  {.foo\n   \n  .bar}\n  paragraph\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{.foo</p>\n<p>.bar}\nparagraph</p>\n</dd>\n</dl>\n",
            ],
            'brace lines after a reference definition in a list item stay in the item' => [
                ": t\n\n  - [link]: /a\n     {.foo\n    .bar}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n.bar}\nlazy\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'apostrophe in an id keeps the dd attribute' => [
                ": t\n\n  body\n  {#O'Brien}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"O'Brien\">\n<p>body</p>\n</dd>\n</dl>\n",
            ],
            'hash inside a quoted value keeps the dd attribute' => [
                ": t\n\n  intro\n  {title=\"See #one\\\" now\"}\n",
                "<dl>\n<dt>t</dt>\n<dd title=\"See #one&quot; now\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'id with a non-ASCII letter next to a numeric key stays text' => [
                "{#café 1=foo}\nhello\n",
                "<p>{#café 1=foo}\nhello</p>\n",
            ],
            'shorthand glued to a quoted value stays text in a body' => [
                ": t\n\n  {title=\"v\"#d}\nhello\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{title=“v”#d}\nhello</p>\n</dd>\n</dl>\n",
            ],
            'braced marker line keeps a lazy line after a multi-line attribute' => [
                ": t\n\n  {_key=v}\n  {.foo\n   .bar}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{_key=v}\n\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'closing line of a multi-line attribute is no dd attribute line' => [
                ": t\n\n  {.note % comment\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{.note % comment\n</p>\n</dd>\n</dl>\n",
            ],
            'id with a non-ASCII letter is still a dd attribute line' => [
                ": t\n\n  intro\n  {#café .note}\n",
                "<dl>\n<dt>t</dt>\n<dd class=\"note\" id=\"café\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'second one-space fence keeps relative indent' => [
                ": t\n\n ~~~\n  x\n ~~~\n\n ~~~\n   y\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code> x\n</code></pre>\n<pre><code>  y\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'one-space fence after a paragraph starting with code' => [
                ": t\n\n `a` b\n\n ~~~\n  y\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p><code>a</code> b</p>\n<pre><code> y\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'one-space fence after a list' => [
                ": t\n\n  - a\n\n ~~~\n  y\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code> y\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'one-space fence after a multi-line attribute' => [
                ": t\n\n  {.c\n   #e}\n ~~~\n  x\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre class=\"c\" id=\"e\"><code> x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'multi-line attribute before a fence keeps a brace line as code' => [
                ": t\n\n  {.sample\n    .bar}\n  ~~~\n  {#data}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre class=\"sample bar\"><code>{#data}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'comment after a paragraph keeps a lazy line in the description' => [
                ": t\n\n  foo\n  %%%\n\n  {.a\n  .b}\n  %%%\n  hello\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>foo</p>\n<p>hello\nlazy</p>\n</dd>\n</dl>\n",
            ],
            'brace lines across two list items are no attribute' => [
                ": t\n\n  - item\n\n    {title=\"hi\n  - next\"}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<p>item</p>\n<p>{title=“hi</p>\n</li>\n<li>\n<p>next”\nlazy</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'table row before a fence keeps a brace line as code' => [
                ": t\n\n  | a |\n  ~~~\n  {#data}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n<pre><code>{#data}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'indented table row before a fence keeps a brace line as code' => [
                ": t\n\n     | a |\n  ~~~\n  {#data}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n<pre><code>{#data}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after a list item paragraph keeps a brace line as code' => [
                ": t\n\n  - item\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after a quote paragraph keeps a brace line as code' => [
                ": t\n\n  > q\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>q</p>\n</blockquote>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence in a list item closes before an unindented attribute line' => [
                ": t\n\n  - item\n\n    ~~~\n    x\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\n<p>item</p>\n<pre><code>x\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'fence inside a list item paragraph is text' => [
                ": t\n\n  - item\n    ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\nitem\n~~~\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'fence inside a closed div leaves the attribute line' => [
                ": t\n\n  ::: d\n  ~~~\n  x\n  ~~~\n  :::\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<div class=\"d\">\n<pre><code>x\n</code></pre>\n</div>\n</dd>\n</dl>\n",
            ],
            'comment interrupting a paragraph holds a brace line' => [
                ": t\n\n  foo\n  %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>foo</p>\n</dd>\n</dl>\n",
            ],
            'fence after a footnote line keeps a brace line as code' => [
                ": t\n\n  [^n]: note\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after an empty list item keeps a brace line as code' => [
                ": t\n\n  -\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n</li>\n</ul>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after a lazy list line keeps a brace line as code' => [
                ": t\n\n  - a\n  lazy\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\nlazy\n</li>\n</ul>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'fence after a line block keeps a brace line as code' => [
                ": t\n\n  | a\n  | b\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div class=\"line-block\">\n<p>a<br>\nb</p>\n</div>\n<pre><code>{#d}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'comment in a list item closes before an unindented attribute line' => [
                ": t\n\n  - a\n\n    %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\n<p>a</p>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'fence in a quoted list closes before an unquoted attribute line' => [
                ": t\n\n  > - a\n  > ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<blockquote>\n<ul>\n<li>\na\n</li>\n</ul>\n<pre><code></code></pre>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'fence in a list item on a one-space line keeps the default strip' => [
                ": t\n\n - ~~~\n   x\n   ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\n<pre><code>x\n</code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'tab before a heading leaves fence-shaped text' => [
                ": t\n\n  \t# h\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p># h\n~~~</p>\n</dd>\n</dl>\n",
            ],
            'fence after a blank quote line closes with the quote' => [
                ": t\n\n  > a\n  >\n  > ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<blockquote>\n<p>a</p>\n<pre><code></code></pre>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'fence in an indented div keeps a brace line as code' => [
                ": t\n\n   :::\n   ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div>\n<pre><code>{#d}\n</code></pre>\n</div>\n</dd>\n</dl>\n",
            ],
            'div after a list holds a fence and its brace line' => [
                ": t\n\n  - item\n\n  ::: box\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nitem\n</li>\n</ul>\n<div class=\"box\">\n<pre><code>{#d}\n</code></pre>\n</div>\n</dd>\n</dl>\n",
            ],
            'multi-line attribute does not close past the description' => [
                ": t\n\n  {title=\"hi\n: next\"}\n\n  body\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>{title=“hi</p>\n</dd>\n<dt>next”</dt>\n<dd>\n<p>body</p>\n</dd>\n</dl>\n",
            ],
            'fence after a table and a line-block-shaped row' => [
                ": t\n\n  | a |\n  | text\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<table>\n<tr>\n<td>a</td>\n</tr>\n</table>\n<p>| text\n~~~</p>\n</dd>\n</dl>\n",
            ],
            'lazy quote line shaped like a comment' => [
                ": t\n\n  > q\n   %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<blockquote>\n<p>q\n%%%</p>\n</blockquote>\n</dd>\n</dl>\n",
            ],
            'attribute line after a caption' => [
                ": t\n\n  | a |\n  ^ caption\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<table>\n<caption>caption</caption>\n<tr>\n<td>a</td>\n</tr>\n</table>\n</dd>\n</dl>\n",
            ],
            // djot.js ends the dl before `lazy`; the body's lazy-line tracker keeps it.
            'multi-line attribute indented past its brace before the body indent' => [
                ": t\n\n {.a\n  .b\n  .c}\n  ---\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<hr class=\"a b c\">\n<p>lazy</p>\n</dd>\n</dl>\n",
            ],
            'attribute line after a nested term belongs to the outer description' => [
                ": outer\n\n  : inner\n  {#desc}\n",
                "<dl>\n<dt>outer</dt>\n<dd id=\"desc\">\n<dl>\n<dt>inner</dt>\n<dd>\n</dd>\n</dl>\n</dd>\n</dl>\n",
            ],
            'closed brace with trailing text keeps a lazy line' => [
                ": t\n\n  {#one % note} hello\n  world{.foo}\nlazy\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p> hello\n<span class=\"foo\">world</span>\nlazy</p>\n</dd>\n</dl>\n",
            ],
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
            'whitespace-only code line keeps the spaces past the body indent' => [
                ": t\n\n  ~~~\n    x\n    \n    y\n  ~~~",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>  x\n  \n  y\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'unindented attribute line ends the list' => [
                ": t\n\n  > q\n{#x}\ntail",
                "<dl>\n<dt>t</dt>\n<dd>\n<blockquote>\n<p>q</p>\n</blockquote>\n</dd>\n</dl>\n<p id=\"x\">tail</p>\n",
            ],
            'break deeper in the item stays paragraph text' => [
                ": t\n\n  - a\n    ---\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\na\n—\noutside\n</li>\n</ul>\n</dd>\n</dl>\n",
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
            'tab after a space is relative indent' => [
                ": t\n\n - parent\n\n \t- child\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<ul>\n<li>\nparent\n<ul>\n<li>\nchild\n</li>\n</ul>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'code keeps a tab after a one-space indent' => [
                ": t\n\n ~~~\n \tfoo\n ~~~\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>\tfoo\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'attribute line with a non-ASCII id' => [
                ": term\n\n  body\n  {#café .note}\n",
                "<dl>\n<dt>term</dt>\n<dd class=\"note\" id=\"café\">\n<p>body</p>\n</dd>\n</dl>\n",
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
            'closed fence keeps the attribute line' => [
                ": t\n\n  ~~~\n  x\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<pre><code>x\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'closed comment keeps the attribute line' => [
                ": t\n\n  %%%\n  c\n  %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n</dd>\n</dl>\n",
            ],
            'fence line inside a paragraph keeps the attribute line' => [
                ": t\n\n  text\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>text\n~~~</p>\n</dd>\n</dl>\n",
            ],
            'indented comment opener keeps the attribute line' => [
                ": t\n\n   %%%\n   note\n  %%%\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n</dd>\n</dl>\n",
            ],
            'div-like line inside a paragraph keeps the attribute line' => [
                ": t\n\n  intro\n  :::\n  ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>intro\n:::\n~~~</p>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open fence after a thematic break' => [
                ": t\n\n\t---\n\t~~~ json\n\t{\"a\":1}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<hr>\n<pre><code class=\"language-json\">{\"a\":1}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open fence after a closed div' => [
                ": t\n\n  ::: d\n  x\n  :::\n  ~~~\n  {#a}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<div class=\"d\">\n<p>x</p>\n</div>\n<pre><code>{#a}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in an indented open fence' => [
                ": t\n\n\t  ~~~ json\n\t{\"k\":1}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code class=\"language-json\">{\"k\":1}\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'comment marker inside an inline attribute keeps the attribute line' => [
                ": t\n\n  body{title=\"abc\n  %%%\n  def\"}\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p><span title=\"abc\n%%%\ndef\">body</span></p>\n</dd>\n</dl>\n",
            ],
            'indented fence in a list item keeps the attribute line' => [
                ": t\n\n  - a\n\n    ~~~\n  {#d}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<ul>\n<li>\n<p>a</p>\n<pre><code></code></pre>\n</li>\n</ul>\n</dd>\n</dl>\n",
            ],
            'unclosed fence ends with its description before a continuation' => [
                ": t\n\n\t~~~\n\tx\n\n: +\n\n\ty\n\t{#d}\n\noutside",
                "<dl>\n<dt>t</dt>\n<dd>\n<pre><code>x\n\n</code></pre>\n</dd>\n<dd id=\"d\">\n<p>y</p>\n</dd>\n</dl>\n<p>outside</p>\n",
            ],
            'fence in a footnote ends with the note' => [
                ": t[^f]\n\n  [^f]: note\n\n    ~~~\n    body\n  {#d}\n",
                "<dl>\n<dt>t<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></dt>\n<dd id=\"d\">\n</dd>\n</dl>\n<section role=\"doc-endnotes\">\n<hr>\n<ol>\n<li id=\"fn1\">\n<p>note</p>\n<pre><code>body\n</code></pre>\n<p><a href=\"#fnref1\" role=\"doc-backlink\">↩︎</a></p>\n</li>\n</ol>\n</section>\n",
            ],
            'inline markup on the last line is no attribute block' => [
                ": t\n\n\tbody\n\t{+added+}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>body\n<ins>added</ins></p>\n</dd>\n</dl>\n",
            ],
            'multiword inline markup on the last line is no attribute block' => [
                ": t\n\n\tbody\n\t{+a new feature+}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>body\n<ins>a new feature</ins></p>\n</dd>\n</dl>\n",
            ],
            'forced quotes on the last line are no attribute block' => [
                ": t\n\n\tbody\n\t{\"a new feature\"}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>body\n“a new feature”</p>\n</dd>\n</dl>\n",
            ],
            'attribute-like line in open comment' => [
                ": t\n\n  %%%\n  {.a}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n</dd>\n</dl>\n",
            ],
            'partly valid brace line on the last line stays text' => [
                ": t\n\n  intro\n  {a + b}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro\n{a + b}</p>\n</dd>\n</dl>\n",
            ],
            'partly valid brace line after a nested term stays text' => [
                ": outer\n\n  : inner\n  {a + b}\n",
                "<dl>\n<dt>outer</dt>\n<dd>\n<dl>\n<dt>inner\n{a + b}</dt>\n<dd>\n</dd>\n</dl>\n</dd>\n</dl>\n",
            ],
            'valid brace line after a nested term' => [
                ": outer\n\n  : inner\n  {#x}\n",
                "<dl>\n<dt>outer</dt>\n<dd id=\"x\">\n<dl>\n<dt>inner</dt>\n<dd>\n</dd>\n</dl>\n</dd>\n</dl>\n",
            ],
            'apostrophe in a name before a comment' => [
                ": t\n\n  intro\n  {#O'Brien % 2024}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"O'Brien\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'apostrophe in a name before a comment and a quoted value' => [
                ": t\n\n  intro\n  {#O'Brien % note % title='x'}\n",
                "<dl>\n<dt>t</dt>\n<dd id=\"O'Brien\" title=\"x\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'double quotes inside a single-quoted value hide no class' => [
                ": t\n\n  intro\n  {title='\" .a \"' .real data=\"x\"}\n",
                "<dl>\n<dt>t</dt>\n<dd class=\"real\" title=\"&quot; .a &quot;\" data=\"x\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'percent sign inside a quoted value is no comment' => [
                ": t\n\n  intro\n  {k='a % b' .c}\n",
                "<dl>\n<dt>t</dt>\n<dd class=\"c\" k=\"a % b\">\n<p>intro</p>\n</dd>\n</dl>\n",
            ],
            'brace line with a non-attribute token stays text' => [
                ": t\n\n  intro\n  {.x y.z}\n",
                "<dl>\n<dt>t</dt>\n<dd>\n<p>intro\n{.x y.z}</p>\n</dd>\n</dl>\n",
            ],
        ];
    }

    public function testFrontmatterShapeInABodyStaysCode(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new FrontmatterExtension());

        $this->assertSame(
            "<dl>\n<dt>t</dt>\n<dd>\n<hr>\n<pre><code>---\n{#d}\n</code></pre>\n</dd>\n</dl>\n",
            $converter->convert(": t\n\n  ---\n  ~~~\n  ---\n  {#d}\n"),
        );
    }

    public function testBlockPatternsRunOncePerDefinitionBody(): void
    {
        $converter = new DjotConverter();
        $calls = 0;
        $converter->getParser()->addBlockPattern('/^!count$/', function (array $lines, int $start, $parent) use (&$calls): int {
            $calls++;
            $paragraph = new Paragraph();
            $paragraph->appendChild(new Text('n' . $calls));
            $parent->appendChild($paragraph);

            return 1;
        });

        $html = $converter->convert(": t\n\n  !count\n  {#d}\n\n: u\n\n  !count\n  {#e}\n");

        $this->assertSame(2, $calls);
        $this->assertStringContainsString("<dd id=\"d\">\n<p>n1</p>", $html);
        $this->assertStringContainsString("<dd id=\"e\">\n<p>n2</p>", $html);
    }

    public function testStrictErrorLeavesNoDefinitionStateBehind(): void
    {
        $converter = new DjotConverter(strict: true);
        try {
            $converter->convert(": t\n\n ~~~\n  old\n ~~~\n  ~~~");
            $this->fail('Expected a parse error');
        } catch (ParseException) {
        }

        $this->assertSame(
            "<blockquote>\n<pre><code>new\n</code></pre>\n</blockquote>\n",
            $converter->convert("> ~~~\n> new\n> ~~~\n"),
        );
    }

    public function testUnclosedAttributeLinesScaleLinearly(): void
    {
        $source = static fn (int $count): string => ": t\n\n" . str_repeat("  {foo\n  \n", $count);
        // Linear is four times; copying every remaining line per opener was sixteen.
        $this->assertLessThan(8.0, $this->bestTime($source(8000)) / $this->bestTime($source(2000)));
    }

    public function testMultiLineAttributesScaleLinearly(): void
    {
        $source = static fn (int $count): string => ": t\n\n" . str_repeat("  {.foo\n   .bar}\n", $count);
        // Linear is four times; the quadratic scan this guards against was sixteen.
        $this->assertLessThan(8.0, $this->bestTime($source(8000)) / $this->bestTime($source(2000)));
    }

    public function testAttributeLineWhenBlocksInterruptParagraphs(): void
    {
        $converter = new DjotConverter(blocksInterruptParagraphs: true);

        $this->assertSame(
            "<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<p>text</p>\n<pre><code>x\n\n</code></pre>\n</dd>\n</dl>\n",
            $converter->convert(": t\n\n  text\n  ```\n  x\n\n  ```\n  {#d}\n"),
        );
    }

    public function testAttributeLineAfterContainersPastTheNestingLimit(): void
    {
        $html = (new DjotConverter())->convert(": t\n\n  " . str_repeat('> ', 300) . "q\n  {#d}\n");

        $this->assertStringStartsWith("<dl>\n<dt>t</dt>\n<dd id=\"d\">\n<blockquote>", $html);
    }

    /**
     * @return array<string, array{string}> PHP appended to each nested term line.
     */
    public static function nestedBodyProvider(): array
    {
        return [
            'plain nested terms' => [''],
            'one-space heading before each nested term' => [' . str_repeat("  ", $i) . " # h\n\n"'],
            'empty one-space fence before each nested term' => [' . str_repeat("  ", $i) . " ~~~\n" . str_repeat("  ", $i) . " ~~~\n\n"'],
        ];
    }

    #[DataProvider('nestedBodyProvider')]
    public function testNestedBodiesKeepNoSecondCopyOfTheirLines(string $after): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . ';'
            . '$s = "";'
            . 'for ($i = 0; $i < 80; $i++) { $s .= str_repeat("  ", $i) . ": t$i\n\n"' . $after . '; }'
            . '$s .= str_repeat("  ", 80) . str_repeat("word ", 190000) . "\n";'
            . '(new \Djot\DjotConverter())->convert($s);'
            . 'echo "done";';
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=120M', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('done', $output);
    }

    public function testDefinitionBodiesScale(): void
    {
        $flat = static function (int $count): string {
            $source = '';
            for ($k = 0; $k < $count; $k++) {
                $source .= ": t{$k}\n\n  - a\n  > q\n\n ~~~\n  x\n ~~~\n  {#d{$k}}\n\n";
            }

            return $source;
        };
        $nested = static function (int $depth): string {
            $source = '';
            for ($k = 0; $k < $depth; $k++) {
                $source .= str_repeat('  ', $k) . ": t{$k}\n\n";
            }
            for ($k = $depth - 1; $k >= 0; $k--) {
                $source .= str_repeat('  ', $k + 1) . "{#d{$k}}\n";
            }

            return $source;
        };
        // Doubling the input may cost up to about twice (flat) or four times (nested, like master).
        $this->assertLessThan(4.0, $this->bestTime($flat(800)) / $this->bestTime($flat(400)));
        $this->assertLessThan(7.0, $this->bestTime($nested(60)) / $this->bestTime($nested(30)));
    }

    private function bestTime(string $source): float
    {
        $best = INF;
        for ($run = 0; $run < 3; $run++) {
            $start = hrtime(true);
            (new DjotConverter())->convert($source);
            $best = min($best, hrtime(true) - $start);
        }

        return (float)$best;
    }
}
