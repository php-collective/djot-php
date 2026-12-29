<?php

declare(strict_types=1);

namespace Djot\Converter;

/**
 * A small CommonMark block scanner for MarkdownToDjot.
 *
 * It keeps one stack of open containers (blockquotes, list items, footnote definitions)
 * and the open leaf (paragraph, fenced or indented code), updated once per line with the
 * CommonMark continuation and close rules. The converter uses it to know which lines are
 * code, to write Djot fences for indented code and for fences that end with their container,
 * and to collapse the gap before a task box. Columns count tabs to the next multiple of 4.
 *
 * @internal
 */
class MarkdownBlockScanner
{
    /**
     * Text outside code: converted as Markdown.
     *
     * @var string
     */
    public const TEXT = 'text';

    /**
     * Indented code, written as a Djot fenced block.
     *
     * @var string
     */
    public const INDENTED = 'indented';

    /**
     * A fence opener.
     *
     * @var string
     */
    public const OPEN = 'open';

    /**
     * A line inside fenced code.
     *
     * @var string
     */
    public const CODE = 'code';

    /**
     * A closing fence.
     *
     * @var string
     */
    public const CLOSE = 'close';

    /**
     * Open containers; `content` is the column where an item or footnote's content starts.
     *
     * @var list<array{type: string, content: int, prefix?: array{string, int, string}}>
     */
    protected array $stack = [];

    /**
     * Open leaf block: '', 'paragraph', 'fence' or 'indented'.
     */
    protected string $leaf = '';

    protected string $fenceChar = '';

    protected int $fenceLength = 0;

    protected bool $fenceTop = false;

    protected int $fenceIndent = 0;

    /**
     * The opener's container prefix with markers blanked, to write an explicit closer.
     */
    protected string $fencePrefix = '';

    /**
     * Closer to emit before the current line when it ends a fence's container.
     */
    protected ?string $pendingCloser = null;

    protected int $lineIndex = 0;

    /**
     * Whether the current line continues an open blockquote.
     */
    protected bool $inQuote = false;

    /**
     * Whether the current line continues a paragraph.
     */
    protected bool $continued = false;

    /**
     * Fenced blocks: opener line, closer line, fence, the longest same-char run among the code lines.
     *
     * @var list<array{open: int, close: int|null, char: string, length: int, run: int}>
     */
    protected array $fences = [];

    /**
     * Indented code blocks: first line, the line that ends them, the opener's prefix, the longest backtick run.
     *
     * @var list<array{open: int, close: int|null, prefix: string, run: int}>
     */
    protected array $indented = [];

    /**
     * Per line: where the trailing run of one break character and spaces starts.
     *
     * @var array<string, int>
     */
    protected array $breakSuffix = [];

    /**
     * Scan all lines of a document.
     *
     * `line` is the line to write: task-box gap collapsed, fence indent dropped, indented code
     * fenced. `top` marks fence lines outside any container. `separator` is the blank line to
     * insert before a block that interrupts a paragraph; `closer` is the closing fence to insert
     * before a line that ends the fence's container. `quoted` and `continued` say whether the
     * line continues a blockquote or a paragraph.
     *
     * @param list<string> $lines
     *
     * @return list<array{kind: string, top: bool, line: string, separator: string|null, closer: string|null, quoted: bool, continued: bool}>
     */
    public function scan(array $lines): array
    {
        $this->stack = [];
        $this->leaf = '';
        $this->indented = [];
        $this->fences = [];
        $result = [];
        foreach ($lines as $this->lineIndex => $line) {
            $result[] = $this->scanLine($line);
        }
        $text = array_column($result, 'line');
        $closers = array_column($result, 'closer');
        // A code line that Markdown keeps but Djot would read as the closer: lengthen the fence.
        foreach ($this->fences as $fence) {
            if ($fence['run'] < $fence['length']) {
                continue;
            }
            $char = preg_quote($fence['char'], '/');
            $longer = str_repeat($fence['char'], $fence['run'] + 1);
            $text[$fence['open']] = (string)preg_replace('/' . $char . '{' . $fence['length'] . '}(?!' . $char . ')/', $longer, $text[$fence['open']], 1);
            $close = $fence['close'];
            if ($close === null) {
                continue;
            }
            if ($closers[$close] !== null) {
                $closers[$close] = (string)preg_replace('/' . $char . '+/', $longer, $closers[$close], 1);
            } else {
                $text[$close] = (string)preg_replace('/' . $char . '+/', $longer, $text[$close], 1);
            }
        }
        // Djot has no indented code: wrap each block in a fence longer than any backtick run in it.
        foreach ($this->indented as $block) {
            $fence = str_repeat('`', max(3, $block['run'] + 1));
            $closer = $this->blank($block['prefix']) . $fence;
            $text[$block['open']] = $block['prefix'] . $fence . "\n" . $text[$block['open']];
            if ($block['close'] !== null) {
                $closers[$block['close']] = $closer;
            } else {
                $text[count($text) - 1] .= "\n" . $closer;
            }
        }
        foreach ($result as $i => $entry) {
            $entry['line'] = $text[$i];
            $entry['closer'] = $closers[$i];
            $result[$i] = $entry;
        }

        return $result;
    }

