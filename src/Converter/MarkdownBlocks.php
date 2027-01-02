<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\Parser\Block\FencedBlockParser;

/**
 * Rewrites Markdown whose block structure Djot spells differently, before MarkdownToDjot converts it line by line.
 *
 * Follows the block rules of CommonMark: containers first, then leaf blocks. The result is Markdown with the same
 * meaning, apart from the blank lines Djot needs around blocks, which can make a Markdown list loose.
 *
 * @internal
 */
final class MarkdownBlocks
{
    /**
     * @var string
     */
    public const THEMATIC_BREAK = '/^ {0,3}([-*_])(?:[ \t]*\1){2,}\s*$/';

    /**
     * @var string
     */
    public const HTML_BLOCK = '/^ {0,3}<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup'
        . '|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html'
        . '|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|summary|table'
        . '|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:\s|\/?>|$)/i';

    /**
     * A line that is one complete tag, which starts an HTML block outside a paragraph
     *
     * @var string
     */
    public const HTML_TAG_LINE = '/^ {0,3}<(?:[A-Za-z][A-Za-z0-9-]*(?:\s(?:[^<>"\']|"[^"]*"|\'[^\']*\')*+)?\/?|\/[A-Za-z][A-Za-z0-9-]*\s*)>\s*$/';

    /**
     * Deeper markers are text, which keeps the cost of a line linear.
     *
     * @var int
     */
    private const MAX_DEPTH = 500;

    /**
     * Empty cells to add to short rows at most, so that a wide header cannot make a small file large.
     *
     * @var int
     */
    private const MAX_PADDING = 50000;

    /**
     * @var string
     */
    private const TABLE_SEPARATOR = '/^\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*+\|?[ \t]*$/';

    /**
     * Open containers, outermost first: `>`, `^` for a footnote, or the end of an item's marker, with the content
     * width of the last two, whether an item has no content yet, and how its further lines start.
     *
     * @var array<int, array{type: string, width: int, empty: bool, prefix: string}>
     */
    private array $containers = [];

    /**
     * The open leaf block: '', 'paragraph', 'heading', 'fence', 'html', 'separator' (next in a table) or 'table'.
     */
    private string $leaf = '';

    /**
     * Pattern of the line that ends the open fence or HTML block, null for an HTML block that ends at a blank line.
     */
    private ?string $leafEnd = null;

    /**
     * Length of the backtick run that may have opened a code span in the open paragraph.
     */
    private int $openRun = 0;

    private string $line = '';

    private string $eol = '';

    private int $position = 0;

    private int $column = 0;

    /**
     * Columns left of a tab that a container took a part of.
     */
    private int $tabRest = 0;

    /**
     * What the containers took of the line, in the spelling Djot reads.
     */
    private string $prefix = '';

    /**
     * @var array<int, string>
     */
    private array $result = [];

    /**
     * Fences the line by line conversion cannot follow, by the placeholder that stands for them.
     *
     * @var array<string, string>
     */
    private array $held = [];

    private string $holding = '';

    /**
     * Indexes of the result lines with a one-character box such as `[x]` right after a bullet.
     *
     * @var array<int, true>
     */
    private array $boxLines = [];

    /**
     * Cells in the header row of the open table
     */
    private int $columns = 0;

    private int $padding = 0;

    /**
     * @param array<int, string> $lines
     * @param string $key Start of the placeholders, which is not in the lines
     */
    private function __construct(private array $lines, private string $key)
    {
    }

    /**
     * @param array<int, string> $lines
     * @param int $start Index of the first line that is no metadata
     * @param string $key Start of the placeholders, which is not in the lines
     *
     * @return array{array<int, string>, array<string, string>, array<int, true>} The lines, the code for each
     *     placeholder in them, and the indexes of the lines that may start a task
     */
    public static function normalize(array $lines, int $start, string $key): array
    {
        $blocks = new self($lines, $key);
        $blocks->result = array_slice($lines, 0, $start);
        $count = count($lines);
        for ($i = $start; $i < $count; $i++) {
            $i = $blocks->addLine($i);
        }

        return [$blocks->result, $blocks->held, $blocks->boxLines];
    }

