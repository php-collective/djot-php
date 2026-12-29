<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded generator of small HTML documents for the HtmlToDjot round trip.
 *
 * A case puts one or two inline shapes into one block context (paragraph, list
 * item, table cell, definition, quote, div, footnote), so a failing case points at
 * one defect. The HTML follows djot-php's own output (attribute order, footnote
 * section, item layout), so a difference after HTML -> Djot -> HTML is a converter
 * defect, not a spelling of the input.
 */
class HtmlCaseGenerator
{
    /**
     * @var array
     */
    private const TEXT = [
        'x', 'foo bar', 'a|b', '|x', 'x|', '| x |', 'x)', '(y', 'a\\b', 'a\\',
        '*s*', '_u_', '`', '{x}', '[x]',
        'x:', ': x', '- x', '1. x', '# h', 'a<b', 'a&b', '"q"', '~x~', '^x^',
        '+', '> x', '::: x',
        ':x:', '[^x]', 'a]b', '{.c}',
    ];

    /**
     * @var array
     */
    private const CODE = [
        'c', 'c|d', "a\n\nb", "a\nb", '`', 'a\\', 'x)', ' x', '``', '|',
        "\n\nx", 'a  b', ' ', "x\n", 'a\`',
    ];

    /**
     * @var array
     */
    private const DESTINATIONS = [
        '/u', '/a)b', '/a(b', '/a(b)c', '/u\\', 'https://e.x/?a=1&b=2', '#f', '/a"b', '/a\\)b', '/a<b',
        '/a|b', '/a*b', '/a`b', '/a b', '/a)(b', '', '/a\\`b', '/a\\*b', '/a(b"c',
    ];

    /**
     * @var array
     */
    private const TITLES = ['t', 't "q"', 'a)b', 'a\\b', 'x\'y', '(t)', 'a|b'];

    /**
     * @var array
     */
    private const IDS = ['a', 'a.b', 'x-1', 'a:b', 'a_b', 'p-1.5'];

    /**
     * @var array
     */
    private const CLASSES = ['c', 'p-1.5', 'a.b', 'c d', 'x-1', 'a:b'];

    /**
     * @var array
     */
    private const CONTEXTS = [
        'p', 'p', 'tight', 'loose', 'single', 'nested', 'ordered', 'cell', 'header', 'term',
        'definition',
        'quote', 'div', 'note', 'note-list', 'paren',
    ];

    private Randomizer $random;

    /**
     * @var list<array{string, bool}>
     */
    private array $noteBodies = [];

    public function __construct(private int $seed = 398)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * @return array<string, string> Case id => HTML
     */
    public function generate(int $count): array
    {
        $this->random = new Randomizer(new Mt19937($this->seed));
        $cases = [];
        $size = 0;
        while ($size < $count) {
            $html = $this->document();
            $cases[substr(sha1($html), 0, 12)] = $html;
            $size = count($cases);
        }

        return $cases;
    }

    private function document(): string
    {
        $this->noteBodies = [];
        $blocks = [$this->context($this->pick(self::CONTEXTS), $this->inlines())];
        if ($this->int(0, 4) === 0) {
            $blocks[] = $this->int(0, 1) === 0
                ? '<pre><code>' . $this->escape($this->pick(self::CODE)) . "\n</code></pre>"
                : $this->context($this->pick(self::CONTEXTS), $this->inlines());
        }
        if ($this->noteBodies) {
            $items = [];
            foreach ($this->noteBodies as $n => [$body, $paragraph]) {
                $number = $n + 1;
                $backlink = '<a href="#fnref' . $number . '" role="doc-backlink">↩︎</a>';
                $items[] = '<li id="fn' . $number . '">' . "\n"
                    . ($paragraph ? '<p>' . $body . $backlink . '</p>' : $body . "\n<p>" . $backlink . '</p>') . "\n" . '</li>';
            }
            $blocks[] = '<section role="doc-endnotes">' . "\n<hr>\n<ol>\n" . implode("\n", $items) . "\n</ol>\n</section>";
        }

        return implode("\n", $blocks) . "\n";
    }