    /**
     * @return array{kind: string, top: bool, line: string, separator: string|null, closer: string|null, quoted: bool, continued: bool}
     */
    protected function scanLine(string $line): array
    {
        [$text, $map] = $this->expandTabs($line);
        $this->breakSuffix = [];
        $end = strlen(rtrim($text, " \r"));
        $pos = 0;
        $matched = 0;
        foreach ($this->stack as $container) {
            if ($container['type'] === 'quote') {
                $indent = strspn($text, ' ', $pos);
                if ($indent > 3 || ($text[$pos + $indent] ?? '') !== '>') {
                    break;
                }
                $pos += $indent + 1;
                if (($text[$pos] ?? '') === ' ') {
                    $pos++;
                }
            } elseif ($pos >= $end) {
                $pos = max($pos, min($end, $container['content']));
            } elseif ($pos + strspn($text, ' ', $pos) >= $container['content']) {
                $pos = $container['content'];
            } else {
                break;
            }
            $matched++;
        }
        $allMatched = $matched === count($this->stack);
        $this->inQuote = false;
        for ($i = 0; $i < $matched; $i++) {
            $this->inQuote = $this->inQuote || $this->stack[$i]['type'] === 'quote';
        }

        if ($this->leaf === 'fence') {
            if ($allMatched) {
                $indent = strspn($text, ' ', $pos);
                $run = strspn($text, $this->fenceChar, $pos + $indent);
                if ($indent <= 3 && $run >= $this->fenceLength && $pos + $indent + $run >= $end) {
                    $this->leaf = '';
                    $this->fences[count($this->fences) - 1]['close'] = $this->lineIndex;

                    return $this->result(self::CLOSE, $this->dedent($line, $map, $pos), $this->fenceTop, null, $map[$pos] ?? $pos);
                }
                if ($run >= $this->fenceLength) {
                    $last = count($this->fences) - 1;
                    $this->fences[$last]['run'] = max($this->fences[$last]['run'], $run);
                }

                return $this->result(self::CODE, $this->dedent($line, $map, $pos), $this->fenceTop, null, $map[$pos] ?? $pos);
            }
            // Markdown ends the fence with its container; Djot needs the closer.
            $this->pendingCloser = $this->fencePrefix . str_repeat($this->fenceChar, $this->fenceLength);
            $this->fences[count($this->fences) - 1]['close'] = $this->lineIndex;
            $this->leaf = '';
        }
        if ($this->leaf === 'indented') {
            if ($allMatched && ($pos >= $end || strspn($text, ' ', $pos) >= 4)) {
                return $this->result(self::INDENTED, $this->indentedLine($line, $text, $map, $pos, $this->containerPrefix()));
            }
            $this->endIndented();
        }

        $leafBefore = $this->leaf;
        $orig = $line;
        $matchedEnd = $pos;
        $opened = false;
        $gap = null;
        $separator = null;
        $lead = null;
        while (true) {
            $indent = strspn($text, ' ', $pos);
            if ($indent > 3 || $pos + $indent >= $end) {
                break;
            }
            $start = $pos + $indent;
            if ($pos === $matchedEnd && $indent > 0 && ($pos === 0 || ($map[$pos - 1] ?? -1) !== ($map[$pos] ?? -2))) {
                $from = $map[$pos] ?? $pos;
                $lead = [$from, ($map[$start] ?? $start) - $from];
            }
            // CommonMark checks paragraph interruption against the last matched container only.
            $paragraphContext = $leafBefore === 'paragraph' && !$opened && $allMatched;
            if ($text[$start] === '>') {
                $this->open($matched, $opened, ['type' => 'quote', 'content' => 0]);
                $pos = $start + 1 + (($text[$start + 1] ?? '') === ' ' ? 1 : 0);
                $this->stack[$matched - 1]['prefix'] = [$line, $map[$pos] ?? min($pos, strlen($line)), ''];

                continue;
            }
            if ($text[$start] === '[' && preg_match('/\G\[\^[^\]]+\]:/', $text, $match, 0, $start) === 1) {
                $this->open($matched, $opened, ['type' => 'footnote', 'content' => $start + 4]);
                $pos = $start + strlen($match[0]);
                $this->stack[$matched - 1]['prefix'] = [$line, $map[$start] ?? $start, '    '];

                continue;
            }
            if ($this->isThematicBreak($text, $start, $end)) {
                break;
            }
            $digits = strspn($text, '0123456789', $start, 9);
            $markerEnd = $start + ($digits > 0 ? $digits + 1 : 1);
            $marker = $digits > 0 ? ($text[$start + $digits] ?? '') : $text[$start];
            $isMarker = ($digits > 0 ? $marker === '.' || $marker === ')' : str_contains('-*+', $marker))
                && ($markerEnd >= $end || $text[$markerEnd] === ' ');
            if ($isMarker) {
                $after = strspn($text, ' ', $markerEnd);
                $empty = $markerEnd + $after >= $end;
                $ordered = $digits > 0;
                if ($paragraphContext && ($empty || ($ordered && (int)substr($text, $start, $digits) !== 1))) {
                    break;
                }
                // A sibling item closes the previous one; Djot needs no blank line there.
                if ($paragraphContext && ($this->stack[$matched]['type'] ?? '') !== 'item') {
                    $separator = rtrim($this->spaceQuotes(substr($line, 0, $map[$matchedEnd] ?? $matchedEnd), ''));
                }
                $content = $empty || $after > 4 ? $markerEnd + 1 : $markerEnd + $after;
                $this->open($matched, $opened, ['type' => 'item', 'content' => $content]);
                $this->stack[$matched - 1]['prefix'] = [$line, $map[$markerEnd] ?? min($markerEnd, strlen($line)), ' '];
                $this->leaf = '';
                $leafBefore = '';
                if (!$ordered && !$empty && $after <= 4 && ($text[$content] ?? '') === '[' && preg_match('/\G\[[ xX]\](?:[ ]|\r?$)/', $text, $box, 0, $content) === 1) {
                    $gap = [$map[$markerEnd] ?? $markerEnd, $map[$content] ?? $content];
                }
                $pos = $empty ? $end : $content;

                continue;
            }
            if (($text[$start] === '`' || $text[$start] === '~') && preg_match('/\G(?:`{3,}(?!.*`)|~{3,})/', $text, $match, 0, $start) === 1) {
                $separator = null;
                if ($leafBefore === 'paragraph' && !$opened) {
                    $separator = rtrim($this->spaceQuotes(substr($line, 0, $map[$matchedEnd] ?? $matchedEnd), ''));
                }
                $this->stack = array_slice($this->stack, 0, $matched);
                $this->leaf = 'fence';
                $this->fenceChar = $match[0][0];
                $this->fenceLength = strlen($match[0]);
                $this->fenceTop = $this->stack === [];
                $this->fenceIndent = $indent;
                $this->fencePrefix = $this->containerPrefix();
                $this->fences[] = ['open' => $this->lineIndex, 'close' => null, 'char' => $this->fenceChar, 'length' => $this->fenceLength, 'run' => 0];

                return $this->result(self::OPEN, $this->dedent($line, $map, $pos), $this->fenceTop, $separator, $map[$pos] ?? $pos);
            }

            break;
        }

        $prefixEnd = $map[$pos] ?? min($pos, strlen($line));
        if ($gap !== null && substr($line, $gap[0], $gap[1] - $gap[0]) !== ' ') {
            $line = substr($line, 0, $gap[0]) . ' ' . substr($line, $gap[1]);
            $prefixEnd = $gap[0] + 1;
        }
        // Up to three spaces before a new block are no indent in Markdown, but nest it in Djot.
        if ($lead !== null && ($opened || ($leafBefore !== 'paragraph' && strspn($text, ' ', $pos) < 4))) {
            $line = substr($line, 0, $lead[0]) . substr($line, $lead[0] + $lead[1]);
            $prefixEnd = max($lead[0], $prefixEnd - $lead[1]);
        }

        if ($pos >= $end) {
            if (!$opened) {
                $this->stack = array_slice($this->stack, 0, $matched);
            }
            $this->leaf = '';

            return $this->result(self::TEXT, $line, false, $separator, strlen($line));
        }
        $start = $pos + strspn($text, ' ', $pos);
        $heading = ($text[$start] ?? '') === '#' && preg_match('/\G#{1,6}(?:[ \t]|\r?$)/', $text, $match, 0, $start) === 1;
        $closesParagraph = $start - $pos < 4 && ($heading || $this->isThematicBreak($text, $start, $end));
        if ($leafBefore === 'paragraph' && !$opened && !$closesParagraph) {
            $this->continued = true;
            if ($allMatched) {
                return $this->result(self::TEXT, $line, false, null, $prefixEnd);
            }
            $rest = ltrim(substr($line, $prefixEnd), " \t");
            if ($rest === '' || ($rest[0] !== '`' && $rest[0] !== '~')) {
                return $this->result(self::TEXT, $line, false, null, $prefixEnd);
            }
            // Djot would open a fence on this lazy line: repeat the container prefix to keep it in the paragraph.
            $this->inQuote = in_array('quote', array_column($this->stack, 'type'), true);

            return $this->result(self::TEXT, $this->containerPrefix() . $rest);
        }
        if (!$opened) {
            $this->stack = array_slice($this->stack, 0, $matched);
        }
        if (strspn($text, ' ', $pos) >= 4) {
            $this->leaf = 'indented';
            if ($opened) {
                $prefix = substr($orig, 0, $map[$pos] ?? $pos);
                if ($lead !== null) {
                    $prefix = substr($prefix, 0, $lead[0]) . substr($prefix, $lead[0] + $lead[1]);
                }
                $prefix = $this->spaceQuotes($prefix, '`');
            } else {
                $prefix = $this->containerPrefix();
            }
            $this->indented[] = ['open' => $this->lineIndex, 'close' => null, 'prefix' => $prefix, 'run' => 0];

            return $this->result(self::INDENTED, $this->indentedLine($orig, $text, $map, $pos, $prefix), false, $separator);
        }
        $this->leaf = $closesParagraph ? '' : 'paragraph';

        return $this->result(self::TEXT, $line, false, $separator, $prefixEnd);
    }

