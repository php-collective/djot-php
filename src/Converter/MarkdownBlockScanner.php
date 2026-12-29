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
     * @var int
     */
    protected const QUOTE = 0;

    /**
     * @var int
     */
    protected const ITEM = 1;

    /**
     * @var int
     */
    protected const FOOTNOTE = 2;

    /**
     * Set on an item that has no content yet.
     *
     * @var int
     */
    protected const EMPTY = 4;

    /**
     * Open containers, one int each to keep deep nesting small: the type in the low bits, then
     * the indent a line needs to continue an item or footnote (relative to its parent) from bit 3,
     * then the width of its Djot continuation prefix from bit 32.
     *
     * @var array<int, int>
     */
    protected array $stack = [];

    /**
     * Open leaf block: '', 'paragraph', 'fence' or 'indented'.
     */
    protected string $leaf = '';

    /**
     * Whether the open top-level leaf passes through unchanged.
     */
    protected bool $raw = false;

    /**
     * Bumped whenever an open container changes, so a blank line can reuse `$blankStop`.
     */
    protected int $version = 0;

    /**
     * @var array<int, string>
     */
    protected array $spaces = [];

    /**
     * For a blank line: [version, stack size, number of containers it continues].
     *
     * @var array{int, int, int}
     */
    protected array $blankStop = [-1, 0, 0];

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
     * The scan so far, one list per field, to keep long documents small.
     *
     * @var array{kind: array<int, string>, top: array<int, true>, line: array<int, string>, separator: array<int, string>, closer: array<int, string>, quoted: array<int, true>, continued: array<int, true>}
     */
    protected array $out = ['kind' => [], 'top' => [], 'line' => [], 'separator' => [], 'closer' => [], 'quoted' => [], 'continued' => []];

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
     * @var list<array{open: int, last: int, prefix: string, continuation: string, run: int, tilde: int, end: int}>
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
     * @return array{kind: array<int, string>, top: array<int, true>, line: array<int, string>, separator: array<int, string>, closer: array<int, string>, quoted: array<int, true>, continued: array<int, true>}
     */
    public function scan(array $lines): array
    {
        $this->stack = [];
        $this->leaf = '';
        $this->indented = [];
        $this->fences = [];
        $this->djotParagraph = false;
        $this->raw = false;
        $this->out = ['kind' => [], 'top' => [], 'line' => [], 'separator' => [], 'closer' => [], 'quoted' => [], 'continued' => []];
        $this->blankStop = [-1, 0, 0];
        $frontmatter = $this->frontmatterEnd($lines);
        foreach ($lines as $this->lineIndex => $line) {
            if ($this->lineIndex < $frontmatter) {
                $this->result(self::TEXT, $line, true);

                continue;
            }
            $this->scanLine($line);
        }
        // A code line that Markdown keeps but Djot would read as the closer: lengthen the fence.
        foreach ($this->fences as $fence) {
            if ($fence['run'] < $fence['length'] && $fence['length'] <= self::MAX_FENCE) {
                continue;
            }
            $longer = $this->fence($fence['char'], max($fence['length'] - 1, $fence['run']), $fence['other']);
            $open = $fence['open'];
            $this->out['line'][$open] = $this->replaceRun($this->out['line'][$open], $fence['char'], $fence['length'], $longer);
            $close = $fence['close'];
            if ($close !== null && isset($this->out['closer'][$close])) {
                $this->out['closer'][$close] = $this->replaceRun($this->out['closer'][$close], $fence['char'], 3, $longer);
            } elseif ($close !== null) {
                $this->out['line'][$close] = $this->replaceRun($this->out['line'][$close], $fence['char'], 3, $longer);
            }
        }
        // Djot has no indented code: wrap each block in a fence longer than any backtick run in it,
        // closed after its last non-blank line.
        foreach ($this->indented as $block) {
            $fence = $this->fence('`', $block['run'], $block['tilde']);
            $this->out['line'][$block['open']] = $block['prefix'] . $fence . "\n" . $this->out['line'][$block['open']];
            $this->out['line'][$block['last']] .= "\n" . $block['continuation'] . $fence;
            // Blank lines after the closer are no code.
            for ($i = $block['last'] + 1; $i <= $block['end']; $i++) {
                $this->out['kind'][$i] = self::TEXT;
            }
        }
        $out = $this->out;
        $this->out = ['kind' => [], 'top' => [], 'line' => [], 'separator' => [], 'closer' => [], 'quoted' => [], 'continued' => []];

        return $out;
    }

    protected function scanLine(string $line): void
    {
        if ($this->stack !== [] && ($this->leaf === '' || $this->leaf === 'paragraph') && trim($line) === '') {
            $this->blankLine();

            return;
        }
        [$text, $map] = $this->expandTabs($line);
        $this->breakSuffix = [];
        $inContainer = $this->stack !== [];
        $end = strlen(rtrim($text, " \r"));
        $pos = 0;
        $matched = 0;
        // The Djot prefix, built from the containers rather than copied from the Markdown line.
        $prefix = '';
        $inQuote = false;
        foreach ($this->stack as $depth => $container) {
            // Bounded by what this container needs, so deep nesting stays linear.
            $width = ($container >> 3) & 0x1FFFFFFF;
            $indent = strspn($text, ' ', $pos, max(4, $width));
            if (($container & 3) === self::QUOTE) {
                if ($indent > 3 || ($text[$pos + $indent] ?? '') !== '>') {
                    break;
                }
                $pos += $indent + 1;
                if (($text[$pos] ?? '') === ' ') {
                    $pos++;
                }
                $inQuote = true;
            } elseif ($pos >= $end) {
                // A blank line continues an item or footnote, except an item that has no content yet.
                if (($container & self::EMPTY) !== 0) {
                    break;
                }
                $pos += min($indent, $width);
            } elseif ($indent >= $width) {
                $pos += $width;
                if (($container & self::EMPTY) !== 0) {
                    $this->stack[$depth] = $container & ~self::EMPTY;
                    $this->version++;
                }
            } else {
                break;
            }
            $prefix .= $this->piece($container);
            $matched++;
        }
        $allMatched = $matched === count($this->stack);
        $this->inQuote = $inQuote;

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
                // Markdown drops up to the opener's indent from every fence line, and a closer's own indent.
                $rest = $this->tail($line, $map, $pos + ($kind === self::CLOSE ? $indent : min($indent, $this->fenceIndent)));

                $this->result($kind, $this->join($prefix, $rest), $this->fenceTop);

                return;
            }
            // Markdown ends the fence with its container; Djot needs the closer.
            $this->pendingCloser = $this->fencePrefix . str_repeat($this->fenceChar, $this->fenceLength);
            $this->fences[count($this->fences) - 1]['close'] = $this->lineIndex;
            $this->leaf = '';
        }
        if ($this->leaf === 'indented') {
            if ($allMatched && ($pos >= $end || strspn($text, ' ', $pos, 4) >= 4)) {
                if ($this->stack === [] && $this->raw) {
                    $this->result(self::TEXT, $line);

                    return;
                }
                $this->result(self::INDENTED, $this->indentedLine($line, $text, $map, $pos, $end, $prefix));

                return;
            }
            $this->leaf = '';
        }

        $leafBefore = $this->leaf;
        $opened = false;
        $separator = null;
        // Djot still reads a paragraph that Markdown ended with a setext underline or a break.
        $djotParagraph = $this->djotParagraph;
        $this->djotParagraph = false;
        if ($djotParagraph && $pos < $end) {
            $separator = rtrim($prefix);
        }
        $fenceStart = null;
        // A footnote opened on this line: [stack index, width of its marker].
        $footnote = null;
        while (true) {
            $indent = strspn($text, ' ', $pos, 4);
            if ($indent > 3 || $pos + $indent >= $end) {
                break;
            }
            $start = $pos + $indent;
            // CommonMark checks paragraph interruption against the last matched container only.
            $paragraphContext = $leafBefore === 'paragraph' && !$opened && $allMatched;
            if ($text[$start] === '>') {
                // Djot quotes cannot interrupt a paragraph.
                if ($paragraphContext) {
                    $separator = rtrim($prefix);
                }
                $this->alignFootnote($footnote, $matched);
                $this->open($matched, $opened, $this->container(self::QUOTE, 0, 2));
                $pos = $start + 1 + (($text[$start + 1] ?? '') === ' ' ? 1 : 0);
                $prefix .= '> ';

                continue;
            }
            if ($text[$start] === '[' && preg_match('/\G\[\^[^\]]+\]:[ ]?/', $text, $match, 0, $start) === 1) {
                // Djot reads footnote content two columns in, Markdown four.
                $this->open($matched, $opened, $this->container(self::FOOTNOTE, 4, 2));
                $footnote = [$matched - 1, strlen(rtrim($match[0]) . ' ')];
                $pos = $start + strlen($match[0]);
                $prefix .= rtrim($match[0]) . ' ';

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
                if (isset($this->stack[$matched]) && ($this->stack[$matched] & 3) === self::ITEM && !$opened) {
                    $separator = null;
                } elseif ($paragraphContext) {
                    $separator = rtrim($prefix);
                }
                $content = $empty || $after > 4 ? $markerEnd + 1 : $markerEnd + $after;
                // One space after the marker, as Djot reads a task box and code; more before a `[`
                // that is no GFM box, which one space would turn into a djot-php task.
                $gap = 1;
                $byte = $map[$content] ?? $content;
                // The box is read on the original bytes: a tab inside it is a space wherever it sits.
                $isBox = !$ordered && preg_match('/\G\[[ \txX]\](?:[ \t]|\r?$)/', $line, $box, 0, $byte) === 1;
                $gapText = null;
                if (!$empty && $after <= 4 && ($text[$content] ?? '') === '[' && !$isBox) {
                    $gap = max(2, $after);
                    // djot-php reads `[-]` after any run of spaces as a task box, but not after a tab:
                    // keep the Markdown's own gap there.
                    if (!$ordered && preg_match('/\G\[.\](?:\{[^{}]+\})?(?:[ \t]|\r?$)/', $line, $box, 0, $byte) === 1) {
                        $gapText = substr($line, $map[$markerEnd] ?? $markerEnd, $byte - ($map[$markerEnd] ?? $markerEnd));
                    }
                }
                if ($isBox && !$empty && $after <= 4 && $line[$byte + 1] === "\t") {
                    $line[$byte + 1] = ' ';
                }
                $markerText = substr($text, $start, $markerEnd - $start);
                $this->alignFootnote($footnote, $matched);
                $this->open($matched, $opened, $this->container(self::ITEM, $content - $pos, strlen($markerText) + $gap) | ($empty ? self::EMPTY : 0));
                $prefix .= $markerText . ($gapText ?? str_repeat(' ', $gap));
                $leafBefore = '';
                $pos = $empty ? $end : $content;

                continue;
            }
            if (($text[$start] === '`' || $text[$start] === '~') && preg_match('/\G(?:`{3,}(?!.*`)|~{3,})/', $text, $match, 0, $start) === 1) {
                if (($leafBefore === 'paragraph' || $djotParagraph) && !$opened) {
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
            $this->result(self::OPEN, $this->join($prefix, $this->tail($line, $map, $fenceStart)), $this->fenceTop, $separator);

            return;
        }

        if ($pos >= $end) {
            if (!$opened) {
                $this->stack = array_slice($this->stack, 0, $matched);
            }
            $this->leaf = '';

            $rest = $this->tail($line, $map, $pos);

            $this->result(self::TEXT, $this->stack === [] ? $line : rtrim($prefix) . ltrim($rest, " \t"), false, $this->stack === [] ? null : $separator);

            return;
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
            if ($this->stack === [] && $this->raw) {
                $this->result(self::TEXT, $line);

                return;
            }
            $this->continued = true;
            $rest = $this->tail($line, $map, $pos);
            $trimmed = ltrim($rest, " \t");
            if ($allMatched || preg_match('/^(?:`{3}|~{3})/', $trimmed) !== 1) {
                $this->result(self::TEXT, $this->join($prefix, $rest));

                return;
            }
            // Djot would open a fence on this lazy line: repeat the container prefix to keep it in the paragraph.
            foreach ($this->stack as $container) {
                $this->inQuote = $this->inQuote || ($container & 3) === self::QUOTE;
            }

            $this->result(self::TEXT, $this->containerPrefix() . $trimmed);

            return;
        }
        if (!$opened) {
            $this->stack = array_slice($this->stack, 0, $matched);
        }
        // Outside any container the line goes to the converter as it is, unless it follows one:
        // the rewritten container would take it in.
        $this->raw = $this->stack === [] && !$inContainer;
        if ($this->raw) {
            $this->leaf = $indent >= 4 ? 'indented' : ($closesParagraph ? '' : 'paragraph');
            $this->result(self::TEXT, $line);

            return;
        }
        if ($indent >= 4) {
            $this->leaf = 'indented';
            $continuation = $this->containerPrefix();
            $this->indented[] = ['open' => $this->lineIndex, 'last' => $this->lineIndex, 'prefix' => $prefix, 'continuation' => $continuation, 'run' => 0, 'tilde' => 0, 'end' => $this->lineIndex];

            $this->result(self::INDENTED, $this->indentedLine($line, $text, $map, $pos, $end, $continuation), false, $separator);

            return;
        }
        $this->leaf = $closesParagraph ? '' : 'paragraph';

        // Up to three spaces before a new block are no indent in Markdown, but would nest it in Djot.
        $this->result(self::TEXT, $this->join($prefix, $this->tail($line, $map, $start)), false, $separator);

        return;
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
     * An indented code line without its four columns of indent, behind the Djot prefix of its containers.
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
        $last = count($this->indented) - 1;
        $block = $this->indented[$last];
        $rest = $this->tail($line, $map, $pos + 4);
        $block['end'] = $this->lineIndex;
        $this->indented[$last] = $block;
        if ($pos < $end) {
            $block['last'] = $this->lineIndex;
            if (preg_match_all('/`+/', $line, $runs) > 0) {
                $block['run'] = max($block['run'], ...array_map('strlen', $runs[0]));
            }
            $block['tilde'] = max($block['tilde'], strspn($text, '~', $pos + 4 + strspn($text, ' ', $pos + 4)));
            $this->indented[$last] = $block;
        }

        return $this->join($prefix, $rest);
    }

    /**
     * A Djot prefix and the content after it; a blank line keeps no trailing prefix space.
     */
    protected function join(string $prefix, string $rest): string
    {
        return $rest === '' || $rest === "\r" ? rtrim($prefix) . $rest : $prefix . $rest;
    }

    protected function container(int $type, int $width, int $piece): int
    {
        return $type | $width << 3 | $piece << 32;
    }

    /**
     * The Djot continuation prefix of one open container.
     */
    protected function piece(int $container): string
    {
        return ($container & 3) === self::QUOTE ? '> ' : ($this->spaces[$container >> 32] ??= str_repeat(' ', $container >> 32));
    }

    /**
     * The Djot continuation prefix of the first $depth open containers (all by default).
     */
    protected function containerPrefix(?int $depth = null): string
    {
        $prefix = '';
        foreach (array_slice($this->stack, 0, $depth) as $container) {
            $prefix .= $this->piece($container);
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
     * A container that starts on the footnote's marker line sits behind the marker in Djot,
     * so the footnote's continuation lines take the marker's width.
     *
     * @param array{int, int}|null $footnote
     * @param int $matched
     */
    protected function alignFootnote(?array $footnote, int $matched): void
    {
        if ($footnote !== null && $footnote[0] === $matched - 1) {
            $this->stack[$footnote[0]] = $this->container(self::FOOTNOTE, 4, $footnote[1]);
        }
    }

    /**
     * A whitespace-only line outside code: it continues the open items and footnotes up to the
     * first blockquote or empty item, without matching them one by one.
     */
    protected function blankLine(): void
    {
        $count = count($this->stack);
        if ($this->blankStop[0] !== $this->version || $this->blankStop[1] !== $count) {
            $stop = 0;
            while ($stop < $count && ($this->stack[$stop] & 3) !== self::QUOTE && ($this->stack[$stop] & self::EMPTY) === 0) {
                $stop++;
            }
            $this->blankStop = [$this->version, $count, $stop];
        }
        if ($this->blankStop[2] < $count) {
            array_splice($this->stack, $this->blankStop[2]);
        }
        $this->leaf = '';
        $this->inQuote = false;
        $this->djotParagraph = false;

        $this->result(self::TEXT, '');
    }

    /**
     * Lines up to and including the closing delimiter of a frontmatter block, as
     * FrontmatterExtension reads it; 0 without one.
     *
     * @param array<int, string> $lines
     */
    protected function frontmatterEnd(array $lines): int
    {
        if (preg_match('/^---(\w*)\s*$/', $lines[0] ?? '') !== 1) {
            return 0;
        }
        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            if (preg_match('/^---\s*$/', $lines[$i]) === 1) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * Open a container at the current depth, closing the unmatched ones first.
     *
     * @param int $matched
     * @param bool $opened
     * @param int $container
     */
    protected function open(int &$matched, bool &$opened, int $container): void
    {
        if (count($this->stack) > $matched) {
            $this->stack = array_slice($this->stack, 0, $matched);
        }
        $this->stack[] = $container;
        $this->version++;
        $matched++;
        $opened = true;
        $this->leaf = '';
    }

    /**
     * Record the scan of the current line.
     */
    protected function result(string $kind, string $line, bool $top = false, ?string $separator = null): void
    {
        $closer = $this->pendingCloser;
        $this->pendingCloser = null;
        $continued = $this->continued;
        $this->continued = false;

        // Only kind and line are kept for every line; the rest only where set, to keep memory low.
        $i = count($this->out['kind']);
        $this->out['kind'][] = $kind;
        $this->out['line'][] = $line;
        if ($top) {
            $this->out['top'][$i] = true;
        }
        if ($separator !== null) {
            $this->out['separator'][$i] = $separator;
        }
        if ($closer !== null) {
            $this->out['closer'][$i] = $closer;
        }
        if ($this->inQuote) {
            $this->out['quoted'][$i] = true;
        }
        if ($continued) {
            $this->out['continued'][$i] = true;
        }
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
