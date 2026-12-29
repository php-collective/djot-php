<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded generator of small Djot documents for the Markdown output differential.
 *
 * A case puts one or two inline shapes into one block context (paragraph, heading,
 * table cell, list item, quote, footnote), so a failing case points at one defect.
 * The pools hold the shapes that broke GFM fidelity before: pipes in table cells
 * and code spans, footnote labels GFM folds or rejects, backslashes and parens in
 * link destinations, titles, padded code spans and braces. SHAPES adds fixed
 * cases for defects found in review.
 */
class DjotCaseGenerator
{
    /**
     * @var array
     */
    private const WORDS = [
        'x', 'foo bar', 'a|b', 'a\\|b', '1*2', 'a_b', 'x~y', '#', '<t>', 'a & b',
        'a\\\\b', 'a\\\\',
        '{x}', 'x}', '[x]', 'q\'s', '"q"', 'x:', '+', 'a\\*b', 'x)', '(y',
        '%', 'a\\\\|b',
    ];

    /**
     * @var array
     */
    private const CODE = [
        'c', 'c|d', 'a\\|b', 'a\\\\|b', 'a\\', '|', ' x ', '{x}', 'a*b', '[x](y)',
        '`', ' ` ', 'x  y',
    ];

    /**
     * @var array
     */
    private const DESTINATIONS = [
        '/u', '/u\\\\', '/a(b)', '/a\\)b', '/a\\(b', '/a|b', '/a\\\\|b', '<u>', '/a>b', '/a*b_c',
        'https://e.x/?a=1&b=2', '', '/a"b', '/a\'b', '/a%20b', '#f', '/a\\\\\\)b', '/a{b}', '/a b', '/a<b',
    ];

    /**
     * @var array
     */
    private const TITLES = ['t', 'a \\"q\\"', 'a|b', 'x)y', 'a\\\\b', 'it\'s', '(t)', 'a\\\\'];

    /**
     * @var array
     */
    private const AUTOLINKS = [
        'https://e.x/a', 'https://e.x/a\\\\', 'https://e.x/a|b', 'https://e.x/(a)', 'https://e.x/a)b', 'me@e.x',
    ];

    /**
     * @var array
     */
    private const LABELS = [
        'a', 'A', 'a b', 'A B', '1', 'x-2', 'x', 'ä', 'Ä', 'n_1',
        'fn', 'fn_2', 'x-1', 'a.b', 'ß', 'SS',
    ];

    /**
     * @var array
     */
    private const CONTEXTS = [
        'p', 'p', 'heading', 'cell', 'header', 'tight', 'loose', 'nested', 'ordered', 'quote',
        'note',
        'continued', 'labels', 'listed', 'long',
    ];

    /**
     * Shapes appended after the random cases, each with the contexts it is checked in.
     * Appending keeps the ids of the random cases stable.
     *
     * @var array<string, list<string>>
     */
    private const SHAPES = [
        '`a`[`b  c`]{.c}' => ['p', 'cell', 'tight'],
        '\\``a`' => ['p', 'cell', 'quote'],
        "[a](/u){title=\"a\n- b\"}" => ['p', 'tight', 'quote'],
        "![a](/u){title=\"a\n> b\"}" => ['p', 'tight', 'quote'],
        '[a](/u){title="Use &copy;"}' => ['p', 'cell'],
        '[a](/u&copy;)' => ['p', 'cell'],
        '[a](/u x&amp;)' => ['p'],
        'a &copy; b' => ['p', 'cell', 'heading'],
        '`a|b`' => ['header only'],
        'a|b' => ['header only'],
        'see https://e.x/&copy;y' => ['p', 'cell'],
        'see www.e.x/a' => ['p', 'tight'],
        'mail me@e.x now' => ['p', 'quote'],
        'x' => ['list into div', 'div into list'],
        '_x!_foo#' => ['p', 'cell'],
        '[me@e.x][missing]' => ['p', 'cell'],
        '[see https://e.x/a][missing]' => ['p'],
        "[\n_a_][missing] more _word_" => ['p', 'quote'],
        '[www.e.x/&copy;](/u)' => ['p', 'cell'],
        'a&copy;b' => ['abbreviation'],
        '[https://e.x/[a&copy;]{.c}](/u)' => ['p', 'cell'],
        '[www.e.x/a\\*b](/u)' => ['p'],
        '[x][r]{TITLE=last}' => ['reference'],
        '[x][missing]{href="/real" title="tip"}' => ['p'],
        '[[https]{.x}://e.x/a&copy;](/u)' => ['p', 'cell'],
    ];