    /**
     * Whether the rest of the line from $start is a thematic break: three or more of one of `-*_`,
     * with spaces only. The all-break suffix is found once per line, so nested markers stay linear.
     */
    protected function isThematicBreak(string $text, int $start, int $end): bool
    {
        $char = $text[$start] ?? '';
        if ($char !== '-' && $char !== '*' && $char !== '_') {
            return false;
        }
        if (!isset($this->breakSuffix[$char])) {
            $i = $end;
            while ($i > 0 && ($text[$i - 1] === $char || $text[$i - 1] === ' ')) {
                $i--;
            }
            $this->breakSuffix[$char] = $i;
        }
        if ($start < $this->breakSuffix[$char]) {
            return false;
        }
        $count = 0;
        for ($i = $start; $i < $end && $count < 3; $i++) {
            $count += $text[$i] === $char ? 1 : 0;
        }

        return $count >= 3;
    }

    /**
     * An indented code line without its four columns of indent, behind its container prefix with markers blanked.
     *
     * @param string $line
     * @param string $text
     * @param array<int, int> $map
     * @param string $prefix
     * @param int $pos
     */
    protected function indentedLine(string $line, string $text, array $map, int $pos, string $prefix): string
    {
        $prefix = $this->blank($prefix);
        $last = count($this->indented) - 1;
        if (preg_match_all('/`+/', $line, $runs) > 0) {
            $this->indented[$last]['run'] = max($this->indented[$last]['run'], ...array_map('strlen', $runs[0]));
        }
        if (trim($text, " \r") === '' || $pos + 4 >= strlen($text)) {
            return rtrim($prefix);
        }
        $column = $pos + 4;
        if ($map === []) {
            return $prefix . substr($line, $column);
        }
        $byte = $map[$column];
        $spaces = 0;
        while ($line[$byte] === "\t" && ($map[$column + $spaces] ?? -1) === $byte) {
            $spaces++;
        }

        return $prefix . str_repeat(' ', $spaces) . substr($line, $spaces > 0 ? $byte + 1 : $byte);
    }

