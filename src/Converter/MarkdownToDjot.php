<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\DjotConverter;
use Djot\Node\Block\RawBlock;
use Djot\Node\Block\Table;
use Djot\Node\Inline\RawInline;
use Djot\Node\Node;
use LogicException;
use RuntimeException;

/**
 * Converts Markdown syntax to Djot syntax
 *
 * This performs a source-to-source transformation, not parsing.
 * It handles common Markdown patterns and converts them to their Djot equivalents.
 *
 * Key differences from Markdown that this converter handles:
 * - Blank lines are required around block elements (headings, code fences, lists)
 * - Nested lists require a blank line before the nested portion
 * - Emphasis uses _ (not *), strong uses * (not **)
 */
class MarkdownToDjot
{
    /**
     * @var string
     */
    protected const THEMATIC_BREAK = '/^ {0,3}([-*_])(?:[ \t]*\1){2,}\s*$/';

    /**
     * @var string
     */
    protected const HTML_BLOCK = '/^ {0,3}<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup'
        . '|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html'
        . '|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|summary|table'
        . '|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:\s|\/?>|$)/i';

    /**
     * @var array<string, true>
     */
    protected array $referenceLabels = [];

    /**
     * Raw HTML spans minted by the importer itself (trusted mode only).
     *
     * @var array<string, string>
     */
    protected array $rawHtml = [];

    protected string $rawHtmlKey = '';

    public function __construct(protected bool $trustedRawHtml = false)
    {
    }

