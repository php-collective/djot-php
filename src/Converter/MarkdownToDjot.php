<?php

declare(strict_types=1);

namespace Djot\Converter;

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
     * @var array<string, true>
     */
    protected array $referenceLabels = [];

    public function __construct(protected bool $trustedRawHtml = false)
    {
    }

    /**
     * Convert Markdown text to Djot text
     */
    public function convert(string $markdown): string
    {
        $this->collectReferenceLabels($markdown);
        $lines = explode("\n", $markdown);
        $result = [];
        /** @var array{char: string, length: int, containers: list<array{string, int}>, top: bool}|null $openFence */
        $openFence = null;
        $prevLineType = 'blank';
        $prevIndent = 0;
        $inList = false;

        $lineCount = count($lines);
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            // Lines inside a fence pass through untouched until its closer or the end of its container.
            if ($openFence !== null) {
                $inner = $this->stripFenceContainers($line, $openFence['containers']);
                if ($inner !== null) {
                    $result[] = $line;
                    $closed = preg_match('/^[ ]{0,3}' . $openFence['char'] . '{' . $openFence['length'] . ',}\s*$/', $inner) === 1;
                    if (!$openFence['top']) {
                        $prevLineType = $trimmed === '' ? 'blank' : $this->lineType($trimmed);
                    } elseif ($closed) {
                        // Ensure blank line after code fence if next line is non-blank
                        if ($i + 1 < $lineCount && trim($lines[$i + 1]) !== '') {
                            $result[] = '';
                        }
                        $prevLineType = 'code_fence';
                    } else {
                        $prevLineType = 'code';
                    }
                    if ($closed) {
                        $openFence = null;
                    }

                    continue;
                }
                $openFence = null;
            }

            $fence = $this->matchFenceOpener($line);
            if ($fence !== null && $fence['containers'] === []) {
                // Ensure blank line before code fence
                if ($prevLineType !== 'blank' && $result !== []) {
                    $result[] = '';
                }
                $result[] = $this->neutralizeRawFence($fence['prefix'] . $fence['fence'], $fence['rest']);
                $openFence = ['char' => $fence['fence'][0], 'length' => strlen($fence['fence']), 'containers' => [], 'top' => true];
                $prevLineType = 'code_fence';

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

                continue;
            }

            // Add blank line before heading if previous wasn't blank/heading
            if ($isHeading && $prevLineType !== 'blank' && $prevLineType !== 'heading') {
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

            if ($fence !== null) {
                // A fence behind `>` markers, list markers or indentation opens code too. Djot fences
                // cannot interrupt a paragraph; a list-marker line starts a new item anyway.
                if (!$fence['list'] && $result !== [] && preg_match('/^[\s>]*$/', (string)end($result)) !== 1) {
                    $result[] = rtrim($fence['prefix']);
                }
                $result[] = $this->neutralizeRawFence($fence['prefix'] . $fence['fence'], $fence['rest']);
                $containers = $fence['containers'];
                // Outside a list item, an indent of up to three spaces belongs to the fence, not to a container.
                if (count($containers) === 1 && $containers[0][0] === 'indent' && (!$inList || $containers[0][1] < 2)) {
                    $containers = [];
                }
                $openFence = ['char' => $fence['fence'][0], 'length' => strlen($fence['fence']), 'containers' => $containers, 'top' => false];
            } else {
                $result[] = $this->convertInlineFormatting($this->normalizeTaskBoxSpacing($line));
            }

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
                $inList = true;
            } elseif ($currentIndent === 0) {
                $inList = false;
            }
        }

        $output = implode("\n", $result);

        // Clean up excessive blank lines (more than 2 consecutive)
        $output = preg_replace('/\n{3,}/', "\n\n", $output) ?? $output;

        return $output;
    }

    /**
     * A foreign code-fence info string is a LANGUAGE, never a raw block directive.
     * Neutralize a leading `=` so untrusted Markdown cannot mint a Djot ` ```=html `
     * raw-HTML block (which the default renderer emits as live HTML); `=html` ->
     * an inert, escaped ` ``` html ` code block.
     */
    protected function neutralizeRawFence(string $opener, string $rest): string
    {
        if (!str_starts_with(ltrim($rest), '=')) {
            return $opener . $rest;
        }
        $lang = ltrim(ltrim(ltrim($rest), '='));

        return $opener . ($lang !== '' ? ' ' . $lang : '');
    }

    /**
     * Markdown allows up to four columns of spaces or tabs before a task box, Djot only one space.
     * Five or more columns make the item start with indented code, so those stay as they are.
     */
    protected function normalizeTaskBoxSpacing(string $line): string
    {
        $pattern = '/^((?:[ \t]*>[ ]?|[ \t]*(?:[-*+]|\d{1,9}[.)])[ \t]+)*[ \t]*[-*+])([ \t]+)(\[[ xX]\](?:[ \t].*|\r)?)$/';
        if (preg_match($pattern, $line, $match) !== 1 || $match[2] === ' ') {
            return $line;
        }
        $start = $this->advanceColumn(0, $match[1]);

        return $this->advanceColumn($start, $match[2]) - $start <= 4 ? $match[1] . ' ' . $match[3] : $line;
    }

    protected function advanceColumn(int $column, string $text): int
    {
        foreach (str_split($text) as $char) {
            $column = $char === "\t" ? $column + 4 - $column % 4 : $column + 1;
        }

        return $column;
    }

    /**
     * Match a fence opener, also behind `>` markers, list markers or indentation.
     * The containers record what each following line must carry to stay inside the fence.
     *
     * @param string $line
     *
     * @return array{prefix: string, fence: string, rest: string, containers: list<array{string, int}>, list: bool}|null
     */
    protected function matchFenceOpener(string $line): ?array
    {
        $pos = 0;
        $column = 0;
        $containers = [];
        $list = false;
        while (true) {
            if (preg_match('/\G[ ]{0,3}>[ ]?/', $line, $match, 0, $pos) === 1) {
                $containers[] = ['quote', 0];
            } elseif (preg_match('/\G[ \t]*(?:[-*+]|\d{1,9}[.)])[ \t]+/', $line, $match, 0, $pos) === 1) {
                $containers[] = ['item', $this->advanceColumn($column, $match[0]) - $column];
                $list = true;
            } else {
                break;
            }
            $pos += strlen($match[0]);
            $column = $this->advanceColumn($column, $match[0]);
        }
        $lead = substr($line, $pos, strspn($line, " \t", $pos));
        if ($lead !== '') {
            $containers[] = ['indent', $this->advanceColumn($column, $lead) - $column];
            $pos += strlen($lead);
        }
        if (preg_match('/\G(?:`{3,}(?!.*`)|~{3,})/', $line, $match, 0, $pos) !== 1) {
            return null;
        }

        return [
            'prefix' => substr($line, 0, $pos),
            'fence' => $match[0],
            'rest' => substr($line, $pos + strlen($match[0])),
            'containers' => $containers,
            'list' => $list,
        ];
    }

    /**
     * Strip the container prefixes of an open fence from a line; null when the line leaves them.
     *
     * @param string $line
     * @param list<array{string, int}> $containers
     */
    protected function stripFenceContainers(string $line, array $containers): ?string
    {
        $pos = 0;
        $column = 0;
        foreach ($containers as [$kind, $width]) {
            if ($kind === 'quote') {
                if (preg_match('/\G[ ]{0,3}>[ ]?/', $line, $match, 0, $pos) !== 1) {
                    return null;
                }
                $pos += strlen($match[0]);
                $column = $this->advanceColumn($column, $match[0]);

                continue;
            }
            $end = $column + $width;
            while ($column < $end && isset($line[$pos]) && ($line[$pos] === ' ' || $line[$pos] === "\t")) {
                $column = $this->advanceColumn($column, $line[$pos]);
                $pos++;
            }
            if ($column < $end) {
                return trim(substr($line, $pos)) === '' ? '' : null;
            }
        }

        return substr($line, $pos);
    }

    protected function lineType(string $trimmed): string
    {
        if (preg_match('/^#{1,6}\s/', $trimmed) === 1) {
            return 'heading';
        }
        if (preg_match('/^[-*+]\s|^\d+\.\s/', $trimmed) === 1) {
            return 'list';
        }

        return str_starts_with($trimmed, '>') ? 'blockquote' : 'text';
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

        return $fence . $html . $fence . '{=html}';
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
            if ($fence === null && preg_match('/^[ ]{0,3}\[([^\]]+)\]:/', $line, $match) === 1) {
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