    /**
     * Djot needs a space after each `>` marker (`>>` is no nested quote there).
     */
    protected function spaceQuotes(string $prefix, string $rest): string
    {
        if (!str_contains($prefix, '>')) {
            return $prefix;
        }
        $prefix = (string)preg_replace('/>(?=[^ \t])/', '> ', $prefix);

        return str_ends_with($prefix, '>') && $rest !== '' && !in_array($rest[0], [' ', "\t", "\r"], true) ? $prefix . ' ' : $prefix;
    }

    /**
     * A container prefix with its markers turned into spaces: `> - ` becomes `> `.
     */
    protected function blank(string $prefix): string
    {
        return (string)preg_replace('/[^>\s]/', ' ', $this->spaceQuotes($prefix, '`'));
    }

    /**
     * The blanked prefix of the innermost open container, '' at the top level.
     */
    protected function containerPrefix(): string
    {
        $prefix = $this->stack === [] ? null : ($this->stack[count($this->stack) - 1]['prefix'] ?? null);

        // Built on demand: deep nesting would make it quadratic per line.
        return $prefix === null ? '' : $this->blank(substr($prefix[0], 0, $prefix[1])) . $prefix[2];
    }

    protected function endIndented(): void
    {
        $this->indented[count($this->indented) - 1]['close'] = $this->lineIndex;
        $this->leaf = '';
    }