    /**
     * Convert Markdown text to Djot text
     */
    public function convert(string $markdown): string
    {
        $this->collectReferenceLabels($markdown);
        $this->rawHtml = [];
        do {
            $this->rawHtmlKey = "\x00RAWHTML" . bin2hex(random_bytes(6)) . 'x';
        } while (str_contains($markdown, $this->rawHtmlKey));
        $lines = explode("\n", $markdown);
        $result = [];
        $inCodeBlock = false;
        $codeFence = '';
        $prevLineType = 'blank';
        $prevIndent = 0;
        $prevHeadingLevel = 0;
        $inParagraph = false;
        $inList = false;
        $inHtmlBlock = false;
        $literalEnd = null;
        // Task box gaps are only touched where no line can be code: no fence, code span or HTML
        // anywhere in the document, and only top-level items (see taskBoxGap()).
        $mayNormalize = preg_match('/`|~~~|<[A-Za-z\/!?]/', $markdown) !== 1;

        $lineCount = count($lines);
        $frontmatterEnd = $this->frontmatterEnd($lines);
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            // Text that may be literal (code, raw HTML, metadata) never becomes a setext heading.
            $isLiteral = $i <= $frontmatterEnd || $literalEnd !== null;
            if ($literalEnd !== null) {
                $literalEnd = preg_match($literalEnd, $line) === 1 ? null : $literalEnd;
            } elseif (!$isLiteral && !$inHtmlBlock) {
                $literalEnd = $this->literalBlockEnd($line, $inList);
                $isLiteral = $literalEnd !== null;
                if ($literalEnd !== null && str_contains($line, '<') && preg_match($literalEnd, $line) === 1) {
                    $literalEnd = null;
                }
            }

            // Track code blocks to avoid converting inside them
            if (!$inCodeBlock && preg_match('/^(`{3,}|~{3,})/', $line, $matches)) {
                // Ensure blank line before code fence
                if ($prevLineType !== 'blank' && $result !== []) {
                    $result[] = '';
                }
                $inCodeBlock = true;
                $codeFence = $matches[1][0]; // First char of fence
                // A foreign code-fence info string is a LANGUAGE, never a raw
                // block directive. Neutralize a leading `=` so untrusted
                // Markdown cannot mint a Djot ` ```=html ` raw-HTML block (which
                // the default renderer emits as live HTML); `=html` -> an inert,
                // escaped ` ``` html ` code block.
                $rest = (string)substr($line, strlen($matches[1]));
                if (str_starts_with(ltrim($rest), '=')) {
                    $lang = ltrim(ltrim(ltrim($rest), '='));
                    $result[] = $matches[1] . ($lang !== '' ? ' ' . $lang : '');
                } else {
                    $result[] = $line;
                }
                $prevLineType = 'code_fence';
                $inParagraph = false;

                continue;
            }

            if ($inCodeBlock) {
                // Check for closing fence
                if (preg_match('/^(' . $codeFence . '{3,})\s*$/', $line)) {
                    $inCodeBlock = false;
                    $codeFence = '';
                    $result[] = $line;
                    // Ensure blank line after code fence if next line is non-blank
                    if ($i + 1 < $lineCount && trim($lines[$i + 1]) !== '') {
                        $result[] = '';
                    }
                    $prevLineType = 'code_fence';
                } else {
                    $result[] = $line;
                    $prevLineType = 'code';
                }

                continue;
            }

            // Detect line type and indentation
            $isBlank = $trimmed === '';
            $isHeading = (bool)preg_match('/^#{1,6}\s/', $trimmed);
            $currentIndent = strlen($line) - strlen(ltrim($line));
            $isList = (bool)preg_match('/^[-*+]\s|^\d+\.\s/', $trimmed);
            $isBlockquote = str_starts_with($trimmed, '>');
            $isNestedContent = $currentIndent > $prevIndent && $prevLineType === 'list';

            if ($isBlank) {
                $result[] = $line;
                $prevLineType = 'blank';
                $prevIndent = 0;
                $inParagraph = false;
                $inHtmlBlock = false;

                continue;
            }

            if (preg_match('/^(?:[-+*]|\d{1,9}[.)])(?:\s|$)/', $trimmed) === 1) {
                $inList = true;
            } elseif ($currentIndent === 0 && !$inParagraph) {
                $inList = false;
            }

            // Djot has no setext headings, so write them with `#` markers.
            $underline = !$isLiteral && !$inParagraph && !$inList
                ? $this->findSetextUnderline($lines, $i)
                : null;
            if ($underline !== null) {
                if ($result !== [] && trim($result[count($result) - 1]) !== '') {
                    $result[] = '';
                }
                $marker = str_contains($lines[$underline], '=') ? '# ' : '## ';
                for (; $i < $underline; $i++) {
                    $text = $i + 1 === $underline ? trim($lines[$i]) : ltrim($lines[$i]);
                    $result[] = $marker . $this->convertInlineFormatting($text);
                }
                if ($i + 1 < $lineCount && trim($lines[$i + 1]) !== '') {
                    $result[] = '';
                }
                $prevLineType = 'heading';
                $prevIndent = 0;

                continue;
            }
            $inHtmlBlock = $inHtmlBlock
                || preg_match(self::HTML_BLOCK, $line) === 1
                || (!$isLiteral && !$inParagraph && $this->startsHtmlBlock($line));
            $inParagraph = $inHtmlBlock || (
                !$isLiteral
                && !$isHeading
                && preg_match(self::THEMATIC_BREAK, $line) !== 1
                && ($inParagraph || $inList || preg_match('/^(?: {4}| {0,3}\t)/', $line) !== 1)
            );

            // Add blank line before heading if previous wasn't blank/heading. Djot reads a heading line
            // right after one of the same level as its continuation, so those are split as well.
            $headingLevel = $isHeading ? strspn($trimmed, '#') : 0;
            $splitHeadings = $headingLevel === $prevHeadingLevel
                && !$isLiteral && !$inHtmlBlock && !$inList && preg_match('/^ {0,3}#/', $line) === 1;
            if ($isHeading && $prevLineType !== 'blank' && ($prevLineType !== 'heading' || $splitHeadings)) {
                $result[] = '';
            }

            // Add blank line before blockquote if previous was non-blank content
            if ($isBlockquote && $prevLineType !== 'blank' && $prevLineType !== 'blockquote') {
                $result[] = '';
            }

            // Add blank line before top-level list if previous was non-blank, non-list content
            if ($isList && $currentIndent === 0 && $prevLineType !== 'blank' && $prevLineType !== 'list') {
                $result[] = '';
            }

            // Add blank line before nested list content to enable nesting in Djot
            if ($isList && $isNestedContent) {
                $result[] = '';
            }

            // GFM takes up to four spaces before a task box; Djot only one.
            if ($mayNormalize) {
                // A lone CR ends a line for the Djot parser too, so each piece starts its own line.
                $line = preg_replace_callback(
                    '/(?:\A|(?<=\r))[ \t]*[-*+][ \t]+\[[^\r]*/',
                    fn (array $match): string => $this->taskBoxGap($match[0]),
                    $line,
                ) ?? $line;
            }

            // Convert inline formatting
            $line = $this->convertInlineFormatting($line);
            $result[] = $line;

            // After heading, add blank line if next line is non-blank and not a heading
            if ($isHeading && $i + 1 < $lineCount) {
                $nextTrimmed = trim($lines[$i + 1]);
                if ($nextTrimmed !== '' && !preg_match('/^#{1,6}\s/', $nextTrimmed)) {
                    $result[] = '';
                }
            }

            // Update prev line type
            if ($isHeading) {
                $prevLineType = 'heading';
                $prevHeadingLevel = $headingLevel;
            } elseif ($isList) {
                $prevLineType = 'list';
            } elseif ($isBlockquote) {
                $prevLineType = 'blockquote';
            } else {
                $prevLineType = 'text';
            }

            // Track indentation for nested list detection
            if ($isList) {
                $prevIndent = $currentIndent;
            }
        }

