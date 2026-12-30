<?php

declare(strict_types=1);

namespace Djot\Parser\Block;

use Closure;
use Djot\Parser\Utility\AttributeParser;

/**
 * Follows the block structure of a quote's inner lines to tell whether they leave a paragraph
 * or heading open, which is what lets an unmarked line continue the quote (djot.js `isLazy`).
 *
 * Works line by line on a stack of open containers and one open leaf block, as djot.js does.
 * It builds no nodes and has no side effects. Which lines open a block must stay in sync with
 * BlockParser::parseBlockLines().
 *
 * @internal
 */
final class OpenTextScanner
{
    /**
     * First characters of the lines that can open a block, apart from alphabetic list markers.
     *
     * @var string
     */
    private const MARKER_CHARS = '#>-*+~`|^[%:({0123456789';

    /**
     * Open containers, outermost first: quote, div, item, term (a definition list item) or footnote.
     * `indent` is the marker's column and `width` the content's, both counted from the content of
     * the container around it; `length` is a div's fence length.
     *
     * @var list<array{type: string, indent: int, width: int, length: int}>
     */
    private array $containers = [];

    /**
     * The open leaf block of the innermost container: text, heading, code, comment, attributes
     * or reference; or term, for a definition term that has no text yet.
     */
    private ?string $leaf = null;

    /**
     * The kind of container on whose marker line the open paragraph started, or '' for a line of its own.
     */
    private string $textStart = '';

    /**
     * Column of an open attribute block or reference definition.
     */
    private int $leafIndent = 0;

    private string $fenceChar = '';

    private int $fenceLength = 0;

    private string $attributeState = '';

    /**
     * @var array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool}
     */
    private array $braces = ['depth' => 0, 'inQuote' => false, 'quoteChar' => '', 'pendingEscape' => false];

    /**
     * Line and offset up to which $braces has read the open paragraph.
     */
    private int $readLine = 0;

    private int $readOffset = 0;

    /**
     * Count of lines scanned.
     */
    private int $scanned = 0;

    /**
     * @param \Djot\Parser\Block\FencedBlockParser $fences
     * @param \Djot\Parser\Block\ListParser $lists
     * @param \Closure(string): bool $isOneLineBlock Whether a line is a table row, thematic break or closed attribute block.
     * @param \Closure(string, bool): bool $interruptsText Whether a line ends the paragraph above it, which starts on a list marker's line or not.
     * @param \Closure(string, array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool}): array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool} $scanBraces
     * @param int $maxContainers Content nested deeper than this is literal text.
     */
    public function __construct(
        private readonly FencedBlockParser $fences,
        private readonly ListParser $lists,
        private readonly Closure $isOneLineBlock,
        private readonly Closure $interruptsText,
        private readonly Closure $scanBraces,
        private readonly int $maxContainers,
    ) {
    }

    /**
     * Whether $lines leave a paragraph or heading open that an unmarked line can continue.
     * Lines seen by an earlier call are not read again.
     *
     * @param array<string> $lines
     * @param string $next The unmarked line, which opens no block.
     */
    public function takesLazyLine(array $lines, string $next): bool
    {
        for ($count = count($lines); $this->scanned < $count; $this->scanned++) {
            $this->scanLine($lines);
        }
        if ($this->leaf === 'attributes' && $this->fences->parseFencedCommentOpener($next) !== null) {
            // After the quote an indented `%%%` would open a comment and hide the text below it.
            $this->startText(0);
        }

        return $this->leaf === 'text' || $this->leaf === 'heading';
    }

    /**
     * Take a lazy line, which changes nothing that is open.
     *
     * @return string The line as the block parser has to see it: list items strip
     *     indentation, so a `%%%` line gets just enough of it to stay text.
     */
    public function addLazyLine(string $line): string
    {
        $this->scanned++;
        if (
            $this->fences->parseFencedCommentOpener($line) === null
            || in_array('footnote', array_column($this->containers, 'type'), true)
        ) {
            return $line;
        }

        $innermost = $this->containers === [] ? null : $this->containers[count($this->containers) - 1];
        $indent = array_sum(array_column($this->containers, 'width')) - ($innermost['width'] ?? 0);
        $indent += match ($innermost['type'] ?? '') {
            'item' => $this->textStart === 'item' ? $innermost['indent'] : $innermost['width'],
            'term' => $innermost['indent'],
            default => 0,
        };

        return str_repeat(' ', $indent + 1) . ltrim($line, " \t");
    }

