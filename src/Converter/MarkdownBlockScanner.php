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
     * The longest fence the Djot parser closes (#438).
     *
     * @var int
     */
    protected const MAX_FENCE = 65535;

    /**
     * Open containers: `width` is the indent a line needs to continue an item or footnote, relative
     * to its parent; `strip` the indent before its marker, dropped from Djot lines; `piece` its Djot continuation prefix.
     *
     * @var list<array{type: string, width: int, strip: int, piece: string}>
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
     * Whether the previous line ended a Markdown paragraph that Djot continues.
     */
    protected bool $djotParagraph = false;

    /**
     * Fenced blocks: opener line, closer line, fence, the longest same-char and other-char run starting a code line.
     *
     * @var list<array{open: int, close: int|null, char: string, length: int, run: int, other: int}>
     */
    protected array $fences = [];

    /**
     * Indented code blocks: first and last non-blank line, the opener's prefix, the longest backtick run,
     * the longest tilde run starting a line.
     *
     * @var list<array{open: int, last: int, prefix: string, run: int, tilde: int}>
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
        $this->djotParagraph = false;
        $result = [];
        foreach ($lines as $this->lineIndex => $line) {
            $result[] = $this->scanLine($line);
        }
        $text = array_column($result, 'line');
        $closers = array_column($result, 'closer');
        // A code line that Markdown keeps but Djot would read as the closer: lengthen the fence.
        foreach ($this->fences as $fence) {
            if ($fence['run'] < $fence['length'] && $fence['length'] <= self::MAX_FENCE) {
                continue;
            }
            $longer = $this->fence($fence['char'], max($fence['length'] - 1, $fence['run']), $fence['other']);
            $text[$fence['open']] = $this->replaceRun($text[$fence['open']], $fence['char'], $fence['length'], $longer);
            $close = $fence['close'];
            if ($close === null) {
                continue;
            }
            if ($closers[$close] !== null) {
                $closers[$close] = $this->replaceRun($closers[$close], $fence['char'], 3, $longer);
            } else {
                $text[$close] = $this->replaceRun($text[$close], $fence['char'], 3, $longer);
            }
        }
        // Djot has no indented code: wrap each block in a fence longer than any backtick run in it,
        // closed after its last non-blank line.
        foreach ($this->indented as $block) {
            $fence = $this->fence('`', $block['run'], $block['tilde']);
            $text[$block['open']] = $block['prefix'] . $fence . "\n" . $text[$block['open']];
            $text[$block['last']] .= "\n" . $this->blank($block['prefix']) . $fence;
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
        // Edits from the Markdown prefix to the Djot one: [column, width, replacement], left to right.
        $strips = [];
        foreach ($this->stack as $container) {
            $indent = strspn($text, ' ', $pos);
            if ($container['type'] === 'quote') {
                if ($indent > 3 || ($text[$pos + $indent] ?? '') !== '>') {
                    break;
                }
                if ($indent > 0) {
                    $strips[] = [$pos, $indent];
                }
                $pos += $indent + 1;
                if (($text[$pos] ?? '') === ' ') {
                    $pos++;
                }
            } elseif ($pos >= $end) {
                // A blank line continues an item or footnote.
            } elseif ($indent >= $container['width']) {
                if ($container['strip'] > 0) {
                    $strips[] = [$pos, $container['strip']];
                }
                $pos += $container['width'];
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
                $last = count($this->fences) - 1;
                $kind = self::CODE;
                if ($indent <= 3 && $run >= $this->fenceLength && $pos + $indent + $run >= $end) {
                    $kind = self::CLOSE;
                    $this->leaf = '';
                    $this->fences[$last]['close'] = $this->lineIndex;
                } else {
                    if ($run >= $this->fenceLength) {
                        $this->fences[$last]['run'] = max($this->fences[$last]['run'], $run);
                    }
                    $other = strspn($text, $this->fenceChar === '`' ? '~' : '`', $pos + $indent);
                    $this->fences[$last]['other'] = max($this->fences[$last]['other'], $other);
                }
                // Markdown drops up to the opener's indent from every fence line.
                $head = $this->head($text, $pos, $strips);

                return $this->result($kind, $head . $this->tail($line, $map, $pos + min($indent, $this->fenceIndent)), $this->fenceTop, null, strlen($head));
            }
            // Markdown ends the fence with its container; Djot needs the closer.
            $this->pendingCloser = $this->fencePrefix . str_repeat($this->fenceChar, $this->fenceLength);
            $this->fences[count($this->fences) - 1]['close'] = $this->lineIndex;
            $this->leaf = '';
        }
        if ($this->leaf === 'indented') {
            if ($allMatched && ($pos >= $end || strspn($text, ' ', $pos) >= 4)) {
                return $this->result(self::INDENTED, $this->indentedLine($line, $text, $map, $pos, $end, $this->containerPrefix()));
            }
            $this->leaf = '';
        }

        $leafBefore = $this->leaf;
        $matchedEnd = $pos;
        $opened = false;
        $separator = null;
        // Djot still reads a paragraph that Markdown ended with a setext underline or a break.
        $djotParagraph = $this->djotParagraph;
        $this->djotParagraph = false;
        if ($djotParagraph && $pos < $end) {
            $separator = rtrim($this->containerPrefix($matched));
        }
        $fenceStart = null;
        while (true) {
            $indent = strspn($text, ' ', $pos);
            if ($indent > 3 || $pos + $indent >= $end) {
                break;
            }
            $start = $pos + $indent;
            // CommonMark checks paragraph interruption against the last matched container only.
            $paragraphContext = $leafBefore === 'paragraph' && !$opened && $allMatched;
            if ($text[$start] === '>') {
                // Djot quotes cannot interrupt a paragraph.
                if ($paragraphContext) {
                    $separator = rtrim($this->containerPrefix($matched));
                }
                $this->open($matched, $opened, ['type' => 'quote', 'width' => 0, 'strip' => 0, 'piece' => '> ']);
                $pos = $start + 1 + (($text[$start + 1] ?? '') === ' ' ? 1 : 0);
                if ($indent > 0) {
                    $strips[] = [$start - $indent, $indent];
                }

                continue;
            }
            if ($text[$start] === '[' && preg_match('/\G\[\^[^\]]+\]:[ ]?/', $text, $match, 0, $start) === 1) {
                $this->open($matched, $opened, ['type' => 'footnote', 'width' => $indent + 4, 'strip' => $indent, 'piece' => '    ']);
                $pos = $start + strlen($match[0]);
                if ($indent > 0) {
                    $strips[] = [$start - $indent, $indent];
                }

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
                if (($this->stack[$matched]['type'] ?? '') === 'item' && !$opened) {
                    $separator = null;
                } elseif ($paragraphContext) {
                    $separator = rtrim($this->containerPrefix($matched));
                }
                $content = $empty || $after > 4 ? $markerEnd + 1 : $markerEnd + $after;
                $this->open($matched, $opened, ['type' => 'item', 'width' => $content - $pos, 'strip' => $indent, 'piece' => str_repeat(' ', $content - $start)]);
                if ($indent > 0) {
                    $strips[] = [$pos, $indent];
                }
                $leafBefore = '';
                if (!$ordered && !$empty && $after <= 4 && ($text[$content] ?? '') === '[' && preg_match('/\G\[[ xX]\](?:[ ]|\r?$)/', $text, $box, 0, $content) === 1) {
                    $strips[] = [$markerEnd, $content - $markerEnd, ' '];
                } elseif ($map !== [] && !$empty && $map[$content] !== $map[$content - 1]) {
                    // Keep a tab gap as it is: expanded to one space it could make `[-]` a Djot task box.
                    $strips[] = [$markerEnd, $content - $markerEnd, substr($line, $map[$markerEnd], $map[$content] - $map[$markerEnd])];
                }
                $pos = $empty ? $end : $content;

                continue;
            }
            if (($text[$start] === '`' || $text[$start] === '~') && preg_match('/\G(?:`{3,}(?!.*`)|~{3,})/', $text, $match, 0, $start) === 1) {
                if ($leafBefore === 'paragraph' && !$opened) {
                    $separator = rtrim($this->containerPrefix($matched));
                }
                $this->stack = array_slice($this->stack, 0, $matched);
                $this->leaf = 'fence';
                $this->fenceChar = $match[0][0];
                $this->fenceLength = strlen($match[0]);
                $this->fenceTop = $this->stack === [];
                $this->fenceIndent = $indent;
                $this->fencePrefix = $this->containerPrefix();
                $this->fences[] = ['open' => $this->lineIndex, 'close' => null, 'char' => $this->fenceChar, 'length' => $this->fenceLength, 'run' => 0, 'other' => 0];
                $fenceStart = $start;

                break;
            }

            break;
        }

        if ($fenceStart !== null) {
            $head = $this->head($text, $pos, $strips);

            return $this->result(self::OPEN, $head . $this->tail($line, $map, $fenceStart), $this->fenceTop, $separator, strlen($head));
        }

        if ($pos >= $end) {
            if (!$opened) {
                $this->stack = array_slice($this->stack, 0, $matched);
            }
            $this->leaf = '';
            $head = $this->head($text, $pos, $strips);

            return $this->result(self::TEXT, $head . $this->tail($line, $map, $pos), false, $separator, strlen($head));
        }
        $indent = strspn($text, ' ', $pos);
        $start = $pos + $indent;
        $heading = ($text[$start] ?? '') === '#' && preg_match('/\G#{1,6}(?:[ \t]|\r?$)/', $text, $match, 0, $start) === 1;
        $underline = $leafBefore === 'paragraph' && !$opened && $allMatched && $indent < 4
            && ($text[$start] === '=' || $text[$start] === '-') && strspn($text, $text[$start], $start) + $start >= $end;
        $closesParagraph = $indent < 4 && ($heading || $underline || $this->isThematicBreak($text, $start, $end));
        if ($closesParagraph && $leafBefore === 'paragraph' && !$heading) {
            $this->djotParagraph = true;
        }
        if ($leafBefore === 'paragraph' && !$opened && !$closesParagraph) {
            $this->continued = true;
            $rest = $this->tail($line, $map, $pos);
            $trimmed = ltrim($rest, " \t");
            if ($allMatched || $trimmed === '' || ($trimmed[0] !== '`' && $trimmed[0] !== '~')) {
                $head = $this->head($text, $pos, $strips);

                return $this->result(self::TEXT, $head . $rest, false, null, strlen($head));
            }
            // Djot would open a fence on this lazy line: repeat the container prefix to keep it in the paragraph.
            $this->inQuote = in_array('quote', array_column($this->stack, 'type'), true);

            return $this->result(self::TEXT, $this->containerPrefix() . $trimmed);
        }
        if (!$opened) {
            $this->stack = array_slice($this->stack, 0, $matched);
        }
        $head = $this->head($text, $pos, $strips);
        if ($indent >= 4) {
            $this->leaf = 'indented';
            $prefix = $opened ? $this->spaceQuotes($head, '`') : $this->containerPrefix();
            $this->indented[] = ['open' => $this->lineIndex, 'last' => $this->lineIndex, 'prefix' => $prefix, 'run' => 0, 'tilde' => 0];

            return $this->result(self::INDENTED, $this->indentedLine($line, $text, $map, $pos, $end, $prefix), false, $separator);
        }
        $this->leaf = $closesParagraph ? '' : 'paragraph';

        // Up to three spaces before a new block are no indent in Markdown, but would nest it in Djot.
        return $this->result(self::TEXT, $head . $this->tail($line, $map, $start), false, $separator, strlen($head));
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
     * The Djot prefix of a line: its tab-expanded Markdown prefix up to $column, with each edit
     * [column, width, replacement] applied (dropped indentation, a collapsed task-box gap).
     *
     * @param string $text
     * @param int $column
     * @param list<array{0: int, 1: int, 2?: string}> $edits
     */
    protected function head(string $text, int $column, array $edits): string
    {
        $head = substr($text, 0, $column);
        for ($i = count($edits) - 1; $i >= 0; $i--) {
            $head = substr($head, 0, $edits[$i][0]) . ($edits[$i][2] ?? '') . substr($head, $edits[$i][0] + $edits[$i][1]);
        }

        return $head;
    }

    /**
     * The line from a column on; a tab that spans the column turns into the spaces left of it.
     *
     * @param string $line
     * @param array<int, int> $map
     * @param int $column
     */
    protected function tail(string $line, array $map, int $column): string
    {
        if ($map === []) {
            return (string)substr($line, min($column, strlen($line)));
        }
        $byte = $map[$column] ?? strlen($line);
        if ($column === 0 || ($line[$byte] ?? '') !== "\t" || $map[$column - 1] !== $byte) {
            return (string)substr($line, $byte);
        }
        $spaces = 0;
        while (($map[$column + $spaces] ?? -1) === $byte) {
            $spaces++;
        }

        return str_repeat(' ', $spaces) . substr($line, $byte + 1);
    }

    /**
     * An indented code line without its four columns of indent, behind its container prefix with markers blanked.
     *
     * @param string $line
     * @param string $text
     * @param array<int, int> $map
     * @param string $prefix
     * @param int $end
     * @param int $pos
     */
    protected function indentedLine(string $line, string $text, array $map, int $pos, int $end, string $prefix): string
    {
        $prefix = $this->blank($prefix);
        if ($pos >= $end) {
            return rtrim($prefix);
        }
        $last = count($this->indented) - 1;
        $block = $this->indented[$last];
        $block['last'] = $this->lineIndex;
        if (preg_match_all('/`+/', $line, $runs) > 0) {
            $block['run'] = max($block['run'], ...array_map('strlen', $runs[0]));
        }
        $block['tilde'] = max($block['tilde'], strspn($text, '~', $pos + 4 + strspn($text, ' ', $pos + 4)));
        $this->indented[$last] = $block;

        return $prefix . $this->tail($line, $map, $pos + 4);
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
     * The Djot continuation prefix of the first $depth open containers (all by default).
     */
    protected function containerPrefix(?int $depth = null): string
    {
        $prefix = '';
        foreach (array_slice($this->stack, 0, $depth) as $container) {
            $prefix .= $container['piece'];
        }

        return $prefix;
    }

    /**
     * The first run of at least $min $char characters: [offset, length], or null.
     *
     * @return array{int, int}|null
     */
    protected function findRun(string $line, string $char, int $min): ?array
    {
        $offset = 0;
        while (($offset = strpos($line, $char, $offset)) !== false) {
            $length = strspn($line, $char, $offset);
            if ($length >= $min) {
                return [$offset, $length];
            }
            $offset += $length;
        }

        return null;
    }

    /**
     * A fence longer than $run $char characters; past the parser's limit, one of the other
     * character longer than $other.
     */
    protected function fence(string $char, int $run, int $other): string
    {
        if ($run < self::MAX_FENCE) {
            return str_repeat($char, max(3, $run + 1));
        }

        return str_repeat($char === '`' ? '~' : '`', min(self::MAX_FENCE, max(3, $other + 1)));
    }

    /**
     * Replace the first run of at least $min $char characters with $fence.
     */
    protected function replaceRun(string $line, string $char, int $min, string $fence): string
    {
        $run = $this->findRun($line, $char, $min);

        return $run === null ? $line : substr($line, 0, $run[0]) . $fence . substr($line, $run[0] + $run[1]);
    }

    /**
     * Open a container at the current depth, closing the unmatched ones first.
     *
     * @param int $matched
     * @param bool $opened
     * @param array{type: string, width: int, strip: int, piece: string} $container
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