    /**
     * Convert line $index, and return the index of the last line that was used.
     */
    private function addLine(int $index): int
    {
        $this->read($index);
        $matched = $this->matchContainers();

        if ($this->leaf === 'fence' || $this->leaf === 'html') {
            $endsHere = $this->leaf === 'html' && $this->leafEnd === null && $this->isBlank();
            if ($matched === count($this->containers) && !$endsHere) {
                if ($this->holding !== '') {
                    $this->held[$this->holding] .= "\n" . $this->prefix . $this->rest() . $this->eol;
                } else {
                    $this->emit($this->rest());
                }
                if ($this->leafEnd !== null && preg_match($this->leafEnd, $this->rest()) === 1) {
                    $this->leaf = '';
                }

                return $index;
            }
            $this->leaf = '';
        }

        if ($this->isBlank()) {
            $this->closeContainers($matched);
            $last = count($this->containers) - 1;
            if ($last >= 0 && $this->containers[$last]['empty']) {
                $this->closeContainers($last);
            }
            $this->leaf = '';
            $this->emit($this->rest());

            return $index;
        }

        return $this->addBlock($index, $matched);
    }

    /**
     * Open the containers that start on the line, and add what is in them.
     */
    private function addBlock(int $index, int $matched): int
    {
        $wasParagraph = $this->leaf === 'paragraph';
        // Some blocks cannot interrupt a paragraph that is directly in the last container.
        $inParagraph = $wasParagraph && $matched === count($this->containers);
        $opened = false;
        $isMarkerLine = false;

        while (true) {
            if ($this->indent() >= 4) {
                if ($wasParagraph && !$opened) {
                    break;
                }
                if (!$opened) {
                    $this->closeContainers($matched);
                }

                return $this->addIndentedCode($index, $isMarkerLine);
            }
            $container = $this->startContainer($this->text(), $inParagraph && !$opened);
            if ($container === null) {
                break;
            }
            if (!$opened) {
                $isSibling = $container['type'] !== '>' && ($this->containers[$matched]['type'] ?? '') === $container['type'];
                $this->closeContainers($matched);
                // Djot lets no list or quote interrupt a paragraph, except for the next item.
                if (!$isSibling && $wasParagraph) {
                    $this->addBlankLine();
                }
                $this->leaf = '';
                $opened = true;
            }
            $this->takeMarker($container['type'], $container['marker']);
            $isMarkerLine = $isMarkerLine || $container['type'] !== '>';
            if ($this->isBlank()) {
                $this->emit($this->rest());

                return $index;
            }
        }

        return $this->addLeaf($index, $matched, $opened);
    }