        $output = implode("\n", $result);

        // Clean up excessive blank lines (more than 2 consecutive)
        $output = preg_replace('/\n{3,}/', "\n\n", $output) ?? $output;

        return strtr($this->neutralizeRawSyntax($output), $this->rawHtml);
    }

    /**
     * Turn every Djot raw block or raw inline in the converted text into inert
     * code, except the importer's own trusted spans (still placeholders here).
     *
     * Markdown has no raw-format syntax, so any `=format` fence or `{=format}`
     * the Djot parser would honor came from Markdown text and must stay text.
     * Which candidates are live is decided by the real parser, not by
     * re-scanning Markdown containers: each candidate's format is swapped for a
     * unique tag, and the tags that come back as raw nodes are the live ones.
     */
    protected function neutralizeRawSyntax(string $djot): string
    {
        // Superset of the parser's raw block opener and raw inline suffix.
        // A newline (and container prefix) may sit between format and brace, and
        // the parser trims whitespace before that newline in headings.
        $pattern = '/(?|(`{3,}[ \t]*=)(\w+)(?=[ \t]*(?:[\r\n]|$))|(`\{=)([a-zA-Z0-9-]+)(?=\}|[\s\x00]*[\r\n]))/';
        if (preg_match_all($pattern, $djot, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return $djot;
        }

        $nonce = 'mdsec' . bin2hex(random_bytes(6)) . 'x';
        $tagged = '';
        $offset = 0;
        foreach ($matches as $index => $match) {
            $tagged .= substr($djot, $offset, $match[2][1] - $offset) . $nonce . $index;
            $offset = $match[2][1] + strlen($match[2][0]);
        }
        $tagged .= substr($djot, $offset);

        // Consumers may parse with any mix of the options that change block
        // structure, and a candidate live in any of them is neutralized.
        $live = [];
        for ($mode = 0; $mode < 8; $mode++) {
            if ($mode === 5 || $mode === 7) {
                // nestedBlocksInLists already overrides nestedListsWithoutBlankLine.
                continue;
            }
            $parser = new DjotConverter(
                nestedBlocksInLists: ($mode & 1) !== 0,
                blocksInterruptParagraphs: ($mode & 2) !== 0,
                nestedListsWithoutBlankLine: ($mode & 4) !== 0,
            );
            $this->collectRawFormats($parser->parse($tagged), $nonce, count($matches), $live);
            if (count($live) === count($matches)) {
                break;
            }
        }

        $result = '';
        $offset = 0;
        foreach ($matches as $index => $match) {
            [$prefix, $format] = [$match[1][0], $match[2][0]];
            $result .= substr($djot, $offset, $match[1][1] - $offset);
            if (!isset($live[$nonce . $index])) {
                $result .= $prefix . $format;
            } elseif ($prefix !== '`{=') {
                // ```=html -> ``` html: an escaped code block keeping the language.
                $result .= rtrim($prefix, " \t=") . ' ' . $format;
            } else {
                // `x`{=html} -> `x`\{=html}: Markdown's code span plus literal
                // text; hyphens escaped so `--` or `-}` stay literal too, and
                // an adjacent closing brace so paragraph brace depth balances.
                $result .= '`\\{=' . str_replace('-', '\\-', $format);
                $end = $match[2][1] + strlen($format);
                if (preg_match('/\G((?:[ \t\v\f\x00]*\r?\n[ \t>#]*)?)\}/', $djot, $closer, 0, $end) === 1) {
                    $result .= $closer[1] . '\\}';
                    $offset = $end + strlen($closer[0]);

                    continue;
                }
            }
            $offset = $match[2][1] + strlen($format);
        }

        return $result . substr($djot, $offset);
    }

    /**
     * Collect the tagged formats of raw nodes; an untagged one means the
     * candidate scan missed a raw spelling, so refuse rather than emit it.
     *
     * @param \Djot\Node\Node $node
     * @param string $nonce
     * @param int $tags
     * @param array<string, true> $formats
     *
     * @throws \LogicException
     */
    protected function collectRawFormats(Node $node, string $nonce, int $tags, array &$formats): void
    {
        if ($node instanceof RawBlock || $node instanceof RawInline) {
            // The parser keeps a newline that sits before the closing brace.
            $format = rtrim($node->getFormat(), "\n");
            $index = substr($format, strlen($nonce));
            if (!str_starts_with($format, $nonce) || !ctype_digit($index) || (int)$index >= $tags) {
                throw new LogicException('Markdown import produced an unexpected raw node.');
            }
            $formats[$format] = true;
        }
        $children = $node->getChildren();
        // A table caption lives outside the child list.
        if ($node instanceof Table && $node->getCaption() !== null) {
            $children[] = $node->getCaption();
        }
        foreach ($children as $child) {
            $this->collectRawFormats($child, $nonce, $tags, $formats);
        }
    }

    /**
     * Index of the underline when a top-level setext heading starts at $start, else null.
     *
     * Anything that may not be a plain top-level paragraph returns null, which leaves it unchanged.
     *
     * @param array<int, string> $lines
     * @param int $start
     */
    protected function findSetextUnderline(array $lines, int $start): ?int
    {
        if (preg_match('/^ {0,3}(?:[^\s]|$)/', $lines[$start]) !== 1) {
            return null;
        }
        // List items, reference and footnote definitions, Djot attributes, captions and definition terms
        if (
            preg_match('/^ {0,3}(?:(?:[-+*]|\d{1,9}[.)])(?:\s|$)|\[[^\]]+\]:|\{[^}]*\}\s*$|[:^]\s)/', $lines[$start]) === 1
            || $this->startsHtmlBlock($lines[$start])
        ) {
            return null;
        }

        $lineCount = count($lines);
        for ($i = $start; $i < $lineCount; $i++) {
            $line = $lines[$i];
            // Not trim(), which copies the line
            if (strspn($line, " \t\n\r\0\x0B") === strlen($line)) {
                return null;
            }
            if ($i > $start && preg_match('/^ {0,3}(?:=+|-+)\s*$/', $line) === 1) {
                return $i;
            }
            // Blocks that interrupt a paragraph, tables, and Djot divs
            if (
                preg_match('/^ {0,3}(?:#{1,6}(?:\s|$)|>|\||:{3}|[-+*]\s+\S|1[.)]\s+\S)/', $line) === 1
                || preg_match(self::THEMATIC_BREAK, $line) === 1
                || preg_match(self::HTML_BLOCK, $line) === 1
                || $this->literalBlockEnd($line) !== null
                || (str_contains($line, '|') && preg_match('/^[\s|:-]+$/', $line) === 1)
            ) {
                return null;
            }
        }

        return null;
    }

    /**
     * Pattern of the line that ends the code fence or raw HTML block opened by this line, else null.
     */
    protected function literalBlockEnd(string $line, bool $inList = true): ?string
    {
        // A fence may sit behind list and block quote markers
        if (
            preg_match('/^((?:[\s>*+-]|\d{1,9}[.)])*)(`{3,}(?=[^`]*$)|~{3,})/', $line, $match) === 1
            && ($inList || preg_match('/^(?: {4}| {0,3}\t)\s*$/', $match[1]) !== 1)
        ) {
            $prefix = preg_match('/^ {0,3}$/', $match[1]) === 1 ? ' {0,3}' : '[\s>]*';

            // PCRE allows at most 65535 per quantifier
            $char = $match[2][0];
            $length = strlen($match[2]);
            $run = str_repeat($char . '{60000}', intdiv($length, 60000)) . $char . '{' . $length % 60000 . ',}';

            return '/^' . $prefix . $run . '\s*$/';
        }

        return match (1) {
            preg_match('/^ {0,3}<(?:pre|script|style|textarea)(?:[\s>]|$)/i', $line) => '/<\/(?:pre|script|style|textarea)>/i',
            preg_match('/^ {0,3}<!--/', $line) => '/-->/',
            preg_match('/^ {0,3}<\?/', $line) => '/\?>/',
            preg_match('/^ {0,3}<!\[CDATA\[/', $line) => '/\]\]>/',
            preg_match('/^ {0,3}<![A-Za-z]/', $line) => '/>/',
            default => null,
        };
    }

    /**
     * Whether an HTML block that ends at the next blank line can start here.
     */
    protected function startsHtmlBlock(string $line): bool
    {
        return preg_match(self::HTML_BLOCK, $line) === 1
            || preg_match('/^ {0,3}<(?:[A-Za-z][A-Za-z0-9-]*(?:\s(?:[^<>"\']|"[^"]*"|\'[^\']*\')*+)?\/?|\/[A-Za-z][A-Za-z0-9-]*\s*)>\s*$/', $line) === 1;
    }

    /**
     * Index of the line that closes a leading metadata block such as `---yaml`, or -1.
     *
     * @param array<int, string> $lines
     */
    protected function frontmatterEnd(array $lines): int
    {
        $lineCount = count($lines);
        $start = 0;
        // Blank lines and block attributes may come first
        while ($start < $lineCount && preg_match('/^\s*(?:\{\s*[.#%\w][^{}]*\}\s*)?$/', $lines[$start]) === 1) {
            $start++;
        }
        if (preg_match('/^---\w*\s*$/', $lines[$start] ?? '') !== 1) {
            return -1;
        }
        for ($i = $start + 1; $i < $lineCount; $i++) {
            if (preg_match('/^---\s*$/', $lines[$i]) === 1) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * GFM takes up to four columns before a task box, Djot one. Only for a top-level bullet item:
     * its marker sits in the first four columns, so the line is never indented code, and the box
     * follows after one to four columns.
     */
    protected function taskBoxGap(string $line): string
    {
        $indent = strspn($line, " \t");
        $col = $this->column(substr($line, 0, $indent), 0);
        if ($col > 3 || preg_match('/\G[-*+]([ \t]+)\[[ \txX]\](?:[ \t]|$)/', $line, $match, 0, $indent) !== 1) {
            return $line;
        }
        $gap = $this->column($match[1], $col + 1) - $col - 1;
        // Djot wants exactly one space; a tab of one column is no space to the parser.
        if ($gap > 4 || $match[1] === ' ') {
            return $line;
        }

        return substr($line, 0, $indent + 1) . ' ' . substr($line, $indent + 1 + strlen($match[1]));
    }

    /**
     * The column after $whitespace that starts at $col (tabs stop every four columns).
     */
    protected function column(string $whitespace, int $col): int
    {
        $pos = 0;
        while (($tab = strpos($whitespace, "\t", $pos)) !== false) {
            $col += $tab - $pos;
            $col += 4 - $col % 4;
            $pos = $tab + 1;
        }

        return $col + strlen($whitespace) - $pos;
    }

    /**
     * Convert inline Markdown formatting to Djot
     */
    protected function convertInlineFormatting(string $line): string
    {
        // Protect inline code spans from conversion
        $protected = [];
        $line = preg_replace_callback('/`[^`]+`/', function ($match) use (&$protected) {
            $placeholder = "\x00PROTECTED" . count($protected) . "\x00";
            $protected[$placeholder] = $match[0];

            return $placeholder;
        }, $line) ?? $line;

        // Djot has no pointy destination form. Remove the CommonMark wrapper
        // before its closing tag-shaped text can be mistaken for raw HTML.
        $line = preg_replace_callback(
            '/\]\(<([^>\n]+)>([ \t]+(?:"(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\'|\([^)]*\)))?\)/',
            fn (array $match): string => ']('
                . str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $match[1])
                . ')'
                . (isset($match[2]) ? '{title=' . $this->quoteMarkdownTitle($match[2]) . '}' : ''),
            $line,
        ) ?? $line;

        if ($this->trustedRawHtml) {
            $line = preg_replace_callback(
                '/<!--[\s\S]*?-->|<\/?[A-Za-z][A-Za-z0-9-]*(?:\s[^>]*|\s*\/?)>/',
                function (array $match) use (&$protected): string {
                    if (preg_match('/^<\/?(?:mark|ins|del|s|sup|sub|em|strong|b|i|code|kbd|samp|var)>$/i', $match[0]) === 1) {
                        return $match[0];
                    }
                    $placeholder = "\x00PROTECTED" . count($protected) . "\x00";
                    $protected[$placeholder] = $this->rawHtmlInline($match[0]);

                    return $placeholder;
                },
                $line,
            ) ?? $line;
        }

        // Markdown character references represent characters, not authored
        // ampersand text. Decode them before emitting Djot source.
        $line = preg_replace_callback(
            '/&(?:#[0-9]+|#x[0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]+);/',
            fn (array $match): string => $this->escapeDecodedEntity(
                html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ),
            $line,
        ) ?? $line;

        // A defined Markdown shortcut reference must stay a reference. Bare
        // `[label]` is a Djot span, so give the link its collapsed suffix.
        $line = preg_replace_callback(
            '/(?<![!\]])\[([^\]\n]+)\](?![\[(:])/',
            function (array $match): string {
                return isset($this->referenceLabels[$this->normalizeReferenceLabel($match[1])])
                    ? $match[0] . '[]'
                    : $match[0];
            },
            $line,
        ) ?? $line;
        $line = preg_replace_callback(
            '/!\[([^\]\n]+)\](?![\[(:])/',
            function (array $match): string {
                return isset($this->referenceLabels[$this->normalizeReferenceLabel($match[1])])
                    ? $match[0] . '[]'
                    : $match[0];
            },
            $line,
        ) ?? $line;

        // Protect existing Djot syntax from double-conversion
        // Protect {-text-}, {=text=}, {^text^}, {~text~}
        $line = preg_replace_callback('/\{[-=^~][^}]+[-=^~]\}/', function ($match) use (&$protected) {
            $placeholder = "\x00PROTECTED" . count($protected) . "\x00";
            $protected[$placeholder] = $match[0];

            return $placeholder;
        }, $line) ?? $line;

        // Use placeholder to prevent re-matching
        $strongPlaceholders = [];

        // Convert ___bold italic___ to *_bold italic_* (Djot)
        $line = preg_replace_callback('/___(.+?)___/', function ($match) use (&$strongPlaceholders) {
            $placeholder = "\x00STRONG" . count($strongPlaceholders) . "\x00";
            $strongPlaceholders[$placeholder] = '*_' . $match[1] . '_*';

            return $placeholder;
        }, $line) ?? $line;

        // Convert ***bold italic*** to *_bold italic_* (Djot)
        // Match 3+ asterisks to avoid partial matches
        $line = preg_replace_callback('/(\*{3,})(.+?)(\*{3,})/', function ($match) use (&$strongPlaceholders) {
            $placeholder = "\x00STRONG" . count($strongPlaceholders) . "\x00";
            $strongPlaceholders[$placeholder] = '*_' . $match[2] . '_*';

            return $placeholder;
        }, $line) ?? $line;

        // Convert **bold with nested content** to *bold* (Djot strong)
        $line = preg_replace_callback('/\*\*(.+?)\*\*/', function ($match) use (&$strongPlaceholders) {
            $placeholder = "\x00STRONG" . count($strongPlaceholders) . "\x00";
            // Recursively convert any *italic* inside to _italic_
            $inner = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '_$1_', $match[1]) ?? $match[1];
            $strongPlaceholders[$placeholder] = '*' . $inner . '*';

            return $placeholder;
        }, $line) ?? $line;

        // Convert __bold__ to *bold* (Djot strong)
        $line = preg_replace_callback('/__(.+?)__/', function ($match) use (&$strongPlaceholders) {
            $placeholder = "\x00STRONG" . count($strongPlaceholders) . "\x00";
            $strongPlaceholders[$placeholder] = '*' . $match[1] . '*';

            return $placeholder;
        }, $line) ?? $line;

        // Convert *italic* to _italic_ (Djot emphasis)
        // Only match single asterisks not preceded/followed by asterisks
        // Skip if it looks like already-Djot *strong* (single word without spaces surrounded by single *)
        $line = preg_replace_callback('/(?<!\*)\*([^*]+)\*(?!\*)/', function ($match) {
            // If this looks like Djot strong (content has no internal formatting markers), leave it
            // This is a heuristic - can't be perfect without full parsing
            return '_' . $match[1] . '_';
        }, $line) ?? $line;

        // Convert ~~strikethrough~~ to {-strikethrough-} (Djot delete)
        $line = preg_replace('/~~([^~]+)~~/', '{-$1-}', $line) ?? $line;

        // Convert ==highlight== to {=highlight=} (Djot highlight, GFM extension)
        $line = preg_replace('/==([^=]+)==/', '{=$1=}', $line) ?? $line;

        // Convert ^superscript^ to ^superscript^ (already valid Djot, just ensure not double-wrapped)
        // No conversion needed - bare form is valid Djot

        // Convert ~subscript~ - already valid Djot bare form
        // No conversion needed - bare form is valid Djot

        // Convert HTML tags to Djot equivalents (for round-trip support)
        // These run AFTER Markdown extension conversions to avoid double-processing

        // <mark>text</mark> → {=text=}
        $line = preg_replace('/<mark>([^<]+)<\/mark>/i', '{=$1=}', $line) ?? $line;

        // <ins>text</ins> → {+text+}
        $line = preg_replace('/<ins>([^<]+)<\/ins>/i', '{+$1+}', $line) ?? $line;

        // <del>text</del> → {-text-} (alternative to ~~)
        $line = preg_replace('/<del>([^<]+)<\/del>/i', '{-$1-}', $line) ?? $line;

        // <s>text</s> → {-text-} (HTML5 strikethrough)
        $line = preg_replace('/<s>([^<]+)<\/s>/i', '{-$1-}', $line) ?? $line;

        // <sup>text</sup> → ^text^
        $line = preg_replace('/<sup>([^<]+)<\/sup>/i', '^$1^', $line) ?? $line;

        // <sub>text</sub> → ~text~
        $line = preg_replace('/<sub>([^<]+)<\/sub>/i', '~$1~', $line) ?? $line;

        // <em>text</em> → _text_
        $line = preg_replace('/<em>([^<]+)<\/em>/i', '_$1_', $line) ?? $line;

        // <strong>text</strong> → *text*
        $line = preg_replace('/<strong>([^<]+)<\/strong>/i', '*$1*', $line) ?? $line;

        // <b>text</b> → *text*
        $line = preg_replace('/<b>([^<]+)<\/b>/i', '*$1*', $line) ?? $line;

        // <i>text</i> → _text_
        $line = preg_replace('/<i>([^<]+)<\/i>/i', '_$1_', $line) ?? $line;

        // <code>text</code> → `text`
        $line = preg_replace('/<code>([^<]+)<\/code>/i', '`$1`', $line) ?? $line;

        // Semantic spans rendered via attribute syntax (matches HtmlToDjot).
        // <kbd>text</kbd> → [text]{kbd}
        $line = preg_replace('/<kbd>([^<]+)<\/kbd>/i', '[$1]{kbd}', $line) ?? $line;

        // <samp>text</samp> → [text]{samp}
        $line = preg_replace('/<samp>([^<]+)<\/samp>/i', '[$1]{samp}', $line) ?? $line;

        // <var>text</var> → [text]{var}
        $line = preg_replace('/<var>([^<]+)<\/var>/i', '[$1]{var}', $line) ?? $line;

        // <abbr title="...">text</abbr> → [text]{abbr="..."}
        // The quote char is captured and back-referenced so a title may contain
        // the other quote (e.g. title="Bob's API").
        $line = preg_replace_callback(
            '/<abbr\s+title=(["\'])(.*?)\1\s*>([^<]+)<\/abbr>/i',
            static fn (array $matches): string => '[' . $matches[3] . ']{abbr="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $matches[2]) . '"}',
            $line,
        ) ?? $line;

        // <abbr>text</abbr> → [text]{abbr}
        $line = preg_replace('/<abbr>([^<]+)<\/abbr>/i', '[$1]{abbr}', $line) ?? $line;

        // <dfn title="...">text</dfn> → [text]{dfn="..."}
        $line = preg_replace_callback(
            '/<dfn\s+title=(["\'])(.*?)\1\s*>([^<]+)<\/dfn>/i',
            static fn (array $matches): string => '[' . $matches[3] . ']{dfn="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $matches[2]) . '"}',
            $line,
        ) ?? $line;

        // <dfn>text</dfn> → [text]{dfn}
        $line = preg_replace('/<dfn>([^<]+)<\/dfn>/i', '[$1]{dfn}', $line) ?? $line;

        // Convert $$math$$ to $$`math` (Djot display math) - must come before inline
        $line = preg_replace('/\$\$([^$]+)\$\$/', '$$`$1`', $line) ?? $line;

        // Convert $math$ to $`math` (Djot inline math)
        // Only match $...$ that looks like math (not currency)
        $line = preg_replace_callback('/\$([^$\s][^$]*[^$\s]|\S)\$/', function ($match) {
            // Skip if it looks like currency ($5, $100)
            if (preg_match('/^\d/', $match[1])) {
                return $match[0];
            }

            return '$`' . $match[1] . '`';
        }, $line) ?? $line;

        // One pass each: a str_replace per placeholder rescans the line every time.
        $line = strtr($line, $strongPlaceholders);

        return strtr($line, $protected);
    }

    protected function rawHtmlInline(string $html): string
    {
        preg_match_all('/`+/', $html, $runs);
        $width = 1;
        foreach ($runs[0] as $run) {
            $width = max($width, strlen($run) + 1);
        }
        $fence = str_repeat('`', $width);
        // Restored after neutralizeRawSyntax(), which must not see trusted spans.
        $placeholder = $this->rawHtmlKey . count($this->rawHtml) . "\x00";
        $this->rawHtml[$placeholder] = $fence . $html . $fence . '{=html}';

        return $placeholder;
    }

    protected function quoteMarkdownTitle(string $title): string
    {
        $title = trim($title);
        $title = substr($title, 1, -1);
        $title = preg_replace('/\\\\(.)/s', '$1', $title) ?? $title;

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $title) . '"';
    }

    protected function normalizeReferenceLabel(string $label): string
    {
        return strtolower(trim((string)preg_replace('/\s+/', ' ', $label)));
    }

    protected function collectReferenceLabels(string $markdown): void
    {
        $this->referenceLabels = [];
        $fence = null;
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^[ ]{0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $marker = $match[1][0];
                if ($fence === null) {
                    $fence = $marker;
                } elseif ($fence === $marker) {
                    $fence = null;
                }

                continue;
            }
            // `[^label]:` defines a footnote, and its references take no `[]`.
            if ($fence === null && preg_match('/^[ ]{0,3}\[(?!\^[^\s\]]+\]:)([^\]]+)\]:/', $line, $match) === 1) {
                $this->referenceLabels[$this->normalizeReferenceLabel($match[1])] = true;
            }
        }
    }

    protected function escapeDecodedEntity(string $text): string
    {
        return preg_replace('/([\\\\`*_\[\]{}~^<$="])/u', '\\\\$1', $text) ?? $text;
    }

    /**
     * Convert a Markdown file to Djot
     *
     * @throws \RuntimeException If file cannot be read
     */
    public function convertFile(string $inputPath): string
    {
        if (!is_file($inputPath)) {
            throw new RuntimeException("File not found: {$inputPath}");
        }

        $content = file_get_contents($inputPath);
        if ($content === false) {
            throw new RuntimeException("Failed to read file: {$inputPath}");
        }

        return $this->convert($content);
    }

    /**
     * Convert a Markdown file and save as Djot
     *
     * @throws \RuntimeException If file cannot be read or written
     */
    public function convertFileAndSave(string $inputPath, ?string $outputPath = null): void
    {
        $djot = $this->convertFile($inputPath);

        if ($outputPath === null) {
            // Replace .md extension with .djot
            $outputPath = preg_replace('/\.md$/i', '.djot', $inputPath) ?? $inputPath;
            if ($outputPath === $inputPath) {
                $outputPath .= '.djot';
            }
        }

        $result = file_put_contents($outputPath, $djot);
        if ($result === false) {
            throw new RuntimeException("Failed to write file: {$outputPath}");
        }
    }
}
