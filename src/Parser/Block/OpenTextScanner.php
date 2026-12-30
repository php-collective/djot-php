<?php

declare(strict_types=1);

namespace Djot\Parser\Block;

use Closure;
use Djot\Node\Block\ListBlock;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Util\StringUtil;

/**
 * Follows the block structure of the lines of a quote, list item, definition body or note to tell
 * whether they leave a paragraph or heading open, which is what lets a line without the
 * container's marker or indentation continue it (djot.js `isLazy`).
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
     * `column` is the marker's column and `content` the one the lines below it are stripped to, both
     * in the source; `list` is the column of its list's first item and `marker` the parsed marker of
     * a list item; `length` is a div's fence length and `line` the index of the marker's line.
     *
     * @var list<array{type: string, column: int, content: int, list: int, marker: array<string, mixed>|null, length: int, line: int}>
     */
    private array $containers = [];

    /**
     * The open leaf block of the innermost container: text, heading, code, comment, attributes,
     * reference or abbreviation; or empty, for a list item or term that has no text yet.
     */
    private ?string $leaf = null;

    /**
     * The kind of container on whose marker line the open paragraph started, 'caption' for an
     * attached caption, or '' for any other paragraph.
     */
    private string $textStart = '';

    /**
     * Container depth at which a table or quote is the last block, so that a caption attaches to it.
     */
    private ?int $captionDepth = null;

    /**
     * Source column of an open attribute block or reference definition.
     */
    private int $leafColumn = 0;

    private string $fenceChar = '';

    private int $fenceLength = 0;

    /**
     * Whether the open text of a list item holds a fence that did not end it. The lines up to its closer open no block.
     */
    private bool $inTextFence = false;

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
     * Index of the first line not scanned yet.
     */
    private int $scanned = 0;

    private int $lastBlank = -1;

    private int $maxContainers = 0;

    private int $leftoverClosers = 0;

    private bool $atLeftoverCloser = false;

    /**
     * How many list items and terms are open before the first other container, the column their
     * content starts at, and the one a line inside all of them is past.
     */
    private int $flatCount = 0;

    private int $flatContent = 0;

    private int $flatColumn = -1;

    /**
     * Markers and indentation of the last line inside all open containers, '' if they changed since,
     * and where its content started. Most lines repeat them.
     */
    private string $prefix = '';

    private int $prefixBase = 0;

    private int $prefixLost = 0;

    private int $prefixColumn = 0;

    /**
     * Columns the containers around the scanned lines took off the last line read.
     */
    private int $lost = 0;

    /**
     * The same for line $lostLine, which may not be read yet.
     */
    private int $nextLost = 0;

    private int $lostLine = -1;

    private ?int $lazyColumn = null;

    /**
     * @var \Closure(string, int): int|array{array<int, int>, int}
     */
    private Closure|array $lostColumns = [[], 0];

    /**
     * Index of the outermost open div.
     */
    private ?int $firstDiv = null;

    private bool $inQuote = false;

    /**
     * Number of the last paragraph started.
     */
    private int $paragraph = 0;

    private int $tabWidth = IndentationHelper::TAB_WIDTH;

    /**
     * @param \Djot\Parser\Block\FencedBlockParser $fences
     * @param \Djot\Parser\Block\ListParser $lists
     * @param \Closure(string): bool $isOneLineBlock Whether a line is a table row, thematic break or closed attribute block.
     * @param \Closure(string, bool): bool $interruptsText Whether a line ends the paragraph above it, which starts on a list marker's line or not.
     * @param \Closure(string, array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool}): array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool} $scanBraces
     */
    public function __construct(
        private readonly FencedBlockParser $fences,
        private readonly ListParser $lists,
        private readonly Closure $isOneLineBlock,
        private readonly Closure $interruptsText,
        private readonly Closure $scanBraces,
    ) {
    }

    /**
     * A scanner that starts at line $start, inside the body of the definition at $termColumn, if given.
     *
     * @param int $start
     * @param int $maxContainers Content nested deeper than this is literal text.
     * @param \Closure(string, int): int|array{array<int, int>, int} $lostColumns How many columns the containers
     *     around a line took off it: a function, or the numbers by line and the one for the other lines.
     * @param int|null $termColumn
     * @param int $tabWidth
     */
    public function startingAt(
        int $start,
        int $maxContainers,
        Closure|array $lostColumns = [[], 0],
        ?int $termColumn = null,
        int $tabWidth = IndentationHelper::TAB_WIDTH,
    ): self {
        $scanner = clone $this;
        $scanner->scanned = $start;
        $scanner->tabWidth = $tabWidth;
        $scanner->maxContainers = $maxContainers;
        $scanner->lostColumns = $lostColumns;
        if ($termColumn !== null) {
            $scanner->open('term', $termColumn, $termColumn + 2);
        }

        return $scanner;
    }

    /**
     * Read the lines before index $end. Lines read by an earlier call are not read again.
     *
     * @param array<string> $lines
     * @param int $end
     */
    public function scanTo(array $lines, int $end): void
    {
        for (; $this->scanned < $end; $this->scanned++) {
            $this->scanLine($lines);
        }
    }

    public function hasOpenText(): bool
    {
        return $this->leaf === 'text' || $this->leaf === 'heading';
    }

    /**
     * The number of the open paragraph, or 0 if none is open or it is in a quote.
     */
    public function openParagraph(): int
    {
        return $this->leaf === 'text' && !$this->inQuote ? $this->paragraph : 0;
    }

    /**
     * Whether $line, the line after the ones read, stays inside the first $count open containers, or all of them.
     */
    public function staysInside(string $line, ?int $count = null): bool
    {
        $lost = $this->lostIn($line);
        if ($this->repeatsPrefix($line, $lost)) {
            return true;
        }
        $count ??= count($this->containers);
        $end = strlen($line);
        $pos = strspn($line, " \t");
        $column = $lost + $this->columns($line, 0, $pos);
        $base = $this->skipFlat($line, $pos, $lost);
        for ($index = $base === null ? 0 : $this->flatCount, $base ??= 0; $index < $count; $index++) {
            $container = $this->containers[$index];
            if ($container['type'] === 'quote') {
                if (!$this->isQuoteMarker($line, $pos)) {
                    return false;
                }
                $base = min($pos + 2, $end);
                $column += $base - $pos;
                $pos = $base + strspn($line, " \t", $base);
                $column += $this->columns($line, $base, $pos);
            } elseif ($container['type'] !== 'div' && $pos < $end) {
                if (!$this->isPast($container, $column, $line, $pos)) {
                    return false;
                }
                $skip = $container['content'] - $column + $this->columns($line, $base, $pos);
                if ($skip > 0) {
                    $base = $this->skipColumns($line, $base, $pos, $skip);
                    // A tab across that column is stripped whole.
                    $column = min($column, $container['content'] + $this->columns($line, $base, $pos));
                }
            }
        }

        return true;
    }

    public function isInHeading(): bool
    {
        return $this->leaf === 'heading';
    }

    public function isInCode(): bool
    {
        return $this->leaf === 'code';
    }

    public function isInTextFence(): bool
    {
        return $this->inTextFence;
    }

    public function isVerbatim(): bool
    {
        return $this->leaf === 'code' || $this->leaf === 'comment';
    }

    /**
     * Whether a fence, comment or div is open that $line, the line after the ones read, does not leave.
     */
    public function holdsLine(string $line): bool
    {
        return ($this->firstDiv !== null || $this->isVerbatim()) && $this->staysInside($line, $this->firstDiv);
    }

    /**
     * Whether $line has the markers of the open quote, if one is open.
     */
    public function continuesQuote(string $line): bool
    {
        $pos = strspn($line, " \t");
        foreach ($this->containers as $container) {
            if ($container['type'] === 'quote') {
                return $this->isQuoteMarker($line, $pos);
            }
        }

        return false;
    }

    /**
     * Whether $line is the written closer of a div that the closer of a div around it has ended.
     */
    public function isLeftoverCloser(string $line): bool
    {
        return $this->leftoverClosers > 0 && preg_match('/^[ \t]*:{3,}[ \t]*$/', $line) === 1;
    }

    /**
     * Whether such a closer is the last block. It opens an empty div.
     */
    public function isAtLeftoverCloser(): bool
    {
        return $this->atLeftoverCloser;
    }

    /**
     * Whether the lines before index $end leave a paragraph or heading open that a lazy line can continue.
     *
     * @param array<string> $lines
     * @param string $next The lazy line, which opens no block.
     * @param int|null $end Index of the first line not to read, or null to read them all.
     */
    public function takesLazyLine(array $lines, string $next, ?int $end = null): bool
    {
        $this->scanTo($lines, $end ?? count($lines));
        if ($this->leaf === 'attributes' && $this->fences->parseFencedCommentOpener($next) !== null) {
            // After the quote an indented `%%%` would open a comment and hide the text below it.
            $this->startText(0);
        }

        return $this->hasOpenText();
    }

    /**
     * Pass over a lazy line the container took. It changes nothing that is open, unless it ends a heading.
     */
    public function skipLine(bool $endsHeading = false): void
    {
        if ($endsHeading) {
            $this->startText(0);
        }
        $this->scanned++;
    }

    /**
     * Take a lazy line of a quote.
     *
     * @param string $line
     * @param int $lead Indentation of the quote's first line.
     *
     * @return string The line as the block parser has to see it: list items strip
     *     indentation, so a `%%%` line gets just enough of it to stay text.
     */
    public function addLazyLine(string $line, int $lead): string
    {
        $this->scanned++;
        $this->lazyColumn = null;
        if (in_array('footnote', array_column($this->containers, 'type'), true)) {
            // A note reads any indentation as its own, so the quote's does not count.
            return substr($line, strspn($line, " \t", 0, $lead));
        }
        if ($this->fences->parseFencedCommentOpener($line) === null) {
            return $line;
        }

        $column = $this->lost;
        foreach ($this->containers as $index => $container) {
            if ($container['type'] === 'quote' || $container['type'] === 'div') {
                continue;
            }
            // With nested blocks allowed, a line at the content column would open the comment.
            $atMarker = $index === count($this->containers) - 1
                && ($container['type'] === 'term' || ($container['type'] === 'item' && $this->textStart === 'item' && ($this->interruptsText)('%%%', true)));
            $column = $atMarker ? $container['column'] : $container['content'];
        }

        $indent = max(0, $column - $this->lost) + 1;
        $this->lazyColumn = $this->lost + $indent;

        return str_repeat(' ', $indent) . ltrim($line, " \t");
    }

    /**
     * The source column the last lazy line of a quote has to be read at, or null for the one it has.
     */
    public function lazyColumn(): ?int
    {
        return $this->lazyColumn;
    }

    /**
     * @param array<string> $lines
     */
    private function scanLine(array $lines): void
    {
        $line = $lines[$this->scanned];
        if (($this->leftoverClosers > 0 || $this->atLeftoverCloser) && !$this->isVerbatim()) {
            $this->atLeftoverCloser = $this->isLeftoverCloser($line);
            $this->leftoverClosers -= (int)$this->atLeftoverCloser;
        }
        $end = strlen($line);
        $reachesContent = true;
        $reachesAll = true;
        $containers = $this->containers;
        $count = count($containers);
        $this->lost = $this->lostIn($line);
        $repeats = $this->repeatsPrefix($line, $this->lost);
        if ($repeats) {
            $pos = strlen($this->prefix);
            $base = $this->prefixBase;
            $column = $this->prefixColumn;
            $matched = $count;
        } else {
            $pos = strspn($line, " \t");
            $column = $this->lost + $this->columns($line, 0, $pos);
            $base = $this->skipFlat($line, $pos, $this->lost);
            $matched = $base === null ? 0 : $this->flatCount;
            $base ??= 0;
            $reachesAll = $matched === 0 || $pos === $end || $column >= $this->flatContent;
            // The innermost container decides; an outer one can have its content further right.
            $innermost = $containers[$matched - 1] ?? null;
            $reachesContent = $reachesAll || $innermost === null || $column >= $innermost['content'];
        }
        for (; $matched < $count; $matched++) {
            $container = $containers[$matched];
            if ($container['type'] === 'quote') {
                if (!$this->isQuoteMarker($line, $pos)) {
                    break;
                }
                $base = min($pos + 2, $end);
                $column += $base - $pos;
                $pos = $base + strspn($line, " \t", $base);
                $column += $this->columns($line, $base, $pos);
            } elseif ($container['type'] === 'div') {
                if (
                    ($line[$pos] ?? '') === ':' && $this->leaf !== 'code' && $this->leaf !== 'comment'
                    && $this->fences->isDivFenceCloser(substr($line, $pos), $container['length'])
                ) {
                    $inner = array_slice(array_column($this->containers, 'type'), $matched + 1);
                    $this->leftoverClosers = count(array_keys($inner, 'div', true));
                    $this->closeTo($matched);

                    return;
                }
            } else {
                if ($pos < $end && !$this->isPast($container, $column, $line, $pos)) {
                    break;
                }
                if ($pos < $end && $column < $container['content'] && $container['type'] === 'item' && $container['line'] < $this->lastBlank) {
                    // The least indented line below a blank line sets how much the item takes off.
                    $container['content'] = $column;
                    array_splice($this->containers, $matched, 1, [$container]);
                    $this->measure();
                }
                $reachesContent = $column >= $container['content'];
                // Up to the list's first column, the text decides too, so another line may not repeat it.
                $reachesAll = $reachesAll && $reachesContent && $column > $container['list'];
                $skip = $container['content'] - $column + $this->columns($line, $base, $pos);
                if ($skip > 0) {
                    $base = $this->skipColumns($line, $base, $pos, $skip);
                    // A tab across that column is stripped whole.
                    $column = min($column, $container['content'] + $this->columns($line, $base, $pos));
                }
            }
        }

        $inside = $matched === $count;
        if ($inside && !$repeats && $reachesAll && $pos < $end) {
            $this->prefix = substr($line, 0, $pos);
            $this->prefixBase = $base;
            $this->prefixLost = $this->lost;
            $this->prefixColumn = $column;
        }
        if ($inside && ($this->leaf === 'code' || $this->leaf === 'comment')) {
            if ($pos === $end) {
                $this->lastBlank = $this->scanned;
            } elseif ($line[$pos] === $this->fenceChar && $this->closesFence(substr($line, $pos))) {
                $this->leaf = null;
            }

            return;
        }
        if ($pos === $end || trim($line) === '') {
            $this->lastBlank = $this->scanned;
            $this->closeTo($matched);

            return;
        }
        if ($inside && $this->continuesLeaf($lines, $line, $base, $pos, $column, $reachesContent)) {
            return;
        }
        $this->openBlocks($line, $base, $pos, $column, $matched);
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
     * @param int $column Its source column.
     * @param bool $reachesContent Whether the line is indented to the content column of the innermost list item.
     */
    private function continuesLeaf(array $lines, string $line, int $base, int $pos, int $column, bool $reachesContent): bool
    {
        if ($this->leaf === 'text') {
            if ($this->textStart === 'caption') {
                $written = substr($line, $base);
                if (str_starts_with($written, '^ ') || !($this->interruptsText)($written, false)) {
                    return true;
                }
                $this->leaf = null;

                return false;
            }
            if ($this->inTextFence) {
                $this->inTextFence = !$this->closesFence(substr($line, $pos));

                return true;
            }
            if (
                $this->textStart === 'term'
                || ($this->textStart === 'item' && !$reachesContent)
                || !($this->interruptsText)(substr($line, $base), $this->textStart === 'item')
                || ($this->textStart !== 'item' && $this->hasOpenBrace($lines))
            ) {
                $fence = $this->textStart === 'item' ? $this->fences->parseCodeFenceOpener(substr($line, $pos)) : null;
                if ($fence !== null && ($this->interruptsText)('# ', true)) {
                    $this->inTextFence = true;
                    $this->fenceChar = $fence['char'];
                    $this->fenceLength = $fence['length'];
                }

                return true;
            }
            $this->leaf = null;
        } elseif ($this->leaf === 'attributes') {
            $stop = 0;
            if ($column > $this->leafColumn) {
                $stop = AttributeParser::scanLine($line, $pos, $this->attributeState);
            }
            if ($stop !== null) {
                // What turns out not to be attributes is a paragraph.
                $closed = $this->attributeState === 'done' && trim(substr($line, $stop + 1)) === '';
                $this->leaf = null;
                if (!$closed) {
                    $first = $this->readLine;
                    $this->startText($this->readOffset, $this->textStart);
                    $this->readLine = $first;
                }
            }

            return true;
        } elseif ($this->leaf === 'reference') {
            $rest = substr($line, $pos);
            if (
                $column > $this->leafColumn && preg_match('/^\S+[ \t]*$/', $rest) === 1
                && preg_match('/^\[[^\]]*\]:$/', rtrim($rest)) !== 1
                && !($this->interruptsText)(substr($line, $base), false)
            ) {
                return true;
            }
            $this->leaf = null;
        } elseif ($this->leaf === 'abbreviation') {
            if ($pos > $base && !($this->interruptsText)(substr($line, $base), false)) {
                return true;
            }
            $this->leaf = null;
        }

        return false;
    }

    /**
     * Open the blocks that start at $pos, inside the first $matched containers.
     */
    private function openBlocks(string $line, int $base, int $pos, int $column, int $matched): void
    {
        $end = strlen($line);
        $opened = false;
        $inside = $matched === count($this->containers);
        // The container whose first content the line is.
        $startedBy = $inside && $this->leaf === 'empty' ? $this->containers[$matched - 1]['type'] : '';
        while ($matched < $this->maxContainers) {
            $char = $line[$pos];
            if (!str_contains(self::MARKER_CHARS, $char) && !ctype_alpha($char)) {
                break;
            }
            $indent = $this->columns($line, $base, $pos);
            if ($char === '>') {
                if (!$this->isQuoteMarker($line, $pos)) {
                    break;
                }
                if (!$opened) {
                    $this->closeTo($matched);
                    $opened = true;
                }
                $this->open('quote', $column, $column);
                $this->captionDepth = null;
                $matched++;
                $startedBy = 'quote';
                $base = min($pos + 2, $end);
                $column += $base - $pos;
                $pos = $base + strspn($line, " \t", $base);
                $column += $this->columns($line, $base, $pos);
                if ($pos === $end) {
                    return;
                }

                continue;
            }
            $rest = substr($line, $pos);
            // `%%%` and `^ ` are text as a definition term and as an indented lazy line.
            $isText = $startedBy === 'term'
                || (!$opened && $indent > 0 && ($this->leaf === 'text' || $this->leaf === 'attributes')
                    // The list parser reads a line in the marker's own column without its indentation.
                    && ($inside || $this->containers[$matched]['type'] !== 'item' || $this->containers[$matched]['column'] !== $column));
            if (($char === '%' || $char === '^') && $isText) {
                if ($this->leaf === 'attributes' && $this->fences->parseFencedCommentOpener($rest) !== null) {
                    $this->startText($pos);
                }

                break;
            }
            if ($char === '^') {
                // A quote that this line closes takes the caption as well.
                $attaches = $this->captionDepth === $matched || ($this->containers[$matched]['type'] ?? '') === 'quote';
                if (
                    !$opened && $indent === 0
                    && (str_starts_with($rest, '^ ') || ($attaches && str_starts_with($rest, "^\t")))
                ) {
                    $this->closeTo($matched);
                    $this->startText($pos, $this->captionDepth === $matched ? 'caption' : '');

                    return;
                }

                break;
            }
            $keepsAbbreviation = ($inside && $this->leaf === 'heading') || $startedBy === 'item' || $startedBy === 'term'
                || in_array('footnote', array_column($this->containers, 'type'), true);
            $leaf = $this->leafOpenedBy($rest, $indent, $keepsAbbreviation);
            if ($leaf !== null) {
                $this->closeTo($matched);
                $this->leaf = match ($leaf) {
                    'none' => null,
                    'rejected' => 'attributes',
                    default => $leaf,
                };
                $this->leafColumn = match ($leaf) {
                    'rejected' => PHP_INT_MAX,
                    default => $column,
                };
                $this->textStart = $startedBy;
                $this->readLine = $this->scanned;
                $this->readOffset = $pos;
                $this->captionDepth = $char === '|' ? $matched : null;

                return;
            }
            $container = $this->containerOpenedBy($rest);
            if ($container === null) {
                break;
            }
            [$type, $markerLength, $width, $length, $marker] = $container;
            $markerColumn = $column;
            $list = $markerColumn - substr_count($line, "\t", $base, $pos - $base) * ($this->tabWidth - 1);
            $previous = $this->containers[$matched] ?? null;
            if ($marker !== null && ($previous['marker'] ?? null) !== null && $this->lists->itemMatchesList($previous['marker'], $marker)) {
                $list = $previous['list'];
            }
            $this->closeTo($matched);
            $this->open($type, $markerColumn, $type === 'div' ? $markerColumn : $markerColumn + $width, $length, $list, $marker);
            $this->captionDepth = null;
            $matched++;
            $opened = true;
            $startedBy = $type;
            if ($type === 'div') {
                return;
            }
            // Only a definition body and a list on the marker line keep the column of what follows the marker.
            $strip = min($pos + $width, $end);
            $column -= $pos;
            $pos += $markerLength;
            $pos += strspn($line, " \t", $pos);
            $attributes = $marker['attrs'] ?? null;
            $column += $pos - (is_string($attributes) ? strlen($attributes) + 2 : 0);
            if ($type === 'footnote') {
                $column += StringUtil::utf16Length(substr($rest, 0, $markerLength)) - $markerLength;
            }
            $base = $type === 'term' || $this->startsList(substr($line, $pos)) ? $strip : $pos;
            if ($pos === $end) {
                $this->leaf = $type === 'footnote' ? null : 'empty';

                return;
            }
        }

        if (!$opened && ($this->leaf === 'text' || $this->leaf === 'heading')) {
            return;
        }
        $this->closeTo($matched);
        $this->startText($pos, $startedBy);
    }

    /**
     * Open a paragraph at $offset of the current line; see $textStart.
     */
    private function startText(int $offset, string $textStart = ''): void
    {
        $this->leaf = 'text';
        $this->paragraph++;
        $this->inTextFence = false;
        $this->textStart = $textStart;
        $this->captionDepth = null;
        $this->braces = ['depth' => 0, 'inQuote' => false, 'quoteChar' => '', 'pendingEscape' => false];
        $this->readLine = $this->scanned;
        $this->readOffset = $offset;
    }

    /**
     * The leaf block $rest opens, 'none' for one that is over with its line, 'rejected' for a line
     * that only looks like one, or null.
     *
     * @param string $rest
     * @param int $indent
     * @param bool $keepsAbbreviation Whether an abbreviation definition is text here: right below a
     *     heading, at the start of a list item or term, and to the parser of footnote bodies.
     */
    private function leafOpenedBy(string $rest, int $indent, bool $keepsAbbreviation): ?string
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
            case '[':
                return preg_match('/^\[(?!\^[^\]])[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $rest) === 1 ? 'reference' : null;
            case '{':
                if (($this->isOneLineBlock)($rest)) {
                    // Attributes the block parser does not take become text with the next line of the block.
                    return preg_match('/^\{\s*[.#a-zA-Z0-9%}]/', $rest) === 1 ? 'none' : 'rejected';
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
                if ($indent === 0 && preg_match('/^\*\[[^\]]+\]:(?:[ \t]|$)/', $rest) === 1) {
                    return $keepsAbbreviation ? null : 'abbreviation';
                }

                return ($this->isOneLineBlock)($rest) ? 'none' : null;
        }

        return null;
    }

    /**
     * The container other than a quote that $rest opens: its type, the length of its marker, the
     * indentation taken off the lines below it, a div's fence length, and the parsed marker of a list item.
     *
     * @return array{string, int, int, int, array<string, mixed>|null}|null
     */
    private function containerOpenedBy(string $rest): ?array
    {
        if ($rest[0] === '[') {
            return preg_match('/^\[\^[^\]]+\]:(?=[ \t]|$)/', $rest, $matches) === 1
                ? ['footnote', strlen($matches[0]), 2, 0, null]
                : null;
        }
        if ($rest[0] === ':') {
            $div = $this->fences->parseDivFenceOpener($rest);
            if ($div !== null) {
                return ['div', strlen($rest), 0, $div['length'], null];
            }

            return preg_match('/^:(?:[ \t]|$)/', $rest) === 1 ? ['term', 1, 2, 0, null] : null;
        }
        $marker = $this->lists->parseListItemMarker($rest);

        if ($marker === null) {
            return null;
        }
        $width = $this->lists->contentWidth($marker['type'], $rest, $marker['content'], $marker['attrs'] ?? '');

        return ['item', strlen($rest) - strlen($marker['content']), $width, 0, $marker];
    }

    private function startsList(string $content): bool
    {
        $marker = $this->lists->parseListItemMarker($content);

        return $marker !== null && $marker['type'] !== ListBlock::TYPE_DEFINITION;
    }

    /**
     * Width of the indentation between two offsets of a line, as the list parser counts it.
     */
    private function columns(string $line, int $from, int $to): int
    {
        return $from < $to ? $to - $from + substr_count($line, "\t", $from, $to - $from) * ($this->tabWidth - 1) : 0;
    }

    /**
     * Offset after up to $columns of the indentation between $from and $to.
     */
    private function skipColumns(string $line, int $from, int $to, int $columns): int
    {
        if (strcspn($line, "\t", $from, $to - $from) === $to - $from) {
            return min($from + $columns, $to);
        }

        return strlen($line) - strlen(IndentationHelper::stripLeadingIndent(substr($line, $from), $columns, $this->tabWidth));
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
            if ($this->containers[$count]['type'] === 'quote') {
                $this->captionDepth = $count;
            } elseif ($this->captionDepth !== null && $this->captionDepth > $count) {
                $this->captionDepth = null;
            }
            array_splice($this->containers, $count);
            $this->measure();
        }
        $this->leaf = null;
        $this->inTextFence = false;
    }

    /**
     * @param string $type
     * @param int $column
     * @param int $content
     * @param int $length
     * @param int|null $list
     * @param array<string, mixed>|null $marker
     */
    private function open(string $type, int $column, int $content, int $length = 0, ?int $list = null, ?array $marker = null): void
    {
        $container = [
            'type' => $type,
            'column' => $column,
            'content' => $content,
            'list' => $list ?? $column,
            'marker' => $marker,
            'length' => $length,
            'line' => $this->scanned,
        ];
        $this->prefix = '';
        $this->measureContainer(count($this->containers), $container);
        $this->containers[] = $container;
    }

    /**
     * Whether a line whose text starts at $column belongs to an item, term or note. One up to the
     * column of its list's first item does only as an item of that list.
     *
     * @param array{type: string, column: int, content: int, list: int, marker: array<string, mixed>|null, length: int, line: int} $container
     * @param int $column
     * @param string $line
     * @param int $pos
     */
    private function isPast(array $container, int $column, string $line, int $pos): bool
    {
        if ($column <= $container['column'] || $column > $container['list'] || $container['marker'] === null) {
            return $column > $container['column'];
        }

        return $this->lists->continuesList($container['marker'], substr($line, $pos));
    }

    /**
     * Columns the containers around the scanned lines took off $line, the line after the ones read.
     */
    private function lostIn(string $line): int
    {
        if (is_array($this->lostColumns)) {
            return $this->lostColumns[0][$this->scanned] ?? $this->lostColumns[1];
        }
        if ($this->lostLine !== $this->scanned) {
            $this->lostLine = $this->scanned;
            $this->nextLost = ($this->lostColumns)($line, $this->scanned);
        }

        return $this->nextLost;
    }

    private function measure(): void
    {
        $this->prefix = '';
        $this->flatCount = 0;
        $this->flatContent = 0;
        $this->flatColumn = -1;
        $this->firstDiv = null;
        $this->inQuote = false;
        foreach ($this->containers as $index => $container) {
            $this->measureContainer($index, $container);
        }
    }

    /**
     * @param int $index
     * @param array{type: string, column: int, content: int, list: int, marker: array<string, mixed>|null, length: int, line: int} $container
     */
    private function measureContainer(int $index, array $container): void
    {
        if ($container['type'] === 'div') {
            $this->firstDiv ??= $index;
        } elseif ($container['type'] === 'quote') {
            $this->inQuote = true;
        } elseif ($this->flatCount === $index && $container['type'] !== 'footnote') {
            $this->flatCount++;
            $this->flatContent = max($this->flatContent, $container['content']);
            $this->flatColumn = max($this->flatColumn, $container['list'], $container['column']);
        }
    }

    private function repeatsPrefix(string $line, int $lost): bool
    {
        if ($this->prefix === '' || $lost !== $this->prefixLost || !str_starts_with($line, $this->prefix)) {
            return false;
        }
        $next = $line[strlen($this->prefix)] ?? '';

        // A colon could close a div.
        return $next !== '' && $next !== ' ' && $next !== "\t" && $next !== ':';
    }

    /**
     * Where the content of the leading list items and terms starts in a line indented past all of
     * their markers, which saves looking at each of them. Null for any other line.
     */
    private function skipFlat(string $line, int $pos, int $lost): ?int
    {
        $width = $this->flatCount === 0 ? 0 : max(0, $this->flatContent - $lost);
        if ($pos === strlen($line)) {
            return min($width, $pos);
        }

        if ($pos < $width && $this->containers[0]['line'] < $this->lastBlank) {
            // The line may set how much an item takes off.
            return null;
        }
        $width = min($width, $pos);

        return $lost + $pos > $this->flatColumn && strspn($line, $this->tabWidth === 1 ? " \t" : ' ', 0, $width) === $width ? $width : null;
    }

    private function isQuoteMarker(string $line, int $pos): bool
    {
        return ($line[$pos] ?? '') === '>' && str_contains(" \t", $line[$pos + 1] ?? ' ');
    }
}