    private function addLeaf(int $index, int $matched, bool $opened): int
    {
        $text = $this->text();
        $wasParagraph = $this->leaf === 'paragraph';
        $inParagraph = $wasParagraph && $matched === count($this->containers);
        $isIndented = $this->indent() >= 4;

        if ($inParagraph && !$isIndented && preg_match('/^(?:=+|-+)[ \t]*$/', $text) === 1) {
            // The conversion of the heading adds the blank line.
            $this->leaf = '';
            $this->emit($this->rest());

            return $index;
        }
        $leaf = $isIndented ? null : $this->startLeaf($text, $inParagraph);
        if ($leaf !== null) {
            if (!$opened) {
                $this->closeContainers($matched);
                if (($wasParagraph && $leaf['type'] !== 'html') || ($this->leaf === 'heading' && $leaf['type'] === 'heading' && $this->containers !== [])) {
                    $this->addBlankLine();
                }
            }
            $this->fillContainers();
            $this->leaf = $leaf['type'];
            $this->leafEnd = $leaf['end'];
            $this->holding = '';
            if ($this->leaf === 'fence' && $this->needsHolding()) {
                $this->hold($this->prefix . substr($this->rest(), 0, -strlen($text)), $leaf['text'] . $this->eol);
            } else {
                $this->replaceText($text, $leaf['text']);
            }

            return $index;
        }

        $isTable = !$isIndented && (!$wasParagraph || $inParagraph)
            && $this->startsTable($index, $text, $opened ? count($this->containers) : $matched);
        if ($wasParagraph) {
            if ($isTable) {
                $this->addBlankLine();
                $this->addTableRow($text);

                return $index;
            }
            $this->addHardBreak($text);
            // Only the paragraph makes this text.
            $isBlockLike = (!$inParagraph || $isIndented)
                && preg_match('/^(?:(?=#{1,6}[ \t]|>|[-+*][ \t]|(?:\*[ \t]*){3,}$|\||\[[^\]]+\]:)|\d{1,9}(?=[.)][ \t]))/', $text, $start) === 1;
            $this->addParagraphLine($text, $isBlockLike ? $start[0] . '\\' . substr($text, strlen($start[0])) : $text);

            return $index;
        }

        if (!$opened) {
            $isRow = in_array($this->leaf, ['separator', 'table'], true) && $matched === count($this->containers);
            $this->closeContainers($matched);
            // A pipe alone is no row, but text below the table.
            if ($isRow && rtrim($text, " \t") === '|') {
                $this->addBlankLine();
            } elseif ($isRow) {
                $this->addTableRow($text);

                return $index;
            }
            // Djot continues the heading.
            if ($this->leaf === 'heading' && !$isTable) {
                $this->addBlankLine();
            }
        }
        $this->fillContainers();
        if ($isTable) {
            $this->leaf = '';
            $this->addTableRow($text);

            return $index;
        }
        $definition = $this->splitDefinition($index, $text);
        if ($definition !== null) {
            $this->leaf = '';
            $this->replaceText($text, $definition);

            return $index + 1;
        }
        $this->leaf = 'paragraph';
        $this->openRun = 0;
        if ($opened && preg_match('/^\[.\](?:\s|$)/', $text) === 1 && in_array(end($this->containers)['type'] ?? '', ['-', '*', '+'], true)) {
            $this->boxLines[count($this->result)] = true;
        }
        // Djot takes a label without a destination for a definition.
        $this->addParagraphLine($text, preg_match('/^\[(?!\^)[^\[\]]+\]:[ \t]*$/', $text) === 1 ? '\\' . $text : $text);

        return $index;
    }

    /**
     * The quote, list item or footnote that starts with $text.
     *
     * @return array{type: string, marker: string}|null
     */
    private function startContainer(string $text, bool $inParagraph): ?array
    {
        if (count($this->containers) >= self::MAX_DEPTH) {
            return null;
        }
        if ($text[0] === '>') {
            return ['type' => '>', 'marker' => '>'];
        }
        if (preg_match('/^\[\^[^\]\s]++\]:(?=[ \t]|$)/', $text, $match) === 1) {
            return $inParagraph ? null : ['type' => '^', 'marker' => $match[0]];
        }
        if (
            preg_match('/^(?:[-+*]|(\d{1,9})[.)])(?=[ \t]|$)/', $text, $match) !== 1
            || preg_match(self::THEMATIC_BREAK, $text) === 1
            || ($inParagraph && (trim(substr($text, strlen($match[0]))) === '' || (int)($match[1] ?? 1) !== 1))
        ) {
            return null;
        }

        return ['type' => substr($match[0], -1), 'marker' => $match[0]];
    }