    private function context(string $context, string $inline): string
    {
        $attributes = $this->int(0, 5) === 0 ? $this->attributes() : '';
        $item = $this->int(0, 7) === 0 ? ' class="' . $this->attribute($this->pick(self::CLASSES)) . '"' : '';

        return match ($context) {
            'p' => '<p' . $attributes . '>' . $inline . '</p>',
            'tight' => '<ul' . $attributes . ">\n<li" . $item . ">\n" . $inline . "\n</li>\n<li>\nx\n</li>\n</ul>",
            'loose' => '<ul' . $attributes . ">\n<li" . $item . ">\n<p>" . $inline . "</p>\n</li>\n<li>\n<p>x</p>\n</li>\n</ul>",
            // Djot has no single loose item holding one paragraph; a second one keeps it loose.
            'single' => '<ul' . $attributes . ">\n<li" . $item . ">\n<p>" . $inline . "</p>\n<p>x</p>\n</li>\n</ul>",
            'nested' => "<ul>\n<li>\nx\n<ul" . $attributes . ">\n<li" . $item . ">\n" . $inline . "\n</li>\n</ul>\n</li>\n</ul>",
            'ordered' => '<ol' . $attributes . ' start="3">' . "\n<li>\n" . $inline . "\n</li>\n</ol>",
            'cell' => '<table' . $attributes . ">\n<tr>\n<td>" . $inline . "</td>\n<td>x</td>\n</tr>\n</table>",
            'header' => '<table' . $attributes . ">\n<tr>\n<th>" . $inline . "</th>\n</tr>\n<tr>\n<td>x</td>\n</tr>\n</table>",
            'term' => '<dl' . $attributes . ">\n<dt>" . $inline . "</dt>\n<dd>\n<p>x</p>\n</dd>\n</dl>",
            'definition' => '<dl' . $attributes . ">\n<dt>x</dt>\n<dd>\n<p>" . $inline . "</p>\n</dd>\n</dl>",
            'quote' => "<blockquote>\n<p" . $attributes . '>' . $inline . "</p>\n</blockquote>",
            'div' => '<div class="' . $this->attribute($this->pick(self::CLASSES)) . '"'
                . ($attributes === '' ? '' : ' id="' . $this->attribute($this->pick(self::IDS)) . '"') . ">\n<p>" . $inline . "</p>\n</div>",
            'paren' => '<ol' . $attributes . ' start="2">' . "\n<li>\n<p>" . $inline . "</p>\n<p>x</p>\n</li>\n</ol>",
            'note-list' => '<p>x' . $this->noteRef("<ul>\n<li>\n" . $inline . "\n</li>\n</ul>", false) . '</p>',
            default => '<p>x' . $this->noteRef($inline) . '</p>',
        };
    }

    private function attributes(): string
    {
        return match ($this->int(0, 2)) {
            0 => ' id="' . $this->attribute($this->pick(self::IDS)) . '"',
            1 => ' class="' . $this->attribute($this->pick(self::CLASSES)) . '"',
            default => ' id="' . $this->attribute($this->pick(self::IDS)) . '" class="' . $this->attribute($this->pick(self::CLASSES)) . '"',
        };
    }

    private function inlines(): string
    {
        $inline = $this->inline(0);
        if ($this->int(0, 2) === 0) {
            $inline .= $this->pick([' ', '']) . $this->inline(0);
        }

        return $inline;
    }

    private function inline(int $depth): string
    {
        return match ($this->int(0, $depth > 0 ? 5 : 13)) {
            0, 1, 2 => $this->escape($this->pick(self::TEXT)),
            3, 4 => '<code>' . $this->escape($this->pick(self::CODE)) . '</code>',
            5 => $this->wrap($this->pick(['em', 'strong', 'sup', 'sub', 'mark', 'ins', 'del'])),
            6, 7 => '<a href="' . $this->attribute($this->pick(self::DESTINATIONS)) . '"' . $this->title() . '>'
                . $this->inline($depth + 1) . '</a>',
            8, 9 => $this->image(),
            10 => '<span class="' . $this->attribute($this->pick(self::CLASSES)) . '">' . $this->inline($depth + 1) . '</span>',
            11 => '<abbr title="' . $this->attribute($this->pick(self::TITLES)) . '">' . $this->escape($this->pick(['A', 'a|b', 'C++'])) . '</abbr>',
            12 => '<q>' . $this->escape($this->pick(['x', 'a b', 'a|b'])) . '</q>',
            default => $this->escape($this->pick(['x', 'foo'])) . "<br>\n" . $this->escape($this->pick(self::TEXT)),
        };
    }

    private function wrap(string $tag): string
    {
        return '<' . $tag . '>' . $this->escape($this->pick(['x', 'a b', 'a|b', '|x'])) . '</' . $tag . '>';
    }

    private function image(): string
    {
        return '<img alt="' . $this->attribute($this->pick(['i', 'a|b', '', 'a]b', 'a*b'])) . '" src="'
            . $this->attribute($this->pick(self::DESTINATIONS)) . '"' . $this->title() . '>';
    }

    private function title(): string
    {
        return $this->int(0, 2) === 0 ? ' title="' . $this->attribute($this->pick(self::TITLES)) . '"' : '';
    }

    private function noteRef(string $body, bool $paragraph = true): string
    {
        $this->noteBodies[] = [$body, $paragraph];
        $number = count($this->noteBodies);

        return '<a id="fnref' . $number . '" href="#fn' . $number . '" role="doc-noteref"><sup>' . $number . '</sup></a>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES);
    }

    private function attribute(string $value): string
    {
        return htmlspecialchars($value, ENT_COMPAT);
    }

    private function int(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    /**
     * @param list<string> $pool
     */
    private function pick(array $pool): string
    {
        return $pool[$this->random->getInt(0, count($pool) - 1)];
    }
}
