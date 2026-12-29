<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Inline cases where djot-php differed from djot.js.
 */
class InlineParityTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function htmlProvider(): array
    {
        return [
            'F5 unmatched double quote after a digit' => [
                "a 12\" pizza\n",
                "<p>a 12“ pizza</p>\n",
            ],
            'F5 unmatched double quote inside a word' => [
                "foo\"bar\n",
                "<p>foo“bar</p>\n",
            ],
            'F5 unmatched single quote at the end' => [
                "x '\n",
                "<p>x ’</p>\n",
            ],
            'F5 unmatched single quote between spaces' => [
                "a ' b\n",
                "<p>a ’ b</p>\n",
            ],
            'F5 two unmatched single quotes' => [
                "''\n",
                "<p>’’</p>\n",
            ],
            'F5 two unmatched double quotes' => [
                "\"\"\n",
                "<p>““</p>\n",
            ],
            'F5 apostrophe in a word closes an open quote' => [
                "x 'a it's\n",
                "<p>x ‘a it’s</p>\n",
            ],
            'F5 matched quotes keep their pairing' => [
                "'a' and \"b\" it's\n",
                "<p>‘a’ and “b” it’s</p>\n",
            ],
            'closing quotes after a colon' => [
                "\"Note:\"\n(\"Tip:\")\nWrite \"Note:\" before it, or 'Tip:' instead.\n",
                "<p>“Note:”\n(“Tip:”)\nWrite “Note:” before it, or ‘Tip:’ instead.</p>\n",
            ],
            'quote after a colon skips an opener a closed pair encloses' => [
                "The 'size \"small' model:\"large\"\n",
                "<p>The ‘size “small’ model:“large”</p>\n",
            ],
            'single quote after a colon does not open' => [
                "key:''value' field:'Note:'\n",
                "<p>key:’‘value’ field:’Note:’</p>\n",
            ],
            'quote after a colon skips an opener inside a finished link' => [
                "[word 'note](url):'\n",
                "<p><a href=\"url\">word ’note</a>:’</p>\n",
            ],
            'quote after a colon skips an opener inside finished emphasis' => [
                "_'a_ x:'\n",
                "<p><em>’a</em> x:’</p>\n",
            ],
            'no-break space after a colon quote is not whitespace' => [
                "key:\"\u{00A0}value\" key:\"\u{00A0} b\"\n",
                "<p>key:“\u{00A0}value” key:“\u{00A0} b”</p>\n",
            ],
            'quotes after a colon close openers under dropped ones' => [
                "\"a \"b \" \" x:\" x:\"\n",
                "<p>“a “b “ “ x:” x:”</p>\n",
            ],
            'single quote after a colon drops the opener above the one it closes' => [
                "'a ' x:'\n",
                "<p>‘a ’ x:’</p>\n",
            ],
            'quote after a colon skips an opener a plain closer closed' => [
                "\"The symbol \" means inches\" key:\"value\"\n",
                "<p>“The symbol “ means inches” key:“value”</p>\n",
            ],
            'quote after a colon skips an opener inside an explicit pair' => [
                "{\"He said 'hello\"} X:'\n",
                "<p>“He said ’hello” X:’</p>\n",
            ],
            'quote run after a colon keeps a digit opener' => [
                "key:''123' key:''til tomorrow'\n",
                "<p>key:’‘123’ key:’‘til tomorrow’</p>\n",
            ],
            'quote after a colon after explicit closers without openers' => [
                "a\"} b'} x:\"c\"\n",
                "<p>a” b’ x:“c”</p>\n",
            ],
            'quotes after colons after closed pairs' => [
                "\"a _\"b_ \"c\" x:\"d\" e:\"f\"\n",
                "<p>“a _”b_ “c” x:“d” e:“f”</p>\n",
            ],
            'apostrophe after a colon quote leaves a link opener alone' => [
                "[word 'note](url):' can't\n",
                "<p><a href=\"url\">word ’note</a>:’ can’t</p>\n",
            ],
            'F10 trailing space in a term' => [
                ": term \n\n  def\n",
                "<dl>\n<dt>term</dt>\n<dd>\n<p>def</p>\n</dd>\n</dl>\n",
            ],
            'F10 trailing space on a continued term' => [
                ": a\n  b \n\n  d\n",
                "<dl>\n<dt>a\nb</dt>\n<dd>\n<p>d</p>\n</dd>\n</dl>\n",
            ],
            'F11 spaces around a destination' => [
                "[x]( http://y )\n",
                "<p><a href=\" http://y \">x</a></p>\n",
            ],
            'F11 spaces around an image source' => [
                "![a]( b )\n",
                "<p><img alt=\"a\" src=\" b \"></p>\n",
            ],
            'F11 indentation after a break in a destination' => [
                "[x](y \n  z)\n",
                "<p><a href=\"y z\">x</a></p>\n",
            ],
            'F16 dashes in a failed attribute' => [
                "{1--}\n\n{1-}\n",
                "<p>{1--}</p>\n<p>{1-}</p>\n",
            ],
            'F16 dashes after a class in a failed attribute' => [
                "{.a --}\n",
                "<p>{.a --}</p>\n",
            ],
            'F16 dots in an unclosed attribute' => [
                "{...\n",
                "<p>{...</p>\n",
            ],
            'F16 dashes inside a key' => [
                "w{1--x} y\n",
                "<p>w{1--x} y</p>\n",
            ],
            'F16 dashes after a failed attribute key' => [
                "{a -- b}\n",
                "<p>{a – b}</p>\n",
            ],
            'F16 dashes before a closing brace' => [
                "x --}\n",
                "<p>x --}</p>\n",
            ],
            'F16 longer dash run before a closing brace' => [
                "a----}\n",
                "<p>a—-}</p>\n",
            ],
            'Unclosed delete opener before two more hyphens' => [
                '{---',
                "<p>{-–</p>\n",
            ],
            'Unclosed delete opener before one more hyphen' => [
                '{--_',
                "<p>{--_</p>\n",
            ],
            'Unclosed delete opener before a smart quote' => [
                '{--"',
                "<p>{--“</p>\n",
            ],
            'Unclosed delete opener after code' => [
                '`x`{---',
                "<p><code>x</code>{-–</p>\n",
            ],
            'Unclosed delete opener across a line break' => [
                "{--\né",
                "<p>{--\né</p>\n",
            ],
            'Unclosed delete opener before a colon' => [
                '{--:',
                "<p>{--:</p>\n",
            ],
            'Unclosed delete opener before a heading marker' => [
                "{--\n=",
                "<p>{--\n=</p>\n",
            ],
            'Closed delete with a hyphen in its content' => [
                '{---}',
                "<p><del>-</del></p>\n",
            ],
            'F25 comment-only attribute with a blank' => [
                "{ %}\npara\n",
                "<p>para</p>\n",
            ],
            'F25 comment-only attribute with blanks around it' => [
                "{ % }\n",
                '',
            ],
            'F25 empty highlight' => [
                "{==}\n",
                "<p>{==}</p>\n",
            ],
            'F25 empty insert and later closer' => [
                "{++}y+}\n",
                "<p><ins>+}y</ins></p>\n",
            ],
            'F25 empty delete' => [
                "{--}\n",
                "<p>{--}</p>\n",
            ],
            'F25 unclosed verbatim trailing space' => [
                "x `y \n",
                "<p>x <code>y</code></p>\n",
            ],
            'F25 unclosed double verbatim trailing spaces' => [
                "x ``y  \n",
                "<p>x <code>y</code></p>\n",
            ],
            'F25 unclosed math trailing space' => [
                "x \$`y \n",
                "<p>x <span class=\"math inline\">\\(y\\)</span></p>\n",
            ],
            'F25 unclosed display math trailing space' => [
                "x \$\$`y \n",
                "<p>x <span class=\"math display\">\\[y\\]</span></p>\n",
            ],
            'F25 unclosed fence in a definition keeps two blank lines' => [
                ": ```\n\n\n",
                "<dl>\n<dt></dt>\n<dd>\n<pre><code>\n\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'F25 unclosed fence in a definition keeps a blank line' => [
                ": ```\n\n",
                "<dl>\n<dt></dt>\n<dd>\n<pre><code>\n</code></pre>\n</dd>\n</dl>\n",
            ],
            'F25 empty reference label' => [
                "[]: /u\n\n[x][]\n",
                "<p><a>x</a></p>\n",
            ],
            'F25 empty reference label is not used' => [
                "[][]\n\n[]: /u\n",
                "<p><a></a></p>\n",
            ],
            'F25 empty reference label is not used inside text' => [
                "x [][] y\n\n[]: /u\n",
                "<p>x <a></a> y</p>\n",
            ],
        ];
    }

    #[DataProvider('htmlProvider')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($input));
    }
}