    /**
     * Open a container and move past its marker.
     */
    private function takeMarker(string $type, string $marker): void
    {
        $this->fillContainers();
        $indent = $this->indent();
        $this->take($indent);
        $this->prefix .= $marker;
        $this->position += strlen($marker);
        $this->column += strlen($marker);
        $width = 4;
        $isEmpty = false;
        if ($type === '>') {
            $this->takeQuoteSpace();
        } elseif ($type !== '^') {
            $isEmpty = $this->isBlank();
            $gap = $this->indent();
            $gap = $isEmpty || $gap > 4 ? 1 : $gap;
            $width = $indent + strlen($marker) + $gap;
            $this->take($isEmpty ? 0 : $gap);
        } else {
            $this->take($this->isBlank() ? 0 : $this->indent());
        }
        $prefix = $type === '>' ? str_repeat(' ', $indent) . '> ' : str_repeat(' ', $width);
        $this->containers[] = ['type' => $type, 'width' => $width, 'empty' => $isEmpty, 'prefix' => $prefix];
    }

    /**
     * The heading, fence, thematic break or HTML block that starts with $text, and $text as Djot reads it.
     *
     * @return array{type: string, end: string|null, text: string}|null
     */
    private function startLeaf(string $text, bool $inParagraph): ?array
    {
        if (preg_match('/^#{1,6}(?:[ \t]|$)/', $text) === 1) {
            // Djot has no closing run.
            $heading = rtrim(rtrim($text, " \t"), '#');

            return ['type' => 'heading', 'end' => null, 'text' => preg_match('/[ \t]$/', $heading) === 1 ? rtrim($heading, " \t") : $text];
        }
        if (preg_match('/^(`{3,}(?=[^`]*$)|~{3,})([ \t]*)(.*)$/', $text, $match) === 1) {
            $char = $match[1][0];
            $length = strlen($match[1]);
            // PCRE allows at most 65535 per quantifier
            $run = str_repeat($char . '{60000}', intdiv($length, 60000)) . $char . '{' . $length % 60000 . ',}';

            return ['type' => 'fence', 'end' => '/^ {0,3}' . $run . '[ \t]*$/', 'text' => $match[1] . $match[2] . $this->fenceInfo($match[3])];
        }
        if (preg_match(self::THEMATIC_BREAK, $text) === 1) {
            return ['type' => '', 'end' => null, 'text' => str_replace('_', '*', $text)];
        }
        if ($text[0] !== '<') {
            return null;
        }
        $end = match (1) {
            preg_match('/^<(?:pre|script|style|textarea)(?:[\s>]|$)/i', $text) => '/<\/(?:pre|script|style|textarea)>/i',
            preg_match('/^<!--/', $text) => '/-->/',
            preg_match('/^<\?/', $text) => '/\?>/',
            preg_match('/^<!\[CDATA\[/', $text) => '/\]\]>/',
            preg_match('/^<![A-Za-z]/', $text) => '/>/',
            default => null,
        };
        if ($end !== null) {
            return ['type' => preg_match($end, $text) === 1 ? '' : 'html', 'end' => $end, 'text' => $text];
        }

        return preg_match(self::HTML_BLOCK, $text) === 1 || (!$inParagraph && preg_match(self::HTML_TAG_LINE, $text) === 1)
            ? ['type' => 'html', 'end' => null, 'text' => $text]
            : null;
    }

    /**
     * The part of an info string that Djot takes: the language, line numbers and a `[label]`.
     */
    private function fenceInfo(string $info): string
    {
        $words = trim($info);
        if (preg_match('/\s/', $words) !== 1 || preg_match(FencedBlockParser::SPACED_INFO, $words) === 1) {
            return $info;
        }
        $language = substr($words, 0, strcspn($words, " \t"));
        $labeled = preg_match('/\s(\[[^\[\]]+\])/', $words, $label) === 1 ? $language . ' ' . $label[1] : '';

        return preg_match(FencedBlockParser::SPACED_INFO, $labeled) === 1 ? $labeled : $language;
    }

