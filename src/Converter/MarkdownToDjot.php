<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\DjotConverter;
use Djot\Node\Block\RawBlock;
use Djot\Node\Block\Table;
use Djot\Node\Inline\RawInline;
use Djot\Node\Node;
use Djot\Parser\Utility\AttributeParser;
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
    protected const THEMATIC_BREAK = MarkdownBlocks::THEMATIC_BREAK;

    /**
     * @var string
     */
    protected const HTML_BLOCK = MarkdownBlocks::HTML_BLOCK;

    /**
     * A link destination in angle brackets, or without spaces
     *
     * @var string
     */
    protected const DESTINATION = '(?:<(?:\\\\.|[^<>\\\\])*+>|[^\s<]\S*)';

    /**
     * @var string
     */
    protected const TITLE = '"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\((?:\\\\.|[^()\\\\])*+\)';

    /**
     * A line that may be a link reference definition: a destination and at most a title after the label
     *
     * @var string
     */
    protected const DEFINITION_LINE = '/^ {0,3}\[(?!\^)[^\]]+\]:[ \t]*(?:<[^<>]*>|\S*+)'
        . '(?:[ \t]+(?:"(?:\\\\.|[^"\\\\])*+"?|\'(?:\\\\.|[^\'\\\\])*+\'?|\((?:\\\\.|[^()\\\\])*+\)?)?[ \t]*)?\r?$/';

    /**
     * Stands before the `]` that ends the text of a link or image with a destination, until markEmphasis()
     *
     * @var string
     */
    protected const LINK_END = "\x00LINK0\x00";

    /**
     * @var array<string, true>
     */
    protected array $referenceLabels = [];

    /**
     * Line of the first possible definition of each Markdown label, containers included.
     *
     * @var array<string, int>
     */
    protected array $firstDefinitions = [];

    /**
     * The Markdown label of each Djot label, or null when several share it.
     *
     * @var array<string, string|null>
     */
    protected array $djotLabels = [];

    /**
     * Djot label, destination and title attribute of each definition Markdown surely uses, by Markdown label.
     *
     * @var array<string, array{string, string, string}>
     */
    protected array $definedLabels = [];

    /**
     * Djot labels of the lines that may define a Markdown label.
     *
     * @var array<string, array<string, true>>
     */
    protected array $labelSpellings = [];

    /**
     * Markdown label of each `\x00REF<n>\x00`, which stands before a reference label, and the Djot
     * label an empty one looks up.
     *
     * @var list<array{string, string|null}>
     */
    protected array $references = [];

    /**
     * Whether the current line starts with a list number that cannot interrupt the paragraph before it.
     */
    protected bool $numberIsText = false;

    /**
     * Raw HTML spans minted by the importer itself (trusted mode only).
     *
     * @var array<string, string>
     */
    protected array $rawHtml = [];

    protected string $rawHtmlKey = '';

    /**
     * Lines of the block that is being converted that hold a backtick run, by run length.
     *
     * @var array<int, array<int, int>>
     */
    protected array $codeRuns = [];

    /**
     * For each line, the next blank or underline-like line, and the least space indentation before it
     *
     * @var array<int, array{int, int}>
     */
    protected array $setextStops = [];

    /**
     * Position of the current line in each list of $codeRuns.
     *
     * @var array<int, int>
     */
    protected array $codeRunCursors = [];

    /**
     * Run lengths that were left as they are because it is unclear what closes them.
     *
     * @var array<int, true>
     */
    protected array $unclearRuns = [];

    /**
     * Paragraph number of each line in the block; a code span never leaves its paragraph.
     *
     * @var array<int, int>
     */
    protected array $codeParagraphs = [];

    /**
     * Line index and run length that close the code span open at the start of the line.
     *
     * @var array{int, int}|null
     */
    protected ?array $openCodeSpan = null;

    protected int $inlineLine = 0;

    /**
     * Index of the last frontmatter line, or -1
     */
    protected int $frontmatterLast = -1;

    /**
     * How far a container fence without a closer was searched, by fence, quote depth and column.
     *
     * @var array<string, int>
     */
    protected array $unclosedFences = [];

    protected bool $inlineLiteral = true;

    /**
     * Unmatched `[` up to the end of line $bracketLine.
     */
    protected int $openBrackets = 0;

    protected int $bracketLine = -2;

    /**
     * Runs of `*` or `_` and bare URLs with `_`, each in the output as `\x00EM<n>\x00` until its
     * paragraph is complete, see resolveEmphasis().
     *
     * @var list<array{char: string, text: string, paragraph: int, open: bool, close: bool, before: string, after: string}>
     */
    protected array $emphasisRuns = [];

    /**
     * The runs in the text of each link, as the first index and the one after the last, by paragraph. Inner links come first.
     *
     * @var array<int, list<array{int, int}>>
     */
    protected array $linkTexts = [];

    /**
     * For each open `[` of the paragraph, the index of the next run and whether it is an image.
     *
     * @var list<array{int, bool}>
     */
    protected array $linkOpeners = [];

    /**
     * How many of $linkOpeners surround a link, so that only images can start there.
     */
    protected int $linkOuters = 0;

    protected int $linkParagraph = 0;

    /**
     * Paragraphs that hold emphasis from HTML tags too.
     *
     * @var array<int, true>
     */
    protected array $taggedParagraphs = [];

    protected int $emphasisParagraph = 0;

    protected int $emphasisLine = -2;

    /**
     * Whether an unescaped run may open a code span for the Djot parser, up to the next blank line.
     */
    protected bool $strayRun = false;

    /**
     * Unmatched `[` after the line protectLiterals() last scanned.
     */
    protected int $bracketsAfterLine = 0;

    public function __construct(protected bool $trustedRawHtml = false)
    {
    }

    /**
     * Convert Markdown text to Djot text
     */
    public function convert(string $markdown): string
    {
        // Markdown replaces NUL, so it can delimit the placeholders.
        $markdown = str_replace("\x00", "\u{FFFD}", $markdown);
        $this->rawHtmlKey = "\x00RAWHTML" . bin2hex(random_bytes(6)) . 'x';
        $source = explode("\n", $markdown);
        [$lines, $heldCode, $boxLines] = MarkdownBlocks::normalize($source, $this->frontmatterEnd($source) + 1, $this->rawHtmlKey . 'CODE');
        if ($lines !== $source) {
            $markdown = implode("\n", $lines);
        }
        unset($source);
        $this->collectReferenceLabels($markdown);
        $this->rawHtml = [];
        $this->definedLabels = [];
        $this->labelSpellings = [];
        $this->references = [];
        $this->numberIsText = false;
        $this->codeRuns = [];
        $this->setextStops = [];
        $this->codeParagraphs = [];
        $this->openCodeSpan = null;
        $this->unclosedFences = [];
        $this->bracketLine = $this->emphasisLine = -2;
        $this->emphasisRuns = [];
        $this->taggedParagraphs = [];
        $this->linkTexts = [];
        $result = [];
        $inCodeBlock = false;
        $codeFence = '';
        $prevLineType = 'blank';
        $prevIndent = 0;
        $prevHeadingLevel = 0;
        $inParagraph = false;
        $inList = false;
        // Only a fence on the marker line opened the list; it ends with the item's columns.
        $inFencedItem = false;
        $inHtmlBlock = false;
        $literalEnd = null;
        $isHtmlLiteral = false;
        // Content column of the list item that block is in
        $literalItem = 0;
        // The previous line was a complete link reference definition, which leaves no paragraph text.
        $afterReferenceDefinition = false;
        // The previous line was no code or HTML. If it is paragraph text, an indented line after it is no code.
        $afterText = false;
        // The previous line may be a definition without a title; what follows it is no code either.
        $afterDefinition = false;
        // Content column of the outermost open list item
        $outerItemColumn = 0;
        // Pattern that ends a raw HTML block opened behind container markers
        $containerLiteralEnd = null;
        // Quote depth and content column of the container that block is in
        $literalDepth = $literalColumn = 0;
        // An HTML block behind container markers, which ends at a blank line
        $containerHtmlBlock = false;
        $quoteParagraph = false;
        $containerHeadingEnd = -2;
        // Closing line of the last fence behind container markers
        $containerFenceClose = -2;

        $lineCount = count($lines);
        $this->frontmatterLast = $frontmatterEnd = $this->frontmatterEnd($lines);
        // Content columns of the open list items, outermost first
        $itemColumns = [];
        // Marks a blank line in code, which the clean-up at the end must not drop
        $emptyCodeLine = $this->rawHtmlKey . 'BLANK';
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);
            [$wasText, $wasDefinition] = [$afterText, $afterDefinition];
            $afterText = $afterDefinition = false;

            if ($trimmed !== '' && !$inCodeBlock && $literalEnd === null && !$inHtmlBlock && $i > $frontmatterEnd) {
                $close = $this->containerFenceEnd($lines, $i, $itemColumns, $prevLineType === 'blank');
                $close = str_contains($line, $this->rawHtmlKey . 'CODE') ? $i : $close;
                if ($inFencedItem && $itemColumns === []) {
                    $inFencedItem = $inList = false;
                }
                if ($close !== null) {
                    $isBlockquote = $trimmed[0] === '>';
                    $indent = strspn($line, ' ');
                    $isList = preg_match('/^(?:[-*+]|\d+[.)])\s/', $trimmed) === 1;
                    if (
                        ($isBlockquote && $prevLineType !== 'blank' && $prevLineType !== 'blockquote' && !($prevLineType === 'text' && $quoteParagraph)
                            && !($prevLineType === 'list' && $this->continuesItemQuote($line, $lines[$i - 1])))
                        || ($isList && $prevLineType !== 'blank' && ($prevLineType !== 'list' || $indent > $prevIndent))
                        // Djot lets no fence interrupt the item's paragraph.
                        || (!$isBlockquote && !$isList && $itemColumns !== [] && $prevLineType !== 'blank' && $i !== $containerFenceClose + 1
                            && $containerLiteralEnd === null && !$containerHtmlBlock
                            && preg_match('/^(?:[ \t]*(?:>|[-+*]|\d{1,9}[.)])(?=\s))*[ \t]*(?:#{1,6}(?:\s|$)|>)/', $lines[$i - 1]) !== 1)
                    ) {
                        $result[] = '';
                    }
                    if ($isList) {
                        if ((!$inList || $indent < $outerItemColumn) && preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])( *)/', $line, $marker) === 1) {
                            $outerItemColumn = $this->itemContentColumn($marker[0], $marker[1]);
                        }
                        $prevIndent = $indent;
                    }
                    for (; $i <= $close; $i++) {
                        $result[] = trim($lines[$i]) === '' ? $emptyCodeLine . $lines[$i] : $lines[$i];
                    }
                    $i--;
                    $containerFenceClose = $i;
                    $prevLineType = $isBlockquote ? 'blockquote' : ($itemColumns !== [] ? 'list' : 'text');
                    $inParagraph = $quoteParagraph = false;
                    $inFencedItem = $inFencedItem || (!$inList && $itemColumns !== []);
                    $inList = $inList || $inFencedItem;

                    continue;
                }
            }

            // Text that may be literal (code, raw HTML, metadata) never becomes a setext heading.
            $indentColumn = $this->column(substr($line, 0, strspn($line, " \t")), 0);
            if ($trimmed !== '' && $indentColumn < $literalItem) {
                $literalEnd = null;
                $literalItem = 0;
            }
            $isLiteral = $i <= $frontmatterEnd || $literalEnd !== null;
            if ($literalEnd !== null) {
                $literalEnd = preg_match($literalEnd, $line) === 1 ? null : $literalEnd;
            } elseif (!$isLiteral && !$inHtmlBlock) {
                $literalEnd = $this->literalBlockEnd($line, $inList);
                $isLiteral = $literalEnd !== null;
                $isHtmlLiteral = $isLiteral && $trimmed[0] === '<';
                $literalItem = $isHtmlLiteral && $inList && $indentColumn >= $outerItemColumn ? $outerItemColumn : 0;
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
                $codeFence = $matches[1];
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
                if (
                    preg_match('/^ {0,3}(' . $codeFence[0] . '+)\s*$/', $line, $closer) === 1
                    && strlen($closer[1]) >= strlen($codeFence)
                ) {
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
            // Only the number 1 interrupts a paragraph.
            $this->numberIsText = $prevLineType === 'text' && $inParagraph && !$inList && !$inHtmlBlock && !$isLiteral
                && !$afterReferenceDefinition && ($trimmed[0] ?? '') <= '9' && preg_match('/^(?!0*1[.)])\d{1,9}[.)]\s/', $trimmed) === 1;
            $isList = !$this->numberIsText && preg_match('/^[-*+]\s|^\d+\.\s/', $trimmed) === 1;
            $isBlockquote = str_starts_with($trimmed, '>');
            $isNestedContent = $currentIndent > $prevIndent && $prevLineType === 'list';

            if ($isBlank) {
                $result[] = $line;
                $prevLineType = 'blank';
                $prevIndent = 0;
                $inParagraph = false;
                $inHtmlBlock = false;
                $containerHtmlBlock = false;
                $containerLiteralEnd = $literalDepth > 0 ? null : $containerLiteralEnd;

                continue;
            }

            $wasInList = $inList;
            $lineColumn = $indentColumn;
            if (
                !$this->numberIsText && preg_match('/^(?:[-+*]|\d{1,9}[.)])(?:\s|$)/', $trimmed) === 1
                && preg_match(self::THEMATIC_BREAK, $line) !== 1
            ) {
                if (
                    (!$inList || $lineColumn < $outerItemColumn)
                    && preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])( *)/', $line, $marker) === 1
                ) {
                    $outerItemColumn = $this->itemContentColumn($marker[0], $marker[1]);
                }
                $inList = true;
                $inFencedItem = false;
            } elseif (
                $currentIndent === 0
                && (!$inParagraph || preg_match('/^(?:#{1,6}(?:\s|$)|>|`{3}|~{3})/', $trimmed) === 1)
            ) {
                // A heading, quote or fence at column 0 interrupts the item paragraph: the list ends.
                $inList = false;
            }

            // A line indented less than any item's content after a blank line has left the list.
            // A marker there starts a sibling item, unless it is indented code.
            $leftList = $wasInList && $prevLineType === 'blank' && $lineColumn < $outerItemColumn
                && ($lineColumn >= 4 || preg_match('/^(?:[-+*]|\d{1,9}[.)])(?:\s|$)/', $trimmed) !== 1);
            $inList = $inList && !$leftList;
            // Raw HTML behind container markers stays as it is, see literalBlockEnd().
            $isContainerLine = $inList || $isBlockquote;
            // Only an HTML block needs the depth.
            $quoteDepth = $isContainerLine && ($literalDepth > 0 || str_contains($line, '<'))
                && preg_match('/^(?:\s*(?:>|[-+*](?=\s)|\d{1,9}[.)](?=\s)))+/', $line, $quotes) === 1 ? substr_count($quotes[0], '>') : 0;
            if ($quoteDepth < $literalDepth || $lineColumn < $literalColumn) {
                $containerLiteralEnd = null;
                $containerHtmlBlock = false;
            }
            if ($containerLiteralEnd !== null) {
                $containerLiteralEnd = preg_match($containerLiteralEnd, $line) === 1 ? null : $containerLiteralEnd;
                $isContainerLiteral = true;
            } elseif ($containerHtmlBlock) {
                $isContainerLiteral = true;
            } else {
                $stripped = $isContainerLine
                    ? (string)preg_replace('/^(?:[ \t]*(?:>|[-+*](?=\s)|\d{1,9}[.)](?=\s)))*[ \t]*/', '', $line)
                    : '';
                $containerLiteralEnd = $stripped !== '' && $stripped[0] === '<' ? $this->literalBlockEnd($stripped) : null;
                if ($containerLiteralEnd !== null && preg_match($containerLiteralEnd, substr($stripped, 1)) === 1) {
                    $containerLiteralEnd = null;
                }
                $containerHtmlBlock = $stripped !== '' && $this->startsHtmlBlock($stripped);
                $literalDepth = $quoteDepth;
                $hasMarker = preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])\s/', $line) === 1;
                $literalColumn = match (true) {
                    $hasMarker => strcspn(substr($line, 0, strlen($line) - strlen($stripped)), '>'),
                    $inList => min($lineColumn, $itemColumns === [] ? $outerItemColumn : end($itemColumns)),
                    default => 0,
                };
                $isContainerLiteral = $containerLiteralEnd !== null || $containerHtmlBlock;
            }

            // A quote starts a paragraph unless it continues one through a lazy line.
            $afterBlock = $prevLineType === 'blank' || $i === $containerHeadingEnd + 1 || $i === $containerFenceClose + 1;
            $quoteStart = $afterBlock
                || ($prevLineType !== 'blockquote' && !$quoteParagraph);
            $containerHeading = !$isLiteral && !$inHtmlBlock && !$isContainerLiteral
                ? $this->containerHeading(
                    $lines,
                    $i,
                    $inList ? $itemColumns : [],
                    $afterBlock || ($i > 0 && preg_match(self::THEMATIC_BREAK, $lines[$i - 1]) === 1),
                    $wasInList,
                    $quoteStart,
                )
                : null;
            $wasQuoteParagraph = $quoteParagraph;
            if ($isBlockquote) {
                $quoteParagraph = true;
            } elseif (!$inParagraph) {
                $quoteParagraph = false;
            }
            if ($containerHeading !== null) {
                [$i, $heading, $isQuote] = $containerHeading;
                if (
                    $prevLineType !== 'blank' && $i !== $containerHeadingEnd + 1
                    && ($isQuote ? $prevLineType !== 'blockquote' : preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])\s/', $line) === 1)
                    // The same separators as for a list line without a heading below
                    && ($isQuote || ($currentIndent === 0 ? !$wasInList : $isNestedContent))
                ) {
                    $result[] = '';
                }
                array_push($result, ...$heading);
                if ($isList) {
                    $prevIndent = $currentIndent;
                }
                $prevLineType = $isQuote ? 'blockquote' : 'list';
                $inParagraph = false;
                $quoteParagraph = false;
                $containerHeadingEnd = $i;

                continue;
            }

            $titled = !$isLiteral && !($isContainerLiteral && ctype_space($line[0] ?? '')) && !$inHtmlBlock && (!$inParagraph || $afterReferenceDefinition)
                ? $this->titledDefinition($lines, $i)
                : null;
            if ($titled !== null) {
                if ($result !== [] && trim($result[count($result) - 1]) !== '') {
                    $result[] = '';
                }
                array_push($result, ...$titled['lines']);
                $i = $titled['end'];
                // Djot would read an indented next line as more of the destination.
                if (trim($lines[$i + 1] ?? '') !== '') {
                    $result[] = '';
                }
                $prevLineType = 'blank';
                $inParagraph = false;
                $afterReferenceDefinition = true;

                continue;
            }

            // A complete link reference definition without a title leaves no paragraph text. A title on the
            // next line would belong to it.
            $isReferenceDefinition = !$isLiteral && !($isContainerLiteral && ctype_space($line[0] ?? '')) && !$inHtmlBlock && (!$inParagraph || $afterReferenceDefinition)
                && preg_match('/^( {0,3}\[(?!\^)[^\]]+\]:)[ \t]*(' . self::DESTINATION . ')[ \t]*\r?$/', $line, $definition) === 1
                && ($i + 1 >= $lineCount || trim($lines[$i + 1]) === ''
                    || ($this->balancedDestination($definition[2]) && $this->validReferenceLabel($definition[1])
                        && preg_match('/^\s*["\'(]/', $lines[$i + 1]) !== 1));
            $untitled = $isReferenceDefinition ? $this->untitledDefinition($lines, $i, $definition[1], $definition[2]) : null;
            if ($untitled !== null) {
                array_push($result, ...$untitled);
                $prevLineType = trim((string)end($untitled)) === '' ? 'blank' : 'text';
                $inParagraph = true;
                $afterReferenceDefinition = $afterDefinition = true;

                continue;
            }

            // Djot has no setext headings, so write them with `#` markers.
            $underline = !$isLiteral && (!$inParagraph || $afterReferenceDefinition) && !$inList
                ? $this->findSetextUnderline($lines, $i)
                : null;
            $afterReferenceDefinition = $isReferenceDefinition;
            if ($underline !== null) {
                $inList = false;
                $inParagraph = false;
            }
            if ($underline !== null) {
                if ($result !== [] && trim($result[count($result) - 1]) !== '') {
                    $result[] = '';
                }
                $marker = str_contains($lines[$underline], '=') ? '# ' : '## ';
                $this->numberIsText = true;
                for (; $i < $underline; $i++) {
                    $text = $i + 1 === $underline ? trim($lines[$i]) : ltrim($lines[$i]);
                    $result[] = $marker . $this->hardBreak($lines[$i], $this->convertLine($lines, $i, $text, false));
                }
                if ($i + 1 < $lineCount && trim($lines[$i + 1]) !== '') {
                    $result[] = '';
                }
                $prevLineType = 'heading';
                $prevIndent = 0;

                continue;
            }
            $inHtmlBlock = $inHtmlBlock
                || (!$isLiteral && preg_match(self::HTML_BLOCK, $line) === 1)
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
            if (
                $isBlockquote && $prevLineType !== 'blank' && $prevLineType !== 'blockquote'
                && !($prevLineType === 'text' && $wasQuoteParagraph)
                && !($prevLineType === 'list' && $this->continuesItemQuote($line, $lines[$i - 1]))
            ) {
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
            if (isset($boxLines[$i])) {
                $line = $this->escapeBoxLabel($this->taskBoxGap($line));
            }
            // A lone CR ends a line for the Djot parser too. Code or HTML may span those lines.
            if (
                !$isLiteral && !$inHtmlBlock && !$isContainerLiteral && preg_match('/\r(?!\z)/', $line) === 1
                && preg_match('/(?:\A|\r)[ \t>*+-]*+(?:`{3}|~{3}|<[a-z!\/?])/i', $line) !== 1
            ) {
                $line = preg_replace_callback(
                    '/(?<=\r)[ \t]*[-*+][ \t]+\[[^\r]*/',
                    fn (array $match): string => $this->taskBoxGap($match[0]),
                    $line,
                ) ?? $line;
            }

            // Convert inline formatting
            $itemColumn = $inList && $itemColumns !== [] && $afterBlock && ctype_space($line[0]) ? end($itemColumns) : null;
            $isItemText = $itemColumn !== null && $lineColumn >= $itemColumn && $lineColumn < $itemColumn + 4 && !$isList && !$isBlockquote;
            $mayBeCode = $isLiteral || $inHtmlBlock || (
                $this->mayBeIndentedCode($line) && !$isItemText && !$wasDefinition && !($wasText && $this->continuesParagraph($line, $lines[$i - 1]))
            );
            $afterText = !$mayBeCode && !$isContainerLiteral;
            if ($isLiteral || $inHtmlBlock || $isContainerLiteral) {
                $isHtml = $inHtmlBlock || ($isContainerLiteral && ($isBlockquote || $lineColumn >= $outerItemColumn));
                $definitionLine = $this->literalDefinition($lines, $i, $isLiteral ? $isHtmlLiteral && $i > $frontmatterEnd : $isHtml);
            } else {
                $definitionLine = $this->numberIsText ? null : $this->containerDefinition($lines, $i, $mayBeCode, $wasDefinition);
                $afterDefinition = $definitionLine !== null;
            }
            $line = $definitionLine ?? $this->convertLine($lines, $i, $line, $mayBeCode);
            if (
                $inParagraph
                && !$inList
                && !$mayBeCode
                && !$this->inlineLiteral
                && !str_contains($line, '|')
                && $i + 1 < $lineCount
                && trim($lines[$i + 1]) !== ''
                && !$this->interruptsParagraph($lines[$i + 1])
                // Either line may start a list, quote, definition, attribute block or caption for the Djot parser.
                && preg_match(
                    '/^\s*(?:#{1,6}(?:\s|$)|:(?:\s|$|::)|[>{^]|\[[^\]]+\]:|(?:[-+*]|\d{1,9}[.)])(?:\s|$)|[-=]+\s*$)/m',
                    $lines[$i] . "\n" . $lines[$i + 1],
                ) !== 1
            ) {
                $line = $this->hardBreak($lines[$i], $line);
            }
            $result[] = $line;
            if ($isLiteral && $literalEnd === null) {
                $this->bracketLine = -2;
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

        $output = str_replace($emptyCodeLine, '', $output);
        $output = $this->resolveEmphasis($this->resolveReferences($output), true);

        return strtr($this->neutralizeRawSyntax(strtr($output, $heldCode)), $this->rawHtml);
    }

    /**
     * Index of the line that closes the code fence opened at $start behind indentation, `>` or a
     * list marker, or null when $start opens none or the end is unclear.
     *
     * @param array<int, string> $lines
     * @param int $start
     * @param array<int, int> $itemColumns Content columns of the open list items, updated for $start
     * @param bool $afterBlank Whether a blank line precedes $start
     */
    protected function containerFenceEnd(array $lines, int $start, array &$itemColumns, bool $afterBlank): ?int
    {
        $line = $lines[$start];
        if (preg_match('/^((?: {0,3}>)*)( *)((?:(?:[-+*]|\d{1,9}[.)]) {1,4}(?=[^ ]))*)/', $line, $match) !== 1) {
            return null;
        }
        [$prefix, $quotes, $indent, $markers] = $match;
        $column = strlen($indent);
        if ($quotes === '') {
            // A tab may still reach an item's content column.
            $width = $this->column(substr($line, 0, strspn($line, " \t")), 0);
            while ($itemColumns !== [] && end($itemColumns) > $width && ($afterBlank || $markers !== '')) {
                array_pop($itemColumns);
            }
        } elseif ($afterBlank) {
            $quoteColumn = strspn($line, ' ');
            while ($itemColumns !== [] && end($itemColumns) > $quoteColumn) {
                array_pop($itemColumns);
            }
        }
        $parent = $quotes === '' && $itemColumns !== [] ? end($itemColumns) : 0;
        if ($markers !== '' && $column - $parent < 4 && preg_match(self::THEMATIC_BREAK, $line) !== 1) {
            preg_match_all('/\S+ +/', $markers, $items);
            $end = $column;
            foreach ($items[0] as $item) {
                $end += strlen($item);
                if ($quotes === '') {
                    $itemColumns[] = $end;
                }
            }
            $parent = $column = $end;
        }
        if (
            $prefix === ''
            || $column < $parent
            || $column - $parent > ($quotes === '' ? 3 : 4)
            || preg_match('/\G(`{3,}(?=[^`]*$)|~{3,})/', $line, $fence, 0, strlen($prefix)) !== 1
        ) {
            return null;
        }

        $depth = substr_count($quotes, '>');
        if ($depth > 1000) {
            return null;
        }
        $key = $fence[1] . ' ' . $depth . ' ' . $column;
        if ($start < ($this->unclosedFences[$key] ?? 0)) {
            return null;
        }
        $lineCount = count($lines);
        for ($i = $start + 1; $i < $lineCount; $i++) {
            $content = $lines[$i];
            if ($depth > 0) {
                if (preg_match('/^(?: {0,3}>){' . $depth . '}/', $content, $match) !== 1) {
                    break;
                }
                $content = substr($content, strlen($match[0]));
            }
            if (trim($content) === '') {
                continue;
            }
            $indent = strspn($content, ' ');
            // Less indentation may end the list item, and the fence with it.
            if ($indent < $column) {
                break;
            }
            $run = strspn($content, $fence[1][0], $indent);
            if ($run >= strlen($fence[1]) && $indent - $column < 4 && trim(substr($content, $indent + $run)) === '') {
                return $i;
            }
        }
        $this->unclosedFences[$key] = $i;

        return null;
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
     * The Djot lines for a link reference definition with a title at $start and the index of its
     * last line, or null when there is none.
     *
     * A label that is already defined gives no lines, or the first definition in the new spelling:
     * Markdown takes the first definition, Djot the last.
     *
     * @param array<int, string> $lines
     * @param int $start
     *
     * @return array{lines: array<string>, end: int}|null
     */
    protected function titledDefinition(array $lines, int $start): ?array
    {
        $title = '(?<title>' . self::TITLE . ')[ \t]*\r?$/';
        if (
            preg_match('/^(?<indent> {0,3})(?<label>\[(?!\^)(?:\\\\.|[^\[\]\\\\])++\]:)[ \t]*(?<url>' . self::DESTINATION . ')(?<rest>.*)$/', $lines[$start], $match) !== 1
            || !$this->balancedDestination($match['url'])
            || !$this->validReferenceLabel($match['label'])
        ) {
            return null;
        }
        $end = $start;
        if (trim($match['rest']) !== '') {
            $found = preg_match('/^[ \t]+' . $title, $match['rest'], $titleMatch);
        } else {
            $end++;
            $found = preg_match('/^[ \t]*' . $title, $lines[$end] ?? '', $titleMatch);
        }
        // An indented next line continues the Markdown paragraph, but would be code after the blank line.
        if ($found !== 1 || preg_match('/^(?: {4}| {0,3}\t)\s*\S/', $lines[$end + 1] ?? '') === 1) {
            return null;
        }
        $url = $this->definitionUrl($match['url']);
        $isFirst = $this->isFirstDefinition(substr($match['label'], 1, -2), $start);
        if ($url === null || $url === '' || $isFirst === null) {
            return null;
        }
        $newline = str_ends_with($lines[$end], "\r") ? "\r" : '';
        $label = $this->definitionLabel($lines, $start, $match['indent'] . $match['label']);
        $attribute = $this->titleAttribute($titleMatch['title']);
        if ($isFirst) {
            $this->markDefined($match['label'], $label, $url, $attribute);
        } else {
            $alias = $this->definitionAlias($match['label'], $label);
            if ($alias === null) {
                return ['lines' => [], 'end' => $end];
            }
            [$url, $attribute] = $alias;
        }
        $converted = [$label . ' ' . $url . $newline];
        if ($attribute !== '') {
            array_unshift($converted, $match['indent'] . $attribute . $newline);
        }

        return ['lines' => $converted, 'end' => $end];
    }

    /**
     * The Djot lines for the link reference definition without a title at $index, see titledDefinition(),
     * or null when it stays a normal line.
     *
     * @param array<int, string> $lines
     * @param int $index
     * @param string $label `[...]:` with its indentation
     * @param string $destination
     *
     * @return array<string>|null
     */
    protected function untitledDefinition(array $lines, int $index, string $label, string $destination): ?array
    {
        $url = $this->definitionUrl($destination);
        if ($url === null || !$this->balancedDestination($destination) || !$this->validReferenceLabel($label)) {
            return null;
        }
        $isFirst = $this->isFirstDefinition(substr(ltrim($label), 1, -2), $index);
        $next = $lines[$index + 1] ?? '';
        $djot = $this->definitionLabel($lines, $index, $label);
        $attribute = '';
        if ($isFirst === false) {
            $alias = $this->definitionAlias($label, $djot);
            if ($alias === null) {
                // Djot would read an indented line as more of a definition above.
                return trim($next) !== '' && ctype_space($next[0]) ? [''] : [];
            }
            [$url, $attribute] = $alias;
        } elseif ($isFirst) {
            $this->markDefined($label, $djot, $url, '');
        } else {
            $this->addSpelling($label, $djot);
        }
        $eol = str_ends_with($lines[$index], "\r") ? "\r" : '';
        $result = [rtrim($djot . ' ' . $url) . $eol];
        if ($attribute !== '') {
            array_unshift($result, $eol, str_repeat(' ', strspn($label, ' ')) . $attribute . $eol);
        }
        // Djot would read a further indented line as more of the destination.
        if (trim($next) !== '' && strspn($next, " \t") > strspn($label, ' ')) {
            $result[] = '';
        }

        return $result;
    }

    /**
     * Line $index when it may be a definition without a title behind container markers or indentation, else null.
     *
     * @param array<int, string> $lines
     * @param int $index
     * @param bool $literal Whether the line may be code, so that the destination stays as written
     * @param bool $afterDefinition Whether the previous line is a definition
     */
    protected function containerDefinition(array $lines, int $index, bool $literal, bool $afterDefinition): ?string
    {
        $markers = '(?:[\s>]|(?:[*+-]|\d{1,9}[.)])(?=\s))*+';
        if (
            !str_contains($lines[$index], ']:')
            || preg_match('/^(' . $markers . ')(\[(?!\^)[^\[\]]+\]:)([ \t]*)(' . self::DESTINATION . ')(?:[ \t]+(' . self::TITLE . '))?([ \t]*\r?)$/', $lines[$index], $match) !== 1
        ) {
            return null;
        }
        [$title, $end] = [$match[5], $match[6]];
        $previous = $index > 0 ? $lines[$index - 1] : '';
        $startsParagraph = $afterDefinition
            || preg_match('/[-+*.)]/', $match[1]) === 1
            || preg_match('/^' . $markers . '$/', $previous) === 1
            || (str_contains($match[1], '>') && !str_starts_with(ltrim($previous), '>'));
        // The next line may hold the title.
        if ($title === '' && preg_match('/^' . $markers . '["\'(]/', $lines[$index + 1] ?? '') === 1) {
            return null;
        }
        $url = $startsParagraph && $this->balancedDestination($match[4])
            ? ($literal ? $match[4] : $this->definitionUrl($match[4]))
            : null;
        $isFirst = $this->isFirstDefinition(substr($match[2], 1, -2), $index);
        if ($url === null || $url === '' || ($title !== '' && ($isFirst === null || !$this->validReferenceLabel($match[2])))) {
            return null;
        }
        $label = $this->definitionLabel($lines, $index, $match[1] . $match[2]);
        $djot = substr($label, (int)strpos($label, '['));
        if ($literal) {
            $this->addSpelling($match[2], $djot);

            return $label . $match[3] . $url . ($title === '' ? '' : ' ' . $title) . $end;
        }
        $attribute = $title === '' ? '' : $this->titleAttribute($title);
        if ($isFirst === true) {
            $this->markDefined($match[2], $djot, $url, $attribute);
        } elseif ($isFirst === false) {
            $alias = $this->definitionAlias($match[2], $djot);
            if ($alias === null) {
                // `- - -` alone would be a thematic break.
                return rtrim($match[1]) . (preg_match(self::THEMATIC_BREAK, $match[1]) === 1 ? ' {}' : '') . $end;
            }
            [$url, $attribute] = $alias;
        }
        $this->addSpelling($match[2], $djot);
        if ($attribute !== '') {
            $label = $match[1] . $attribute . $end . "\n" . preg_replace('/[^\s>]/', ' ', $match[1]) . $djot;
        }

        return $label . ($match[3] === '' ? ' ' : $match[3]) . $url . $end;
    }

    /**
     * Line $index of a code or HTML block when it looks like a definition, else null. Code stays as it is.
     * HTML is text for the Djot parser, so there the bracket is escaped.
     *
     * @param array<int, string> $lines
     * @param int $index
     * @param bool $isHtml
     */
    protected function literalDefinition(array $lines, int $index, bool $isHtml): ?string
    {
        $line = $lines[$index];
        if (preg_match('/^((?:[\s>]|(?:[*+-]|\d{1,9}[.)])(?=\s))*+)\[(?!\^)[^\[\]]+\]:[ \t]*' . self::DESTINATION . '\s*$/', $line, $match) !== 1) {
            return null;
        }

        return $isHtml ? $match[1] . '\\' . substr($this->convertLine($lines, $index, $line, true), strlen($match[1])) : $line;
    }

    /**
     * @param array<int, string> $lines
     * @param int $index
     * @param string $label `[...]:` with what precedes it on the line
     */
    protected function definitionLabel(array $lines, int $index, string $label): string
    {
        return rtrim($this->resolveEmphasis($this->convertLine($lines, $index, $label, false), false));
    }

    /**
     * The destination of a definition as Djot reads it: literally and without angle brackets. Null when
     * Djot cannot hold it.
     */
    protected function definitionUrl(string $destination): ?string
    {
        if ($destination[0] === '<') {
            $destination = str_replace([' ', "\t"], ['%20', '%09'], substr($destination, 1, -1));
        }
        $url = $this->unescapeMarkdown($destination);

        return preg_match('/[\s\x00]/', $url) === 1 ? null : $url;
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
            if ($this->interruptsParagraph($line)) {
                return null;
            }
        }

        return null;
    }

    /**
     * Last line, Djot lines and whether it is quoted, for a setext heading that starts a paragraph in
     * a block quote or list item at $start, else null.
     *
     * @param array<int, string> $lines
     * @param int $start
     * @param array<int, int> $itemColumns Content columns of the open list items, $start included
     * @param bool $afterBlank
     * @param bool $inList Whether a list was open before $start
     * @param bool $quoteStart Whether a quoted line at $start starts a paragraph
     *
     * @return array{int, array<int, string>, bool}|null
     */
    protected function containerHeading(
        array $lines,
        int $start,
        array $itemColumns,
        bool $afterBlank,
        bool $inList,
        bool $quoteStart,
    ): ?array {
        $line = $lines[$start];
        if (str_contains(substr($line, 0, (int)strspn($line, " \t>-+*.)0123456789")), "\t")) {
            return null;
        }
        $prefixes = [];
        $content = [];
        $lineCount = count($lines);
        if (preg_match('/^(?: {0,3}> ?)+/', $line, $match) === 1) {
            $depth = substr_count($match[0], '>');
            $previous = $start > 0 ? $lines[$start - 1] : '';
            if ($depth > 1000 || (!$quoteStart && preg_match('/^(?: {0,3}>)*\s*$/', $previous) !== 1)) {
                return null;
            }
            $indent = str_repeat(' ', strspn($line, ' '));
            // Continuation lines keep the indentation of the deepest list item the quote is in.
            $item = 0;
            foreach ($itemColumns as $column) {
                if ($column <= strlen($indent)) {
                    $item = $column;
                }
            }
            $quote = '/^ {' . $item . '}(?: {0,3}> ?){' . $depth . '}/';
            for ($i = $start; $i < $lineCount && preg_match($quote, $lines[$i], $match) === 1; $i++) {
                $prefixes[] = rtrim($match[0]) . ' ';
                $content[] = substr($lines[$i], strlen($match[0]));
                if ($this->endsSetextScan($content[$i - $start], $i - $start)) {
                    break;
                }
            }
            // Indented text in a quote may belong to a list inside it.
            if ($content !== [] && strspn($content[0], " \t") > 0) {
                return null;
            }
            $after = static function (string $next) use ($depth, $indent): string {
                $nextDepth = preg_match('/^(?: {0,3}> ?)+/', $next, $match) === 1 ? substr_count($match[0], '>') : 0;

                return $nextDepth === 0 ? '' : $indent . trim(str_repeat('> ', min($depth, $nextDepth)));
            };
        } else {
            if ($itemColumns === []) {
                return null;
            }
            $column = (int)end($itemColumns);
            $indent = strspn($line, ' ');
            if (preg_match('/^ *(?:(?:[-+*]|\d{1,9}[.)]) +)+$/', substr($line, 0, $column)) === 1) {
                // An ordered item other than 1 cannot interrupt a paragraph, only follow a sibling item.
                $previous = $start > 0 ? $lines[$start - 1] : '';
                $afterSibling = $inList && strspn($previous, ' ') === $indent
                    && preg_match('/^ *(?:[-+*]|\d{1,9}[.)])(?:\s|$)/', $previous) === 1;
                if (!$afterBlank && !$afterSibling && preg_match('/^ *(?:[-+*]|1[.)])/', $line) !== 1) {
                    return null;
                }
            } elseif (!$afterBlank || $indent < $column || $indent >= $column + 4) {
                return null;
            }
            if (trim(substr($line, $column)) === '' || preg_match(self::THEMATIC_BREAK, $line) === 1) {
                return null;
            }
            // Without an underline in the item's content column ahead, no scan can find one.
            [$stop, $least] = $this->setextStop($lines, $start);
            $underlineIndent = $stop < $lineCount ? strspn($lines[$stop], ' ') : -1;
            if ($least < $column || trim($lines[$stop] ?? '') === '' || $underlineIndent < $column || $underlineIndent > $column + 3) {
                return null;
            }
            for ($i = $start; $i < $lineCount; $i++) {
                if ($i > $start && strspn($lines[$i], ' ') < $column) {
                    break;
                }
                $prefixes[] = $i === $start ? substr($line, 0, $column) : str_repeat(' ', $column);
                $content[] = substr($lines[$i], $column);
                if ($this->endsSetextScan($content[$i - $start], $i - $start)) {
                    break;
                }
            }
            // A sibling item keeps a tight list tight.
            $after = static fn (string $next): ?string => strspn($next, ' ') < $column
                && preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])\s/', $next) === 1 ? null : '';
        }

        if ($content === []) {
            return null;
        }
        $underline = $this->findSetextUnderline($content, 0);
        if ($underline === null) {
            return null;
        }
        $marker = str_contains($content[$underline], '=') ? '# ' : '## ';
        $heading = [];
        for ($k = 0; $k < $underline; $k++) {
            $text = $k + 1 === $underline ? trim($content[$k]) : ltrim($content[$k]);
            $heading[] = $prefixes[$k] . $marker . $this->hardBreak($content[$k], $this->convertLine($lines, $start + $k, $text, false));
        }
        $last = $start + $underline;
        $separator = $last + 1 < $lineCount && trim($lines[$last + 1]) !== '' ? $after($lines[$last + 1]) : null;
        if ($separator !== null) {
            $heading[] = $separator;
        }

        return [$last, $heading, str_contains($prefixes[0], '>')];
    }

    /**
     * The first blank or underline-like line after $start (or the line count), and the least space
     * indentation of the lines between them. Computed once per document, from the end.
     *
     * @param array<int, string> $lines
     * @param int $start
     *
     * @return array{int, int}
     */
    protected function setextStop(array $lines, int $start): array
    {
        if ($this->setextStops === []) {
            $count = count($lines);
            $stop = $count;
            $least = PHP_INT_MAX;
            for ($i = $count - 1; $i >= 0; $i--) {
                $this->setextStops[$i] = [$stop, $least];
                if (trim($lines[$i]) === '' || preg_match('/^[ \t]*(?:=+|-+)[ \t]*\r?$/', $lines[$i]) === 1) {
                    $stop = $i;
                    $least = PHP_INT_MAX;
                } else {
                    $least = min($least, strspn($lines[$i], ' '));
                }
            }
        }

        return $this->setextStops[$start];
    }

    /**
     * Content column of a list item whose marker prefix (indentation included) is $prefix, followed by $gap.
     */
    protected function itemContentColumn(string $prefix, string $gap): int
    {
        return strlen($prefix) - strlen($gap) + (strlen($gap) > 4 ? 1 : max(1, strlen($gap)));
    }

    /**
     * Whether a reference destination is in angle brackets or has balanced unescaped parentheses.
     */
    protected function balancedDestination(string $destination): bool
    {
        if (str_starts_with($destination, '<')) {
            return true;
        }
        $depth = 0;
        $parentheses = (string)preg_replace('/\\\\.|[^()\\\\]++/', '', $destination);
        for ($at = 0, $length = strlen($parentheses); $at < $length; $at++) {
            $depth += match ($parentheses[$at]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * Whether container line $line, the one at $offset from the start, ends the search for an underline.
     */
    protected function endsSetextScan(string $line, int $offset): bool
    {
        return trim($line) === ''
            || ($offset > 0 && (preg_match('/^ {0,3}(?:=+|-+)\s*$/', $line) === 1 || $this->interruptsParagraph($line)));
    }

    /**
     * Whether $line starts a block that interrupts a paragraph, a table, or a Djot div.
     */
    protected function interruptsParagraph(string $line): bool
    {
        return preg_match('/^ {0,3}(?:#{1,6}(?:\s|$)|>|\||:{3}|[-+*]\s+\S|1[.)]\s+\S)/', $line) === 1
            || preg_match(self::THEMATIC_BREAK, $line) === 1
            || preg_match(self::HTML_BLOCK, $line) === 1
            || $this->literalBlockEnd($line) !== null
            || (str_contains($line, '|') && preg_match('/^[\s|:-]+$/', $line) === 1);
    }

    /**
     * Whether line $index, which follows a non-blank line, starts a new block.
     *
     * @param array<int, string> $lines
     * @param int $index
     */
    protected function startsBlock(array $lines, int $index): bool
    {
        $line = (string)preg_replace('/^(?: {0,3}> ?)++/', '', $lines[$index]);
        $previous = (string)preg_replace('/^(?: {0,3}> ?)++/', '', $lines[$index - 1]);

        return trim($line) === ''
            || ($line !== $lines[$index] && $previous === $lines[$index - 1])
            || (!$this->numberIsText && preg_match('/^\s*(?:[-+*]|\d{1,9}[.)])(?:\s|$)/', $line) === 1)
            || preg_match('/^\s*(?:#{1,6}\s|\[[^\]]+\]:\s*\S+\s*$)/', $previous) === 1
            || $this->interruptsParagraph($line);
    }

    /**
     * $converted, the conversion of Markdown line $markdown, with a trailing hard break (two or more
     * spaces) spelled the Djot way.
     */
    protected function hardBreak(string $markdown, string $converted): string
    {
        $eol = str_ends_with($markdown, "\r") ? "\r" : '';
        $markdown = substr($markdown, 0, strlen($markdown) - strlen($eol));
        $content = rtrim($markdown, ' ');
        if (
            strlen($markdown) - strlen($content) < 2
            || trim($content) === ''
            || str_ends_with($content, '\\')
            || $this->openCodeSpan !== null
            || $this->mayFollowStrayRun()
            || !str_ends_with($converted, '  ' . $eol)
        ) {
            return $converted;
        }

        return rtrim(substr($converted, 0, strlen($converted) - strlen($eol)), ' ') . '\\' . $eol;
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
            || preg_match(MarkdownBlocks::HTML_TAG_LINE, $line) === 1;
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
        while (
            $start < $lineCount && preg_match('/^\s*(?:\{(.*)\}\s*)?$/', $lines[$start], $match) === 1
            && (!isset($match[1]) || AttributeParser::isValid($match[1]))
        ) {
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
        if ($col > 3 || preg_match('/\G[-*+]([ \t]+)\[[ \txX]\](?:[ \t\r]|$)/', $line, $match, 0, $indent) !== 1) {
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
     * Djot takes any character in a task box, Markdown only a space or an x: `- [a] text` is a label there.
     */
    protected function escapeBoxLabel(string $line): string
    {
        $item = '/^(?:[ \t>]|[-*+][ \t]|\d{1,9}[.)][ \t]|\[\^[^\]\s]++\]:[ \t])*+(?<=[-*+] )\[([^ \txX])\](?=\s|$)/';
        if (preg_match($item, $line, $match) !== 1 || isset($this->referenceLabels[$this->definitionKeys($match[1])[0]])) {
            return $line;
        }
        $at = strlen($match[0]) - 3;

        return substr($line, 0, $at) . '\\' . substr($line, $at);
    }

    /**
     * Hold the braces of `{name}`, which Djot reads as attributes and drops, for their escaped form.
     *
     * Right after a span, link or code they are attributes that the author added to the Markdown.
     *
     * @param string $line
     * @param array<string, string> $protected
     * @param array<string, string> $source
     */
    protected function holdPlaceholderBraces(string $line, array &$protected, array &$source): string
    {
        if (!str_contains($line, '{') || $this->inlineLine <= $this->frontmatterLast) {
            return $line;
        }
        [$open, $close] = ["\x00BRACE0\x00", "\x00BRACE1\x00"];
        $protected += [$open => '\\{', $close => '\\}'];
        $source += [$open => '{', $close => '}'];
        $word = '[A-Za-z][\w:-]*+';
        // A run of `*` or `_` with text before it ends a span.
        $text = '[^\s*_(\["\']';

        return preg_replace_callback(
            '/<(?:[A-Za-z][A-Za-z0-9+.-]*+:|[^\s<>@]++@)[^\s<>]*+>(*SKIP)(*FAIL)'
            . '|(?<span>~~[^~]++~~|==[^=]++==|~[^~\s]++~|\^[^^\s]++\^)(?<attributes>\{[^{}]*+\})'
            . '|(?<![\]`\x00})\\\\]|' . $text . '[*_]|' . $text . '[*_]{2}|' . $text . '[*_]{3})'
            . '\{(?<text>[ \t]*+' . $word . '(?:[ \t]++' . $word . ')*+[ \t]*+)\}/',
            function (array $match) use ($open, $close, &$protected, &$source): string {
                return isset($match['text'])
                    ? $open . $match['text'] . $close
                    : $this->holdPlaceholderBraces($match['span'], $protected, $source) . $match['attributes'];
            },
            $line,
        ) ?? $line;
    }

    /**
     * Convert inline Markdown formatting to Djot
     */
    protected function convertInlineFormatting(string $line): string
    {
        // Protect inline code spans and backslash escapes from conversion
        $protected = [];
        $source = [];
        $line = $this->protectLiterals($line, $protected, $source);

        // An empty comment between two code spans only keeps them apart.
        if (!$this->trustedRawHtml && !$this->inlineLiteral) {
            $line = preg_replace('/(\x00CODE\d+\x00)<!--\s*-->(?=\x00CODE)/', '$1{}', $line) ?? $line;
        }

        // Djot has no pointy destination form. Remove the CommonMark wrapper
        // before its closing tag-shaped text can be mistaken for raw HTML.
        $line = preg_replace_callback(
            '/\]\(<([^>\n]*)>([ \t]+(?:"(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\'|\([^)]*\)))?\)/',
            fn (array $match): string => $match[1] === '' && $this->inlineLiteral ? $match[0] : ']('
                . str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $match[1])
                . ')'
                . (isset($match[2]) ? '{title=' . $this->quoteMarkdownTitle($this->restore($match[2], $source)) . '}' : ''),
            $line,
        ) ?? $line;

        if ($this->trustedRawHtml) {
            $line = preg_replace_callback(
                '/<!--[\s\S]*?-->|<\/?[A-Za-z][A-Za-z0-9-]*(?:\s[^>]*|\s*\/?)>/',
                function (array $match) use (&$protected, $source): string {
                    if (preg_match('/^<\/?(?:mark|ins|del|s|sup|sub|em|strong|b|i|code|kbd|samp|var)>$/i', $match[0]) === 1) {
                        return $match[0];
                    }
                    $placeholder = "\x00PROTECTED" . count($protected) . "\x00";
                    $protected[$placeholder] = $this->rawHtmlInline($this->restore($match[0], $source));

                    return $placeholder;
                },
                $line,
            ) ?? $line;
        }

        // A defined Markdown shortcut reference must stay a reference. Bare
        // `[label]` is a Djot span, so give the link its collapsed suffix.
        $collapse = function (array $match) use (&$source): string {
            $label = $this->restore($match[1], $source);

            return isset($this->referenceLabels[$this->definitionKeys($label)[0]])
                ? substr($match[0], 0, strlen($match[1]) + (int)strpos($match[0], '[') + 2) . '[' . $this->referenceMark($label, true, $source) . ']'
                : $match[0];
        };
        $line = preg_replace_callback('/(?<![!\]])\[([^\]\n]+)\](?:\[\]|(?![\[(:]))/', $collapse, $line) ?? $line;
        $line = preg_replace_callback('/!\[([^\]\n]+)\](?:\[\]|(?![\[(:]))/', $collapse, $line) ?? $line;

        $line = $this->holdPlaceholderBraces($line, $protected, $source);
        $line = preg_replace_callback('/\{_[^{}]+_\}/', static fn (array $match): string => BracedMarkup::escape($match[0]), $line) ?? $line;
        $line = $this->markEmphasis($line, $source);

        // Markdown character references represent characters, not authored
        // ampersand text. Decode them before emitting Djot source.
        $isTableRow = str_contains($line, '|') && preg_match('/^ {0,3}\[[^\]]+\]:/', $line) !== 1;
        $line = preg_replace_callback(
            '/&(?:#[0-9]+|#x[0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]+);/',
            function (array $match) use ($isTableRow): string {
                $text = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return $isTableRow && $text === '|' ? '\\|' : $this->escapeDecodedEntity($text);
            },
            $line,
        ) ?? $line;

        // Protect existing Djot syntax from double-conversion
        // Protect {-text-}, {=text=}, {^text^}, {~text~}
        $line = preg_replace_callback('/\{[-=^~][^}]+[-=^~]\}/', function ($match) use (&$protected) {
            $placeholder = "\x00PROTECTED" . count($protected) . "\x00";
            $protected[$placeholder] = BracedMarkup::escape($this->restore($match[0], $protected));

            return $placeholder;
        }, $line) ?? $line;

        // Convert ~~strikethrough~~ to {-strikethrough-} (Djot delete)
        $deletion = fn (array $match): string => BracedMarkup::escape('{-' . $match[1] . '-}', '{-' . $this->restore($match[1], $source) . '-}');
        $line = preg_replace_callback('/~~([^~]+)~~/', $deletion, $line) ?? $line;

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
        $line = preg_replace_callback('/<del>([^<]+)<\/del>/i', $deletion, $line) ?? $line;

        // <s>text</s> → {-text-} (HTML5 strikethrough)
        $line = preg_replace_callback('/<s>([^<]+)<\/s>/i', $deletion, $line) ?? $line;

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
        $line = preg_replace_callback(
            '/<code>([^<]+)<\/code>/i',
            fn (array $match): string => '`' . $this->restore($match[1], $source) . '`',
            $line,
        ) ?? $line;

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
            fn (array $matches): string => '[' . $matches[3] . ']{abbr="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $this->restore($matches[2], $source)) . '"}',
            $line,
        ) ?? $line;

        // <abbr>text</abbr> → [text]{abbr}
        $line = preg_replace('/<abbr>([^<]+)<\/abbr>/i', '[$1]{abbr}', $line) ?? $line;

        // <dfn title="...">text</dfn> → [text]{dfn="..."}
        $line = preg_replace_callback(
            '/<dfn\s+title=(["\'])(.*?)\1\s*>([^<]+)<\/dfn>/i',
            fn (array $matches): string => '[' . $matches[3] . ']{dfn="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $this->restore($matches[2], $source)) . '"}',
            $line,
        ) ?? $line;

        // <dfn>text</dfn> → [text]{dfn}
        $line = preg_replace('/<dfn>([^<]+)<\/dfn>/i', '[$1]{dfn}', $line) ?? $line;

        // Convert $$math$$ to $$`math` (Djot display math) - must come before inline
        $line = preg_replace_callback(
            '/\$\$([^$]+)\$\$/',
            fn (array $match): string => '$$`' . $this->restore($match[1], $source) . '`',
            $line,
        ) ?? $line;

        // Convert $math$ to $`math` (Djot inline math)
        // Only match $...$ that looks like math (not currency)
        $line = preg_replace_callback('/\$([^$\s][^$]*[^$\s]|\S)\$/', function ($match) use ($source) {
            // Skip if it looks like currency ($5, $100)
            if (preg_match('/^\d/', $match[1])) {
                return $match[0];
            }

            return '$`' . $this->restore($match[1], $source) . '`';
        }, $line) ?? $line;

        return strtr($line, $protected);
    }

    /**
     * Replace each run of `*` or `_` with a mark that keeps what CommonMark lets it be.
     *
     * @param string $line
     * @param array<string, string> $source Markdown text by placeholder
     */
    protected function markEmphasis(string $line, array &$source): string
    {
        if (preg_match('/<\/(?:em|i|strong|b)>/i', $line) === 1) {
            $this->taggedParagraphs[$this->emphasisParagraph] = true;
        }
        // The rest of a `:::` line is the name of a div.
        if (strpbrk($line, '*_[]') === false || preg_match('/^[\s>]*:{3}/', $line) === 1) {
            return str_replace(self::LINK_END, '', $line);
        }
        if (preg_match('/^[\s>]*(?:(?:[-+]|\d{1,9}[.)])\s+)*+\*[ \t]*\*[ \t]*\*[*\s]*$/', $line) === 1) {
            // A thematic break
            $this->emphasisParagraph++;

            return $line;
        }

        $space = '[\s\p{Z}]';
        // Placeholders stand for markup and escapes, which start and end with punctuation.
        $punctuation = '[\p{P}\p{S}\x00]';
        // Reference and footnote labels, autolinks, symbols and attributes stay as they are.
        $pattern = '/(?<literal>\]\[\x00REF\d+\x00[^\]]*+\]|\[\^[^\[\]\s]++\]|<(?:[A-Za-z][A-Za-z0-9+.-]*+:|[^\s<>@]++@)[^\s<>]*+>'
            . '|:[a-zA-Z0-9_+-]++:|\{[ \t]*+[.#][^{}]*+\}|\{[^{}"]*+="[^{}]*+\})'
            . '|(?<url>\bhttps?:\/\/(?:(?!\\\\$)[^\s<>|*\x00()\[\]]|\([^\s<>|*\x00()\[\]]*+\))+(?<![?!.,:;_~\'"]))'
            . '|(?<tag><\/?[A-Za-z][A-Za-z0-9-]*+(?:\s(?:[^<>"\']|"[^"]*+"|\'[^\']*+\')*+)?\/?>)'
            . '|(?<pipe>\|)'
            . '|(?:(?:^|(?<=' . $space . '))(?<spaceBefore>)|(?<=' . $punctuation . ')(?<punctuationBefore>)|)(?<run>\*++|_++)'
            // A backslash at the end is a line break.
            . '(?:(?=\\\\?$|' . $space . ')(?<spaceAfter>)|(?=' . $punctuation . ')(?<punctuationAfter>)|)/';
        $flags = PREG_SET_ORDER | PREG_OFFSET_CAPTURE;
        $tokens = [];
        if (preg_match_all($pattern . 'u', $line, $tokens, $flags) === false) {
            preg_match_all($pattern, $line, $tokens, $flags);
        }
        $isTableRow = preg_match('/^[\s>*+-]*\|/', $line) === 1;
        $has = static fn (array $token, string $name): bool => ($token[$name][1] ?? -1) !== -1;

        $result = '';
        $end = 0;
        $brackets = $this->openBrackets;
        foreach ($tokens as $token) {
            [$text, $at] = $token[0];
            $between = substr($line, $end, $at - $end);
            $result .= $between;
            $end = $at + strlen($text);
            $brackets = $this->countOpenBrackets($between, $brackets);
            $this->collectLinkTexts($between);
            if ($has($token, 'url')) {
                $before = $at === 0 ? '' : $line[$at - 1];
                $isLink = $brackets === 0 && ($before === '' || ctype_space($before) || ($before === '(' && ($at < 2 || $line[$at - 2] !== ']')));
                $result .= str_contains($text, '_') ? $this->emphasisMark($isLink ? '<' : '', $text, false, false, 'x', 'x', $source) : $text;
            } elseif ($has($token, 'tag')) {
                $result .= preg_replace_callback(
                    '/\*+|_+/',
                    function (array $run) use (&$source): string {
                        return $this->emphasisMark($run[0][0], $run[0], false, false, 'x', 'x', $source);
                    },
                    $text,
                );
            } elseif ($has($token, 'run')) {
                $before = $has($token, 'spaceBefore') ? ' ' : $line[$at - 1];
                $after = $has($token, 'spaceAfter') ? ' ' : $line[$end];
                $isLeft = $after !== ' '
                    && (!$has($token, 'punctuationAfter') || $before === ' ' || $has($token, 'punctuationBefore'));
                $isRight = $before !== ' '
                    && (!$has($token, 'punctuationBefore') || $after === ' ' || $has($token, 'punctuationAfter'));
                $isStar = $text[0] === '*';
                // Djot looks at the backslash of a line break.
                $isBeforeBreak = $after === ' ' && $end + 3 >= strlen($line) && in_array(rtrim(substr($line, $end), "\r"), ['\\', '  '], true);
                $result .= $this->emphasisMark(
                    $text[0],
                    $text,
                    $isLeft && ($isStar || !$isRight || $has($token, 'punctuationBefore')),
                    $isRight && ($isStar || !$isLeft || $has($token, 'punctuationAfter')),
                    $before,
                    $isBeforeBreak ? '\\' : $after,
                    $source,
                );
            } else {
                $result .= $text;
                if ($has($token, 'literal')) {
                    $brackets = $this->countOpenBrackets($text, $brackets);
                    if ($text[0] === ']') {
                        $this->collectLinkTexts(self::LINK_END . ']');
                    }
                } elseif ($isTableRow) {
                    $this->emphasisParagraph++;
                }
            }
        }

        $rest = substr($line, $end);
        $this->collectLinkTexts($rest);

        return str_replace(self::LINK_END, '', $result . $rest);
    }

    /**
     * Follow the brackets in $text, which holds no runs, and note the runs between those of a link.
     */
    protected function collectLinkTexts(string $text): void
    {
        if ($this->linkParagraph !== $this->emphasisParagraph) {
            $this->linkParagraph = $this->emphasisParagraph;
            $this->linkOpeners = [];
            $this->linkOuters = 0;
        }
        if (strpbrk($text, '[]') === false) {
            return;
        }
        $next = count($this->emphasisRuns);
        preg_match_all('/!?\[|(?:\x00LINK0\x00)?\]/', $text, $brackets);
        foreach ($brackets[0] as $bracket) {
            if (str_ends_with($bracket, '[')) {
                $this->linkOpeners[] = [$next, $bracket !== '['];

                continue;
            }
            $opener = array_pop($this->linkOpeners);
            $depth = count($this->linkOpeners);
            if ($opener !== null && $bracket !== ']' && ($opener[1] || $depth >= $this->linkOuters)) {
                if ($opener[0] < $next) {
                    $this->linkTexts[$this->emphasisParagraph][] = [$opener[0], $next];
                }
                // A link cannot hold another one.
                $this->linkOuters = $opener[1] ? $this->linkOuters : $depth;
            }
            $this->linkOuters = min($this->linkOuters, $depth);
        }
    }

    /**
     * @param string $char `*`, `_`, `<` for a URL that can be an autolink, or empty for another URL
     * @param string $text
     * @param bool $open
     * @param bool $close
     * @param string $before The character before, a space at the start of a line
     * @param string $after
     * @param array<string, string> $source
     */
    protected function emphasisMark(string $char, string $text, bool $open, bool $close, string $before, string $after, array &$source): string
    {
        $mark = "\x00EM" . count($this->emphasisRuns) . "\x00";
        $source[$mark] = $text;
        $this->emphasisRuns[] = [
            'char' => $char,
            'text' => $text,
            'paragraph' => $this->emphasisParagraph,
            'open' => $open,
            'close' => $close,
            'before' => $before,
            'after' => $after,
        ];

        return $mark;
    }

    /**
     * Write the marks of markEmphasis() as Djot: `_` and `*` where CommonMark has emphasis, else text.
     */
    protected function resolveEmphasis(string $djot, bool $escape): string
    {
        if (!str_contains($djot, "\x00EM") || preg_match_all('/\x00EM(\d+)\x00/', $djot, $matches) < 1) {
            return $djot;
        }
        $paragraphs = [];
        foreach ($matches[1] as $id) {
            $paragraphs[$this->emphasisRuns[(int)$id]['paragraph']][] = (int)$id;
        }
        $replacements = [];
        foreach ($paragraphs as $paragraph => $ids) {
            $replacements += $this->resolveParagraph($ids, $this->linkTexts[$paragraph] ?? [], $escape, isset($this->taggedParagraphs[$paragraph]));
        }

        return preg_replace_callback(
            '/\x00EM(\d+)\x00/',
            static fn (array $match): string => $replacements[(int)$match[1]] ?? '',
            $djot,
        ) ?? $djot;
    }

    /**
     * The Djot text of each run of a paragraph, by the "process emphasis" steps of CommonMark.
     *
     * @param array<int> $ids Indexes in $emphasisRuns, in document order
     * @param list<array{int, int}> $links The runs in link texts, see $linkTexts
     * @param bool $escape
     * @param bool $always Escape every run that could be markup, whatever else is in the paragraph
     *
     * @return array<int, string>
     */
    protected function resolveParagraph(array $ids, array $links, bool $escape, bool $always): array
    {
        $rest = $opens = $closes = $open = [];
        $pairs = 0;
        $next = 0;
        foreach ([...$links, [0, PHP_INT_MAX]] as [$start, $end]) {
            while (isset($ids[$next]) && $ids[$next] < $end) {
                $open[] = $ids[$next++];
            }
            $inside = [];
            while ($open !== [] && end($open) >= $start) {
                $inside[] = array_pop($open);
            }
            $this->pairRuns(array_reverse($inside), $rest, $opens, $closes, $pairs);
        }

        // Djot characters that a later run could close with
        $closers = ['*' => 0, '_' => 0];
        $endsWith = [];
        foreach (array_reverse($ids) as $id) {
            $endsWith[$id] = $closers;
            $run = $this->emphasisRuns[$id];
            foreach ($closes[$id] as [$mark]) {
                $closers[$mark]++;
            }
            // Each character of a run counts on its own in Djot, so one has a neighbor.
            if ($rest[$id] > 0 && ($run['before'] !== ' ' || $rest[$id] > 1)) {
                $closers[$run['char'] === '*' ? '*' : '_']++;
            }
        }

        $openers = $depth = ['*' => 0, '_' => 0];
        $braced = $result = [];
        foreach ($ids as $id) {
            ['char' => $char, 'text' => $text, 'before' => $before, 'after' => $after] = $this->emphasisRuns[$id];
            $djot = '';
            foreach ($closes[$id] as [$mark, $number]) {
                $djot .= $mark . (isset($braced[$number]) ? '}' : '');
                $depth[$mark]--;
            }
            if ($rest[$id] > 0) {
                $kind = $char === '*' ? '*' : '_';
                $isPart = $rest[$id] < strlen($text);
                $isUrl = $char !== '*' && $char !== '_';
                $canOpen = $after !== ' ' || $rest[$id] > 1;
                $canClose = $before !== ' ' || $rest[$id] > 1;
                $isMarkup = $escape && (
                    $isPart
                    || ($canOpen && ($always || $endsWith[$id][$kind] > 0))
                    || ($canClose && ($always || $openers[$kind] > 0))
                    || ($isUrl && substr_count($text, '_') > 1)
                );
                $djot .= match (true) {
                    !$isMarkup => $isUrl ? $text : str_repeat($char, $rest[$id]),
                    // The autolink extension would take a backslash as part of the URL.
                    $char === '<' => '<' . $text . '>',
                    $isUrl => str_replace('_', '\\_', $text),
                    default => str_repeat('\\' . $char, $rest[$id]),
                };
                if ($canOpen) {
                    $openers[$kind]++;
                }
            }
            $previous = '';
            foreach (array_reverse($opens[$id]) as [$mark, $number]) {
                // Bare, it would close the outer one.
                if ($depth[$mark] > 0 && $previous !== $mark && ($djot !== '' || $before !== ' ')) {
                    $braced[$number] = true;
                    $djot .= '{';
                }
                $djot .= $mark;
                $depth[$mark]++;
                $openers[$mark]++;
                $previous = $mark;
            }
            $result[$id] = $djot;
        }

        return $result;
    }

    /**
     * Pair the runs $ids, none of which is in a link text that the others are not in.
     *
     * @param array<int> $ids
     * @param array<int, int> $rest Characters of each run that are left as text
     * @param array<int, list<array{string, int}>> $opens Djot marker and number of each pair a run opens
     * @param array<int, list<array{string, int}>> $closes
     * @param int $pairs
     */
    protected function pairRuns(array $ids, array &$rest, array &$opens, array &$closes, int &$pairs): void
    {
        $stack = $bottoms = [];
        foreach ($ids as $id) {
            $run = $this->emphasisRuns[$id];
            $length = strlen($run['text']);
            $rest[$id] = $length;
            $opens[$id] = $closes[$id] = [];
            if ($run['close']) {
                // No opener before this one can match, as an earlier search has shown.
                $bottom = $run['char'] . ($run['open'] ? 'o' : 'c') . $length % 3;
                $at = count($stack) - 1;
                while ($rest[$id] > 0 && $at >= 0 && $stack[$at] >= ($bottoms[$bottom] ?? 0)) {
                    $opener = $stack[$at];
                    $other = $this->emphasisRuns[$opener];
                    $otherLength = strlen($other['text']);
                    if (
                        $other['char'] !== $run['char']
                        || (($run['open'] || $other['close']) && ($length + $otherLength) % 3 === 0 && $length % 3 !== 0)
                    ) {
                        $at--;

                        continue;
                    }
                    for ($top = count($stack) - 1; $top > $at; $top--) {
                        array_pop($stack);
                    }
                    $least = min($rest[$id], $rest[$opener]);
                    // `***a***` is strong outside, emphasis inside.
                    $isStrong = $least > 1 && ($rest[$id] !== 3 || $rest[$opener] !== 3);
                    $opens[$opener][] = $closes[$id][] = [$isStrong ? '*' : '_', $pairs++];
                    $used = $isStrong ? 2 : 1;
                    $rest[$id] -= $used;
                    $rest[$opener] -= $used;
                    if ($rest[$opener] === 0) {
                        array_pop($stack);
                        $at--;
                    }
                }
                if ($rest[$id] === $length) {
                    $bottoms[$bottom] = $id;
                }
            }
            if ($run['open'] && $rest[$id] > 0) {
                $stack[] = $id;
            }
        }
    }

    /**
     * Put back only the placeholders in $text; strtr() would prepare the whole map each time.
     *
     * @param string $text
     * @param array<string, string> $map
     */
    protected function restore(string $text, array $map): string
    {
        if (!str_contains($text, "\x00")) {
            return $text;
        }

        return preg_replace_callback(
            '/\x00[A-Z]+\d+\x00/',
            static fn (array $match): string => $map[$match[0]] ?? $match[0],
            $text,
        ) ?? $text;
    }

    /**
     * Convert line $index of $lines, whose text may already be trimmed to $text.
     *
     * @param array<int, string> $lines
     * @param int $index
     * @param string $text
     * @param bool $literal Whether the line may be code, so that nothing is escaped in it
     */
    protected function convertLine(array $lines, int $index, string $text, bool $literal): string
    {
        $this->inlineLine = $index;
        $this->inlineLiteral = $literal || preg_match(self::DEFINITION_LINE, $text) === 1;
        if (!isset($this->codeParagraphs[$index]) && str_contains($text, '`')) {
            $this->collectCodeRuns($lines, $index);
        }

        if ($index !== $this->bracketLine + 1 || ($this->openBrackets > 0 && $this->startsBlock($lines, $index))) {
            $this->openBrackets = 0;
        }
        $first = count($this->emphasisRuns);
        if (
            $this->inlineLiteral
            || $index !== $this->emphasisLine + 1
            || (($this->emphasisRuns[$first - 1]['paragraph'] ?? -1) === $this->emphasisParagraph && $this->startsBlock($lines, $index))
        ) {
            $this->emphasisParagraph++;
        }
        $converted = $this->convertInlineFormatting($text);
        $this->emphasisLine = $index;
        if ($this->inlineLiteral) {
            $converted = $this->resolveEmphasis($converted, false);
            $this->emphasisParagraph++;
        }
        // protectLiterals() counted the brackets outside code spans and escapes.
        $this->openBrackets = $this->bracketsAfterLine;
        $this->bracketLine = $index;

        // Moving a link title out of the parentheses can leave one word after the label, a Djot definition.
        $definition = '/^((?:[\s>]|(?:[*+-]|\d{1,9}[.)])(?=\s))*+)(?=\[(?!\^)[^\]]+\]:[ \t]+\S+\s*$)/';
        if (str_contains($converted, ']:') && preg_match($definition, $converted, $match) === 1 && preg_match($definition, $text) !== 1) {
            return $match[1] . '\\' . substr($converted, strlen($match[1]));
        }

        return $converted;
    }

    /**
     * Whether $line, at the same quote depth as $previous and without a list marker, continues a
     * paragraph that $previous ends in.
     */
    protected function continuesParagraph(string $line, string $previous): bool
    {
        $quotes = '/^(?: {0,3}>)+/';
        $prefix = preg_match($quotes, $line, $match) === 1 ? $match[0] : '';
        $before = preg_match($quotes, $previous, $match) === 1 ? $match[0] : '';
        if (
            substr_count($prefix, '>') !== substr_count($before, '>')
            || preg_match('/\G\s*(?:>|(?:[-+*]|\d{1,9}[.)])(?:\s|$))/', $line, $match, 0, strlen($prefix)) === 1
        ) {
            return false;
        }
        $text = (string)preg_replace('/^(?:[ \t]*(?:>|[-+*](?=\s)|\d{1,9}[.)](?=\s)))*+[ \t]*/', '', $previous);

        return trim($text) !== ''
            && preg_match(self::THEMATIC_BREAK, $previous) !== 1
            && preg_match('/^(?:[-+*]|\d{1,9}[.)])\s*$|^\[[^\]]+\]:/', $text) !== 1
            && !$this->startsHtmlBlock($text)
            && !$this->interruptsParagraph($text);
    }

    /**
     * Whether the quoted line $line continues a quote that $previous starts behind a list marker.
     */
    protected function continuesItemQuote(string $line, string $previous): bool
    {
        return ctype_space($line[0]) && preg_match('/^\s*(?:(?:[-+*]|\d{1,9}[.)])\s+)+>/', $previous) === 1;
    }

    /**
     * Unmatched `[` after $text, with $open of them before it.
     */
    protected function countOpenBrackets(string $text, int $open): int
    {
        if (strpbrk($text, '[]') === false) {
            return $open;
        }
        preg_match_all('/[\[\]]/', $text, $brackets);
        foreach ($brackets[0] as $bracket) {
            $open = $bracket === '[' ? $open + 1 : max(0, $open - 1);
        }

        return $open;
    }

    /**
     * Record the backtick runs from line $index up to the next blank line.
     *
     * @param array<int, string> $lines
     * @param int $index
     */
    protected function collectCodeRuns(array $lines, int $index): void
    {
        $this->codeRuns = [];
        $this->codeRunCursors = [];
        $this->unclearRuns = [];
        $this->strayRun = false;
        $this->codeParagraphs = [];
        $paragraph = 0;
        $lineCount = count($lines);
        $end = $index;
        while ($end > 0 && str_contains($lines[$end - 1], '|')) {
            $end--;
        }
        $isTable = false;
        $quotes = '/^(?: {0,3}>)+/';
        $depth = $index > 0 && preg_match($quotes, $lines[$index - 1], $match) === 1 ? substr_count($match[0], '>') : 0;
        while ($end < $lineCount && trim($lines[$end]) !== '') {
            $isTable = $isTable || preg_match('/^(?=[^|]*\|)(?=[^-]*-)[\s>|:-]+$/', $lines[$end]) === 1;
            $end++;
        }
        $isHeading = false;
        for ($i = $index; $i < $end; $i++) {
            $afterHeading = $isHeading;
            $quote = preg_match($quotes, $lines[$i], $match) === 1 ? $match[0] : '';
            $text = substr($lines[$i], strlen($quote));
            $outerDepth = $depth;
            $depth = substr_count($quote, '>');
            // An empty quote line ends the paragraph like a heading does.
            $isHeading = trim($text) === '' || preg_match('/^\s*#{1,6}\s/', $text) === 1;
            if (
                $isHeading
                || $afterHeading
                || $depth > $outerDepth
                || ($isTable && str_contains($lines[$i], '|'))
                || preg_match('/^\s*(?:>|[-+*](?:\s|$)|\d{1,9}[.)](?:\s|$)|`{3}|~{3}|[-=_* \t]+$|<|\[[^\]]+\]:)/', $text) === 1
            ) {
                $paragraph++;
            }
            $this->codeParagraphs[$i] = $paragraph;
            preg_match_all('/`+/', $lines[$i], $runs);
            foreach ($runs[0] as $run) {
                $this->codeRuns[strlen($run)][] = $i;
            }
        }
    }

    protected function mayFollowStrayRun(): bool
    {
        return $this->strayRun && isset($this->codeParagraphs[$this->inlineLine]);
    }

    protected function mayBeIndentedCode(string $line): bool
    {
        return preg_match('/^(?:\s*(?:>|[-+*]|\d{1,9}[.)]|\[\^[^\]]+\]:))*(?: {4}| *\t)/', $line) === 1;
    }

    /**
     * Replace code spans and backslash escapes with placeholders.
     *
     * A backtick run that nothing closes is text in Markdown but opens a code span in Djot,
     * so it is escaped unless the line may be code.
     *
     * @param string $line
     * @param array<string, string> $protected Djot text by placeholder
     * @param array<string, string> $source Markdown text by placeholder
     */
    protected function protectLiterals(string $line, array &$protected, array &$source): string
    {
        $source[self::LINK_END] = '';
        $result = '';
        $offset = 0;
        $protect = static function (string $kind, string $djot, string $markdown) use (&$protected, &$source): string {
            $placeholder = "\x00" . $kind . count($protected) . "\x00";
            $protected[$placeholder] = $djot;
            $source[$placeholder] = $markdown;

            return $placeholder;
        };

        if ($this->openCodeSpan !== null) {
            [$closeLine, $length] = $this->openCodeSpan;
            if ($this->inlineLine < $closeLine) {
                $this->bracketsAfterLine = $this->openBrackets;

                return $protect('CODE', $line, $line);
            }
            $this->openCodeSpan = null;
            preg_match_all('/`+/', $line, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$run, $at]) {
                if (strlen($run) === $length) {
                    $offset = $at + $length;
                    $result = $protect('CODE', substr($line, 0, $offset), substr($line, 0, $offset));

                    break;
                }
            }
        }

        if (strpbrk($line, '\\`') === false && !str_contains($line, '](') && !str_contains($line, '][')) {
            $this->bracketsAfterLine = $this->countOpenBrackets(substr($line, $offset), $this->openBrackets);

            return $result . substr($line, $offset);
        }

        // Start offsets of the runs on this line by length, to find each closer without a rescan.
        $runs = [];
        preg_match_all('/`+/', $line, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            $runs[strlen($run)][] = $at;
        }
        $next = [];
        if (
            $offset === 0
            && preg_match('/^( {0,3}\[)(?!\^)((?:\\\\[^\]]|[^\[\]\\\\])*+)\]:/', $line, $match) === 1
            && str_contains($match[2], '`')
        ) {
            // The label of a definition stays as written, like the label of its references.
            $offset = strlen($match[0]) - 2;
            $result = $match[1] . $protect('PROTECTED', $match[2], $match[2]);
        }
        $openBrackets = $cellBrackets = $this->openBrackets;

        // Parentheses in pairs, up to two deep, belong to the destination.
        $part = '[^\s()<>\\\\]++|\\\\[()]?';
        $destination = '(?:' . $part . '|\((?:' . $part . '|\((?:' . $part . ')*+\))*+\))*+';
        $linkEnd = '\]\[[^\]]*\]|\]\((?:<[^<>]*>|' . $destination . ')(?:[ \t]+(?<title>"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'))?[ \t]*\)';
        // Without a pipe at the end, the line is no table row in Djot.
        $isTableRow = preg_match('/^[\s>*+-]*\|/', $line) === 1 && str_ends_with(rtrim($line), '|');
        // An attribute at the end would turn `::: [x](/u "t")` into a div.
        $keepTitle = $this->inlineLiteral || preg_match('/^(?:[\s>*+-]|\d{1,9}[.)])*+:{3}/', $line) === 1;
        while (preg_match('/\\\\[!-\/:-@\[-`{-~]|`+|' . $linkEnd . '/', $line, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$token, $at] = $match[0];
            $text = substr($line, $offset, $at - $offset);
            $result .= $text;
            $openBrackets = $this->countOpenBrackets($text, $openBrackets);
            $cell = $isTableRow ? strrchr($text, '|') : false;
            $cellBrackets = $this->countOpenBrackets($cell === false ? $text : $cell, $cell === false ? $cellBrackets : 0);
            if ($token[0] === ']') {
                // A reference label, destination or title is literal: no code span, no emphasis.
                // A pipe between the brackets and `)` ends the table cell, so there is no link.
                $isSplit = $isTableRow && ($cellBrackets === 0 || preg_match('/(?<!\\\\)\|/', $token) === 1);
                $literal = $token[1] === '(' && !$isSplit ? strpbrk($token, '`*_~=$"\'[') !== false : str_contains($token, '`');
                // A label without a definition may be the text of the next link, `[a][b](/u)`.
                $mark = $token[1] === '[' && $openBrackets > 0 && !$isSplit
                    && isset($this->firstDefinitions[$this->definitionKeys(substr($token, 2, -1))[0]])
                    && preg_match('/(?<!!)\[\^[^\[\]]*$/', $text) !== 1
                    ? $this->referenceMark(substr($token, 2, -1), false, $source)
                    : '';
                if ($token === '][]' && $openBrackets > 0) {
                    $offset = $at + 3;
                    $result .= $token;
                } elseif ($mark !== '' && !$literal) {
                    $offset = $at + strlen($token);
                    $result .= '][' . $mark . preg_replace_callback(
                        '/\\\\[!-\/:-@\[-`{-~]/',
                        fn (array $escape): string => $protect('PROTECTED', $escape[0], $escape[0]),
                        substr($token, 2),
                    );
                } elseif ($openBrackets === 0 || !$literal) {
                    $result .= $openBrackets > 0 && $token[1] === '(' && !$isSplit ? self::LINK_END . ']' : ']';
                    $offset = $at + 1;
                } elseif ($token[1] === '(') {
                    $offset = $at + strlen($token);
                    // A pointy destination and its title are rewritten in convertInlineFormatting().
                    $title = $token[2] === '<' || $keepTitle || $isSplit || $this->mayFollowStrayRun() ? null : $match['title'] ?? null;
                    $target = $title === null ? substr($token, 0, -1) : rtrim(substr($token, 0, $title[1] - $at));
                    $result .= ($isSplit ? '' : self::LINK_END) . preg_replace_callback(
                        $isSplit ? '/`+/' : '/\\\\[!-\/:-@\[-`{-~]|[`*_~=$\[]+/',
                        fn (array $run): string => $protect('PROTECTED', $run[0], $run[0]),
                        $target,
                    );
                    // Djot has no link title, so the title becomes an attribute.
                    $result .= $title === null
                        ? ')'
                        : $protect('PROTECTED', ')' . $this->titleAttribute($title[0]), substr($token, strlen($target)));
                } else {
                    $offset = $at + strlen($token);
                    $result .= substr($token, 0, 2) . $mark . $protect('PROTECTED', substr($token, 2, -1), substr($token, 2, -1)) . substr($token, -1);
                }
                $openBrackets = max(0, $openBrackets - 1);
                $cellBrackets = max(0, $cellBrackets - 1);

                continue;
            }
            $offset = $at + strlen($token);
            if ($token[0] === '\\') {
                $result .= $protect('PROTECTED', $token, $token);

                continue;
            }

            $length = strlen($token);
            $next[$length] ??= 0;
            while (isset($runs[$length][$next[$length]]) && $runs[$length][$next[$length]] < $offset) {
                $next[$length]++;
            }
            $close = $runs[$length][$next[$length]] ?? null;
            if ($close !== null) {
                $content = substr($line, $offset, $close - $offset);
                $offset = $close + $length;
                $markdown = $token . $content . $token;
                $result .= $protect('CODE', $token . $this->trimCodePadding($content) . $token, $markdown);

                continue;
            }

            $later = $this->closingLine($length);
            if ($this->inlineLiteral || $later === false) {
                $this->strayRun = true;
                $this->unclearRuns[$length] = true;
                $result .= $token;

                continue;
            }
            if ($later === null) {
                $result .= $protect('PROTECTED', str_repeat('\\`', $length), $token);

                continue;
            }
            $this->openCodeSpan = [$later, $length];
            $this->bracketsAfterLine = $openBrackets;
            $rest = substr($line, $at);

            return $result . $protect('CODE', $rest, $rest);
        }
        $this->bracketsAfterLine = $this->countOpenBrackets(substr($line, $offset), $openBrackets);

        return $result . substr($line, $offset);
    }

    /**
     * The later line that closes a run of $length, null if none does, false if that is unclear.
     */
    protected function closingLine(int $length): int|false|null
    {
        $paragraph = $this->codeParagraphs[$this->inlineLine] ?? null;
        if ($paragraph === null) {
            return false;
        }
        $at = $this->codeRunCursors[$length] ?? 0;
        while (isset($this->codeRuns[$length][$at]) && $this->codeRuns[$length][$at] <= $this->inlineLine) {
            $at++;
        }
        $this->codeRunCursors[$length] = $at;
        $line = $this->codeRuns[$length][$at] ?? null;
        if ($line !== null) {
            if ($this->codeParagraphs[$line] === $paragraph) {
                return $line;
            }
            $this->unclearRuns[$length] = true;

            return false;
        }

        // A run left alone earlier in the block may be what this one closes.
        return isset($this->unclearRuns[$length]) ? false : null;
    }

    /**
     * Markdown drops one space at each end of a padded code span; Djot only does next to a backtick.
     */
    protected function trimCodePadding(string $content): string
    {
        if (
            $this->inlineLiteral
            || !str_starts_with($content, ' ')
            || !str_ends_with($content, ' ')
            || trim($content, ' ') === ''
        ) {
            return $content;
        }
        if ($content[1] !== '`') {
            $content = substr($content, 1);
        }

        return $content[strlen($content) - 2] !== '`' ? substr($content, 0, -1) : $content;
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

    /**
     * A quoted Markdown link title as a Djot `{title=...}` attribute.
     */
    protected function titleAttribute(string $title): string
    {
        $title = $this->unescapeMarkdown(substr($title, 1, -1));

        if ($title === '') {
            return '';
        }

        // `\|` keeps a table cell together; a line break could end the paragraph.
        return '{title="' . str_replace(['\\', '"', '|', "\n", "\r"], ['\\\\', '\\"', '\\|', ' ', ' '], $title) . '"}';
    }

    /**
     * Decode escaped ASCII punctuation and character references, as Markdown does.
     */
    protected function unescapeMarkdown(string $text): string
    {
        return preg_replace_callback(
            '/\\\\[!-\/:-@\[-`{-~]|&(?:#[0-9]+|#x[0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]+);/',
            static fn (array $match): string => $match[0][0] === '\\'
                ? substr($match[0], 1)
                : html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $text,
        ) ?? $text;
    }

    protected function quoteMarkdownTitle(string $title): string
    {
        $title = trim($title);
        $title = substr($title, 1, -1);
        $title = preg_replace('/\\\\(.)/s', '$1', $title) ?? $title;

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $title) . '"';
    }

    /**
     * Whether $label, `[...]:` with its indentation, is a valid Markdown link label.
     */
    protected function validReferenceLabel(string $label): bool
    {
        $inner = substr(ltrim($label), 1, -2);

        return trim($inner) !== '' && preg_match('/^.{0,999}$/su', $inner) === 1 && preg_match('/^(?:\\\\.|[^\\\\\[\]])*$/s', $inner) === 1;
    }

    protected function normalizeReferenceLabel(string $label): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $label));
    }

    /**
     * Placeholder before the label of a reference, or in the empty brackets of a collapsed one, for
     * resolveReferences(). It is dropped where the Markdown source is restored.
     *
     * @param string $label
     * @param bool $collapsed
     * @param array<string, string> $source
     */
    protected function referenceMark(string $label, bool $collapsed, array &$source): string
    {
        if ($this->inlineLiteral) {
            return '';
        }
        [$key, $djot] = $this->definitionKeys($label);
        $mark = "\x00REF" . count($this->references) . "\x00";
        // Djot drops these characters from the text of a collapsed reference to look it up.
        $this->references[] = [$key, $collapsed ? $this->normalizeReferenceLabel(preg_replace('/[_*~^+={}`\[\]]/', '', $djot) ?? $djot) : null];
        $source[$mark] = '';

        return $mark;
    }

    /**
     * Write each reference with the label its definition has in Djot, which compares labels exactly.
     */
    protected function resolveReferences(string $djot): string
    {
        if ($this->references === []) {
            return $djot;
        }

        return preg_replace_callback(
            '/\x00REF(\d+)\x00([^\]\x00]*)/',
            function (array $match): string {
                [$key, $lookup] = $this->references[(int)$match[1]] ?? ['', null];
                $label = $this->normalizeReferenceLabel($lookup ?? $match[2]);
                $spellings = $this->labelSpellings[$key] ?? [];
                $defined = $this->definedLabels[$key][0] ?? (isset($spellings[$label]) ? $label : array_key_first($spellings));

                return $defined === null || (string)$defined === $label ? $match[2] : (string)$defined;
            },
            $djot,
        ) ?? $djot;
    }

    /**
     * @param string $label `[...]:` as written in Markdown
     * @param string $djot `[...]:` as written in Djot
     * @param string $url
     * @param string $attribute
     */
    protected function markDefined(string $label, string $djot, string $url, string $attribute): void
    {
        $key = $this->definitionKeys(substr(ltrim($label), 1, -2))[0];
        $this->definedLabels[$key] = [$this->normalizeReferenceLabel(substr(ltrim($djot), 1, -2)), $url, $attribute];
        $this->addSpelling($label, $djot);
    }

    /**
     * Destination and title attribute of the definition Markdown uses for a label that is defined again.
     * Null when Djot already knows this spelling; a new one is kept for references that could not be rewritten.
     *
     * @param string $label `[...]:` as written in Markdown
     * @param string $djot `[...]:` as written in Djot
     *
     * @return array{string, string}|null
     */
    protected function definitionAlias(string $label, string $djot): ?array
    {
        $key = $this->definitionKeys(substr(ltrim($label), 1, -2))[0];
        $spelling = $this->normalizeReferenceLabel(substr(ltrim($djot), 1, -2));
        if (
            !isset($this->definedLabels[$key]) || isset($this->labelSpellings[$key][$spelling])
            // Another Markdown label reads the same in Djot.
            || !isset($this->djotLabels[$this->definitionKeys(substr(ltrim($label), 1, -2))[1]])
        ) {
            return null;
        }
        $this->addSpelling($label, $djot);

        return [$this->definedLabels[$key][1], $this->definedLabels[$key][2]];
    }

    /**
     * @param string $label `[...]:` as written in Markdown
     * @param string $djot `[...]:` as written in Djot
     */
    protected function addSpelling(string $label, string $djot): void
    {
        $key = $this->definitionKeys(substr(ltrim($label), 1, -2))[0];
        $this->labelSpellings[$key][$this->normalizeReferenceLabel(substr(ltrim($djot), 1, -2))] = true;
    }

    protected function collectReferenceLabels(string $markdown): void
    {
        $this->referenceLabels = [];
        $this->collectDefinitions($markdown);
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
            if ($fence === null && preg_match('/^(?:[\s>]|(?:[*+-]|\d{1,9}[.)])(?=\s))*+\[(?!\^[^\s\]]+\]:)([^\]]+)\]:/', $line, $match) === 1) {
                $this->referenceLabels[$this->definitionKeys($match[1])[0]] = true;
            }
        }
    }

    /**
     * Fill $firstDefinitions and $djotLabels. Only lines in a closed top-level fence are surely no
     * definitions, and after an indented fence line, which may sit in a list item, no fence is sure.
     */
    protected function collectDefinitions(string $markdown): void
    {
        $fence = null;
        $isSure = true;
        $fenced = [];
        $labels = [];
        foreach (explode("\n", $markdown) as $index => $line) {
            if ($fence === null && preg_match('/^( {0,3})(`{3,}(?=[^`]*$)|~{3,})/', $line, $match) === 1) {
                $isSure = $isSure && $match[1] === '';
                $fence = $isSure ? $match[2] : null;
            } elseif (
                $fence !== null && preg_match('/^ {0,3}(`{3,}|~{3,})\s*$/', $line, $match) === 1
                && str_starts_with($match[1], $fence)
            ) {
                $fence = null;
                $fenced = [];
            } elseif (preg_match('/^(?:[\s>*+-]|\d{1,9}[.)])*+\[((?:\\\\.|[^\]\\\\])++)\]:/', $line, $match) === 1) {
                if ($fence === null) {
                    $labels[$index] = $match[1];
                } else {
                    $fenced[$index] = $match[1];
                }
            }
        }
        $this->firstDefinitions = [];
        $this->djotLabels = [];
        foreach ($labels + $fenced as $index => $label) {
            [$key, $djot] = $this->definitionKeys($label);
            $this->firstDefinitions[$key] ??= $index;
            $isShared = array_key_exists($djot, $this->djotLabels) && $this->djotLabels[$djot] !== $key;
            $this->djotLabels[$djot] = $isShared ? null : $key;
        }
    }

    /**
     * Whether the definition of $label on line $index is the one Markdown uses, false when an earlier
     * one is, null when that is unclear or Djot reads the label differently.
     */
    protected function isFirstDefinition(string $label, int $index): ?bool
    {
        [$key, $djot] = $this->definitionKeys($label);
        if (isset($this->definedLabels[$key])) {
            return false;
        }

        // Djot ends a label at the first `]`, escaped or not.
        return !str_contains($label, ']') && ($this->firstDefinitions[$key] ?? -1) === $index && ($this->djotLabels[$djot] ?? null) === $key
            ? true
            : null;
    }

    /**
     * The label as Markdown compares it and as it reads in Djot, where character references are decoded.
     *
     * @return array{string, string}
     */
    protected function definitionKeys(string $label): array
    {
        $decoded = preg_replace_callback(
            '/\\\\.|&(?:#[0-9]+|#x[0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]+);/s',
            fn (array $match): string => $match[0][0] === '\\'
                ? $match[0]
                : $this->escapeDecodedEntity(html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            $label,
        ) ?? $label;

        $source = $this->normalizeReferenceLabel($label);

        // Djot compares labels with their case.
        return [
            'm ' . (function_exists('mb_convert_case') ? mb_convert_case($source, MB_CASE_FOLD, 'UTF-8') : strtolower($source)),
            $this->normalizeReferenceLabel($decoded),
        ];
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