    /**
     * @param array<string> $lines
     */
    private function scanLine(array $lines): void
    {
        $line = $lines[$this->scanned];
        $end = strlen($line);
        $base = 0;
        $pos = strspn($line, " \t");
        $matched = 0;
        $reachesContent = true;
        foreach ($this->containers as $container) {
            if ($container['type'] === 'quote') {
                if (!$this->isQuoteMarker($line, $pos)) {
                    break;
                }
                $base = min($pos + 2, $end);
                $pos = $base + strspn($line, " \t", $base);
            } elseif ($container['type'] === 'div') {
                if (
                    ($line[$pos] ?? '') === ':' && $this->leaf !== 'code' && $this->leaf !== 'comment'
                    && $this->fences->isDivFenceCloser(substr($line, $pos), $container['length'])
                ) {
                    $this->closeTo($matched);

                    return;
                }
            } else {
                if ($pos < $end && $pos - $base <= $container['indent']) {
                    break;
                }
                $reachesContent = $pos - $base >= $container['width'];
                $base += min($pos - $base, $container['width']);
            }
            $matched++;
        }

        $inside = $matched === count($this->containers);
        if ($inside && ($this->leaf === 'code' || $this->leaf === 'comment')) {
            if (($line[$pos] ?? '') === $this->fenceChar && $this->closesFence(substr($line, $pos))) {
                $this->leaf = null;
            }

            return;
        }
        if ($pos === $end || trim($line) === '') {
            $this->closeTo($matched);

            return;
        }
        if ($inside && $this->continuesLeaf($lines, $line, $base, $pos, $reachesContent)) {
            return;
        }
        $this->openBlocks($line, $base, $pos, $matched);
    }

    /**
     * Whether a non-blank line inside every open container belongs to the open leaf block.
     *
     * A heading is left to openBlocks(): any block start ends it, other lines continue it.
     *
     * @param array<string> $lines
     * @param string $line
     * @param int $base Where the content of the innermost container starts.
     * @param int $pos First non-blank character.
     * @param bool $reachesContent Whether the line is indented to the content column of the innermost list item.
     */
    private function continuesLeaf(array $lines, string $line, int $base, int $pos, bool $reachesContent): bool
    {
        if ($this->leaf === 'text') {
            if (
                $this->textStart === 'term'
                || ($this->textStart === 'item' && !$reachesContent)
                || !($this->interruptsText)(substr($line, $base), $this->textStart === 'item')
                || ($this->textStart !== 'item' && $this->hasOpenBrace($lines))
            ) {
                return true;
            }
            $this->leaf = null;
        } elseif ($this->leaf === 'attributes') {
            $stop = 0;
            if ($pos - $base > $this->leafIndent) {
                $stop = AttributeParser::scanLine($line, $pos, $this->attributeState);
            }
            if ($stop !== null) {
                // What turns out not to be attributes is a paragraph.
                $closed = $this->attributeState === 'done' && trim(substr($line, $stop + 1)) === '';
                $this->leaf = null;
                if (!$closed) {
                    $this->startText($pos);
                }
            }

            return true;
        } elseif ($this->leaf === 'reference') {
            $rest = substr($line, $pos);
            if (
                $pos - $base > $this->leafIndent && preg_match('/^\S+[ \t]*$/', $rest) === 1
                && preg_match('/^\[[^\]]*\]:$/', rtrim($rest)) !== 1
                && !($this->interruptsText)(substr($line, $base), false)
            ) {
                return true;
            }
            $this->leaf = null;
        }

        return false;
    }

    /**
     * Open the blocks that start at $pos, inside the first $matched containers.
     */
    private function openBlocks(string $line, int $base, int $pos, int $matched): void
    {
        $end = strlen($line);
        $opened = false;
        while ($matched < $this->maxContainers) {
            $char = $line[$pos];
            if (!str_contains(self::MARKER_CHARS, $char) && !ctype_alpha($char)) {
                break;
            }
            $indent = $pos - $base;
            if ($char === '>') {
                if (!$this->isQuoteMarker($line, $pos)) {
                    break;
                }
                if (!$opened) {
                    $this->closeTo($matched);
                    $opened = true;
                }
                $this->containers[] = ['type' => 'quote', 'indent' => $indent, 'width' => 0, 'length' => 0];
                $matched++;
                $base = min($pos + 2, $end);
                $pos = $base + strspn($line, " \t", $base);
                if ($pos === $end) {
                    return;
                }

                continue;
            }
            $rest = substr($line, $pos);
            // `%%%` is text as a definition term and as an indented lazy line.
            $isText = $opened
                ? $this->containers[$matched - 1]['type'] === 'term'
                : $this->leaf === 'term' || ($indent > 0 && ($this->leaf === 'text' || $this->leaf === 'attributes'));
            if ($char === '%' && $isText) {
                if ($this->leaf === 'attributes' && $this->fences->parseFencedCommentOpener($rest) !== null) {
                    $this->startText($pos);
                }

                break;
            }
            $leaf = $this->leafOpenedBy($rest);
            if ($leaf !== null) {
                $this->closeTo($matched);
                $this->leaf = $leaf === 'none' ? null : $leaf;
                $this->leafIndent = $indent;

                return;
            }
            $container = $this->containerOpenedBy($rest);
            if ($container === null) {
                break;
            }
            [$type, $width, $length] = $container;
            $this->closeTo($matched);
            $this->containers[] = ['type' => $type, 'indent' => $indent, 'width' => $indent + $width, 'length' => $length];
            $matched++;
            $opened = true;
            $base = min($pos + $width, $end);
            $pos = $base + strspn($line, " \t", $base);
            if ($pos === $end) {
                $this->leaf = $type === 'term' ? 'term' : null;

                return;
            }
        }

        if (!$opened && ($this->leaf === 'text' || $this->leaf === 'heading')) {
            return;
        }
        $this->closeTo($matched);
        $this->startText($pos, $opened ? $this->containers[$matched - 1]['type'] : '');
    }

