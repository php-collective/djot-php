<?php

declare(strict_types=1);

namespace Djot\Parser\Utility;

use Djot\Node\Inline\Text;

/**
 * Pairs a double quote after a colon with its opener the way djot.js does, within one inline text.
 *
 * The quotes of a markup-free stretch of the text are matched by djot.js's rules. Markup ends the stretch:
 * the parser may read it differently from djot.js, so nothing is paired across it. A quote that might close
 * an opener outside the stretch makes what it could remove uncertain, and an uncertain opener is never paired.
 *
 * @internal
 */
final class ColonQuoteScan
{
    /**
     * @var string
     */
    private const BOUNDARIES = '[]_*^~{}<>`$\\';

    private int $scannedTo = 0;

    /**
     * Whether nothing before the stretch can hold an opener: the start of a root text.
     */
    private bool $closed;

    /**
     * Openers below this stack index may already be gone in djot.js.
     */
    private int $uncertainBelow = 0;

    /**
     * @var list<array{quote: string, at: int, node: ?\Djot\Node\Inline\Text, uncertain: bool}>
     */
    private array $openers = [];

    /**
     * Stack indexes of the openers of each quote, oldest first.
     *
     * @var array<string, list<int>>
     */
    private array $byQuote = ['"' => [], "'" => []];

    /**
     * @param string $text The inline text the parser reads
     * @param bool $root Whether the text is a whole paragraph, cell or heading, so nothing encloses it
     */
    public function __construct(private string $text, private bool $root)
    {
        $this->closed = $root;
    }

    public function reads(string $text): bool
    {
        return $text === $this->text;
    }

    /**
     * The opener a double quote at $at, right after a colon, closes in djot.js, when it is certain.
     */
    public function colonOpener(int $at): ?Text
    {
        $this->advance($at);
        $count = count($this->byQuote['"']);
        $index = $count === 0 ? null : $this->byQuote['"'][$count - 1];
        if ($index === null || $index < $this->uncertainBelow) {
            return null;
        }
        $opener = $this->openers[$index];

        return $opener['uncertain'] || $opener['at'] === $at - 1 ? null : $opener['node'];
    }

    /**
     * Reads the quote the parser rendered at $at as $node; a forced quote is markup.
     */
    public function quote(int $at, string $quote, Text $node, bool $forced): void
    {
        $this->advance($at);
        if ($forced) {
            $this->boundary();
        } else {
            $this->match($at, $quote, $node);
        }
        $this->scannedTo = $at + 1;
    }

    /**
     * Reads the text before $at; quotes there were not rendered as quotes, so they have no node.
     */
    private function advance(int $at): void
    {
        $from = $this->scannedTo;
        while (($next = $from + strcspn($this->text, self::BOUNDARIES . "\"'", $from, max(0, $at - $from))) < $at) {
            $char = $this->text[$next];
            if ($char === '"' || $char === "'") {
                $this->match($next, $char, null);
            } else {
                $this->boundary();
            }
            $from = $next + 1;
        }
        $this->scannedTo = max($this->scannedTo, $at);
    }

    private function boundary(): void
    {
        $this->openers = [];
        $this->byQuote = ['"' => [], "'" => []];
        $this->uncertainBelow = 0;
        $this->closed = false;
    }

    private function match(int $at, string $quote, ?Text $node): void
    {
        $prev = $at > 0 ? $this->text[$at - 1] : null;
        // null: the character before the text is not known.
        $prevSpace = $prev === null ? ($this->root ? true : null) : str_contains(" \t\r\n", $prev);
        $next = $this->text[$at + 1] ?? null;
        // The end of a nested text is its container's closing delimiter.
        $nextSpace = $next === null ? $this->root : str_contains(" \t\r\n", $next);

        $count = count($this->byQuote[$quote]);
        $index = $count === 0 ? null : $this->byQuote[$quote][$count - 1];
        $uncertain = false;
        if ($prevSpace === false && $index !== null && $this->openers[$index]['at'] !== $at - 1) {
            $opener = $this->openers[$index];
            $this->popTo($index);
            if (!$opener['uncertain'] && $index >= $this->uncertainBelow) {
                return;
            }
            // If that opener was gone, this quote closes an older one or opens.
            $this->uncertainBelow = count($this->openers);
            $uncertain = true;
        } elseif ($prevSpace !== true && $index === null && !$this->closed) {
            // It may close an opener before the stretch, which removes every opener in it.
            $this->uncertainBelow = count($this->openers);
            $uncertain = true;
        }
        if ($nextSpace) {
            return;
        }
        if ($quote === "'" && $prevSpace !== true) {
            if ($prev !== null && !str_contains("\"'-([", $prev)) {
                return;
            }
            $uncertain = $uncertain || $prev === null;
        }
        $this->byQuote[$quote][] = count($this->openers);
        $this->openers[] = ['quote' => $quote, 'at' => $at, 'node' => $node, 'uncertain' => $uncertain];
    }

    private function popTo(int $index): void
    {
        for ($top = count($this->openers) - 1; $top >= $index; $top--) {
            array_pop($this->byQuote[$this->openers[$top]['quote']]);
            array_pop($this->openers);
        }
        $this->uncertainBelow = min($this->uncertainBelow, $index);
    }
}