    private Randomizer $random;

    public function __construct(private int $seed = 390)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * @return array<string, string> Case id => Djot source
     */
    public function generate(int $count): array
    {
        $this->random = new Randomizer(new Mt19937($this->seed));
        $cases = [];
        $size = 0;
        while ($size < $count) {
            $djot = $this->context($this->pick(self::CONTEXTS), $this->inlines());
            if ($this->int(0, 4) === 0) {
                $djot .= "\n\n" . $this->context($this->pick(['p', 'cell', 'tight', 'quote']), $this->inlines());
            }
            $djot .= "\n";
            $cases[substr(sha1($djot), 0, 12)] = $djot;
            $size = count($cases);
        }
        foreach (self::SHAPES as $inline => $contexts) {
            foreach ($contexts as $context) {
                $djot = $this->context($context, $inline) . "\n";
                $cases[substr(sha1($djot), 0, 12)] = $djot;
            }
        }

        return $cases;
    }

    private function context(string $context, string $inline): string
    {
        $align = $this->pick(['---', ':--', '--:', ':-:']);

        return match ($context) {
            'p' => $inline,
            'heading' => '# ' . $inline,
            'cell' => "| h | i |\n|" . $align . "|---|\n| " . $inline . ' | x |',
            'header' => '| ' . $inline . " | i |\n|---|" . $align . "|\n| x | y |",
            'tight' => '- ' . $inline . "\n- x",
            'loose' => '1. ' . $inline . "\n\n2. x",
            'nested' => "- x\n\n  + " . $inline,
            'ordered' => '3) ' . $inline,
            'quote' => '> ' . $inline,
            'note' => 'x[^n]' . "\n\n[^n]: " . $inline,
            'continued' => 'x[^n]' . "\n\n[^n]: y\n\n    " . $inline . "\n\n    z",
            'labels' => $this->labels(),
            'long' => '1234567890. ' . $inline . "\n1234567891. x",
            'header only' => '| ' . $inline . " |\n|" . $align . '|',
            'list into div' => "1. a\n\na. b\n\n::: d\n\n3) " . $inline . "\n\n:::",
            'reference' => $inline . "\n\n{title=first}\n[r]: /u",
            'abbreviation' => $inline . "\n\n*[" . $inline . ']: T',
            'div into list' => "::: d\n\n1) a\n\n:::\n\na) " . $inline,
            default => "- x\n\n  | " . $inline . " |\n  |---|\n  | y |",
        };
    }

    private function labels(): string
    {
        $first = $this->pick(self::LABELS);
        $second = $this->pick(self::LABELS);

        return 'x[^' . $first . '] y[^' . $second . ']' . "\n\n[^" . $first . ']: one' . "\n\n[^" . $second . ']: two';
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
        return match ($this->int(0, $depth > 0 ? 6 : 13)) {
            0, 1, 2 => $this->pick(self::WORDS),
            3, 4 => $this->code(),
            5 => '_' . $this->pick(['x', 'a b', 'a|b']) . '_',
            6 => '*' . $this->pick(['x', 'a b', 'a|b']) . '*',
            7, 8 => '[' . ($this->int(0, 3) === 0 ? $this->inline($depth + 1) : $this->pick(['x', 'a|b', 'a b']))
                . '](' . $this->pick(self::DESTINATIONS) . ')' . $this->attributes(),
            9 => '![' . $this->pick(['i', 'a|b', 'a b', '']) . '](' . $this->pick(self::DESTINATIONS) . ')' . $this->attributes(),
            10 => '<' . $this->pick(self::AUTOLINKS) . '>',
            11 => '[' . $this->inline($depth + 1) . ']{' . $this->pick(['.c', '#i', 'k=v']) . '}',
            12 => $this->pick(['{=x=}', '{+a|b+}', '{-x-}', '^a|b^', '~x~', '{=a|b=}']),
            default => $this->pick(['\\*', '\\|', '\\{', '\\}', '\\[', '\\\\', '\\`']) . 'x',
        };
    }

    private function code(): string
    {
        $content = $this->pick(self::CODE);

        return str_contains($content, '`') ? '`` ' . $content . ' ``' : '`' . $content . '`';
    }

    private function attributes(): string
    {
        return $this->int(0, 2) === 0 ? '{title="' . $this->pick(self::TITLES) . '"}' : '';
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