    /**
     * Drops the fence's own indent after the container prefix: Markdown strips it from every fence line.
     *
     * @param string $line
     * @param array<int, int> $map
     * @param int $pos
     */
    protected function dedent(string $line, array $map, int $pos): string
    {
        $at = $map[$pos] ?? min($pos, strlen($line));

        return $this->fenceIndent > 0 ? substr($line, 0, $at) . substr($line, $at + strspn($line, ' ', $at, $this->fenceIndent)) : $line;
    }

    /**
     * Open a container at the current depth, closing the unmatched ones first.
     *
     * @param int $matched
     * @param bool $opened
     * @param array{type: string, content: int, prefix?: array{string, int, string}} $container
     */
    protected function open(int &$matched, bool &$opened, array $container): void
    {
        if (count($this->stack) > $matched) {
            $this->stack = array_slice($this->stack, 0, $matched);
        }
        $this->stack[] = $container;
        $matched++;
        $opened = true;
        $this->leaf = '';
    }

    /**
     * @return array{kind: string, top: bool, line: string, separator: string|null, closer: string|null, quoted: bool, continued: bool}
     */
    protected function result(string $kind, string $line, bool $top = false, ?string $separator = null, int $prefixEnd = 0): array
    {
        if ($prefixEnd > 0) {
            $rest = (string)substr($line, $prefixEnd);
            $line = $this->spaceQuotes(substr($line, 0, $prefixEnd), $rest) . $rest;
        }
        $closer = $this->pendingCloser;
        $this->pendingCloser = null;
        $continued = $this->continued;
        $this->continued = false;

        return ['kind' => $kind, 'top' => $top, 'line' => $line, 'separator' => $separator, 'closer' => $closer, 'quoted' => $this->inQuote, 'continued' => $continued];
    }

    /**
     * Expand tabs to spaces and map each expanded column back to its byte offset
     * (an empty map when the line has no tab, so columns are byte offsets).
     *
     * @return array{string, array<int, int>}
     */
    protected function expandTabs(string $line): array
    {
        $length = strlen($line);
        if (!str_contains($line, "\t")) {
            return [$line, []];
        }
        $text = '';
        $map = [];
        for ($i = 0; $i < $length; $i++) {
            $width = $line[$i] === "\t" ? 4 - strlen($text) % 4 : 1;
            for ($j = 0; $j < $width; $j++) {
                $map[] = $i;
            }
            $text .= $line[$i] === "\t" ? str_repeat(' ', $width) : $line[$i];
        }
        $map[] = $length;

        return [$text, $map];
    }
}