    /**
     * Open a paragraph at $offset of the current line; see $textStart.
     */
    private function startText(int $offset, string $textStart = ''): void
    {
        $this->leaf = 'text';
        $this->textStart = $textStart;
        $this->braces = ['depth' => 0, 'inQuote' => false, 'quoteChar' => '', 'pendingEscape' => false];
        $this->readLine = $this->scanned;
        $this->readOffset = $offset;
    }

    /**
     * The leaf block $rest opens, 'none' for one that is over with its line, or null.
     */
    private function leafOpenedBy(string $rest): ?string
    {
        switch ($rest[0]) {
            case '#':
                return preg_match('/^#{1,6}(?:[ \t]|$)/', $rest) === 1 ? 'heading' : null;
            case '`':
            case '~':
                $fence = $this->fences->parseCodeFenceOpener($rest);
                if ($fence === null) {
                    return null;
                }
                $this->fenceChar = $fence['char'];
                $this->fenceLength = $fence['length'];

                return 'code';
            case '%':
                $fence = $this->fences->parseFencedCommentOpener($rest);
                if ($fence === null) {
                    return null;
                }
                $this->fenceChar = '%';
                $this->fenceLength = $fence['length'];

                return 'comment';
            case '^':
                return preg_match('/^\^[ \t]/', $rest) === 1 ? 'heading' : null;
            case '[':
                return preg_match('/^\[(?!\^[^\]])[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $rest) === 1 ? 'reference' : null;
            case '{':
                if (($this->isOneLineBlock)($rest)) {
                    return 'none';
                }
                // Only some unclosed attribute lines end a paragraph or heading above them.
                if (($this->leaf === 'text' || $this->leaf === 'heading') && !AttributeParser::opensUnclosedBlock($rest)) {
                    return null;
                }
                $this->attributeState = 'scan';

                return AttributeParser::scanLine($rest, 1, $this->attributeState) === null ? 'attributes' : null;
            case '|':
            case '-':
                return ($this->isOneLineBlock)($rest) ? 'none' : null;
            case '*':
                return preg_match('/^\*\[[^\]]+\]:(?:[ \t]|$)/', $rest) === 1 || ($this->isOneLineBlock)($rest) ? 'none' : null;
        }

        return null;
    }

    /**
     * The container other than a quote that $rest opens: its type, the width of its marker and a div's fence length.
     *
     * @return array{string, int, int}|null
     */
    private function containerOpenedBy(string $rest): ?array
    {
        if ($rest[0] === '[') {
            return preg_match('/^\[\^[^\]]+\]:(?=[ \t]|$)/', $rest, $matches) === 1
                ? ['footnote', strlen($matches[0]), 0]
                : null;
        }
        if ($rest[0] === ':') {
            $div = $this->fences->parseDivFenceOpener($rest);
            if ($div !== null) {
                return ['div', strlen($rest), $div['length']];
            }

            return preg_match('/^:(?:[ \t]|$)/', $rest) === 1 ? ['term', 2, 0] : null;
        }
        $marker = $this->lists->parseListItemMarker($rest);

        return $marker === null ? null : ['item', strlen($rest) - strlen($marker['content']), 0];
    }

    private function closesFence(string $rest): bool
    {
        return $this->leaf === 'comment'
            ? $this->fences->isFencedCommentCloser($rest, $this->fenceLength)
            : $this->fences->isCodeFenceCloser($rest, $this->fenceChar, $this->fenceLength);
    }

    /**
     * Whether the open paragraph has an unclosed brace, inside which no block starts.
     *
     * @param array<string> $lines
     */
    private function hasOpenBrace(array $lines): bool
    {
        for (; $this->readLine < $this->scanned; $this->readLine++) {
            $this->braces = ($this->scanBraces)(substr($lines[$this->readLine], $this->readOffset) . "\n", $this->braces);
            $this->readOffset = 0;
        }

        return $this->braces['depth'] > 0;
    }

    /**
     * Close the open leaf block and all but the first $count containers.
     */
    private function closeTo(int $count): void
    {
        if ($count < count($this->containers)) {
            array_splice($this->containers, $count);
        }
        $this->leaf = null;
    }

    private function isQuoteMarker(string $line, int $pos): bool
    {
        return ($line[$pos] ?? '') === '>' && str_contains(" \t", $line[$pos + 1] ?? ' ');
    }
}