    /**
     * Write the indented code from line $index on as a fence, and return its last line.
     */
    private function addIndentedCode(int $index, bool $isMarkerLine): int
    {
        $this->fillContainers();
        if ($this->containers === [] && trim(end($this->result) ?: '') !== '') {
            $this->result[] = '';
        }
        $prefix = $this->containerPrefix();
        $first = $isMarkerLine ? $this->prefix : $prefix;
        $eol = $this->eol;
        $code = [];
        $last = 0;
        $longest = 2;
        for ($i = $index; isset($this->lines[$i]); $i++) {
            if ($i > $index) {
                $this->read($i);
                if ($this->matchContainers() < count($this->containers) || (!$this->isBlank() && $this->indent() < 4)) {
                    break;
                }
            }
            $isBlank = $this->isBlank();
            $this->take(min(4, $this->indent()));
            $line = $this->rest();
            $code[] = $isBlank && $line === '' ? rtrim($prefix) : $prefix . $line;
            if (!$isBlank) {
                $last = count($code);
                preg_match_all('/`+/', $line, $runs);
                $longest = max([$longest, ...array_map('strlen', $runs[0])]);
            }
        }
        $fence = str_repeat('`', $longest + 1);
        $this->hold($first, implode($eol . "\n", [$fence, ...array_slice($code, 0, $last), $prefix . $fence]) . $eol);
        $this->leaf = '';
        if ($this->containers === [] && trim($this->lines[$index + $last] ?? '') !== '') {
            $this->result[] = '';
        }

        return $index + $last - 1;
    }

    private function needsHolding(): bool
    {
        $types = array_column($this->containers, 'type');

        return in_array('^', $types, true) || preg_match('/[^>]>/', implode('', $types)) === 1;
    }

    private function hold(string $prefix, string $code): void
    {
        $this->holding = $this->key . count($this->held) . "\x00";
        $this->held[$this->holding] = $code;
        $this->result[] = $prefix . $this->holding;
    }

    /**
     * Whether $text on line $index is the header row of a table in the first $depth containers.
     */
    private function startsTable(int $index, string $text, int $depth): bool
    {
        if (rtrim($text, " \t") === '|') {
            return false;
        }
        $next = $this->peek($index + 1, $depth, 4);

        return $next !== null
            && strspn($next, "|:- \t") === strlen($next)
            // An underline makes a heading first.
            && strpbrk($next, '|:') !== false
            && preg_match(self::TABLE_SEPARATOR, $next) === 1
            && $this->countCells($text) === $this->countCells($next);
    }

    private function countCells(string $row): int
    {
        $row = trim($row);
        $row = str_starts_with($row, '|') ? substr($row, 1) : $row;

        return $this->countPipes($row) + ($this->endsWithPipe($row) ? 0 : 1);
    }

    private function endsWithPipe(string $row): bool
    {
        return str_ends_with($row, '|') && !str_ends_with($row, '\\|');
    }

    /**
     * The pipes that end a cell: one right after a backslash never does, not even after two.
     */
    private function countPipes(string $row): int
    {
        return substr_count($row, '|') - substr_count($row, '\\|');
    }

    /**
     * Djot needs a pipe at both ends of a row, and no spaces in the separator.
     */
    private function addTableRow(string $text): void
    {
        $row = rtrim($text);
        if ($this->leaf === 'separator') {
            $this->leaf = 'table';
            $this->replaceText($text, '|' . trim((string)preg_replace('/[ \t]+/', '', $row), '|') . '|');

            return;
        }
        $start = str_starts_with($row, '|') ? '' : '| ';
        $end = $row !== '|' && $this->endsWithPipe($row) ? substr($text, strlen($row)) : ' |';
        $djot = $this->escapeSpanMarkers($start . $row . $end);
        if ($this->leaf === 'table') {
            $this->replaceText($text, $this->padRow($djot));

            return;
        }
        $this->leaf = 'separator';
        $this->columns = $this->countCells($text);
        $this->replaceText($text, $djot);
    }

    /**
     * Alone in a cell, `<` and `^` would merge it with the one beside or above it.
     */
    private function escapeSpanMarkers(string $row): string
    {
        $marker = '/(?<!\\\\)\|[ \t]*+\K[<^](?=[ \t]*+\|)/';

        return preg_match($marker, $row) === 1 && $this->hasPlainCells($row) ? (string)preg_replace($marker, '\\\\$0', $row) : $row;
    }

    /**
     * $row, which has a pipe at both ends, with at least as many cells as the header.
     */
    private function padRow(string $row): string
    {
        $missing = $this->columns + 1 - $this->countPipes($row);
        if ($missing <= 0 || !$this->hasPlainCells($row)) {
            return $row;
        }
        $this->padding += $missing;

        return $this->padding > self::MAX_PADDING ? $row : rtrim($row, " \t") . str_repeat(' |', $missing);
    }

    /**
     * Whether each pipe in $row ends a cell in Djot too, where code spans can hold one.
     */
    private function hasPlainCells(string $row): bool
    {
        preg_match_all('/(\\\\*+)(`++)/', $row, $runs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $open = null;
        foreach ($runs as [, [$backslashes], [$run, $at]]) {
            if ($open === null) {
                // An escaped backtick opens no code; in code a backslash is text.
                $escaped = strlen($backslashes) % 2;
                $open = $escaped === strlen($run) ? null : [substr($run, $escaped), $at + $escaped];
            } elseif ($open[0] === $run) {
                if ($this->countPipes(substr($row, $open[1], $at - $open[1])) > 0) {
                    return false;
                }
                $open = null;
            }
        }

        return $open === null;
    }

    /**
     * A definition whose destination is on the next line, written on one line, else null.
     */
    private function splitDefinition(int $index, string $text): ?string
    {
        if (preg_match('/^\[(?!\^)(?:\\\\.|[^\[\]\\\\])++\]:[ \t]*$/', $text) !== 1) {
            return null;
        }
        $next = trim($this->peek($index + 1, count($this->containers), PHP_INT_MAX) ?? '');
        if ($next === '' || $this->startContainer($next, true) !== null || $this->startLeaf($next, true) !== null) {
            return null;
        }
        $title = '"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\((?:\\\\.|[^()\\\\])*+\)';

        return preg_match('/^(?:<[^<>]*>|[^\s<]\S*)(?:[ \t]+(?:' . $title . '))?$/', $next) === 1 ? rtrim($text) . ' ' . $next : null;
    }

    private function addParagraphLine(string $text, string $djot): void
    {
        preg_match_all('/`+/', $text, $runs);
        foreach ($runs[0] as $run) {
            if ($this->openRun === 0) {
                $this->openRun = strlen($run);
            } elseif ($this->openRun === strlen($run)) {
                $this->openRun = 0;
            }
        }
        $this->replaceText($text, $djot);
    }

    /**
     * Spell the spaces at the end of the previous line as a backslash, now that $text continues its paragraph.
     */
    private function addHardBreak(string $text): void
    {
        $last = count($this->result) - 1;
        $previous = rtrim($this->result[$last], "\r");
        $content = rtrim($previous, ' ');
        if (
            strlen($previous) - strlen($content) < 2 || $this->openRun !== 0 || str_ends_with($content, '\\')
            // The line may end inside a tag.
            || (int)strrpos($content, '<') > (int)strrpos($content, '>')
            // Djot blocks in the Markdown
            || preg_match('/^(?:[:^](?:\s|:|$)|\{)/', $text) === 1
            || preg_match('/^[\s>]*(?:[:^](?:\s|:|$)|\{|\|)/', $content) === 1
            || preg_match('/^[\s>]*(?:[-+*]|\d{1,9}[.)])[ \t]+\[[ xX]\]$/', $content) === 1
        ) {
            return;
        }
        $this->result[$last] = $content . '\\' . substr($this->result[$last], strlen($previous));
    }

    /**
     * What line $index holds in the first $depth containers, null if it leaves them, is blank or is indented by $indent.
     */
    private function peek(int $index, int $depth, int $indent): ?string
    {
        if (!isset($this->lines[$index])) {
            return null;
        }
        $state = [$this->line, $this->eol, $this->position, $this->column, $this->tabRest, $this->prefix];
        $this->read($index);
        $isInside = $this->matchContainers() >= $depth;
        $text = $isInside && !$this->isBlank() && $this->indent() < $indent ? $this->text() : null;
        [$this->line, $this->eol, $this->position, $this->column, $this->tabRest, $this->prefix] = $state;

        return $text;
    }

    private function read(int $index): void
    {
        $this->line = rtrim($this->lines[$index], "\r");
        $this->eol = substr($this->lines[$index], strlen($this->line));
        $this->position = $this->column = $this->tabRest = 0;
        $this->prefix = '';
    }

    /**
     * Move past the markers and indentation of the open containers, and return how many the line is in.
     */
    private function matchContainers(): int
    {
        foreach ($this->containers as $matched => $container) {
            $indent = $this->indent();
            if ($container['type'] === '>') {
                if ($indent > 3 || !str_starts_with($this->text(), '>')) {
                    return $matched;
                }
                $this->take($indent);
                $this->prefix .= '>';
                $this->position++;
                $this->column++;
                $this->takeQuoteSpace();
            } elseif (!$this->isBlank()) {
                if ($indent < $container['width']) {
                    return $matched;
                }
                $this->take($container['width']);
            }
        }

        return count($this->containers);
    }

    /**
     * The space after `>` is optional in Markdown, not in Djot.
     */
    private function takeQuoteSpace(): void
    {
        if ($this->indent() > 0) {
            $this->take(1);
        } elseif (!$this->isBlank()) {
            $this->prefix .= ' ';
        }
    }

    private function fillContainers(): void
    {
        $last = count($this->containers) - 1;
        if ($last >= 0) {
            $this->containers[$last]['empty'] = false;
        }
    }

    private function closeContainers(int $keep): void
    {
        if ($keep < count($this->containers)) {
            $this->containers = array_slice($this->containers, 0, $keep);
        }
    }

    private function containerPrefix(): string
    {
        return implode('', array_column($this->containers, 'prefix'));
    }

    private function addBlankLine(): void
    {
        $this->result[] = rtrim($this->containerPrefix());
    }

    private function emit(string $rest): void
    {
        $this->result[] = $this->prefix . $rest . $this->eol;
    }

    /**
     * Emit the line with $new in place of $text at its end.
     */
    private function replaceText(string $text, string $new): void
    {
        $this->emit(substr($this->rest(), 0, -strlen($text)) . $new);
    }

    /**
     * Columns of whitespace before the text; a tab ends at a multiple of four.
     */
    private function indent(): int
    {
        $columns = $this->tabRest;
        $column = $this->column + $columns;
        $end = $this->position + strspn($this->line, " \t", $this->position);
        for ($at = $this->position; $at < $end; $at++) {
            $step = $this->line[$at] === "\t" ? 4 - $column % 4 : 1;
            $column += $step;
            $columns += $step;
        }

        return $columns;
    }

    /**
     * Move $columns of whitespace to the prefix.
     */
    private function take(int $columns): void
    {
        while ($columns > 0) {
            if ($this->tabRest === 0) {
                $isTab = ($this->line[$this->position] ?? '') === "\t";
                $width = $isTab ? 4 - $this->column % 4 : 1;
                $this->position++;
                if ($isTab && $width <= $columns) {
                    $this->prefix .= "\t";
                    $this->column += $width;
                    $columns -= $width;

                    continue;
                }
                $this->tabRest = $width;
            }
            $this->tabRest--;
            $this->column++;
            $this->prefix .= ' ';
            $columns--;
        }
    }

    private function isBlank(): bool
    {
        return $this->position + strspn($this->line, " \t", $this->position) >= strlen($this->line);
    }

    /**
     * The line from its first character that is no whitespace.
     */
    private function text(): string
    {
        return ltrim(substr($this->line, $this->position), " \t");
    }

    private function rest(): string
    {
        return str_repeat(' ', $this->tabRest) . substr($this->line, $this->position);
    }
}
