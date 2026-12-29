<?php

declare(strict_types=1);

namespace Djot\Parser;

use Closure;
use Djot\Exception\ParseException;
use Djot\Exception\ParseWarning;
use Djot\Node\Block\BlockQuote;
use Djot\Node\Block\Caption;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Comment;
use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\DefinitionTerm;
use Djot\Node\Block\Div;
use Djot\Node\Block\Figure;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\Heading;
use Djot\Node\Block\LineBlock;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\RawBlock;
use Djot\Node\Block\Table;
use Djot\Node\Block\TableCell;
use Djot\Node\Block\TableRow;
use Djot\Node\Block\ThematicBreak;
use Djot\Node\Document;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\Block\FencedBlockParser;
use Djot\Parser\Block\ListParser;
use Djot\Parser\Block\TableParser;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Renderer\HeadingIdTracker;
use Djot\Util\CycleCollection;
use Djot\Util\StringUtil;
use ReflectionMethod;

/**
 * Block-level parser for Djot
 */
class BlockParser
{
    /**
     * Lines and bytes of probe views, nested probes included, that one outermost list item or
     * definition may build; past them the lazy-line tracker decides there, as before probes.
     * Views are charged before they are built, so no shifted copy outgrows the budget.
     *
     * @var int
     */
    protected const LAZY_PROBE_MAX_LINES = 512;

    /**
     * @var int
     */
    protected const LAZY_PROBE_MAX_BYTES = 32768;

    /**
     * Non-letter first (post-indent) characters that can begin a built-in block
     * construct: headings (#), bullet/ordered lists (-*+, digits, parenthesized),
     * thematic breaks (-*), block quotes (>), fenced code/div/raw/comment (` ~ %),
     * tables and line blocks (|), captions (^), footnote/reference defs ([),
     * abbreviations (*), divs/definition lists (:), and block attributes ({).
     *
     * Letters are handled separately in parseBlocksImpl() because they only begin a
     * block when shaped like an alphabetic/roman ordered-list marker. A line whose
     * first non-blank character is neither in this set nor such a marker can only be
     * a paragraph. Keep this in sync with the probes in parseBlocksImpl().
     *
     * @var string
     */
    private const BLOCK_MARKER_CHARS = '#>-*+~`|^[%:({0123456789';

    /**
     * Neutral starting point for incremental brace scanning.
     *
     * @var array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool}
     */
    private const INITIAL_BRACE_STATE = ['depth' => 0, 'inQuote' => false, 'quoteChar' => '', 'pendingEscape' => false];

    /**
     * A heading line: 1-6 `#` and then spaces (never a tab) or the line end.
     * The body scanners use it too, so they open a heading exactly where tryParseHeading() does.
     *
     * @var string
     */
    private const HEADING_PATTERN = '/^[ ]{0,3}(#{1,6})(?:[ \t]+(.*))?$/';

    /**
     * Maximum block-container nesting depth. Every level of blockquote / div /
     * list / footnote recurses through parseBlocks(), so unbounded nesting (e.g.
     * `> ` repeated thousands of times) exhausts the stack or memory. Past this
     * depth, container content is emitted as a literal paragraph instead of
     * recursing. Far above any real document; only adversarial input reaches it.
     *
     * @var int
     */
    private const MAX_NESTING_DEPTH = 200;

    private int $nestingDepth = 0;

    /**
     * Line index of row 0 while tryParseTable() parses a dedented slice of its rows.
     */
    private int $tableLineOffset = 0;

    /**
     * Source line map of the lines parseBlocksImpl() is parsing, for block parsers that take none.
     *
     * @var array<int>|null
     */
    private ?array $blockLineMap = null;

    /**
     * Source lines a paragraph or heading took as continuation lines, recorded only
     * while firstNonLazyLine() probes a container body.
     *
     * @var array<int, true>|null
     */
    private ?array $continuationLines = null;

    /**
     * The parser firstNonLazyLine() probes with; a probe that needs a probe of its own uses its own.
     */
    private ?self $lazyProbe = null;

    /**
     * Whether this probe parser met a line it cannot place lazy lines around.
     */
    private bool $probeUnsure = false;

    /**
     * The parser a probe parser works for.
     */
    private ?self $lazyProbeRoot = null;

    /**
     * Whether a list item or definition is being parsed, so a list or definition list starting
     * now is not the outermost one.
     */
    private bool $inLazyContainer = false;

    /**
     * Probe view lines and bytes the outermost list item or definition has spent so far.
     */
    private int $lazyProbeLines = 0;

    private int $lazyProbeBytes = 0;

    /**
     * Lists open around the line a probe parser is at.
     */
    private int $probeListDepth = 0;

    private bool $mayHaveTableRowspans = true;

    protected InlineParser $inlineParser;

    protected ListParser $listParser;

    protected TableParser $tableParser;

    protected FencedBlockParser $fencedBlockParser;

    private bool $collectingReferences = false;

    private int $referenceSourceLine = 0;

    /**
     * @var array<int, array{node: \Djot\Node\Inline\Link|\Djot\Node\Inline\Image, label: string, line: int, column: int}>
     */
    private array $deferredReferences = [];

    /**
     * @var array<string, \Djot\Parser\ReferenceDefinition>
     */
    protected array $references = [];

    /**
     * @var array<string, \Djot\Node\Block\Footnote>
     */
    protected array $footnotes = [];

    /**
     * @var array<array{string, \Djot\Exception\ParseWarning}>
     */
    protected array $undefinedFootnoteWarnings = [];

    /**
     * Abbreviation definitions: maps abbreviation text to its definition
     *
     * @var array<string, string>
     */
    protected array $abbreviations = [];

    /**
     * Pending block attributes to apply to next block
     *
     * @var array<string, string>
     */
    protected array $pendingAttributes = [];

    /**
     * Source lines for pending block attributes.
     *
     * @var array<string>
     */
    protected array $pendingAttributeSourceLines = [];

    /**
     * Whether to collect warnings during parsing
     */
    protected bool $collectWarnings = false;

    /**
     * Whether to throw on parse errors
     */
    protected bool $strictMode = false;

    /**
     * Collected warnings during parsing
     *
     * @var array<\Djot\Exception\ParseWarning>
     */
    protected array $warnings = [];

    /**
     * References that have been used (for validation)
     * Only populated when collectWarnings is true
     *
     * @var array<string, int> Maps reference label to line where used
     */
    protected array $usedReferences = [];

    /**
     * Anchor links found during parsing (for validation)
     * Only populated when collectWarnings is true
     *
     * @var array<array{fragment: string, line: int, column: int}>
     */
    protected array $anchorLinks = [];

    /**
     * Heading IDs generated during heading reference extraction
     * Used for anchor link validation
     *
     * @var array<string, true>
     */
    protected array $headingIds = [];

    /**
     * Current line offset for nested parsing (0-indexed internally, 1-indexed for errors)
     */
    protected int $lineOffset = 0;

    /**
     * @var array<string>
     */
    protected array $sourceLines = [];

    /**
     * @var array<int, int>
     */
    protected array $warningColumnCursors = [];

    /**
     * The table cell whose inlines are being parsed: the text its offsets hold for, per source
     * line the byte offset where it starts and its escaped pipes, and per line the escape walk
     * (last mapped cell offset, its source offset, next escaped pipe, escaped pipes left).
     * Saved and restored around each cell parse, so a nested parse never sees an outer cell.
     *
     * Lines where a warning fell back to the marker search keep that search. Each start also
     * holds where the cell ends, and columns caches each line's results by fallback column and marker,
     * so a position visited twice gets the same column without moving the search on.
     *
     * @var array{id: int, text: string, starts: array<int, array{int, int, int}>, walk: array<int, array{int, int, int, int}>, claimed: bool, searched: array<int, true>, columns: array<int, array<string, int>>}|null
     */
    protected ?array $tableCellFrame = null;

    protected int $tableCellFrameIds = 0;

    /**
     * Whether sourceWarningColumn() is this class's own, resolved on first use.
     */
    private ?bool $defaultWarningColumns = null;

    /**
     * Custom block patterns: array of [pattern => callback]
     * Callback receives (array $lines, int $startIndex, Node $parent, BlockParser $parser)
     * and should return number of lines consumed, or null if not matched
     *
     * @var array<string, callable(array<string>, int, \Djot\Node\Node, self): ?int>
     */
    protected array $customBlockPatterns = [];

    /**
     * When true, a top-level block element (lists, blockquotes, headings,
     * tables, thematic breaks, and code/div/comment fences) may interrupt a
     * paragraph without a preceding blank line. This is the behavior the
     * now-deprecated significantNewlines flag exposed for the top level; it
     * also governs the lone-marker rule.
     */
    protected bool $blocksInterruptParagraphs = false;

    /**
     * When true, indentation alone can introduce nested blocks inside list items
     * without enabling global paragraph interruption.
     *
     * @deprecated Broad deprecated lever superseded by the two granular levers
     *   blocksInterruptParagraphs (non-list blocks) and nestedListsWithoutBlankLine (sublists).
     */
    protected bool $nestedBlocksInLists = false;

    /**
     * When true, indentation alone can introduce a nested *list* inside a list
     * item without a blank line, while every other block type stays
     * spec-strict. Focused successor to the deprecated nestedBlocksInLists.
     */
    protected bool $nestedListsWithoutBlankLine = false;

    /**
     * Optional heading-id transform, mirrored from the renderer's
     * HeadingIdTracker so parser-side id computation (heading reference
     * resolution) matches the rendered ids. Set by AsciiHeadingIdsExtension.
     *
     * @var \Closure|null
     * @phpstan-var (\Closure(string): string)|null
     */
    protected ?Closure $headingIdTransformer = null;

    /**
     * When true, block nodes are stamped with a `data-source-line` attribute
     * holding the 1-based source line where the block started. Opt-in (default
     * off): used by editor live-preview to sync scroll to the source textarea.
     * Off by default so normal rendering output is unchanged.
     *
     * @var bool
     */
    protected bool $trackSourceLines = false;

    /**
     * The list item whose body is being parsed, and the line indexes where its
     * direct child blocks start.
     *
     * @var array{item: \Djot\Node\Block\ListItem, starts: array<int, true>}|null
     */
    private ?array $itemBlockStarts = null;

    /**
     * The definition body being parsed: the depth of its own blocks, its lines, the lines
     * with one space of definition indent stripped, the index of a last line that may become
     * the dd attributes (or null), and whether it ended as a standalone attribute line.
     *
     * @var array{depth: int, lines: array<string>, raw: array<string>, last: int|null, trailing: bool}|null
     */
    private ?array $definitionBody = null;

    public function __construct(
        bool $collectWarnings = false,
        bool $strictMode = false,
        bool $significantNewlines = false,
        bool $nestedBlocksInLists = false,
        bool $blocksInterruptParagraphs = false,
        bool $nestedListsWithoutBlankLine = false,
        bool $trackSourceLines = false,
    ) {
        $this->collectWarnings = $collectWarnings;
        $this->strictMode = $strictMode;
        // significantNewlines is the deprecated union of blocksInterruptParagraphs
        // and nestedListsWithoutBlankLine (NOT the broad nestedBlocksInLists).
        $this->blocksInterruptParagraphs = $blocksInterruptParagraphs || $significantNewlines;
        $this->nestedBlocksInLists = $nestedBlocksInLists;
        $this->nestedListsWithoutBlankLine = $nestedListsWithoutBlankLine || $significantNewlines;
        $this->trackSourceLines = $trackSourceLines;
        $this->inlineParser = new InlineParser($this);
        $this->listParser = new ListParser();
        $this->tableParser = new TableParser();
        $this->fencedBlockParser = new FencedBlockParser();
    }

    /**
     * Set the optional heading-id transform used by the heading-reference
     * resolution pass, so parser-computed ids match the renderer's. Set by
     * AsciiHeadingIdsExtension to keep ids and `[Heading][]` links in parity.
     *
     * @param \Closure(string): string|null $transformer
     */
    public function setHeadingIdTransformer(?Closure $transformer): void
    {
        $this->headingIdTransformer = $transformer;
    }

    /**
     * Enable or disable significant newlines mode.
     *
     * @deprecated Use setBlocksInterruptParagraphs() and/or
     *   setNestedListsWithoutBlankLine(). significantNewlines is the union of both.
     */
    public function setSignificantNewlines(bool $value): self
    {
        $this->blocksInterruptParagraphs = $value;
        $this->nestedListsWithoutBlankLine = $value;

        return $this;
    }

    /**
     * Check if significant newlines mode is enabled.
     *
     * @deprecated Use getBlocksInterruptParagraphs() / getNestedListsWithoutBlankLine().
     *   Returns the top-level interruption bit for backward compatibility.
     */
    public function getSignificantNewlines(): bool
    {
        return $this->blocksInterruptParagraphs;
    }

    /**
     * Enable or disable top-level paragraph interruption by block elements.
     */
    public function setBlocksInterruptParagraphs(bool $value): self
    {
        $this->blocksInterruptParagraphs = $value;

        return $this;
    }

    /**
     * Check if top-level paragraph interruption is enabled.
     */
    public function getBlocksInterruptParagraphs(): bool
    {
        return $this->blocksInterruptParagraphs;
    }

    /**
     * Enable or disable nested blocks in list items without blank lines.
     *
     * @deprecated Broad nesting of all block types in list items. Prefer setBlocksInterruptParagraphs() (non-list blocks) and/or setNestedListsWithoutBlankLine() (sublists).
     */
    public function setNestedBlocksInLists(bool $value): self
    {
        $this->nestedBlocksInLists = $value;

        return $this;
    }

    /**
     * Check if nested blocks in list items are enabled.
     *
     * @deprecated Prefer getBlocksInterruptParagraphs() / getNestedListsWithoutBlankLine().
     */
    public function getNestedBlocksInLists(): bool
    {
        return $this->nestedBlocksInLists;
    }

    /**
     * Enable or disable nested lists in list items without blank lines.
     */
    public function setNestedListsWithoutBlankLine(bool $value): self
    {
        $this->nestedListsWithoutBlankLine = $value;

        return $this;
    }

    /**
     * Check if nested lists in list items without blank lines are enabled.
     */
    public function getNestedListsWithoutBlankLine(): bool
    {
        return $this->nestedListsWithoutBlankLine;
    }

    /**
     * Register a custom block pattern
     *
     * The pattern should match the first line of the block.
     * The callback receives the full lines array, start index, parent node, and parser,
     * and should return the number of lines consumed (or null if not a match).
     *
     * Example - :::spoiler blocks:
     * ```php
     * $parser->addBlockPattern('/^:::spoiler\s*$/', function($lines, $start, $parent, $parser) {
     *     $endPattern = '/^:::\s*$/';
     *     $content = [];
     *     $i = $start + 1;
     *     while ($i < count($lines) && !preg_match($endPattern, $lines[$i])) {
     *         $content[] = $lines[$i];
     *         $i++;
     *     }
     *     $div = new Div();
     *     $div->setAttribute('class', 'spoiler');
     *     // Parse content inside
     *     $parser->parseBlockContent($div, $content);
     *     $parent->appendChild($div);
     *     return $i - $start + 1; // +1 for closing :::
     * });
     * ```
     *
     * Example - custom admonitions:
     * ```php
     * $parser->addBlockPattern('/^!!!\s*(note|warning|danger)\s*$/', function($lines, $start, $parent, $parser) {
     *     $type = trim(substr($lines[$start], 3));
     *     $content = [];
     *     $i = $start + 1;
     *     while ($i < count($lines) && preg_match('/^\s+/', $lines[$i])) {
     *         $content[] = ltrim($lines[$i]);
     *         $i++;
     *     }
     *     $div = new Div();
     *     $div->setAttribute('class', 'admonition ' . $type);
     *     $parser->parseBlockContent($div, $content);
     *     $parent->appendChild($div);
     *     return $i - $start;
     * });
     * ```
     *
     * @param string $pattern Regex pattern to match the first line
     * @param callable(array<string>, int, \Djot\Node\Node, self): ?int $callback
     */
    public function addBlockPattern(string $pattern, callable $callback): void
    {
        $this->customBlockPatterns[$pattern] = $callback;
    }

    /**
     * Remove a custom block pattern
     */
    public function removeBlockPattern(string $pattern): void
    {
        unset($this->customBlockPatterns[$pattern]);
    }

    /**
     * Get all registered custom block patterns
     *
     * @return array<string, callable>
     */
    public function getBlockPatterns(): array
    {
        return $this->customBlockPatterns;
    }

    /**
     * Parse block content (for use in custom block callbacks)
     *
     * The extracted lines carry no positions in the original document, so
     * source-line tracking skips them (a null map would mis-stamp local
     * indices as document lines); the custom block node itself is still
     * stamped by the caller.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     */
    public function parseBlockContent(Node $parent, array $lines): void
    {
        $this->mayHaveTableRowspans = true;
        // Probe answers depend on the parser options, which may change between such calls.
        $this->lazyProbe = null;
        $this->inLazyContainer = false;
        $this->lazyProbeLines = 0;
        $this->lazyProbeBytes = 0;
        $this->parseBlocks($parent, $lines, 0, array_fill(0, count($lines), -1));
    }

    /**
     * Enable or disable warning collection
     */
    public function setCollectWarnings(bool $collect): self
    {
        $this->collectWarnings = $collect;

        return $this;
    }

    /**
     * Enable or disable strict mode
     */
    public function setStrictMode(bool $strict): self
    {
        $this->strictMode = $strict;

        return $this;
    }

    /**
     * Get collected warnings
     *
     * @return array<\Djot\Exception\ParseWarning>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Clear collected warnings
     */
    public function clearWarnings(): self
    {
        $this->warnings = [];

        return $this;
    }

    /**
     * Add a warning or throw exception in strict mode
     *
     * @throws \Djot\Exception\ParseException In strict mode for errors
     */
    protected function addWarning(
        string $message,
        int $line,
        int $column = 1,
        bool $isError = false,
        ?string $category = null,
        ?string $suggestion = null,
    ): void {
        // Convert from 0-indexed to 1-indexed for user-facing messages
        $line = $line + $this->lineOffset + 1;

        if ($isError && $this->strictMode) {
            throw new ParseException($message, $line, $column);
        }

        if ($this->collectWarnings) {
            $this->warnings[] = new ParseWarning($message, $line, $column, $category, $suggestion);
        }
    }

    protected function addSourceWarning(
        string $message,
        int $line,
        int $column = 1,
        ?string $category = null,
        ?string $suggestion = null,
    ): void {
        if ($this->collectWarnings) {
            $this->warnings[] = new ParseWarning($message, $line + 1, $column, $category, $suggestion);
        }
    }

    public function parse(string $input): Document
    {
        try {
            return CycleCollection::paused(fn () => $this->parseDocument($input));
        } finally {
            $this->collectingReferences = false;
            $this->deferredReferences = [];
        }
    }

    private function parseDocument(string $input): Document
    {
        $this->mayHaveTableRowspans = str_contains($input, '^');
        $this->lazyProbe = null;
        $this->lazyProbeLines = 0;
        $this->lazyProbeBytes = 0;
        $this->references = [];
        $this->collectingReferences = false;
        $this->deferredReferences = [];
        $this->footnotes = [];
        $this->undefinedFootnoteWarnings = [];
        $this->abbreviations = [];
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];
        $this->warnings = [];
        $this->usedReferences = [];
        $this->anchorLinks = [];
        $this->headingIds = [];
        $this->lineOffset = 0;
        $document = new Document();

        // Replace any NUL (U+0000) with the U+FFFD replacement character so a
        // control byte never reaches output (decided cross-impl behavior;
        // WHATWG-style). A raw NUL must never reach rendered output.
        if (str_contains($input, "\0")) {
            $input = str_replace("\0", "\u{FFFD}", $input);
        }

        $lines = $this->splitLines($input);
        $this->sourceLines = $lines;
        $this->inLazyContainer = false;
        $this->warningColumnCursors = [];
        $this->tableCellFrame = null;

        // Gate document-wide collectors by syntax family. The predicates only
        // skip impossible families; false positives merely retain the existing
        // authoritative pass.
        $hasReferenceDefinitions = preg_match(
            '/\[[^\]\r\n]+\]:(?:[ \t]+\S*)?[ \t]*(?:\r?\n|$)/',
            $input,
        ) === 1;
        $hasAbbreviations = str_contains($input, '*[');
        $hasImplicitHeadingReferences = preg_match('/\]\s*\[/', $input) === 1;
        $this->collectingReferences = $hasImplicitHeadingReferences || $this->collectWarnings;
        if ($hasReferenceDefinitions) {
            $this->extractReferences($lines);
        }
        if ($hasAbbreviations) {
            $this->extractAbbreviations($lines);
        }

        // Second pass: parse blocks
        $this->parseBlocks($document, $lines, 0);

        // Append footnotes section if any
        foreach ($this->footnotes as $footnote) {
            $document->appendChild($footnote);
        }

        // Apply explicit reference attributes before reserving IDs. Heading
        // labels then come from parsed nodes, including container content.
        if ($hasImplicitHeadingReferences || $this->collectWarnings) {
            $this->resolveDeferredReferences(false);
            $this->extractHeadingReferences($document);
        }
        $this->resolveDeferredReferences();
        $this->collectingReferences = false;

        // Validate references and anchor links if warnings are enabled
        if ($this->collectWarnings) {
            // A definition inside a container is parsed after earlier references.
            $resolved = [];
            foreach ($this->undefinedFootnoteWarnings as [$label, $warning]) {
                if (isset($this->footnotes[$label])) {
                    $resolved[spl_object_id($warning)] = true;
                }
            }
            if ($resolved !== []) {
                $this->warnings = array_values(array_filter(
                    $this->warnings,
                    static fn (ParseWarning $w): bool => !isset($resolved[spl_object_id($w)]),
                ));
            }
            $this->validateReferences();
            $this->validateAnchorLinks($document);
            usort(
                $this->warnings,
                static fn (ParseWarning $a, ParseWarning $b): int => [$a->getLine(), $a->getColumn()]
                    <=> [$b->getLine(), $b->getColumn()],
            );
        }

        // Store abbreviations on document for round-trip support
        if ($this->abbreviations !== []) {
            $document->setAbbreviations($this->abbreviations);
        }

        return $document;
    }

    /**
     * Collect definitions during block parsing and resolve reference nodes afterward.
     *
     * @param array<string> $lines
     */
    protected function extractReferences(array $lines): void
    {
        $this->collectingReferences = true;
    }

    /**
     * Extract abbreviation definitions from the document
     *
     * Syntax: *[ABBR]: Full Definition Text
     *
     * This is an extension feature inspired by PHP Markdown Extra.
     *
     * @param array<string> $lines
     */
    protected function extractAbbreviations(array $lines): void
    {
        $i = 0;
        $count = count($lines);

        while ($i < $count) {
            $line = $lines[$i];

            // Match abbreviation definition: *[abbr]: definition (requires whitespace after colon)
            if (preg_match('/^\*\[([^\]]+)\]:(?:[ \t]+(.*))?[ \t]*$/', $line, $matches)) {
                $abbr = $matches[1];
                $definition = trim($matches[2] ?? '');

                // Collect continuation lines (indented)
                $j = $i + 1;
                while ($j < $count) {
                    $nextLine = $lines[$j];
                    if (IndentationHelper::isBlankLine($nextLine)) {
                        break;
                    }
                    // Check if next line starts a new abbreviation definition
                    if (preg_match('/^\*\[([^\]]+)\]:(?=[ \t]|$)/', $nextLine)) {
                        break;
                    }
                    if ($this->startsNewBlock($nextLine)) {
                        break;
                    }
                    // Continuation line (indented)
                    if (preg_match('/^\s+(.+)$/', $nextLine, $contMatch)) {
                        $definition .= ' ' . $contMatch[1];
                        $j++;
                    } else {
                        break;
                    }
                }

                // Store the abbreviation (case-sensitive)
                $this->abbreviations[$abbr] = $definition;
                $i = $j;

                continue;
            }

            $i++;
        }
    }

    /**
     * Register implicit heading references from the parsed document.
     */
    protected function extractHeadingReferences(Document $document): void
    {
        $tracker = new HeadingIdTracker($this->headingIdTransformer);
        $tracker->reserveExplicitIds($document);

        /** @var array<string, string> $urlByLabel */
        $urlByLabel = [];
        $this->collectHeadingIds($document, $tracker, $urlByLabel);
        foreach ($urlByLabel as $label => $url) {
            // Explicit reference definitions take precedence over heading labels.
            if (!isset($this->references[$label])) {
                $this->references[$label] = new ReferenceDefinition($url);
            }
        }
    }

    /**
     * @param \Djot\Node\Node $node
     * @param \Djot\Renderer\HeadingIdTracker $tracker
     * @param array<string, string> $out
     */
    protected function collectHeadingIds(Node $node, HeadingIdTracker $tracker, array &$out): void
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Heading) {
                $id = $tracker->getIdForHeading($child);
                // Remember the renderer-visible id so `validateAnchorLinks`
                // doesn't flag valid links to deduped headings as broken.
                $this->headingIds[$id] = true;

                $plain = $tracker->getPlainText($child);
                $label = preg_replace('/\s+/', ' ', trim($plain)) ?? $plain;
                // The first heading with a label owns its reference; later
                // duplicates only receive deduplicated IDs.
                if (!isset($out[$label])) {
                    $out[$label] = '#' . $id;
                }

                continue;
            }
            $this->collectHeadingIds($child, $tracker, $out);
        }
    }

    /**
     * Recurse into block content, but cap nesting depth so pathologically
     * nested input degrades to literal text instead of overflowing the stack
     * (or exhausting memory). See MAX_NESTING_DEPTH.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     */
    protected function parseBlocks(Node $parent, array $lines, int $indent, ?array $lineMap = null): void
    {
        if ($this->nestingDepth >= self::MAX_NESTING_DEPTH) {
            $text = implode("\n", $lines);
            if ($this->continuationLines !== null) {
                // Past the depth cap every line is literal paragraph text.
                foreach (array_keys($lines) as $index) {
                    $this->continuationLines[$this->sourceLineFor($lineMap, $index)] = true;
                }
            }
            if (trim($text) !== '') {
                $paragraph = new Paragraph();
                $this->inlineParser->parse($paragraph, $text);
                $parent->appendChild($paragraph);
            }

            return;
        }

        $this->nestingDepth++;
        try {
            $this->parseBlocksImpl($parent, $lines, $indent, $lineMap);
        } finally {
            $this->nestingDepth--;
        }
        // Attributes with no block left in a container are dropped, not passed on (jgm/djot.js#175).
        if ($this->nestingDepth > 0) {
            $this->pendingAttributes = [];
            $this->pendingAttributeSourceLines = [];
        }
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     */
    private function parseBlocksImpl(Node $parent, array $lines, int $indent, ?array $lineMap): void
    {
        $outerLineMap = $this->blockLineMap;
        $this->blockLineMap = $lineMap;
        try {
            $this->parseBlockLines($parent, $lines, $indent, $lineMap);
        } finally {
            $this->blockLineMap = $outerLineMap;
        }
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     */
    private function parseBlockLines(Node $parent, array $lines, int $indent, ?array $lineMap): void
    {
        $i = 0;
        $count = count($lines);
        /** @var array<int, array<string>> $dedented */
        $dedented = [];

        while ($i < $count) {
            CycleCollection::checkpoint();
            $line = $lines[$i];

            // Skip blank lines
            if (IndentationHelper::isBlankLine($line)) {
                $this->pendingAttributes = [];
                $this->pendingAttributeSourceLines = [];
                $i++;

                continue;
            }

            if ($this->itemBlockStarts !== null && $this->itemBlockStarts['item'] === $parent) {
                $this->itemBlockStarts['starts'][$i] = true;
            }

            // Try to parse block attributes first
            $attrConsumed = $this->tryParseBlockAttributes($lines, $i);
            $lead = strspn($line, ' ');
            if ($attrConsumed === null && $lead > 0 && ($line[$lead] ?? '') === '{') {
                $attrConsumed = $this->tryParseBlockAttributes($this->dedentedLines($lines, $lead, $dedented), $i);
            }
            if ($attrConsumed !== null) {
                $this->probeUnsure = $this->continuationLines !== null;
                $i += $attrConsumed;

                continue;
            }

            // Source-line tracking (opt-in): remember where this block starts and
            // how many children the parent had, so newly appended blocks can be
            // stamped with `data-source-line` after the dispatch below.
            $blockStart = $i;
            $sourceLine = $this->sourceLineFor($lineMap, $blockStart);
            $childrenBefore = ($this->trackSourceLines && $sourceLine >= 0) ? count($parent->getChildren()) : -1;

            // Try custom block patterns first (before built-in syntax)
            $customConsumed = $this->tryCustomBlockPatterns($parent, $lines, $i);
            if ($customConsumed !== null) {
                $this->stampSourceLine($parent, $childrenBefore, $sourceLine);
                $i += $customConsumed;

                continue;
            }

            // Fast path: every built-in block construct begins with a fixed marker
            // character (after optional leading whitespace). If the first non-blank
            // character is none of them, the line can only be a paragraph, so skip
            // the probe chain below. Letters can begin alphabetic/roman ordered list
            // markers (a. / iv) / etc.), so a letter only enters the chain when it
            // matches that marker shape; plain prose words fall straight through.
            $marker = $line[strspn($line, " \t")] ?? '';
            if (
                $marker !== ''
                && !str_contains(self::BLOCK_MARKER_CHARS, $marker)
                && !($marker >= 'A' && preg_match('/^[ \t]*[A-Za-z]+[.)](?:\{[^{}]+\})?([ \t]|$)/', $line) === 1)
            ) {
                $consumedFast = $this->tryParseParagraph($parent, $lines, $i, $lineMap);
                $this->stampSourceLine($parent, $childrenBefore, $sourceLine);
                $i += $consumedFast;

                continue;
            }

            // Indentation before a block start is insignificant (djot syntax:
            // "Indentation is only significant for list item or footnote
            // nesting"), so parse these openers on the lines shifted left.
            if ($lead > 0 && str_contains('#>|:^[', $marker)) {
                // A heading reads its own indentation, so it needs no shifted copy of the lines.
                $view = $marker === '#' ? $lines : $this->dedentedLines($lines, $lead, $dedented);
                $consumed = match ($marker) {
                    '#' => $this->tryParseHeading($parent, $lines, $i),
                    '>' => $this->tryParseBlockQuote($parent, $view, $i, $lineMap),
                    '|' => $this->tryParseTable($parent, $view, $i),
                    ':' => $this->tryParseList($parent, $view, $i, $lineMap),
                    '[' => $this->tryParseFootnoteDefinition($view, $i, $parent, $lineMap),
                    default => $this->tryParseCaption($parent, $view, $i),
                };
                if ($consumed !== null) {
                    $this->stampSourceLine($parent, $childrenBefore, $sourceLine);
                    $i += $consumed;

                    continue;
                }
            }

            // Try to match block elements in order of precedence
            // Fenced comment must come before thematic break (%%% vs ---)
            // Comment and raw block must come before code block since ``` =format is a special case
            // Caption must come before paragraph to catch `^ caption text`
            $consumed = $this->tryParseFencedComment($parent, $lines, $i)
                ?? $this->tryParseComment($parent, $lines, $i, $lineMap)
                ?? $this->tryParseRawBlock($parent, $lines, $i)
                ?? $this->tryParseCodeBlock($parent, $lines, $i)
                ?? $this->tryParseDiv($parent, $lines, $i, $lineMap)
                ?? $this->tryParseHeading($parent, $lines, $i)
                ?? $this->tryParseThematicBreak($parent, $line, $i)
                ?? $this->tryParseBlockQuote($parent, $lines, $i, $lineMap)
                ?? $this->tryParseList($parent, $lines, $i, $lineMap)
                ?? $this->tryParseLineBlock($parent, $lines, $i)
                ?? $this->tryParseTable($parent, $lines, $i)
                ?? $this->tryParseFootnoteDefinition($lines, $i, $parent, $lineMap)
                ?? $this->tryParseReferenceDefinitionAtLine($lines, $i, $sourceLine)
                ?? $this->tryParseAbbreviationDefinition($lines, $i)
                ?? $this->tryParseCaption($parent, $lines, $i)
                ?? $this->tryParseParagraph($parent, $lines, $i, $lineMap);

            $this->stampSourceLine($parent, $childrenBefore, $sourceLine);
            $i += $consumed;
            // A block that took a trailing blank line took the blank line's
            // reset of pending attributes too.
            if ($consumed > 0 && IndentationHelper::isBlankLine($lines[$i - 1])) {
                $this->pendingAttributes = [];
                $this->pendingAttributeSourceLines = [];
            }
        }
    }

    /**
     * The lines with up to $lead leading spaces removed from each, cached per
     * width so a run of indented blocks does not copy the lines again.
     *
     * @param array<string> $lines
     * @param int $lead
     * @param array<int, array<string>> $cache
     *
     * @return array<string>
     */
    private function dedentedLines(array $lines, int $lead, array &$cache): array
    {
        if (!isset($cache[$lead])) {
            $cache[$lead] = array_map(
                static fn (string $l): string => substr($l, min($lead, strspn($l, ' '))),
                $lines,
            );
        }

        return $cache[$lead];
    }

    /**
     * Stamp `data-source-line` on any children appended to $parent since
     * $childrenBefore, using the 1-based source line the block started on.
     * No-op unless source-line tracking is enabled (childrenBefore === -1).
     *
     * @param \Djot\Node\Node $parent
     * @param int $childrenBefore Child count before the block was parsed, or -1 when disabled.
     * @param int $sourceLine 0-indexed source line index; emitted as 1-based (+1).
     *
     * @return void
     */
    private function stampSourceLine(Node $parent, int $childrenBefore, int $sourceLine): void
    {
        if ($childrenBefore < 0) {
            return;
        }

        $children = $parent->getChildren();
        $total = count($children);
        for ($k = $childrenBefore; $k < $total; $k++) {
            if (
                !$children[$k] instanceof RawBlock
                && !$children[$k] instanceof Comment
                && $children[$k]->getAttribute('data-source-line') === null
            ) {
                $children[$k]->setAttribute('data-source-line', (string)($sourceLine + 1));
            }
        }
    }

    /**
     * The source lines of the given local line indexes, as an inline source-line map;
     * null when the lines being parsed are the document's own.
     *
     * @param list<int> $indexes
     *
     * @return list<int>|null
     */
    private function blockInlineLineMap(array $indexes): ?array
    {
        if ($this->blockLineMap === null) {
            return null;
        }
        $map = array_map(fn (int $index): int => $this->sourceLineFor($this->blockLineMap, $index), $indexes);

        // A line without document coordinates (-1, see parseBlockContent()) keeps the local index.
        return ($map[0] ?? -1) >= 0 ? $map : null;
    }

    /**
     * Resolve a local line index to the original document's 0-based line index.
     *
     * @param array<int>|null $lineMap
     * @param int $index
     */
    private function sourceLineFor(?array $lineMap, int $index): int
    {
        return $lineMap === null ? $index : ($lineMap[$index] ?? -1);
    }

    /**
     * Try to match custom block patterns at the current position
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryCustomBlockPatterns(Node $parent, array $lines, int $start): ?int
    {
        if ($this->customBlockPatterns === []) {
            return null;
        }

        $line = $lines[$start];

        foreach ($this->customBlockPatterns as $pattern => $callback) {
            if (preg_match($pattern, $line)) {
                $consumed = $callback($lines, $start, $parent, $this);
                if ($consumed !== null) {
                    return $consumed;
                }
            }
        }

        return null;
    }

    /**
     * Try to parse block attributes {.class #id key=value}
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseBlockAttributes(array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Must start with {
        if (!str_starts_with($line, '{')) {
            return null;
        }

        // Check for empty attribute block {} - just skip it
        if (preg_match('/^\{\s*\}\s*$/', $line)) {
            return 1;
        }

        // A definition body that ends in a standalone attribute line gives it to the dd.
        if ($this->definitionBody !== null && $this->isDefinitionAttributeLine($lines, $start)) {
            $this->definitionBody['trailing'] = true;

            return 1;
        }

        // Check for single-line attribute: {.class} or {#id} or {key=value}
        $attrEnd = AttributeParser::findEnd($line);
        if ($attrEnd !== null) {
            if (!$this->isSingleLineBlockAttribute($line)) {
                return null;
            }
            $attrStr = trim(substr($line, 1, $attrEnd - 1));

            $this->parseAttributeString($attrStr);
            $this->pendingAttributeSourceLines[] = $line;

            return 1;
        }

        // Try multi-line attributes: { on first line, } on a later line
        // Collect lines until we find the closing }
        $count = count($lines);
        $attrContent = substr($line, 1); // Remove opening {
        $sourceLines = [$line];
        $i = $start + 1;

        while ($i < $count) {
            $nextLine = $lines[$i];
            $sourceLines[] = $nextLine;

            // Check if this line ends the attribute block
            if (preg_match('/^(.*)\}\s*$/', $nextLine, $closeMatch)) {
                $attrContent .= ' ' . $closeMatch[1];
                $attrStr = trim($attrContent);

                // Exclude _ * = + - ~ ^ which are braced inline markers (not block attributes)
                // Exclude % which starts comments (handled by tryParseComment)
                if (!preg_match('/^[.#a-zA-Z]/', $attrStr) || str_starts_with($attrStr, '%')) {
                    return null;
                }
                if (!AttributeParser::isValid($attrStr)) {
                    return null;
                }
                $this->parseAttributeString($attrStr);
                array_push($this->pendingAttributeSourceLines, ...$sourceLines);

                return $i - $start + 1;
            }

            // Continuation line (must be indented)
            if (preg_match('/^\s+(.*)$/', $nextLine, $contMatch)) {
                $attrContent .= ' ' . $contMatch[1];
                $i++;
            } else {
                // Not a valid continuation
                return null;
            }
        }

        return null;
    }

    /**
     * Whether tryParseBlockAttributes() takes $line on its own as a one-line attribute block.
     */
    private function isSingleLineBlockAttribute(string $line): bool
    {
        if (!str_starts_with($line, '{')) {
            return false;
        }
        if (preg_match('/^\{\s*\}\s*$/', $line)) {
            return true;
        }
        $attrEnd = AttributeParser::findEnd($line);
        if ($attrEnd === null || trim(substr($line, $attrEnd + 1)) !== '') {
            return false;
        }
        $attrStr = trim(substr($line, 1, $attrEnd - 1));

        // Exclude _ * = + - ~ ^ which are braced inline markers (not block attributes)
        // Comment-only blocks retain their Comment node; with a blank before the
        // comment (`{ %}`) the comment parser does not take the line, so it stays here.
        if (
            !preg_match('/^[.#a-zA-Z%]/', $attrStr)
            || (str_starts_with($line, '{%') && AttributeParser::parse($attrStr) === [])
        ) {
            return false;
        }

        // An invalid character anywhere in the spec invalidates it entirely;
        // the line then renders as literal paragraph text
        return AttributeParser::isValid($attrStr);
    }

    /**
     * Parse attribute string and add to pending attributes
     */
    protected function parseAttributeString(string $attrStr): void
    {
        AttributeParser::parseAndMergeInto($this->pendingAttributes, $attrStr);
    }

    /**
     * Apply pending attributes to a node and clear them
     */
    protected function applyPendingAttributes(Node $node): void
    {
        if ($this->pendingAttributes !== []) {
            $node->setAttributes($this->pendingAttributes);
            $this->pendingAttributes = [];
            $this->pendingAttributeSourceLines = [];
        }
    }

    /**
     * Consume and return pending block attributes
     *
     * This allows custom block pattern callbacks to retrieve any block attributes
     * that were defined on the line(s) before the block started. The attributes
     * are cleared after retrieval.
     *
     * Example usage in a custom block callback:
     * ```php
     * $parser->addBlockPattern('/^---(\w+)/', function($lines, $start, $parent, $parser) {
     *     $myNode = new MyCustomNode();
     *     $attrs = $parser->consumePendingAttributes();
     *     if (!empty($attrs)) {
     *         $myNode->setAttributes($attrs);
     *     }
     *     $parent->appendChild($myNode);
     *     return 1;
     * });
     * ```
     *
     * @return array<string, string> The pending attributes (empty array if none)
     */
    public function consumePendingAttributes(): array
    {
        $attrs = $this->pendingAttributes;
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        return $attrs;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCodeBlock(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Use FencedBlockParser to detect code fence opener
        $fenceInfo = $this->fencedBlockParser->parseCodeFenceOpener($line);
        if ($fenceInfo === null) {
            return null;
        }
        $raw = $this->definitionFenceRaw($lines, $start);

        $fenceChar = $fenceInfo['char'];
        $fenceLength = $fenceInfo['length'];
        $info = $fenceInfo['info'];
        $indentLen = strlen($fenceInfo['indent']);
        if (
            preg_match('/\s/', $info) === 1
            && !(preg_match('/^(?:[^\s\[]+\s*)?\[[^\]]+\]$/', $info) === 1
                && isset($lines[$start + 1]))
        ) {
            return null;
        }

        $content = '';
        $i = $start + 1;
        $count = count($lines);
        $closed = false;

        while ($i < $count) {
            $currentLine = $raw !== null ? self::stripOneSpace($raw[$i]) : $lines[$i];

            // Check for closing fence
            if ($this->fencedBlockParser->isCodeFenceCloser($currentLine, $fenceChar, $fenceLength)) {
                $i++;
                $closed = true;

                break;
            }

            // Remove indent from content lines (up to the same amount as opening fence)
            $currentLine = $this->fencedBlockParser->removeIndent($currentLine, $indentLen);

            $content .= $currentLine . "\n";
            $i++;
        }

        if (!$closed) {
            $this->addWarning('Unclosed code fence', $start, 1, true);
        }

        $language = $info !== '' ? $info : null;

        // The payload is stored VERBATIM, newlines included. `trim()` here removed
        // every leading and trailing newline, which is lossy in both directions:
        // a fence whose payload is one blank line and a fence whose payload is
        // empty both became "", and a leading blank line disappeared. djot.js
        // renders those as `<pre><code>\n</code></pre>` and
        // `<pre><code></code></pre>` respectively - two different documents.
        //
        // The renderer needs no change: it appends a newline only when the
        // content does not already end in one, so a payload that carries its own
        // terminator round-trips unchanged.
        $codeBlock = new CodeBlock($content, $language);
        $this->applyPendingAttributes($codeBlock);
        $parent->appendChild($codeBlock);

        return $i - $start;
    }

    /**
     * Try to parse a comment block {% ... %}
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseComment(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $line = $lines[$start];

        // Use FencedBlockParser to check for comment opener
        if (!$this->fencedBlockParser->isCommentOpener($line)) {
            return null;
        }

        if (!str_contains($line, '}')) {
            $closed = false;
            $invalidContinuation = false;
            for ($next = $start + 1, $total = count($lines); $next < $total; $next++) {
                if (IndentationHelper::isBlankLine($lines[$next])) {
                    break;
                }
                if (preg_match('/^[ \t]+\S/', $lines[$next]) !== 1) {
                    $invalidContinuation = true;

                    break;
                }
                if (str_contains($lines[$next], '%}')) {
                    $closed = true;

                    break;
                }
            }
            if (!$closed) {
                $visibleCloser = false;
                $lookaheadStarted = false;
                for ($lookahead = $next; $lookahead < $total; $lookahead++) {
                    $candidate = $lines[$lookahead];
                    if (IndentationHelper::isBlankLine($candidate)) {
                        if ($invalidContinuation || $lookaheadStarted) {
                            break;
                        }

                        continue;
                    }
                    $lookaheadStarted = true;
                    $openerPos = strpos($candidate, '{%');
                    $closerPos = strpos($candidate, '%}');
                    if ($openerPos !== false && ($closerPos === false || $openerPos < $closerPos)) {
                        break;
                    }
                    if ($closerPos !== false) {
                        $visibleCloser = true;

                        break;
                    }
                    if ($this->startsNewBlock($candidate, $lines, $lookahead)) {
                        break;
                    }
                }
                if ($visibleCloser) {
                    $message = $invalidContinuation
                        ? 'Comment continuation must be indented'
                        : 'Comment cannot contain blank lines';
                    $this->addWarning($message, $start, 1);
                } else {
                    $this->addWarning('Unclosed comment', $start, 1, true);
                }
                $openPos = strpos($line, '{%');
                if ($openPos === false) {
                    return null;
                }
                $literalFirstLine = substr_replace($line, '\\', $openPos, 0);

                return $this->tryParseParagraph($parent, $lines, $start, $lineMap, $literalFirstLine);
            }
        }

        $content = '';
        $i = $start;
        $count = count($lines);
        $inComment = false;
        $closed = false;

        while ($i < $count) {
            $currentLine = $lines[$i];

            if (!$inComment) {
                // Look for opening {%
                $openPos = strpos($currentLine, '{%');
                if ($openPos !== false) {
                    $inComment = true;
                    $afterOpen = substr($currentLine, $openPos + 2);
                    // Check if closing is on same line
                    $closePos = strpos($afterOpen, '}');
                    if ($closePos !== false) {
                        $content .= rtrim(substr($afterOpen, 0, $closePos), '%');
                        $i++;
                        $closed = true;

                        break;
                    }
                    $content .= $afterOpen . "\n";
                }
            } else {
                // Look for closing %}
                $closePos = strpos($currentLine, '%}');
                if ($closePos !== false) {
                    $content .= substr($currentLine, 0, $closePos);
                    $i++;
                    $closed = true;

                    break;
                }
                $content .= $currentLine . "\n";
            }

            $i++;
        }

        if (!$closed) {
            $this->addWarning('Unclosed comment', $start, 1, true);
        }

        // Comments are stored but not rendered
        $comment = new Comment(trim($content));
        $parent->appendChild($comment);

        return $i - $start;
    }

    /**
     * Try to parse a fenced comment block %%% ... %%%
     *
     * This is an extension that allows multi-line comments with blank lines,
     * which the standard {% %} syntax cannot handle.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseFencedComment(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];

        $fenceInfo = $this->fencedBlockParser->parseFencedCommentOpener($line);
        if ($fenceInfo === null) {
            return null;
        }

        $fenceLength = $fenceInfo['length'];
        $contentLines = [];
        $i = $start + 1;
        $count = count($lines);
        $closed = false;

        while ($i < $count) {
            $currentLine = $lines[$i];

            if ($this->fencedBlockParser->isFencedCommentCloser($currentLine, $fenceLength)) {
                $closed = true;
                $i++;

                break;
            }

            $contentLines[] = $currentLine;
            $i++;
        }

        if (!$closed) {
            $this->addWarning('Unclosed fenced comment', $start, 1, true);
        }

        // Trim trailing empty lines but preserve internal blank lines
        while ($contentLines && trim(end($contentLines)) === '') {
            array_pop($contentLines);
        }

        $content = implode("\n", $contentLines);

        // Comments are stored but not rendered
        $comment = new Comment(trim($content));
        $parent->appendChild($comment);

        return $i - $start;
    }

    /**
     * Try to parse a raw block ``` =format
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseRawBlock(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Use FencedBlockParser to detect raw block opener
        $rawInfo = $this->fencedBlockParser->parseRawBlockOpener($line);
        if ($rawInfo === null) {
            return null;
        }
        $raw = $this->definitionFenceRaw($lines, $start);

        $fenceLength = $rawInfo['length'];
        $format = $rawInfo['format'];

        $content = '';
        $i = $start + 1;
        $count = count($lines);
        $closed = false;

        while ($i < $count) {
            $currentLine = $raw !== null ? self::stripOneSpace($raw[$i]) : $lines[$i];

            // Check for closing fence (equal or longer)
            if ($this->fencedBlockParser->isCodeFenceCloser($currentLine, '`', $fenceLength)) {
                $i++;
                $closed = true;

                break;
            }

            $content .= $currentLine . "\n";
            $i++;
        }

        if (!$closed) {
            $this->addWarning('Unclosed raw block', $start, 1, true);
        }

        // Only blank lines: keep them, so the block stays distinct from one with no lines.
        $trimmed = trim($content, "\n");
        $rawBlock = new RawBlock($trimmed !== '' ? $trimmed : $content, $format);
        $this->applyPendingAttributes($rawBlock);
        $parent->appendChild($rawBlock);

        return $i - $start;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDiv(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $line = $lines[$start];

        // Use FencedBlockParser to detect div opener
        $divInfo = $this->fencedBlockParser->parseDivFenceOpener($line);
        if ($divInfo === null) {
            return null;
        }

        $fenceLength = $divInfo['length'];
        $className = $divInfo['className'];
        $openerAttributes = $divInfo['attributes'];

        $div = new Div();
        if ($className !== '') {
            foreach (preg_split('/\s+/', $className) ?: [] as $class) {
                if ($class !== '') {
                    $div->addClass($class);
                }
            }
        }

        // Save and clear pending attributes - they apply to the div, not inner content
        $divAttributes = $this->pendingAttributes;
        $divAttributeSourceLines = $this->pendingAttributeSourceLines;
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        $i = $start + 1;
        $count = count($lines);
        $closed = false;
        $scan = [
            'state' => [
                'inFence' => false,
                'fenceChar' => '',
                'fenceLength' => 0,
                'inComment' => false,
                'commentLength' => 0,
                'paragraphOpen' => false,
                'headingOpen' => false,
            ],
            'inHeading' => false,
            'quoteParagraph' => false,
            'listColumns' => [],
            'fenceItem' => null,
        ];

        while ($i < $count) {
            $currentLine = $lines[$i];
            if (
                !$scan['state']['inComment'] && !$this->fenceHoldsLine($currentLine, $scan)
                && $this->fencedBlockParser->isDivFenceCloser(ltrim($currentLine, " \t"), $fenceLength)
            ) {
                $i++;
                $closed = true;

                break;
            }
            $this->trackDivBodyLine($currentLine, $scan);
            $i++;
        }

        $bodyLength = $i - $start - ($closed ? 2 : 1);
        $innerLines = array_slice($lines, $start + 1, $bodyLength);
        if ($lineMap === null) {
            $innerLineMap = $bodyLength > 0 ? range($start + 1, $start + $bodyLength) : [];
        } elseif (array_is_list($lineMap) && count($lineMap) >= $start + 1 + $bodyLength) {
            $innerLineMap = array_slice($lineMap, $start + 1, $bodyLength);
        } else {
            $innerLineMap = [];
            for ($index = $start + 1; $index <= $start + $bodyLength; $index++) {
                $innerLineMap[] = $this->sourceLineFor($lineMap, $index);
            }
        }

        if (!$closed) {
            $this->addWarning('Unclosed div', $start, 1, true);
        } else {
            $sourceLines = [...$divAttributeSourceLines, ...array_slice($lines, $start, $i - $start)];
            $div->setSource(implode("\n", $sourceLines));
        }

        // Parse inner content as blocks (track line offset for nested content)
        $previousOffset = $this->lineOffset;
        $this->lineOffset = $previousOffset + $start + 1;
        $this->parseBlocks($div, $innerLines, 0, $innerLineMap);
        // The closing fence ends the div; attributes left inside apply to nothing.
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];
        $this->lineOffset = $previousOffset;

        // Apply opener-line attributes (from `::: {#id .class key=value}` syntax)
        foreach ($openerAttributes as $name => $value) {
            $div->setAttribute((string)$name, $value);
        }

        // Apply the saved attributes to the div, merging classes instead of replacing
        foreach ($divAttributes as $name => $value) {
            if ($name === 'class') {
                // Merge class attributes instead of replacing
                foreach (preg_split('/\s+/', trim((string)$value)) ?: [] as $class) {
                    $div->addClass($class);
                }
            } else {
                $div->setAttribute((string)$name, $value);
            }
        }
        $parent->appendChild($div);

        return $i - $start;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseHeading(Node $parent, array $lines, int $start): ?int
    {
        // Space indentation before a heading is insignificant.
        $line = ltrim($lines[$start], ' ');
        if (!isset($line[0]) || $line[0] !== '#') {
            return null;
        }

        // Match heading: optional leading spaces, 1-6 # characters, optionally followed by space(s) and content
        // Can be: "## Heading", "##", "   ## Heading", "##\n", etc.
        // A space or tab separates the markers from the content, as in djot.js
        if (!preg_match(self::HEADING_PATTERN, $line, $matches)) {
            return null;
        }

        $level = strlen($matches[1]);
        $content = trim($matches[2] ?? '');
        $contentLines = $content === '' ? [] : [$start];

        // Collect continuation lines
        $i = $start + 1;
        $count = count($lines);
        while ($i < $count) {
            $nextLine = $lines[$i];

            // Empty line ends the heading
            if (IndentationHelper::isBlankLine($nextLine) || $this->isDefinitionAttributeLine($lines, $i)) {
                break;
            }

            // A repeated marker of the same level continues the heading.
            // e.g., "# Heading\n# more" becomes "Heading\nmore" for a level-1 heading.
            // A bare marker line ("#") continues the heading but contributes no content.
            if (preg_match('/^[ ]*#{' . $level . '}(?:[ \t]+(.*))?[ ]*$/', $nextLine, $contMatch)) {
                $contContent = trim($contMatch[1] ?? '');
                if ($contContent !== '') {
                    if ($content !== '') {
                        $content .= "\n";
                    }
                    $content .= $contContent;
                    $contentLines[] = $i;
                }
                $i++;
            } elseif (preg_match('/^[ ]*#{1,6}(?:[ \t]|$)/', $nextLine)) {
                // Different level heading marker (or empty heading) starts a new heading
                break;
            } elseif (!$this->startsHeadingBlock($nextLine)) {
                // "Lazy" continuation - plain text continues the heading, without its indent
                if ($content !== '') {
                    $content .= "\n";
                }
                $content .= ltrim($nextLine, " \t");
                $contentLines[] = $i;
                if ($this->continuationLines !== null) {
                    $this->continuationLines[$this->sourceLineFor($this->blockLineMap, $i)] = true;
                }
                $i++;
            } else {
                // A caption line after a heading captions nothing and stays in the container as text.
                if ($this->continuationLines !== null && str_starts_with($nextLine, '^ ')) {
                    $this->continuationLines[$this->sourceLineFor($this->blockLineMap, $i)] = true;
                }

                break;
            }
        }

        $heading = new Heading($level);
        $inlineLineMap = $this->blockInlineLineMap($contentLines);
        if ($inlineLineMap === null && $this->blockLineMap === null && $this->collectWarnings && $contentLines !== []) {
            // Bare marker lines add no content, so the content lines need not be consecutive.
            $inlineLineMap = array_map(fn (int $line): int => $line + $this->lineOffset, $contentLines);
        }
        $this->inlineParser->parse($heading, trim($content), $inlineLineMap[0] ?? $start, $inlineLineMap);
        $this->applyPendingAttributes($heading);
        $parent->appendChild($heading);

        return $i - $start;
    }

    /**
     * Headings allow block openers to interrupt unmarked continuation lines.
     */
    protected function startsHeadingBlock(string $line): bool
    {
        $line = ltrim($line, " \t");
        if ($line === '') {
            return false;
        }
        if (
            preg_match('/^\[[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $line)
            || $this->fencedBlockParser->parseCodeFenceOpener($line) !== null
            || $this->fencedBlockParser->parseDivFenceOpener($line) !== null
            || $this->listParser->parseListItemMarker($line) !== null
            || $this->tableParser->isTableRow($line)
            || preg_match('/^(?:>(?:[ \t]|$)|:(?: |$))/', $line)
        ) {
            return true;
        }
        $attributeEnd = $line[0] === '{' ? AttributeParser::findEnd($line) : null;
        if (
            $attributeEnd !== null
            && trim(substr($line, $attributeEnd + 1)) === ''
            && AttributeParser::isValid(substr($line, 1, $attributeEnd - 1))
        ) {
            return true;
        }
        $markers = preg_replace('/\s+/', '', $line) ?? $line;
        if (preg_match('/^[-*]{3,}$/', $markers)) {
            return true;
        }

        return $this->startsNewBlock($line);
    }

    protected function tryParseThematicBreak(Node $parent, string $line, int $start): ?int
    {
        // Match thematic break: 3+ * or - characters (with optional spaces between)
        // Examples: ***, ---, * * *, - - -, *-*-*-*, **   **
        $stripped = preg_replace('/\s+/', '', $line);
        if ($stripped === null || strlen($stripped) < 3) {
            return null;
        }

        // Must contain only * and/or - characters
        if (!preg_match('/^[\*\-]+$/', $stripped)) {
            return null;
        }

        // Must have at least 3 of the marker characters total
        $starCount = substr_count($stripped, '*');
        $dashCount = substr_count($stripped, '-');

        // Valid if we have 3+ stars OR 3+ dashes OR a mix totaling 3+
        if ($starCount + $dashCount < 3) {
            return null;
        }

        $char = $starCount >= $dashCount ? '*' : '-';
        $thematicBreak = new ThematicBreak($char);
        $this->applyPendingAttributes($thematicBreak);
        $parent->appendChild($thematicBreak);

        return 1;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseBlockQuote(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $line = $lines[$start];

        // Fast early exit: block quotes start with >
        if (!isset($line[0]) || $line[0] !== '>') {
            return null;
        }

        // Match block quote: > followed by a space or tab, or end of line
        // (NOT >text or >>). The space/tab is the marker delimiter.
        if (!preg_match('/^>[ \t](.*)$/', $line, $matches) && !preg_match('/^>$/', $line)) {
            return null;
        }

        $blockQuote = new BlockQuote();

        // Save and clear pending attributes - they apply to the blockquote, not inner content
        $quoteAttributes = $this->pendingAttributes;
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        $innerLines = [];
        $innerLineMap = [];
        $lazyState = [
            'inFence' => false,
            'fenceChar' => '',
            'fenceLength' => 0,
            'inComment' => false,
            'commentLength' => 0,
            'paragraphOpen' => false,
            'headingOpen' => false,
        ];

        $nestedState = $lazyState;
        $containers = [];
        $trackedLines = 0;

        if (preg_match('/^>[ \t](.*)$/', $line, $matches)) {
            $innerLines[] = $matches[1];
            $innerLineMap[] = $this->sourceLineFor($lineMap, $start);
        } elseif (preg_match('/^>$/', $line)) {
            $innerLines[] = '';
            $innerLineMap[] = $this->sourceLineFor($lineMap, $start);
        }

        $i = $start + 1;
        $count = count($lines);

        while ($i < $count) {
            $currentLine = $lines[$i];

            if (IndentationHelper::isBlankLine($currentLine)) {
                break;
            }

            // Continue with a "> " or ">\t" prefix (space or tab delimiter), indented or not
            if (preg_match('/^[ \t]*>[ \t](.*)$/', $currentLine, $matches)) {
                $innerLines[] = $matches[1];
                $innerLineMap[] = $this->sourceLineFor($lineMap, $i);
                $i++;
            } elseif (preg_match('/^[ \t]*>$/', $currentLine)) {
                // Empty block quote line (just >)
                $innerLines[] = '';
                $innerLineMap[] = $this->sourceLineFor($lineMap, $i);
                $i++;
            } elseif (
                $this->blockQuoteParagraphOpen($innerLines, $trackedLines, $lazyState, $nestedState, $containers)
                && !$this->opensBlock($currentLine)
            ) {
                // Lazy continuation only extends an OPEN paragraph (djot rule), and
                // only with a line that opens no block of its own. A non-">" line
                // inside an open code fence/comment, or after a block that left no
                // open paragraph (a just-opened div, a closed fence), terminates the
                // quote instead of being swallowed.
                $innerLines[] = $currentLine;
                $innerLineMap[] = $this->sourceLineFor($lineMap, $i);
                $i++;
            } else {
                break;
            }
        }

        $this->parseBlocks($blockQuote, $innerLines, 0, $innerLineMap);

        // Apply the saved attributes to the blockquote
        if ($quoteAttributes !== []) {
            $blockQuote->setAttributes($quoteAttributes);
        }
        $parent->appendChild($blockQuote);

        return $i - $start;
    }

    /**
     * Whether the quote's inner lines leave a paragraph an unquoted line may continue.
     *
     * Runs on demand: most quotes never meet an unquoted line. The container
     * tracker answers while every line stays inside the containers it opened;
     * after the first line that does not, the flat tracker's answer stands.
     *
     * @param array<string> $innerLines
     * @param int $trackedLines Count of inner lines already tracked, advanced in place.
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $flatState
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     * @param array<array{type: string, indent: int, length: int}>|null $containers Null once the container tracker gave up.
     */
    private function blockQuoteParagraphOpen(
        array $innerLines,
        int &$trackedLines,
        array &$flatState,
        array &$state,
        ?array &$containers,
    ): bool {
        for ($count = count($innerLines); $trackedLines < $count; $trackedLines++) {
            $line = $innerLines[$trackedLines];
            $this->trackBlockQuoteLazyState($line, $flatState);
            if ($containers !== null && !$this->trackBlockQuoteLine($line, $state, $containers)) {
                $containers = null;
            }
        }

        return $containers !== null ? $state['paragraphOpen'] : $flatState['paragraphOpen'];
    }

    /**
     * Whether collected container lines leave a paragraph open, as far as the container tracker can tell.
     *
     * @param array<string> $innerLines
     * @param int $trackedLines Count of inner lines already tracked, advanced in place.
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     * @param array<array{type: string, indent: int, length: int}>|null $containers Null once the container tracker gave up.
     *
     * @return bool|null Null when a line left a container in a way only the block parsers can judge.
     */
    private function containersLeaveParagraphOpen(array $innerLines, int &$trackedLines, array &$state, ?array &$containers): ?bool
    {
        for ($count = count($innerLines); $containers !== null && $trackedLines < $count; $trackedLines++) {
            if (!$this->trackBlockQuoteLine($innerLines[$trackedLines], $state, $containers)) {
                $containers = null;
            }
        }

        return $containers !== null ? $state['paragraphOpen'] : null;
    }

    /**
     * Track what one inner line of a block quote leaves open inside nested containers.
     *
     * Looks behind list markers and nested ">" prefixes, so a fence or div opened
     * in a quoted list item is seen to open and to close.
     *
     * @param string $line Inner content line (after the "> " marker is stripped).
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     * @param array<array{type: string, indent: int, length: int}> $containers Open list items, nested quotes, divs and a
     *     trailing reference definition, outermost first. `length` is a div's fence length.
     *
     * @return bool False when the line leaves a container in a way only the block parsers can judge.
     */
    private function trackBlockQuoteLine(string $line, array &$state, array &$containers): bool
    {
        $length = strlen($line);
        $pos = strspn($line, " \t");
        // A reference definition is always innermost; it only holds indented lines of its own.
        $reference = $containers !== [] && $containers[count($containers) - 1]['type'] === 'reference'
            ? array_pop($containers)
            : null;
        $verbatim = $state['inFence'] || $state['inComment'];
        $written = 0;
        foreach ($containers as $index => $container) {
            if ($container['type'] === 'quote') {
                if ($this->isQuotePrefixAt($line, $pos)) {
                    $pos++;
                    $written = $pos + 1;
                    $pos += strspn($line, " \t", $pos);

                    continue;
                }
                // A blank line ends a quote and whatever it holds.
                if ($pos === $length) {
                    array_splice($containers, $index);
                    $state['inFence'] = false;
                    $state['inComment'] = false;
                    $state['paragraphOpen'] = false;

                    return true;
                }
                // A lazy line continues the open paragraph and leaves the quotes open.
                if (!$verbatim && $state['paragraphOpen'] && !$this->opensBlock(substr($line, $written))) {
                    return true;
                }
            } elseif ($container['type'] !== 'item' || $pos === $length || $pos > $container['indent']) {
                continue;
            }
            // With no paragraph to continue, a line opening a block outside a quote, or
            // a marker in the item's own column, the container ends and the line starts over.
            $endsContainer = !$verbatim && (
                !$state['paragraphOpen']
                || $container['type'] === 'quote'
                || ($pos === $container['indent']
                    && $this->listParser->parseListItemMarker(substr($line, $pos)) !== null)
            );
            if ($endsContainer) {
                array_splice($containers, $index);
                $state['paragraphOpen'] = false;

                break;
            }

            // A dedented closer still ends a div that encloses the list.
            return $container['type'] === 'item' && !$verbatim
                && $this->closeBlockQuoteDiv(substr($line, $pos), $state, $containers, $index - 1);
        }

        $rest = substr($line, $pos);
        if (
            $reference !== null && $pos > $reference['indent'] && $rest !== ''
            && !preg_match('/^\[[^\]]*\]:(?=[ \t]|$)/', $rest) && !$this->startsNewBlock($rest)
        ) {
            $containers[] = $reference;

            return true;
        }
        if ($state['inFence'] || $state['inComment'] || $rest === '') {
            $this->trackBlockQuoteLazyState($rest, $state);

            return true;
        }
        if ($this->closeBlockQuoteDiv($rest, $state, $containers, count($containers) - 1)) {
            return true;
        }
        if ($state['paragraphOpen']) {
            return !$this->startsNewBlock($rest);
        }

        // Content nested past the parser's depth cap is literal text, so stop opening containers there.
        $remaining = self::MAX_NESTING_DEPTH - $this->nestingDepth - count($containers);
        while ($remaining-- > 0) {
            if ($this->isQuotePrefixAt($line, $pos)) {
                $containers[] = ['type' => 'quote', 'indent' => $pos, 'length' => 0];
                $pos++;
                $pos += strspn($line, " \t", $pos);
                if ($pos === $length) {
                    return true;
                }

                continue;
            }
            $rest = substr($line, $pos);
            $divInfo = $this->fencedBlockParser->parseDivFenceOpener($rest);
            if ($divInfo !== null) {
                $containers[] = ['type' => 'div', 'indent' => $pos, 'length' => $divInfo['length']];

                return true;
            }
            if (preg_match('/^\[[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $rest)) {
                // A footnote definition holds blocks of its own, and the list parser reads a
                // definition's indented lines its own way; leave both to the flat tracker.
                if (str_starts_with($rest, '[^') || in_array('item', array_column($containers, 'type'), true)) {
                    return false;
                }
                $containers[] = ['type' => 'reference', 'indent' => $pos, 'length' => 0];

                return true;
            }
            if ($this->leavesNoParagraph($rest)) {
                return true;
            }
            $marker = $this->listParser->parseListItemMarker($rest);
            if ($marker === null) {
                break;
            }
            $containers[] = ['type' => 'item', 'indent' => $pos, 'length' => 0];
            $pos = $length - strlen($marker['content']);
            $pos += strspn($line, " \t", $pos);
            if ($pos === $length) {
                return true;
            }
        }

        $rest = substr($line, $pos);
        // Blocks end a heading where they would not end a paragraph; leave it to the flat tracker.
        if (preg_match('/^#{1,6}(?:[ \t]|$)/', $rest)) {
            return false;
        }
        $this->trackBlockQuoteLazyState($rest, $state);

        return true;
    }

    /**
     * Close the div at $index when the line is its closer.
     *
     * @param string $content
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     * @param array<array{type: string, indent: int, length: int}> $containers
     * @param int $index
     */
    private function closeBlockQuoteDiv(string $content, array &$state, array &$containers, int $index): bool
    {
        $div = $containers[$index] ?? null;
        if ($div === null || $div['type'] !== 'div' || !$this->fencedBlockParser->isDivFenceCloser($content, $div['length'])) {
            return false;
        }
        array_splice($containers, $index);
        $state['paragraphOpen'] = false;

        return true;
    }

    /**
     * Whether a line that its container no longer holds opens a block of its own.
     *
     * Such a line is not a lazy paragraph continuation; it ends the container.
     */
    private function opensBlock(string $line): bool
    {
        $trimmed = ltrim($line, " \t");

        // startsNewBlock() gets the line as written: an indented `%%%` or `^ ` is text.
        return $this->isQuotePrefixAt($trimmed, 0)
            || preg_match('/^#{1,6}(?:[ \t]|$)/', $trimmed) === 1
            || preg_match('/^(?:\*\[|\[\^)[^\]]+\]:(?=[ \t]|$)/', $trimmed) === 1
            || preg_match('/^\[[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $trimmed) === 1
            || $this->fencedBlockParser->parseCodeFenceOpener($trimmed) !== null
            || $this->fencedBlockParser->parseDivFenceOpener($trimmed) !== null
            || $this->leavesNoParagraph($trimmed)
            || $this->listParser->parseListItemMarker($trimmed) !== null
            || $this->startsNewBlock($line);
    }

    private function isQuotePrefixAt(string $line, int $pos): bool
    {
        if (($line[$pos] ?? '') !== '>') {
            return false;
        }
        $next = $line[$pos + 1] ?? ' ';

        return $next === ' ' || $next === "\t";
    }

    /**
     * Whether a line is a block that holds no paragraph an unquoted line could extend.
     */
    private function leavesNoParagraph(string $content): bool
    {
        if ($this->tableParser->isTableRow($content) || preg_match('/^(?:[-*][ \t]*){3,}$/', $content)) {
            return true;
        }
        if (!str_starts_with($content, '{')) {
            return false;
        }
        $attrEnd = AttributeParser::findEnd($content);

        return $attrEnd !== null && trim(substr($content, $attrEnd + 1)) === ''
            && AttributeParser::isValid(substr($content, 1, $attrEnd - 1));
    }

    /**
     * Track verbatim/paragraph state across a blockquote's collected inner lines.
     *
     * A non-">" line lazily continues a blockquote only when an open paragraph is
     * available to extend (the djot/CommonMark lazy-continuation rule). Inside an
     * open code fence or fenced comment, or after a structural line that leaves no
     * open paragraph (a just-opened div, a closed fence), such a line must instead
     * terminate the quote - otherwise it is wrongly swallowed into the fence/div.
     *
     * @param string $content Inner content line (after the "> " marker is stripped).
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     *     Running state, mutated in place.
     */
    private function trackBlockQuoteLazyState(string $content, array &$state): void
    {
        if ($state['inComment']) {
            if ($this->fencedBlockParser->isFencedCommentCloser($content, $state['commentLength'])) {
                $state['inComment'] = false;
            }
            $state['paragraphOpen'] = false;

            return;
        }

        if ($state['inFence']) {
            if ($this->fencedBlockParser->isCodeFenceCloser($content, $state['fenceChar'], $state['fenceLength'])) {
                $state['inFence'] = false;
            }
            $state['paragraphOpen'] = false;

            return;
        }

        if (IndentationHelper::isBlankLine($content)) {
            $state['paragraphOpen'] = false;
            $state['headingOpen'] = false;

            return;
        }

        // A fence/comment/div opener starts a new block only when it is allowed to:
        // djot paragraphs are not interrupted by block elements without a blank line,
        // so a fence-looking line mid-paragraph is just paragraph text. With
        // blocksInterruptParagraphs enabled, openers DO interrupt an open paragraph.
        if (!$state['paragraphOpen'] || $this->blocksInterruptParagraphs) {
            // Each opener below requires a specific first non-space character
            // (code fence ` or ~, fenced comment %, div :). Dispatch on it so a
            // plain-text continuation line skips all three probes and their
            // per-line trim allocations - the common case under
            // blocksInterruptParagraphs, where this branch runs for every line.
            $firstChar = $content[strspn($content, " \t\n\r\0\x0B")] ?? '';

            if ($firstChar === '`' || $firstChar === '~') {
                $fenceInfo = $this->fencedBlockParser->parseCodeFenceOpener($content);
                if ($fenceInfo !== null) {
                    $state['inFence'] = true;
                    $state['fenceChar'] = $fenceInfo['char'];
                    $state['fenceLength'] = $fenceInfo['length'];
                    $state['paragraphOpen'] = false;

                    return;
                }
            } elseif ($firstChar === '%') {
                $commentInfo = $this->fencedBlockParser->parseFencedCommentOpener($content);
                if ($commentInfo !== null) {
                    $state['inComment'] = true;
                    $state['commentLength'] = $commentInfo['length'];
                    $state['paragraphOpen'] = false;

                    return;
                }
            } elseif ($firstChar === ':') {
                if ($this->fencedBlockParser->parseDivFenceOpener($content) !== null) {
                    // Div opener/closer line is structural; it opens no paragraph itself.
                    $state['paragraphOpen'] = false;

                    return;
                }
            }
        }

        // Any other non-blank line is paragraph-ish content (plain text, an open
        // paragraph's continuation, or a block that opens with text on the same line:
        // list item, heading, nested quote) - all leave an open paragraph a lazy line
        // may continue.
        $state['paragraphOpen'] = true;
    }

    /**
     * Track a div body line closely enough to tell a code fence (which hides a `:::`)
     * from a fence-looking line inside an open paragraph (which is text).
     *
     * @param string $line
     * @param array{state: array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool}, inHeading: bool, quoteParagraph: bool, listColumns: array<int>, fenceItem: int|null} $scan
     */
    private function trackDivBodyLine(string $line, array &$scan): void
    {
        $state = &$scan['state'];
        $trimmed = ltrim($line, " \t");
        $indent = strlen($line) - strlen($trimmed);
        $innermostItem = $scan['listColumns'] !== [] ? end($scan['listColumns']) : null;
        if ($state['inFence'] && !$this->fenceHoldsLine($line, $scan)) {
            $state['inFence'] = false;
            $state['paragraphOpen'] = false;
        }
        $wasInBlock = $state['inFence'] || $state['inComment'];
        // A paragraph inside a list item or quote ends at a block line outside that container.
        if (
            !$wasInBlock && $state['paragraphOpen']
            && (
                ($scan['quoteParagraph'] && !str_starts_with($trimmed, '>'))
                || ($innermostItem !== null && $indent <= $innermostItem)
            )
            && ($this->isBlockElementStart($trimmed) || $this->isSingleLineBlock($trimmed))
        ) {
            $state['paragraphOpen'] = false;
        }
        $paragraphWasOpen = $state['paragraphOpen'];
        $this->trackBlockQuoteLazyState($line, $state);
        if (!$wasInBlock && $state['inFence']) {
            while ($scan['listColumns'] !== [] && end($scan['listColumns']) >= $indent) {
                array_pop($scan['listColumns']);
            }
            $scan['fenceItem'] = $scan['listColumns'] !== [] ? end($scan['listColumns']) : null;
        }
        if ($wasInBlock || IndentationHelper::isBlankLine($line)) {
            $scan['inHeading'] = false;
            $scan['quoteParagraph'] = false;

            return;
        }
        if (!$paragraphWasOpen || !$state['paragraphOpen']) {
            while ($scan['listColumns'] !== [] && end($scan['listColumns']) >= $indent) {
                array_pop($scan['listColumns']);
            }
            if (
                $this->listParser->parseListItemMarker($trimmed) !== null
                && !preg_match('/^(?:[-*][ \t]*){3,}$/', $trimmed)
            ) {
                $scan['listColumns'][] = $indent;
            }
        }
        if (!$paragraphWasOpen && $state['paragraphOpen'] && $this->onlyContainerMarkers($trimmed)) {
            $state['paragraphOpen'] = false;
        }
        if (!$state['paragraphOpen']) {
            $scan['inHeading'] = false;
            $scan['quoteParagraph'] = false;

            return;
        }
        if (!$paragraphWasOpen) {
            $scan['quoteParagraph'] = str_starts_with($trimmed, '>');
        }
        // A heading (with its continuation lines), thematic break, table row or
        // attribute line opens no paragraph that would turn a fence line into text.
        $scan['inHeading'] = ($scan['inHeading'] && !$this->isBlockElementStart($trimmed) && !$this->isSingleLineBlock($trimmed))
            || (!$paragraphWasOpen && preg_match('/^#+(?:[ \t]|$)/', $trimmed) === 1);
        if ($scan['inHeading'] || (!$paragraphWasOpen && $this->isSingleLineBlock($trimmed))) {
            $state['paragraphOpen'] = false;
        }
    }

    /**
     * Whether the scanner's open fence holds $line; a fence inside a list item ends with the item.
     *
     * @param string $line
     * @param array{state: array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool}, inHeading: bool, quoteParagraph: bool, listColumns: array<int>, fenceItem: int|null} $scan
     */
    private function fenceHoldsLine(string $line, array $scan): bool
    {
        if (!$scan['state']['inFence']) {
            return false;
        }

        return $scan['fenceItem'] === null || IndentationHelper::isBlankLine($line)
            || strspn($line, " \t") > $scan['fenceItem'];
    }

    /**
     * Whether a line holds only quote or list markers (`>`, `- [ ]`, `> -`), which open no paragraph.
     */
    private function onlyContainerMarkers(string $line): bool
    {
        for ($level = 0; $level < self::MAX_NESTING_DEPTH; $level++) {
            $line = ltrim($line, " \t");
            if ($line === '') {
                return true;
            }
            if ($line[0] === '>') {
                $line = substr($line, 1);

                continue;
            }
            $marker = $this->listParser->parseListItemMarker($line);
            if ($marker === null || preg_match('/^(?:[-*][ \t]*){3,}$/', $line)) {
                return false;
            }
            $line = $marker['content'];
        }

        return false;
    }

    private function isSingleLineBlock(string $line): bool
    {
        return preg_match('/^(?:[-*][ \t]*){3,}$/', $line) === 1
            || $this->tableParser->isTableRow($line)
            || (str_starts_with($line, '{') && str_ends_with(rtrim($line), '}')
                && AttributeParser::isValid(substr(rtrim($line), 1, -1)));
    }

    /**
     * @param string $content
     * @param array{inFence:bool,fenceChar:string,fenceLength:int,inComment:bool,commentLength:int,paragraphOpen:bool,headingOpen:bool} $state
     * @param array<int> $divFences
     * @param int $quoteDepth
     * @param int $level Containers already opened on this line.
     * @param int|null $breakRun Length of the line's trailing run of `-`, `*`, space and tab; every
     *   nested call sees a suffix of the line, so this tells in O(1) whether a suffix can be a thematic break.
     */
    private function trackDefinitionLazyState(
        string $content,
        array &$state,
        array &$divFences,
        int &$quoteDepth,
        int $level = 0,
        ?int $breakRun = null,
    ): void {
        $breakRun ??= strlen($content) - strlen(rtrim($content, "-* \t"));
        if ($state['headingOpen'] && !$state['inFence'] && !$state['inComment']) {
            // A heading takes lazy continuation lines, so it leaves a paragraph
            // open below, and headingOpen stays set across those plain lines
            // (as in the div-body scanner). A fence after the heading or its
            // continuation lines still opens a code block; any other block
            // start ends the heading too.
            if (IndentationHelper::isBlankLine($content) || $this->startsHeadingBlock($content)) {
                $state['headingOpen'] = false;
                // A brace line the attribute parser rejects goes on as paragraph text.
                if (
                    !str_starts_with(ltrim($content, " \t"), '{')
                    || $this->isSingleLineBlockAttribute(ltrim($content, ' '))
                ) {
                    $state['paragraphOpen'] = false;
                }
            }
        }
        if ($state['inFence'] || $state['inComment']) {
            for ($depth = 0; $depth < $quoteDepth; $depth++) {
                if (!preg_match('/^>[ \t]?(.*)$/', $content, $matches)) {
                    $state['inFence'] = false;
                    $state['inComment'] = false;
                    $state['paragraphOpen'] = false;
                    $quoteDepth = 0;

                    break;
                }
                $content = $matches[1];
            }
        }
        if (!$state['paragraphOpen'] && !$state['inFence'] && !$state['inComment']) {
            $quoteDepth = 0;
        }
        if ($state['paragraphOpen'] && $quoteDepth > 0 && !$state['inFence'] && !$state['inComment']) {
            // A paragraph inside block quotes: a line of bare markers closes it.
            $inner = ltrim($content, " \t");
            $markers = 0;
            while ($markers < $quoteDepth && preg_match('/^>(?:[ \t]+|$)(.*)$/', $inner, $matches)) {
                $inner = $matches[1];
                $markers++;
            }
            if (trim($inner) === '') {
                $state['paragraphOpen'] = false;
                $quoteDepth = 0;

                return;
            }
            if ($markers > 0 || !$this->startsNewBlock(ltrim($content, " \t"))) {
                return;
            }
            $quoteDepth = 0;
        }
        if (!$state['inFence'] && !$state['inComment']) {
            // Content nested past the parser's depth cap is literal text.
            if ($level >= self::MAX_NESTING_DEPTH - $this->nestingDepth) {
                $state['paragraphOpen'] = $state['paragraphOpen'] || !IndentationHelper::isBlankLine($content);

                return;
            }
            // Headings and attribute lines dedent spaces only; a tab keeps them text.
            $spaceTrimmed = ltrim($content, ' ');
            // Indentation does not change which block a line opens.
            $content = ltrim($content, " \t");
            $divFence = $divFences !== [] ? $divFences[count($divFences) - 1] : null;
            if ($divFence !== null && $this->fencedBlockParser->isDivFenceCloser($content, $divFence)) {
                array_pop($divFences);
                $state['paragraphOpen'] = false;

                return;
            }
            if (!$state['paragraphOpen'] || $this->startsNewBlock($content)) {
                $divInfo = $this->fencedBlockParser->parseDivFenceOpener($content);
                if ($divInfo !== null) {
                    $divFences[] = $divInfo['length'];
                    $state['paragraphOpen'] = false;

                    return;
                }
                // A footnote body continues like the item's own content.
                if (str_starts_with($content, '[^') && preg_match('/^\[\^[^\]]+\]:(?:[ \t]+(.*))?$/', $content, $matches)) {
                    $this->trackDefinitionLazyState($matches[1] ?? '', $state, $divFences, $quoteDepth, $level + 1, $breakRun);

                    return;
                }
                // A heading takes lazy continuation lines, so an unindented
                // plain line still belongs to it; headingOpen lets a fence
                // right after the heading open a code block instead. Nested
                // containers are not tracked closely enough to end such a fence.
                if ($level === 0 && preg_match(self::HEADING_PATTERN, $spaceTrimmed) === 1) {
                    $state['paragraphOpen'] = true;
                    $state['headingOpen'] = true;

                    return;
                }
                // These blocks contain no paragraph for an unindented line to extend.
                if (
                    $this->tableParser->isTableRow($content)
                    || (strlen($content) <= $breakRun && preg_match('/^(?:[-*][ \t]*){3,}$/', $content))
                    || (str_starts_with($content, '[') && preg_match('/^\[[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $content))
                ) {
                    $state['paragraphOpen'] = false;

                    return;
                }
                if (str_starts_with($content, '{')) {
                    $attrEnd = AttributeParser::findEnd($content);
                    if (
                        $attrEnd !== null && trim(substr($content, $attrEnd + 1)) === ''
                        && AttributeParser::isValid(substr($content, 1, $attrEnd - 1))
                    ) {
                        $state['paragraphOpen'] = false;

                        return;
                    }
                }
                if (preg_match('/^>[ \t]?(.*)$/', $content, $matches)) {
                    $this->trackDefinitionLazyState($matches[1], $state, $divFences, $quoteDepth, $level + 1, $breakRun);
                    if ($state['inFence'] || $state['inComment'] || $state['paragraphOpen']) {
                        $quoteDepth++;
                    }

                    return;
                }
                $marker = $this->listParser->parseListItemMarker($content);
                if ($marker !== null) {
                    $this->trackDefinitionLazyState($marker['content'], $state, $divFences, $quoteDepth, $level + 1, $breakRun);

                    return;
                }
            }
        }
        $this->trackBlockQuoteLazyState($content, $state);
        if (!$state['inFence'] && !$state['inComment']) {
            $quoteDepth = 0;
        }
    }

    /**
     * Charge a probe view to the outermost list item or definition; false once that container's
     * budget is spent, and the lazy-line tracker decides from then on.
     */
    private function reserveLazyProbe(int $lines, int $bytes): bool
    {
        $root = $this->lazyProbeRoot ?? $this;
        $root->lazyProbeLines += $lines;
        $root->lazyProbeBytes += $bytes;

        return $root->lazyProbeLines <= static::LAZY_PROBE_MAX_LINES && $root->lazyProbeBytes <= static::LAZY_PROBE_MAX_BYTES;
    }

    /**
     * Whether a probe view of at least these lines and bytes still fits the container's budget.
     */
    private function lazyProbeFits(int $lines, int $bytes): bool
    {
        $root = $this->lazyProbeRoot ?? $this;

        return $root->lazyProbeLines + $lines <= static::LAZY_PROBE_MAX_LINES
            && $root->lazyProbeBytes + $bytes <= static::LAZY_PROBE_MAX_BYTES;
    }

    /**
     * Charge a container body the probe kept lines past a tracker cut in, since parsing it may
     * cost more than the body the tracker leaves; false sends the body back to the tracker's cut.
     *
     * @param array<string> $lines
     */
    private function reserveLazyBody(array $lines): bool
    {
        return $this->reserveLazyProbe(count($lines), array_sum(array_map(strlen(...), $lines)) + count($lines));
    }

    /**
     * A probe that met a decision only the lazy-line tracker makes cannot answer for the body
     * around it; every enclosing probe then yields the tracker's answer.
     */
    private function markProbeUnsure(): void
    {
        if ($this->continuationLines !== null) {
            $this->probeUnsure = true;
        }
    }

    /**
     * Whether an unindented line ends a list item's nested content rather than continuing it.
     */
    private function endsListItem(string $trimmed): bool
    {
        return $this->opensBlock($trimmed) || preg_match('/^:(?: |$)/', $trimmed) === 1;
    }

    /**
     * Whether an unindented line ends a definition body rather than continuing it lazily.
     */
    private function endsDefinitionBody(string $line): bool
    {
        // A `>` opens a quote only before a space, a tab or the line end; `>5` is text.
        return ($this->isBlockElementStart($line) && ($line[0] !== '>' || $this->isQuotePrefixAt($line, 0)))
            // isBlockElementStart() misses breaks that mix `-` and `*`.
            || preg_match('/^(?:[-*][ \t]*){3,}$/', $line) === 1
            || preg_match('/^\[([^\]]*)\]:(?=[ \t]|$)|^\{/', $line) === 1;
    }

    /**
     * Where a list item's lazy run ends: the probe's answer, or the lazy-line tracker's first cut
     * in the run where the probe cannot answer or $probe is false.
     *
     * @param array<string> $bodyLines
     * @param array<bool> $bodyRaw
     * @param int $contentIndent
     * @param array<string> $subLines
     * @param array<string|null> $subRaw
     * @param array<int, int> $candidates
     * @param array<int, int> $trackerCuts
     * @param bool $probe Whether the item belongs to an outermost container the probe serves.
     */
    private function itemLazyCut(
        array $bodyLines,
        array $bodyRaw,
        int $contentIndent,
        array $subLines,
        array $subRaw,
        array $candidates,
        array $trackerCuts,
        bool $probe,
    ): ?int {
        $cut = $probe ? $this->firstNonLazyItemLine($bodyLines, $bodyRaw, $contentIndent, $subLines, $subRaw, $candidates) : false;
        if ($cut === false) {
            // Earlier runs keep their answers; this run gets the tracker's.
            $this->markProbeUnsure();

            return $candidates === [] ? null : self::trackerLazyCut($candidates, $trackerCuts);
        }

        return $cut;
    }

    /**
     * Charge an item body, up to $end of its nested lines, to the container's budget with the
     * padding parseListItemBody() gives it at the least indent of the first $stripEnd nested
     * lines. Returns the body's lines, whether each is raw, and that indent; null once the
     * budget is spent.
     *
     * @param array<string> $bodyLines
     * @param array<bool> $bodyRaw
     * @param int $contentIndent
     * @param array<string> $subLines
     * @param array<string|null> $subRaw
     * @param int $end
     * @param int $stripEnd
     *
     * @return array{list<string>, list<bool>, int}|null
     */
    private function reserveItemBody(
        array $bodyLines,
        array $bodyRaw,
        int $contentIndent,
        array $subLines,
        array $subRaw,
        int $end,
        int $stripEnd,
    ): ?array {
        if (!$this->reserveLazyProbe(0, 0)) {
            return null;
        }
        $strip = $contentIndent;
        foreach ([...array_filter($bodyLines, static fn (int $index): bool => $bodyRaw[$index], ARRAY_FILTER_USE_KEY), ...array_slice($subRaw, 0, $stripEnd)] as $line) {
            if ($line !== null && !IndentationHelper::isBlankLine($line)) {
                $strip = min($strip, IndentationHelper::getLeadingSpaces($line));
            }
        }
        $lines = [...array_values($bodyLines), ''];
        $raw = [...array_values($bodyRaw), false];
        foreach (array_slice($subLines, 0, $end, true) as $subIndex => $subContent) {
            $lines[] = $subRaw[$subIndex] ?? $subContent;
            $raw[] = $subRaw[$subIndex] !== null;
        }
        $shift = $contentIndent - $strip;
        $bytes = 0;
        foreach ($lines as $index => $line) {
            $bytes += strlen($line) + 1 + ($raw[$index] || $line === '' ? 0 : $shift);
        }

        return $this->reserveLazyProbe(count($lines), $bytes) ? [$lines, $raw, $strip] : null;
    }

    /**
     * The first lazy-looking line of an item's nested lines that the item's body parse does not
     * continue a paragraph with, as an index into $subLines. The body is shifted the way
     * parseListItemBody() shifts it, blocks before the nested lines included.
     *
     * @param array<string> $bodyLines
     * @param array<bool> $bodyRaw
     * @param int $contentIndent
     * @param array<string> $subLines
     * @param array<string|null> $subRaw
     * @param array<int, int> $candidates Indexes into $subLines.
     *
     * @return int|false|null False when the lazy-line tracker decides.
     */
    private function firstNonLazyItemLine(
        array $bodyLines,
        array $bodyRaw,
        int $contentIndent,
        array $subLines,
        array $subRaw,
        array $candidates,
    ): int|false|null {
        if ($candidates === []) {
            return null;
        }
        // The probe parses no line past the last candidate; only those are copied and charged.
        $view = $this->reserveItemBody($bodyLines, $bodyRaw, $contentIndent, $subLines, $subRaw, max(array_keys($candidates)) + 1, count($subLines));
        if ($view === null) {
            return false;
        }
        [$lines, $raw, $strip] = $view;
        $shift = str_repeat(' ', $contentIndent - $strip);
        foreach ($lines as $index => $line) {
            $lines[$index] = $raw[$index]
                ? IndentationHelper::stripLeadingIndent($line, $strip)
                : ($line === '' ? '' : $shift . $line);
        }
        $offset = count($bodyLines) + 1;
        $cut = $this->firstNonLazyLine(
            $lines,
            array_map(static fn (int $index): int => $index + $offset, array_keys($candidates)),
        );

        return is_int($cut) ? $cut - $offset : $cut;
    }

    /**
     * The first of a container body's candidate lazy lines that the block parser does not
     * read as a paragraph, heading or caption continuation, or null when it reads them all so.
     *
     * A lazy line continues a container only while the deepest open block takes inline text
     * (djot.js `isLazy`). Parsing the body decides that with the same container rules the real
     * parse uses, so list items, quotes and definition bodies share one answer. The probe runs
     * on its own parser: no warnings, references or attributes leak into this one.
     *
     * @param array<int, string> $lines The body as its own parse will see it.
     * @param array<int, int> $candidates Indexes into $lines, ascending.
     *
     * @return int|false|null False when the probe cannot answer and the lazy-line tracker decides.
     */
    private function firstNonLazyLine(array $lines, array $candidates): int|false|null
    {
        // A line's place depends only on the lines before it, so the probe parses no further.
        if ($candidates === []) {
            return null;
        }
        $continuations = $this->probeContinuationLines(array_slice(array_values($lines), 0, max($candidates) + 1));
        if ($continuations === false) {
            return false;
        }
        $cut = null;
        foreach ($candidates as $index) {
            if (!isset($continuations[$index])) {
                $cut = $index;

                break;
            }
        }

        return $cut;
    }

    /**
     * The lines the block parser reads as paragraph, heading or caption continuations, by index,
     * or false when the probe cannot answer.
     *
     * @param list<string> $lines
     *
     * @return array<int, true>|false
     */
    private function probeContinuationLines(array $lines): array|false
    {
        // The probe cannot run custom block or inline callbacks, which may hold state (an inline
        // one may return the image a caption attaches to), nor a subclass's block parsing.
        if (
            $this->customBlockPatterns !== [] || $this->inlineParser->getInlinePatterns() !== []
            || ($this->lazyProbeRoot ?? $this)::class !== self::class
        ) {
            return false;
        }
        // An attribute block left open may close on a later line, which the probe does not see.
        foreach ($lines as $line) {
            $lead = strspn($line, " \t");
            if (($line[$lead] ?? '') === '{' && AttributeParser::findEnd($line, $lead) === null) {
                return false;
            }
        }
        if ($this->lazyProbe === null) {
            $this->lazyProbe = new self(
                nestedBlocksInLists: $this->nestedBlocksInLists,
                blocksInterruptParagraphs: $this->blocksInterruptParagraphs,
                nestedListsWithoutBlankLine: $this->nestedListsWithoutBlankLine,
            );
            // Only block structure matters here, so inline text is not parsed, except in a
            // paragraph that may hold the lone image a caption attaches to. A plain InlineParser
            // parses that one: a subclass loses its linear attribute scans.
            $this->lazyProbe->inlineParser = new class ($this->lazyProbe, new InlineParser($this->lazyProbe)) extends InlineParser {
                public function __construct(BlockParser $blockParser, private InlineParser $imageParser)
                {
                    parent::__construct($blockParser);
                }

                public function parse(Node $parent, string $text, mixed ...$options): void
                {
                    if ($parent instanceof Paragraph && str_contains($text, '![')) {
                        $this->imageParser->parse($parent, $text, ...$options);
                    }
                }
            };
        }
        $probe = $this->lazyProbe;
        $probe->nestingDepth = $this->nestingDepth;
        $probe->continuationLines = [];
        $probe->lazyProbeRoot = $this->lazyProbeRoot ?? $this;
        $probe->probeUnsure = false;
        $probe->probeListDepth = 0;
        $probe->inLazyContainer = false;
        $probe->parseBlocks(new Document(), $lines, 0, array_keys($lines));
        // Block attribute and abbreviation lines bind to blocks or the container around them in
        // ways a lazy line's place does not follow; the lazy-line tracker decides there.
        if ($probe->probeUnsure) {
            return false;
        }

        return $probe->continuationLines ?? [];
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $nested = $this->inLazyContainer;
        $this->inLazyContainer = true;
        $this->probeListDepth++;
        try {
            return $this->parseListBlock($parent, $lines, $start, $lineMap, $nested);
        } finally {
            $this->inLazyContainer = $nested;
            $this->probeListDepth--;
        }
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     * @param bool $nested Whether an enclosing list item or definition is being parsed.
     */
    private function parseListBlock(Node $parent, array $lines, int $start, ?array $lineMap, bool $nested): ?int
    {
        // Only an outermost container outside a probe gets probes, and a budget per item.
        $outermost = !$nested && $this->continuationLines === null;
        $line = $lines[$start];

        // Try to match the list item marker. The marker may carry leading
        // indentation: at the top level (or any block boundary) djot treats a
        // leading-indented marker as a list, since indentation is only
        // significant for nesting. The leading indent becomes the list's base
        // indentation below. Lazy-continuation lines never reach here (they are
        // collected by the open paragraph or the enclosing list item first).
        $listInfo = $this->listParser->parseListItemMarker(ltrim($line, " \t"));
        if ($listInfo === null) {
            return null;
        }

        // Definition lists are handled separately in djot. That parser wants `:` in the
        // first column and takes the pending attributes, so an indented marker stays text here.
        if ($listInfo['type'] === ListBlock::TYPE_DEFINITION) {
            if ($line[0] !== ':') {
                return null;
            }
            // A definition list is no list level: it starts as if tryParseList() had not run.
            $this->inLazyContainer = $nested;
            $this->probeListDepth--;
            try {
                return $this->tryParseDjotDefinitionList($parent, $lines, $start, $lineMap);
            } finally {
                $this->inLazyContainer = true;
                $this->probeListDepth++;
            }
        }

        // Disambiguate roman vs alphabetical for single-letter markers
        // by looking at subsequent items
        if (!empty($listInfo['ambiguous'])) {
            $listInfo = $this->listParser->disambiguateListStyle($listInfo, $lines, $start);
        }
        // A probe answers for one nested list level; deeper lists leave the container to the tracker.
        if ($this->continuationLines !== null && $this->probeListDepth > 1) {
            $this->probeUnsure = true;
        }

        // Get the base indentation of this list
        $baseIndent = IndentationHelper::getLeadingSpaces($line);

        /** @var string $listType */
        $listType = $listInfo['type'];
        /** @var int $listStart */
        $listStart = $listInfo['start'] ?? 1;
        /** @var string|null $listMarker */
        $listMarker = $listInfo['marker'] ?? null;
        /** @var string|null $listStyle */
        $listStyle = $listInfo['style'] ?? null;

        $list = new ListBlock(
            $listType,
            $listStart,
            true, // Start as tight
            $listMarker,
            $listStyle,
        );

        // Save and clear pending attributes - they apply to the list, not inner content
        $listAttributes = $this->pendingAttributes;
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        $i = $start;
        $count = count($lines);
        $lastItemHadBlankAfter = false;
        $firstItem = true; // Track first item to use listInfo directly
        // An item's blocks are parsed in one piece when the item ends, so a
        // container its first block opens (a definition, a note) keeps the
        // indented content that follows a blank line.
        $bodyItem = null;
        $bodyLines = [];
        $bodyLineMap = [];
        // Per body line: true when it still carries its source indentation.
        $bodyRaw = [];
        $bodyContentIndent = 0;

        while ($i < $count) {
            $currentLine = $lines[$i];

            // Skip blank lines, track them for tight/loose determination
            if (IndentationHelper::isBlankLine($currentLine)) {
                $lastItemHadBlankAfter = true;
                $i++;

                continue;
            }

            // Get indentation of current line
            $currentIndent = IndentationHelper::getLeadingSpaces($currentLine);

            // A less indented line ends the list, unless it is the list's next item.
            if ($currentIndent < $baseIndent) {
                $lowerInfo = $this->listParser->parseListItemMarker(ltrim($currentLine));
                if ($firstItem || $lowerInfo === null || !$this->listParser->itemMatchesList($listInfo, $lowerInfo)) {
                    break;
                }
                $baseIndent = $currentIndent;
            }

            // Check for indented continuation (after blank line = nested content)
            if ($lastItemHadBlankAfter && $currentIndent > $baseIndent) {
                // Content after blank line with indentation belongs to previous item
                if ($bodyItem !== null) {
                    $bodyBlankLine = $this->sourceLineFor($lineMap, $i - 1);
                    // Collect all indented content at this new level
                    $subLines = [];
                    $subLineMap = [];
                    $subRaw = [];
                    $subIndent = $currentIndent;
                    $sawBlankLine = false;
                    $brokeForParentContent = false;
                    // The current run of lazy-looking lines, by index into $subLines, with their index
                    // into $lines. One probe answers for the run, since a line such as `^ ` can end a
                    // paragraph its run opened; each run is decided on its own.
                    $lazyCandidates = [];
                    $lazyCut = null;
                    // The lazy-line tracker's answer, for when the probe cannot give one: lazy lines it
                    // saw no open paragraph for, by index into $subLines, with their index into $lines.
                    $trackerCuts = [];
                    $subState = [
                        'inFence' => false,
                        'fenceChar' => '',
                        'fenceLength' => 0,
                        'inComment' => false,
                        'commentLength' => 0,
                        'paragraphOpen' => false,
                        'headingOpen' => false,
                    ];
                    $subContainers = [];
                    $subTrackedLines = 0;
                    // Bytes of the body and nested lines so far, the least a probe view of them costs.
                    $viewBytes = array_sum(array_map(strlen(...), $bodyLines)) + count($bodyLines) + 1;
                    while ($i < $count) {
                        $subLine = $lines[$i];
                        // Probe a lazy run once it ends in a line the item takes anyway, so no
                        // nested block after a rejected run is parsed on speculation.
                        if (
                            $lazyCandidates !== [] && $subRaw[array_key_last($subRaw)] === null
                            && (IndentationHelper::isBlankLine($subLine) || IndentationHelper::getLeadingSpaces($subLine) > $baseIndent)
                        ) {
                            $lazyCut = $this->itemLazyCut($bodyLines, $bodyRaw, $bodyContentIndent, $subLines, $subRaw, $lazyCandidates, $trackerCuts, $outermost);
                            if ($lazyCut !== null) {
                                break;
                            }
                            $lazyCandidates = [];
                        }
                        if (IndentationHelper::isBlankLine($subLine)) {
                            $subLines[] = '';
                            $subLineMap[] = $this->sourceLineFor($lineMap, $i);
                            $subRaw[] = $subLine;
                            $viewBytes++;
                            $sawBlankLine = true;
                            $i++;

                            continue;
                        }
                        $lineIndent = IndentationHelper::getLeadingSpaces($subLine);

                        // Any line indented past the marker belongs to the item.
                        if ($lineIndent > $baseIndent) {
                            $subLines[] = IndentationHelper::stripLeadingIndent($subLine, $subIndent);
                            $viewBytes += strlen($subLine) + 1;
                            $subLineMap[] = $this->sourceLineFor($lineMap, $i);
                            $subRaw[] = $subLine;
                            $sawBlankLine = false;
                            $i++;
                        } else {
                            // Line is at or before base indent - check if it starts a new block or list item
                            $trimmedLine = ltrim($subLine);
                            // After a blank line, content dropping back to base indent
                            // starts a new item or a block outside the list.
                            if ($sawBlankLine) {
                                $lastItemHadBlankAfter = true;
                                $brokeForParentContent = true;

                                break;
                            }
                            $itemInfo = $this->listParser->parseListItemMarker($trimmedLine);
                            $sameStyle = !isset($listInfo['style']) || !isset($itemInfo['style']) || $itemInfo['style'] === $listInfo['style'];
                            if ($itemInfo !== null && $itemInfo['type'] === $listInfo['type'] && $itemInfo['marker'] === $listInfo['marker'] && $sameStyle) {
                                break;
                            }
                            // A base-indent line that opens a real block ends the list
                            // content; `>x` or `***x` opens none and stays lazy text.
                            if ($this->endsListItem($trimmedLine)) {
                                break;
                            }
                            // Only an open paragraph takes a lazy line; the item's body parse decides for
                            // each, or the tracker where the probe cannot answer.
                            if ($this->containersLeaveParagraphOpen($subLines, $subTrackedLines, $subState, $subContainers) === false) {
                                $trackerCuts[count($subLines)] = $i;
                            }
                            $lazyCandidates[count($subLines)] = $i;
                            $subLines[] = $trimmedLine;
                            $subLineMap[] = $this->sourceLineFor($lineMap, $i);
                            $subRaw[] = null;
                            $sawBlankLine = false;
                            $i++;
                            $viewBytes += strlen($trimmedLine) + 1;
                            // A run the tracker cut that no probe can take back ends now, unbuffered.
                            if (
                                $trackerCuts !== [] && array_key_last($trackerCuts) >= array_key_first($lazyCandidates)
                                && (!$outermost || !$this->lazyProbeFits(count($bodyLines) + 1 + count($subLines), $viewBytes))
                            ) {
                                $lazyCut = $this->itemLazyCut($bodyLines, $bodyRaw, $bodyContentIndent, $subLines, $subRaw, $lazyCandidates, $trackerCuts, false);

                                break;
                            }
                        }
                    }
                    if ($lazyCut === null && $lazyCandidates !== []) {
                        $lazyCut = $this->itemLazyCut($bodyLines, $bodyRaw, $bodyContentIndent, $subLines, $subRaw, $lazyCandidates, $trackerCuts, $outermost);
                    }
                    // A tracker cut before the item's end is one a probe overrode.
                    $firstTrackerCut = $trackerCuts === [] ? null : min(array_keys($trackerCuts));
                    if (
                        $firstTrackerCut !== null && $firstTrackerCut < ($lazyCut ?? count($subLines))
                        && $this->reserveItemBody($bodyLines, $bodyRaw, $bodyContentIndent, $subLines, $subRaw, $lazyCut ?? count($subLines), $lazyCut ?? count($subLines)) === null
                    ) {
                        $this->markProbeUnsure();
                        $lazyCut = $firstTrackerCut;
                    }
                    if ($lazyCut !== null) {
                        $i = $lazyCandidates[$lazyCut] ?? $trackerCuts[$lazyCut];
                        array_splice($subLines, $lazyCut);
                        array_splice($subLineMap, $lazyCut);
                        array_splice($subRaw, $lazyCut);
                        $brokeForParentContent = true;
                        $lastItemHadBlankAfter = false;
                    }
                    // Remove trailing blank lines from subLines
                    $subLineCount = count($subLines);
                    while ($subLineCount > 0 && $subLines[$subLineCount - 1] === '') {
                        array_pop($subLines);
                        array_pop($subLineMap);
                        array_pop($subRaw);
                        $subLineCount--;
                    }
                    if ($subLines !== []) {
                        $bodyLines[] = '';
                        $bodyLineMap[] = $bodyBlankLine;
                        $bodyRaw[] = false;
                        foreach ($subLines as $subIndex => $subContent) {
                            $bodyLines[] = $subRaw[$subIndex] ?? $subContent;
                            $bodyLineMap[] = $subLineMap[$subIndex];
                            $bodyRaw[] = $subRaw[$subIndex] !== null;
                        }
                    }
                    // In djot, blank lines within nested content don't make the parent list loose
                    // The list is only loose if there's a blank line directly after item content
                    // (before nested content starts), which is already handled elsewhere
                    // Only reset if we didn't break to handle content at parent level
                    if (!$brokeForParentContent) {
                        $lastItemHadBlankAfter = false;
                    }

                    continue;
                }
            }

            // For first item, use the already-parsed listInfo (may have been disambiguated)
            // For subsequent items, parse fresh
            $trimmedLine = ltrim($currentLine);
            if ($firstItem) {
                $itemInfo = $listInfo;
                $firstItem = false;
            } else {
                // Only match items at the same indentation level
                if ($currentIndent !== $baseIndent) {
                    break;
                }
                $itemInfo = $this->listParser->parseListItemMarker($trimmedLine);

                // Check if this is a list item of the same type, marker, and style
                if ($itemInfo === null || !$this->listParser->itemMatchesList($listInfo, $itemInfo)) {
                    break;
                }
            }

            $heldBlank = false;
            if ($this->parseListItemBody($bodyItem, $bodyLines, $bodyLineMap, $bodyRaw, $bodyContentIndent, $heldBlank)) {
                $list->setTight(false);
            }
            // A blank line before this item makes the list loose, unless the
            // previous item ends in a nested list, which takes it.
            if ($lastItemHadBlankAfter && !$heldBlank) {
                $list->setTight(false);
            }
            if ($outermost) {
                $this->lazyProbeLines = 0;
                $this->lazyProbeBytes = 0;
            }

            /** @var string|null $taskMarker */
            $taskMarker = $itemInfo['taskMarker'] ?? null;
            $listItem = new ListItem($taskMarker);
            $bodyItem = $listItem;
            $bodyContentIndent = 0;
            $listItemSourceLine = $this->sourceLineFor($lineMap, $i);
            /** @var string $itemContent */
            $itemContent = $itemInfo['content'];

            // A sublist opened on this item's marker line (`- - A`): the content
            // itself begins with a list marker. Such an inner list must behave like
            // any other nested container - its item stays open and absorbs blocks
            // indented to the inner content column, and a following same-indent
            // marker continues it. We achieve that by collecting the whole nested
            // region into the item's lines below and parsing it as blocks, so the
            // recursive list parser builds a persistent inner list (matching the
            // reference djot.js). Definition lists keep their dedicated handling.
            $markerLineSublist = $itemContent !== ''
                && ($subMarker = $this->listParser->parseListItemMarker($itemContent)) !== null
                && $subMarker['type'] !== ListBlock::TYPE_DEFINITION;

            // Collect item content lines (without blank line = tight continuation)
            /** @var array<string> $itemLines */
            $itemLines = [$itemContent];
            $itemLineMap = [$listItemSourceLine];
            $i++;
            $lastItemHadBlankAfter = false;
            $hasNonMarkerContinuation = false;

            // Calculate content indent based on list type and marker width
            // For bullet lists (including task lists): use 2 (for "- ")
            // For ordered lists: use actual marker width (varies with number length)
            // Task list checkbox is considered part of content, not marker
            if ($listType === ListBlock::TYPE_ORDERED) {
                // Ordered list marker width = length of trimmed line - length of content
                // Examples: "1. " = 3, "10. " = 4, "(1) " = 4, "(10) " = 5
                $markerWidth = strlen($trimmedLine) - strlen($itemContent);
                // Marker-adjacent attributes (`1.{.x} item`) sit between the marker
                // and the content but are not part of the content-indent column, so
                // exclude them from the marker width.
                if (isset($itemInfo['attrs'])) {
                    /** @var string $markerAttrsRaw */
                    $markerAttrsRaw = $itemInfo['attrs'];
                    $markerWidth -= strlen('{' . $markerAttrsRaw . '}');
                }
            } else {
                // Bullet and task lists use 2-char base marker ("- " or "* " or "+ ")
                $markerWidth = 2;
            }
            $contentIndent = $baseIndent + $markerWidth;
            $bodyContentIndent = $contentIndent;
            // A sublist opened on the marker line keeps its source column (past a
            // task box or extra spaces), which decides what the lines below continue.
            $contentColumn = $baseIndent + strlen($trimmedLine) - strlen($itemContent);
            if ($markerLineSublist && $contentColumn > $contentIndent) {
                $itemLines[0] = str_repeat(' ', $contentColumn - $contentIndent) . $itemContent;
            }
            $itemState = [
                'inFence' => false,
                'fenceChar' => '',
                'fenceLength' => 0,
                'inComment' => false,
                'commentLength' => 0,
                'paragraphOpen' => false,
                'headingOpen' => false,
            ];
            $itemDivFences = [];
            $itemQuoteDepth = 0;
            $this->trackDefinitionLazyState($itemContent, $itemState, $itemDivFences, $itemQuoteDepth);
            $plainParagraph = $itemState['paragraphOpen'] && !$this->opensBlock($itemContent);
            $paragraphCodeWidth = $plainParagraph
                ? $this->codeSpanDelimiterAfterListLine($itemContent)
                : 0;
            // The open paragraph of a note or list item on the marker line, which an
            // under-indented block line closes.
            $itemNoteOpen = $itemState['paragraphOpen']
                && (str_starts_with($itemContent, '[^') || $this->listParser->parseListItemMarker($itemContent) !== null);

            while ($i < $count) {
                $nextLine = $lines[$i];

                if (IndentationHelper::isBlankLine($nextLine)) {
                    if (!$itemState['inFence'] && !$itemState['inComment'] && $itemDivFences === []) {
                        break;
                    }
                    // Keep the spaces past the content column: a raw or code block shows them.
                    $itemLines[] = IndentationHelper::stripLeadingIndent($nextLine, $contentIndent);
                    $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                    $this->trackDefinitionLazyState('', $itemState, $itemDivFences, $itemQuoteDepth);
                    if (!$itemState['paragraphOpen']) {
                        $plainParagraph = false;
                        $paragraphCodeWidth = 0;
                    }
                    $hasNonMarkerContinuation = true;
                    $i++;

                    continue;
                }

                $nextIndent = IndentationHelper::getLeadingSpaces($nextLine);
                $nextTrimmed = ltrim($nextLine);
                // An unindented line is lazy text only when it opens no block.
                if ($nextIndent <= $baseIndent && (!$itemState['paragraphOpen'] || $this->opensBlock($nextLine))) {
                    break;
                }

                // Check if next line starts a new list item at same level (base indent)
                if ($nextIndent === $baseIndent) {
                    $nextInfo = $this->listParser->parseListItemMarker($nextTrimmed);
                    if ($nextInfo !== null) {
                        break;
                    }
                    // Non-list content at base indent - check if it starts another block
                    if ($this->startsNewBlock($nextTrimmed)) {
                        break;
                    }
                    // An empty item (bare marker, no content yet) has no open
                    // paragraph, so a following base-indent line cannot be lazy
                    // continuation - it starts a new block outside the list.
                    if ($itemContent === '' && $itemLines === ['']) {
                        break;
                    }
                }

                $attributeInsideCode = $itemState['paragraphOpen']
                    && $paragraphCodeWidth > 0
                    && $nextIndent >= $contentIndent
                    && preg_match('/^\{([^{}]+)\}\s*$/', $nextTrimmed);
                // Check for list item attributes (must be at content indent, be a standalone attribute block)
                if (
                    !$itemState['inFence'] && !$itemState['inComment']
                    && $nextIndent >= $contentIndent
                    && preg_match('/^\{([^{}]+)\}\s*$/', $nextTrimmed, $attrMatch)
                    && !$attributeInsideCode
                ) {
                    // This is a list item attribute line - don't add to content
                    break;
                }

                // Content at content indent or more is continuation (even if it looks like a list marker)
                // In djot, "  - b" after "- a" (no blank line) is literal text, not a nested list
                // Unless nested blocks in lists are enabled, indented block markers
                // are treated as plain continuation text here.
                if ($nextIndent >= $contentIndent) {
                    // A note marked at the content column needs deeper lines.
                    if ($itemNoteOpen && $nextIndent === $contentIndent && $this->opensBlock($nextLine)) {
                        $itemState['paragraphOpen'] = false;
                    }
                    // If the active list-nesting mode treats this indented line
                    // as a nested block, break out so normal nesting handles it.
                    if (
                        !$itemState['inFence'] && !$itemState['inComment'] && $itemDivFences === []
                        && $this->allowsImmediateNestedBlock($nextTrimmed, $lines, $i)
                    ) {
                        break;
                    }
                    // Text continuation of the item (not a nested block, which
                    // breaks out above): strip all leading whitespace. Indentation
                    // beyond the content column is not significant for plain text,
                    // matching the reference implementation.
                    $itemLines[] = IndentationHelper::stripLeadingIndent($nextLine, $contentIndent);
                    $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                } else {
                    // Lazy continuation (not properly indented but not at base level either)
                    if ($itemNoteOpen && $this->opensBlock($nextLine)) {
                        $itemState['paragraphOpen'] = false;
                    }
                    $itemLines[] = $nextTrimmed;
                    $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                }
                $tracked = $itemLines[count($itemLines) - 1];
                $wasOpen = $itemState['paragraphOpen'];
                $this->trackDefinitionLazyState($tracked, $itemState, $itemDivFences, $itemQuoteDepth);
                if ($attributeInsideCode) {
                    $itemState['paragraphOpen'] = true;
                }
                if ($itemState['paragraphOpen']) {
                    if (!$wasOpen) {
                        $plainParagraph = !$this->opensBlock($tracked);
                    }
                    if (!$plainParagraph) {
                        $paragraphCodeWidth = 0;
                    } elseif ($wasOpen && $paragraphCodeWidth > 0) {
                        $paragraphCodeWidth = $this->codeSpanDelimiterAfterListLine(
                            $tracked,
                            $paragraphCodeWidth,
                        );
                    } else {
                        $paragraphCodeWidth = $this->codeSpanDelimiterAfterListLine($tracked);
                    }
                } else {
                    $plainParagraph = false;
                    $paragraphCodeWidth = 0;
                }
                $itemNoteOpen = $itemState['paragraphOpen'] && (str_starts_with($tracked, '[^')
                    || ($itemNoteOpen && $wasOpen && !$this->opensBlock($tracked)));
                $hasNonMarkerContinuation = true;
                $i++;
            }

            // Marker-line sublist (`- - A`): pull the whole nested region into
            // this item's lines so the recursive parse builds a persistent inner
            // list. A line that belongs to the inner list is either indented past
            // the inner marker column (`> $contentIndent` - inner item content or
            // a deeper sublist), or a list marker sitting exactly at the inner
            // marker column (`== $contentIndent` - a following/sibling item). A
            // non-marker line at the inner marker column, or anything less
            // indented, is outer-item (or higher-level) content and ends the
            // region, left for the outer loop to attach correctly. Without this
            // the outer "indented continuation" path would steal the inner item's
            // blocks and attach them beside the inner list, on the outer item.
            $markerLineSublistParsed = false;
            if ($markerLineSublist) {
                $j = $i;
                $gathered = [];
                $gatheredLineMap = [];
                $consumedThrough = $i;
                $gatherState = [
                    'inFence' => false,
                    'fenceChar' => '',
                    'fenceLength' => 0,
                    'inComment' => false,
                    'commentLength' => 0,
                    'paragraphOpen' => false,
                    'headingOpen' => false,
                ];
                $gatherDivFences = [];
                $gatherQuoteDepth = 0;
                $this->trackDefinitionLazyState($itemContent, $gatherState, $gatherDivFences, $gatherQuoteDepth);
                while ($j < $count) {
                    $subLine = $lines[$j];
                    if (IndentationHelper::isBlankLine($subLine)) {
                        $gathered[] = '';
                        $gatheredLineMap[] = $this->sourceLineFor($lineMap, $j);
                        $this->trackDefinitionLazyState('', $gatherState, $gatherDivFences, $gatherQuoteDepth);
                        $j++;

                        continue;
                    }
                    $lineIndent = IndentationHelper::getLeadingSpaces($subLine);
                    if ($lineIndent < $contentIndent) {
                        // A lazy line continues the inner item's open paragraph.
                        if (
                            !$gatherState['paragraphOpen'] || $gathered === [] || $gathered[array_key_last($gathered)] === ''
                            || $this->opensBlock($subLine) || preg_match('/^:(?: |$)/', ltrim($subLine)) === 1
                        ) {
                            // Whether a fence or comment the gathered lines leave open ends the
                            // inner item here is the tracker's guess, not the block parser's.
                            if ($gatherState['inFence'] || $gatherState['inComment']) {
                                $this->markProbeUnsure();
                            }

                            break;
                        }
                        $gathered[] = ltrim($subLine);
                        $gatheredLineMap[] = $this->sourceLineFor($lineMap, $j);
                        $j++;
                        $consumedThrough = $j;

                        continue;
                    }
                    if (
                        $lineIndent === $contentIndent
                        && $this->listParser->parseListItemMarker(ltrim($subLine)) === null
                    ) {
                        // A non-marker line sitting exactly at the inner marker
                        // column is the inner item's content only when it lazily
                        // continues an open paragraph (the previously gathered line
                        // is non-blank). After a blank line, or with nothing open
                        // before it, it is outer-item content and ends the region.
                        $previousIsOpenParagraph = $gathered !== []
                            && $gathered[array_key_last($gathered)] !== '';
                        if (!$previousIsOpenParagraph) {
                            break;
                        }
                    }
                    $gathered[] = IndentationHelper::stripLeadingIndent($subLine, $contentIndent);
                    $gatheredLineMap[] = $this->sourceLineFor($lineMap, $j);
                    $this->trackDefinitionLazyState(ltrim($gathered[array_key_last($gathered)]), $gatherState, $gatherDivFences, $gatherQuoteDepth);
                    $j++;
                    $consumedThrough = $j;
                }
                // Drop trailing blank lines collected past the last real content.
                while ($gathered !== [] && $gathered[array_key_last($gathered)] === '') {
                    array_pop($gathered);
                    array_pop($gatheredLineMap);
                }
                if ($gathered !== []) {
                    if ($itemLines !== [] && $itemLines[array_key_last($itemLines)] !== '') {
                        $itemLines[] = '';
                        $itemLineMap[] = -1;
                    }
                    foreach ($gathered as $gatheredIndex => $gatheredLine) {
                        $itemLines[] = $gatheredLine;
                        $itemLineMap[] = $gatheredLineMap[$gatheredIndex];
                    }
                    // Resume after the last consumed content line, not past blank
                    // lines that precede outer content (the outer loop needs them
                    // to detect the loose-list boundary).
                    $i = $consumedThrough;
                    $hasNonMarkerContinuation = true;
                    $markerLineSublistParsed = true;
                }
            }

            // Check for list item attributes on the next line.
            //
            // Rule: a standalone {...} line attaches to the <li> ONLY when it
            // is the last content line of the item. If another block follows
            // within the same item, push the {...} back into itemLines so it
            // is parsed as a standard djot block attribute for the following
            // block inside the item. This keeps the list / item intact instead
            // of terminating it on a mid-item {...} line.
            // Marker-adjacent attributes (`+{.blue} item`, jgm/djot#262) attach to
            // the <li>. They seed the item attributes; the soft-deprecated
            // separate-line form below merges on top of them.
            $itemAttributes = [];
            if (isset($itemInfo['attrs'])) {
                /** @var string $markerAttrsRaw */
                $markerAttrsRaw = $itemInfo['attrs'];
                $itemAttributes = AttributeParser::parseOrdered($markerAttrsRaw);
            }
            $parseItemLinesAsBlocks = $markerLineSublistParsed;
            if (!$markerLineSublistParsed && $i < $count) {
                $potentialAttrLine = $lines[$i];
                $trimmedAttrLine = ltrim($potentialAttrLine);
                if (
                    preg_match('/^\{([^{}]+)\}\s*$/', $trimmedAttrLine, $attrMatch)
                    && IndentationHelper::getLeadingSpaces($potentialAttrLine) >= $contentIndent
                ) {
                    // An item attribute line moves where the item's lines end; the tracker decides there.
                    if ($this->continuationLines !== null) {
                        $this->probeUnsure = true;
                    }
                    // Peek ahead: is there more item content at content indent
                    // (non-blank, non-sibling-marker)?
                    $hasMoreItemContent = false;
                    if ($i + 1 < $count) {
                        $peekLine = $lines[$i + 1];
                        if (!IndentationHelper::isBlankLine($peekLine)) {
                            $peekIndent = IndentationHelper::getLeadingSpaces($peekLine);
                            if ($peekIndent >= $contentIndent) {
                                $hasMoreItemContent = true;
                            }
                        }
                    }

                    // @todo #189: Default mode still treats tight nested-list
                    // markers as continuation text here. nestedBlocksInLists
                    // handles the natural nested-item/block-attribute case.
                    $peekLineIsAttribute = $hasMoreItemContent
                        && preg_match('/^\{([^{}]+)\}\s*$/', ltrim($lines[$i + 1]), $peekAttrMatch);

                    if ($peekLineIsAttribute) {
                        AttributeParser::parseAndMergeInto($itemAttributes, $attrMatch[1]);
                        AttributeParser::parseAndMergeInto($itemAttributes, $peekAttrMatch[1]);
                        $i += 2;

                        while ($i < $count) {
                            $contLine = $lines[$i];
                            if (IndentationHelper::isBlankLine($contLine)) {
                                break;
                            }
                            $contIndent = IndentationHelper::getLeadingSpaces($contLine);
                            if ($contIndent < $contentIndent) {
                                break;
                            }
                            $contTrimmed = ltrim($contLine);
                            if (!preg_match('/^\{([^{}]+)\}\s*$/', $contTrimmed, $contAttrMatch)) {
                                break;
                            }
                            AttributeParser::parseAndMergeInto($itemAttributes, $contAttrMatch[1]);
                            $i++;
                        }

                        if ($i < $count && !IndentationHelper::isBlankLine($lines[$i])) {
                            $contIndent = IndentationHelper::getLeadingSpaces($lines[$i]);
                            if ($contIndent >= $contentIndent) {
                                if ($itemLines !== [] && $itemLines[array_key_last($itemLines)] !== '') {
                                    $itemLines[] = '';
                                    $itemLineMap[] = -1;
                                }
                                $hasNonMarkerContinuation = true;
                                $parseItemLinesAsBlocks = true;
                                while ($i < $count) {
                                    $contLine = $lines[$i];
                                    if (IndentationHelper::isBlankLine($contLine)) {
                                        break;
                                    }
                                    $contIndent = IndentationHelper::getLeadingSpaces($contLine);
                                    if ($contIndent >= $contentIndent) {
                                        $itemLines[] = IndentationHelper::stripLeadingIndent($contLine, $contentIndent);
                                        $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                                        $i++;
                                    } else {
                                        break;
                                    }
                                }
                            }
                        }
                    } elseif ($hasMoreItemContent) {
                        // {...} is not the item's attribute — it is a block
                        // attribute for the next block in the item. Push it back
                        // into itemLines (stripped of the item's content indent)
                        // and keep consuming further indented continuation lines.
                        // Insert a blank-line separator first so parseBlocks
                        // recognizes the previously-consumed paragraph as closed
                        // and reads {...} as a real block attribute for the
                        // following block, instead of folding everything into
                        // one paragraph (standard djot: paragraphs cannot be
                        // interrupted without a blank line).
                        if ($itemLines !== [] && $itemLines[array_key_last($itemLines)] !== '') {
                            $itemLines[] = '';
                            $itemLineMap[] = -1;
                        }
                        $itemLines[] = IndentationHelper::stripLeadingIndent($potentialAttrLine, $contentIndent);
                        $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                        $hasNonMarkerContinuation = true;
                        $parseItemLinesAsBlocks = true;
                        $i++;
                        while ($i < $count) {
                            $contLine = $lines[$i];
                            if (IndentationHelper::isBlankLine($contLine)) {
                                // A blank line ends the tight continuation here;
                                // any further indented content will be picked up
                                // by the existing loose-list path below.
                                break;
                            }
                            $contIndent = IndentationHelper::getLeadingSpaces($contLine);
                            if ($contIndent >= $contentIndent) {
                                $itemLines[] = IndentationHelper::stripLeadingIndent($contLine, $contentIndent);
                                $itemLineMap[] = $this->sourceLineFor($lineMap, $i);
                                $i++;
                            } else {
                                break;
                            }
                        }
                    } else {
                        AttributeParser::parseAndMergeInto($itemAttributes, $attrMatch[1]);
                        $i++;
                    }
                }
            }

            // A bare marker (no same-line content) that is followed by indented
            // continuation lines owns that content directly: the empty lead line
            // is just the absent marker text, so drop it. This keeps the item from
            // rendering a stray blank line and lets a following indented block
            // (blockquote, code fence, ...) be recognized instead of escaped.
            if ($itemContent === '' && count($itemLines) > 1 && $itemLines[0] === '') {
                array_shift($itemLines);
                array_shift($itemLineMap);
            }

            // For tight lists with continuation lines, check if content starts with
            // a block element. If so, parse as blocks; otherwise parse as plain text.
            // This prevents "-like" lines from being parsed as nested lists while
            // still allowing blockquotes, code blocks, etc. to be properly recognized.
            if ($hasNonMarkerContinuation) {
                $firstLine = ltrim($itemLines[0], ' ');
                if (
                    $parseItemLinesAsBlocks || $this->isBlockElementStart($firstLine)
                    || preg_match('/^\[[^\]]*\]:(?:[ \t]+\S*)?[ \t]*$/', $firstLine)
                    // A marker-line `{...}` may be a block attribute for the lines below.
                    || preg_match('/^\{.*\}[ \t]*$/', $firstLine)
                ) {
                    // Content starts with a block element (blockquote, code fence,
                    // etc.) or we pushed a {...} back into itemLines that must be
                    // recognized as a block attribute for the next block.
                    $bodyLines = $itemLines;
                    $bodyLineMap = $itemLineMap;
                    $bodyRaw = array_fill(0, count($itemLines), false);
                } else {
                    if ($this->continuationLines !== null) {
                        foreach (array_slice($itemLineMap, 1) as $sourceLine) {
                            $this->continuationLines[$sourceLine] = true;
                        }
                    }
                    $paragraph = new Paragraph();
                    // Plain-paragraph item: continuation lines strip ALL leading
                    // whitespace (djot soft-break rule), matching tryParseParagraph().
                    // itemLines keep indent relative to the item for the block-parse
                    // branch above; here that surplus indent would leak into the
                    // inline text (e.g. an over-indented continuation rendering as
                    // "  c" instead of "c").
                    $this->inlineParser->parse(
                        $paragraph,
                        implode("\n", array_map('ltrim', $itemLines)),
                        $itemLineMap[0] ?? $start,
                        $itemLineMap,
                    );
                    $listItem->appendChild($paragraph);
                }
            } elseif ($itemLines !== ['']) {
                // A bare marker with no content is an empty item: leave it childless
                // so it renders as `<li>\n</li>` rather than wrapping a blank line.
                $bodyLines = $itemLines;
                $bodyLineMap = $itemLineMap;
                $bodyRaw = array_fill(0, count($itemLines), false);
            }

            // When a list-nesting mode is active, check for immediate nested
            // content after the initial item paragraph.
            $nestingModeActive = $this->nestedBlocksInLists
                || $this->nestedListsWithoutBlankLine
                || $this->blocksInterruptParagraphs;
            if ($nestingModeActive && $i < $count) {
                $nextLine = $lines[$i];
                $nextIndent = IndentationHelper::getLeadingSpaces($nextLine);

                // Broad nestedBlocksInLists collects any indented content (its
                // original behavior). The granular levers only enter nesting
                // when the leading line actually opens a nestable block.
                $enterNesting = $nextIndent >= $contentIndent;
                if ($enterNesting && !$this->nestedBlocksInLists) {
                    $enterNesting = $this->allowsImmediateNestedBlock(ltrim($nextLine), $lines, $i);
                }

                // If there's indented content that could be a nested block
                if ($enterNesting) {
                    if ($this->parseListItemBody($bodyItem, $bodyLines, $bodyLineMap, $bodyRaw, $bodyContentIndent)) {
                        $list->setTight(false);
                    }
                    $subLines = [];
                    $subLineMap = [];
                    $nestedIndent = $nextIndent;
                    while ($i < $count) {
                        $subLine = $lines[$i];
                        if (IndentationHelper::isBlankLine($subLine)) {
                            // Continue across blank lines (same as standard nesting path)
                            $subLines[] = '';
                            $subLineMap[] = $this->sourceLineFor($lineMap, $i);
                            $i++;

                            continue;
                        }
                        $lineIndent = IndentationHelper::getLeadingSpaces($subLine);
                        // Membership is the item's content indent, not the first
                        // nested line's (possibly deeper) indent: a line that drops
                        // back to the content indent is still item content and must
                        // be kept here, otherwise an over-indented first nested line
                        // would detach it into a top-level block and end the list early.
                        if ($lineIndent < $contentIndent) {
                            // Back to the parent (or a shallower) level: this item's
                            // nested content is done.
                            break;
                        }
                        // Normalize the over-indented nested block by its own indent
                        // so it starts at column 0 (required for the sub-parse to
                        // recognize it as a block); lines that fall back to the item
                        // content indent are stripped by that instead, keeping them
                        // in the item rather than letting them escape.
                        $strip = $lineIndent >= $nestedIndent ? $nestedIndent : $contentIndent;
                        $subLines[] = IndentationHelper::stripLeadingIndent($subLine, $strip);
                        $subLineMap[] = $this->sourceLineFor($lineMap, $i);
                        $i++;
                    }
                    if ($subLines !== []) {
                        $this->parseBlocks($listItem, $subLines, 0, $subLineMap);
                    }
                }
            }

            // Apply attributes to list item
            if ($itemAttributes !== []) {
                foreach ($itemAttributes as $key => $value) {
                    $listItem->setAttribute((string)$key, $value);
                }
            }
            if ($this->trackSourceLines && $listItemSourceLine >= 0 && $listItem->getAttribute('data-source-line') === null) {
                $listItem->setAttribute('data-source-line', (string)($listItemSourceLine + 1));
            }
            $list->appendChild($listItem);
        }
        if ($this->parseListItemBody($bodyItem, $bodyLines, $bodyLineMap, $bodyRaw, $bodyContentIndent)) {
            $list->setTight(false);
        }

        // Apply the saved attributes to the list
        if ($listAttributes !== []) {
            $list->setAttributes($listAttributes);
        }
        $parent->appendChild($list);

        return $i - $start;
    }

    /**
     * Track a code span across plain list-paragraph lines.
     */
    private function codeSpanDelimiterAfterListLine(string $line, int $openWidth = 0): int
    {
        if ($openWidth === 0 && !str_contains($line, '`')) {
            return 0;
        }
        $length = strlen($line);
        $bracketDepth = 0;
        for ($i = 0; $i < $length; $i++) {
            if ($openWidth === 0) {
                if ($line[$i] === '[' || $line[$i] === '<' || $line[$i] === '{' || $line[$i] === ']') {
                    $slashes = 0;
                    for ($previous = $i - 1; $previous >= 0 && $line[$previous] === '\\'; $previous--) {
                        $slashes++;
                    }
                    if ($slashes % 2 === 0) {
                        if ($line[$i] === '[') {
                            $bracketDepth++;
                        } elseif ($line[$i] === '<') {
                            $end = $i + 1 + strcspn($line, "<> \t\n", $i + 1);
                            if ($end < $length && $line[$end] === '>') {
                                $inner = substr($line, $i + 1, $end - $i - 1);
                                if (preg_match('/^(?:[a-zA-Z][a-zA-Z0-9+.-]*:[^\s<>]*|[^\s<>@]+@[^\s<>@]+)$/', $inner)) {
                                    $i = $end;

                                    continue;
                                }
                            }
                        } elseif (
                            $line[$i] === '{' && $i > 0
                            && (!ctype_space($line[$i - 1]) || ($line[$i + 1] ?? '') === '%')
                        ) {
                            $nextBrace = $i + 1 + strcspn($line, "{}\n", $i + 1);
                            if ($nextBrace < $length && $line[$nextBrace] === '}') {
                                $end = AttributeParser::findEnd($line, $i);
                                if (
                                    $end !== null
                                    && AttributeParser::isValid(substr($line, $i + 1, $end - $i - 1))
                                ) {
                                    $i = $end;

                                    continue;
                                }
                            }
                        } elseif ($line[$i] === ']') {
                            $hadOpenBracket = $bracketDepth > 0;
                            if ($hadOpenBracket) {
                                $bracketDepth--;
                            }
                            if ($hadOpenBracket && $bracketDepth === 0 && ($line[$i + 1] ?? '') === '(') {
                                $end = $i + 2 + strcspn($line, "()[] \t\n", $i + 2);
                                if ($end < $length && $line[$end] === ')') {
                                    $i = $end;

                                    continue;
                                }
                            }
                        }
                    }
                }
            }
            if ($line[$i] !== '`') {
                continue;
            }
            if ($openWidth === 0) {
                $slashes = 0;
                for ($previous = $i - 1; $previous >= 0 && $line[$previous] === '\\'; $previous--) {
                    $slashes++;
                }
                if ($slashes % 2 === 1) {
                    continue;
                }
            }
            $runWidth = strspn($line, '`', $i);
            if ($openWidth === 0) {
                $openWidth = $runWidth;
            } elseif ($runWidth === $openWidth) {
                $openWidth = 0;
            }
            $i += $runWidth - 1;
        }

        return $openWidth;
    }

    /**
     * Parse the collected lines of a list item and clear them.
     *
     * Raw lines keep their source indentation, the others sit at the content
     * column. A raw line indented less than that column moves the whole body
     * right, so nested containers compare the columns the source has.
     *
     * @param \Djot\Node\Block\ListItem|null $item
     * @param array<string> $lines
     * @param array<int> $lineMap
     * @param array<bool> $raw
     * @param int $contentIndent
     * @param bool $heldBlank Set when the item ends in a nested list.
     *
     * @return bool Whether a blank line separates two of the item's blocks, which makes the list loose.
     */
    private function parseListItemBody(
        ?ListItem $item,
        array &$lines,
        array &$lineMap,
        array &$raw,
        int $contentIndent,
        bool &$heldBlank = false,
    ): bool {
        $loose = false;
        $heldBlank = false;
        if ($item !== null && $lines !== []) {
            $strip = $contentIndent;
            foreach ($lines as $index => $line) {
                if (($raw[$index] ?? false) && !IndentationHelper::isBlankLine($line)) {
                    $strip = min($strip, IndentationHelper::getLeadingSpaces($line));
                }
            }
            $shift = str_repeat(' ', $contentIndent - $strip);
            foreach ($lines as $index => $line) {
                if ($raw[$index] ?? false) {
                    $lines[$index] = IndentationHelper::stripLeadingIndent($line, $strip);
                } elseif ($shift !== '' && $line !== '') {
                    $lines[$index] = $shift . $line;
                }
            }
            $saved = $this->itemBlockStarts;
            $this->itemBlockStarts = ['item' => $item, 'starts' => []];
            try {
                $this->parseBlocks($item, $lines, 0, $lineMap);
                $starts = $this->itemBlockStarts['starts'] ?? [];
            } finally {
                $this->itemBlockStarts = $saved;
            }
            $loose = $this->blankSeparatesItemBlocks($lines, $lineMap, $starts, $heldBlank);
        }
        $lines = [];
        $lineMap = [];
        $raw = [];

        return $loose;
    }

    /**
     * Whether a blank line in an item body comes before one of its direct blocks.
     *
     * A blank line inside a nested container, after a nested list, or before a
     * sublist does not count. A body that opens with
     * a blank line follows the item's first paragraph.
     *
     * @param array<string> $lines
     * @param array<int> $lineMap
     * @param array<int, true> $starts
     * @param bool $heldBlank Set when the last block is a nested list.
     */
    private function blankSeparatesItemBlocks(array $lines, array $lineMap, array $starts, bool &$heldBlank): bool
    {
        $loose = false;
        $sawBlank = false;
        $previousHoldsBlank = false;
        foreach ($lines as $index => $line) {
            if (IndentationHelper::isBlankLine($line)) {
                $sawBlank = $sawBlank || ($lineMap[$index] ?? -1) >= 0;

                continue;
            }
            if (!isset($starts[$index])) {
                continue;
            }
            $trimmed = ltrim($line);
            // `- - -` parses as a marker but opens a thematic break.
            $opensList = $this->listParser->parseListItemMarker($trimmed) !== null
                && !preg_match('/^(?:[-*][ \t]*){3,}$/', $trimmed);
            if ($sawBlank && !$opensList && !$previousHoldsBlank) {
                $loose = true;
            }
            $previousHoldsBlank = $opensList;
            $sawBlank = false;
        }
        $heldBlank = $previousHoldsBlank;

        return $loose;
    }

    /**
     * Whether the text after a definition item's `: ` opens a block other than a paragraph.
     *
     * Reference and footnote definitions stay term text: they leave no visible block.
     */
    private function definitionStartsWithBlock(string $content): bool
    {
        return $this->isQuotePrefixAt($content, 0) || $content === '>'
            || preg_match('/^#{1,6}(?:[ \t]|$)/', $content) === 1
            || $this->fencedBlockParser->parseDivFenceOpener($content) !== null
            || $this->tableParser->isTableRow($content)
            || preg_match('/^(?:[-*][ \t]*){3,}$/', $content) === 1
            || $this->listParser->parseListItemMarker($content) !== null;
    }

    /**
     * Whether line $index of $lines is the last line of the definition body being parsed that
     * may become the dd attributes. Paragraph, heading and caption text end before it, so the
     * block parser reads it as a standalone attribute line.
     *
     * @param array<string> $lines
     * @param int $index
     */
    private function isDefinitionAttributeLine(array $lines, int $index): bool
    {
        $body = $this->definitionBody;

        return $body !== null && $index === $body['last'] && $this->nestingDepth === $body['depth']
            && ($lines[$index] ?? null) === $body['lines'][$index];
    }

    /**
     * The unstripped definition body lines when a fence opened at $start sits on a line indented
     * by one space past the marker. Its content then loses one space, not two, so the code keeps
     * its indentation relative to the fence. Null for any other fence.
     *
     * @param array<string> $lines
     * @param int $start
     *
     * @return array<string>|null
     */
    private function definitionFenceRaw(array $lines, int $start): ?array
    {
        $body = $this->definitionBody;
        if (
            $body === null || $this->nestingDepth !== $body['depth'] || !isset($body['raw'][$start])
            || ($lines[$start] ?? null) !== $body['lines'][$start]
            || strspn($body['raw'][$start], ' ') !== 1 || ($body['raw'][$start][1] ?? '') === "\t"
        ) {
            return null;
        }

        return $body['raw'];
    }

    private static function stripOneSpace(string $line): string
    {
        return $line !== '' && ($line[0] === ' ' || $line[0] === "\t") ? substr($line, 1) : $line;
    }

    /**
     * Strip the indent past the `:` marker from a definition body line: up to two spaces, or
     * one tab when the line starts with a tab. A tab after a space is relative indent and stays.
     */
    private function stripDefinitionIndent(string $line): string
    {
        if ($line === '' || $line[0] === "\t") {
            return substr($line, 1);
        }

        return substr($line, min(2, strspn($line, ' ')));
    }

    /**
     * Drop a definition body's lazy-looking lines from the first one its parse does not
     * take as paragraph text, and return that line's index into the parsed lines.
     *
     * @param array<int, string> $defLines
     * @param array<int, int> $defLineMap
     * @param array<int, int> $candidates Unindented lines by index into $defLines, with their index into the lines.
     * @param array<int, int> $trackerCuts Lazy lines the lazy-line tracker saw no open paragraph for, indexed alike.
     * @param bool $probe Whether the definition is an outermost container the probe serves.
     */
    private function cutDefinitionLazyLines(array &$defLines, array &$defLineMap, array $candidates, array $trackerCuts, bool $probe): ?int
    {
        if ($candidates === []) {
            return null;
        }
        // Where a lazy caption line attaches is decided by blocks, attribute and reference lines
        // around it in ways the probe does not follow: the lazy-line tracker decides from there.
        $probed = $candidates;
        $captions = [];
        foreach (array_keys($candidates) as $index) {
            if (str_starts_with($defLines[$index], '^ ')) {
                $probed = array_filter($candidates, static fn (int $key): bool => $key < $index, ARRAY_FILTER_USE_KEY);
                $captions = array_diff_key($candidates, $probed);

                break;
            }
        }
        $cut = null;
        if (!$probe || !$this->reserveLazyProbe(0, 0)) {
            $cut = false;
        } elseif ($probed !== []) {
            // The probe parses no line past the last candidate; only those are copied and charged.
            $view = array_slice($defLines, 0, max(array_keys($probed)) + 1);
            $cut = $this->reserveLazyProbe(count($view), array_sum(array_map(strlen(...), $view)) + count($view))
                ? $this->firstNonLazyLine(array_map($this->stripDefinitionIndent(...), $view), array_keys($probed))
                : false;
        }
        if ($cut === false) {
            $this->markProbeUnsure();
            $cut = self::trackerLazyCut($candidates, $trackerCuts);
        } elseif ($cut === null && $captions !== []) {
            $this->markProbeUnsure();
            $cut = self::trackerLazyCut($captions, $trackerCuts);
        }
        if ($cut === null) {
            return null;
        }
        array_splice($defLines, $cut);
        array_splice($defLineMap, $cut);

        return $candidates[$cut] ?? $trackerCuts[$cut];
    }

    /**
     * The first lazy line, from the first candidate on, that the lazy-line tracker saw no open paragraph for.
     *
     * @param non-empty-array<int, int> $candidates
     * @param array<int, int> $trackerCuts
     */
    private static function trackerLazyCut(array $candidates, array $trackerCuts): ?int
    {
        $from = array_key_first($candidates);
        foreach (array_keys($trackerCuts) as $index) {
            if ($index >= $from) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Parse djot-style definition list (: term with indented definition)
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDjotDefinitionList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        // A probe does not judge lazy lines around a nested definition: the tracker decides.
        if ($this->continuationLines !== null) {
            $this->probeUnsure = true;
        }
        $nested = $this->inLazyContainer;
        $this->inLazyContainer = true;
        try {
            return $this->parseDefinitionListBlock($parent, $lines, $start, $lineMap, !$nested && $this->continuationLines === null);
        } finally {
            $this->inLazyContainer = $nested;
        }
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     * @param bool $outermost Whether the list is an outermost container outside a probe.
     */
    private function parseDefinitionListBlock(Node $parent, array $lines, int $start, ?array $lineMap, bool $outermost): ?int
    {
        $defList = new DefinitionList();

        // Save pending attributes for the definition list before parsing children
        $defListAttributes = $this->pendingAttributes;
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        $i = $start;
        $count = count($lines);

        while ($i < $count) {
            $line = $lines[$i];

            // Skip blank lines
            if (IndentationHelper::isBlankLine($line)) {
                $i++;

                continue;
            }

            // Must start with ": " (a space or tab separates the marker),
            // or be a bare ":" (empty term and definition)
            if (!preg_match('/^:(?:[ \t]+(.*))?$/', $line, $matches)) {
                break;
            }
            $iterationStart = $i;
            if ($outermost) {
                $this->lazyProbeLines = 0;
                $this->lazyProbeBytes = 0;
            }

            // Collect all consecutive terms (multiple `: term` lines can share one definition)
            /** @var array<array{lines: array<string>, attributes: array<string, string>, sourceLine: int, map?: list<int>}> $terms */
            $terms = [];
            $codeFenceInfo = null;
            $blockStartLine = null;

            while ($i < $count) {
                $termLine = $lines[$i];

                // Skip blank lines between terms
                if (IndentationHelper::isBlankLine($termLine)) {
                    $i++;

                    continue;
                }

                // Check if this is a term line (bare ":" means empty term)
                if (!preg_match('/^:(?:[ \t]+(.*))?$/', $termLine, $termMatch)) {
                    break;
                }

                $termContent = $termMatch[1] ?? '';

                // Check for continuation marker `: +` - not a new term, breaks term collection.
                // Before any term it is an empty list item, handled as a block below.
                if ($termContent === '+' && $terms !== []) {
                    break;
                }

                // Special case: if term starts with code fence, term is empty and fence is part of definition
                $termStartsWithCodeFence = preg_match('/^(`{3,}|~{3,})/', $termContent, $fenceMatch);

                if ($termStartsWithCodeFence) {
                    // Code fence starts definition - create empty term and break
                    $codeFenceInfo = $termContent;
                    $terms[] = ['lines' => [], 'attributes' => [], 'sourceLine' => $this->sourceLineFor($lineMap, $i)];
                    $i++;

                    break;
                }

                // Any other block that is not a paragraph likewise leaves the term empty.
                if ($this->definitionStartsWithBlock($termContent)) {
                    // Keep the block's column; the body's indent is stripped from it with the other lines.
                    $blockStartLine = str_repeat(' ', strlen($termLine) - strlen($termContent)) . $termContent;
                    $terms[] = ['lines' => [], 'attributes' => [], 'sourceLine' => $this->sourceLineFor($lineMap, $i)];
                    $i++;

                    break;
                }

                $termLines = [$termContent];
                $termSourceLine = $this->sourceLineFor($lineMap, $i);
                $termLineMap = [$termSourceLine];
                $termAttributes = [];
                $i++;

                // The term is a paragraph: it runs to a blank line, and an unindented
                // line continues it unless it opens a block or the term is still empty.
                while ($i < $count) {
                    $nextLine = $lines[$i];
                    if (IndentationHelper::isBlankLine($nextLine)) {
                        break;
                    }
                    // A probe does not judge whether a line continues a term, since the lines it sees
                    // may be lazy ones padded to the body's column; the tracker decides.
                    if ($this->continuationLines !== null) {
                        $this->probeUnsure = true;
                    }
                    if ($termLines === [''] && !in_array($nextLine[0], [' ', "\t"], true)) {
                        break;
                    }
                    if (
                        !in_array($nextLine[0], [' ', "\t"], true)
                        && ($nextLine[0] === '{' || $this->isBlockElementStart($nextLine) || $this->opensBlock($nextLine))
                    ) {
                        break;
                    }
                    if ($termLines === ['']) {
                        $termLines = [];
                        $termLineMap = [];
                    }
                    $termLines[] = ltrim($nextLine, " \t");
                    $termLineMap[] = $this->sourceLineFor($lineMap, $i);
                    $i++;
                }

                // Check for term attributes on the next line (standalone attribute block)
                if ($i < $count) {
                    $potentialAttrLine = $lines[$i];
                    // A line the enclosing description takes as its attributes is no term attribute.
                    if (
                        preg_match('/^\{([^{}]+)\}\s*$/', $potentialAttrLine, $attrMatch)
                        && !$this->isDefinitionAttributeLine($lines, $i)
                    ) {
                        $termAttributes = AttributeParser::parse($attrMatch[1]);
                        $i++;
                    }
                }

                $terms[] = ['lines' => $termLines, 'attributes' => $termAttributes, 'sourceLine' => $termSourceLine, 'map' => $termLineMap];

                // Check if next non-blank line is another term or definition content
                $peekIdx = $i;
                while ($peekIdx < $count && IndentationHelper::isBlankLine($lines[$peekIdx])) {
                    $peekIdx++;
                }

                // If next content is indented definition, stop collecting terms
                if ($peekIdx < $count && preg_match('/^  /', $lines[$peekIdx])) {
                    break;
                }
            }

            // Create term nodes
            foreach ($terms as $termData) {
                $term = new DefinitionTerm();
                $termLines = $termData['lines'];
                if ($termLines !== []) {
                    $termMap = $lineMap !== null && ($termData['map'][0] ?? -1) >= 0 ? $termData['map'] : null;
                    if ($lineMap === null && $this->collectWarnings) {
                        // At document level the map holds local indexes; later terms do not start at the list start.
                        $termMap = array_map(fn (int $line): int => $line + $this->lineOffset, $termData['map'] ?? []) ?: null;
                    }
                    $this->inlineParser->parse($term, rtrim(implode("\n", $termLines), ' '), $termMap[0] ?? $start, $termMap);
                }
                // Apply term attributes
                if ($termData['attributes'] !== []) {
                    foreach ($termData['attributes'] as $key => $value) {
                        $term->setAttribute((string)$key, $value);
                    }
                }
                if (
                    $this->trackSourceLines
                    && $termData['sourceLine'] >= 0
                    && $term->getAttribute('data-source-line') === null
                ) {
                    $term->setAttribute('data-source-line', (string)($termData['sourceLine'] + 1));
                }
                $defList->appendChild($term);
            }

            // Now collect definition content (after blank line, 2-space indent)
            // Use `: +` marker to create additional dd elements for the same term
            $defLines = [];
            $defLineMap = [];
            /** @var array<array{lines: array<string>, map: array<int>, openFence: bool}> $allDefBlocks */
            $allDefBlocks = [];

            // If term started with code fence, add it to definition content
            if ($codeFenceInfo !== null) {
                $defLines[] = $codeFenceInfo;
                $defLineMap[] = $terms[array_key_last($terms)]['sourceLine'];
            }
            if ($blockStartLine !== null) {
                $defLines[] = $blockStartLine;
                $defLineMap[] = $terms[array_key_last($terms)]['sourceLine'];
            }

            $lazyState = [
                'inFence' => false,
                'fenceChar' => '',
                'fenceLength' => 0,
                'inComment' => false,
                'commentLength' => 0,
                'paragraphOpen' => false,
                'headingOpen' => false,
            ];
            if ($codeFenceInfo !== null) {
                $this->trackBlockQuoteLazyState($codeFenceInfo, $lazyState);
            }
            $divFences = [];
            $quoteDepth = 0;
            /** @var array<int, int> $lazyCandidates Unprobed unindented lines by index into $defLines, with their index into $lines. */
            $lazyCandidates = [];
            /** @var array<int, int> $trackerCuts Lazy lines the lazy-line tracker saw no open paragraph for, indexed alike. */
            $trackerCuts = [];
            $lazyRun = false;
            $lazyEnd = null;
            // The first tracker cut a probe overrode in this term's descriptions, by description.
            $override = null;
            // Lines indented one space next to deeper ones lose different amounts of indent, which
            // shifts their relative columns; the probe would misread such a body, so the lazy-line
            // tracker decides there.
            $oneSpaceLine = false;
            $deeperLine = false;
            if ($blockStartLine !== null) {
                $this->trackDefinitionLazyState(substr($blockStartLine, 2), $lazyState, $divFences, $quoteDepth);
            }
            // Bytes of $defLines, the least a probe view of them costs.
            $viewBytes = array_sum(array_map(strlen(...), $defLines)) + count($defLines);

            while ($i < $count) {
                $defLine = $lines[$i];

                // Probe each lazy run once it ends in a line the body takes anyway; see the list item loop.
                if (
                    $lazyRun && $lazyCandidates !== []
                    && (IndentationHelper::isBlankLine($defLine) || $defLine[0] === ' ' || $defLine[0] === "\t")
                ) {
                    $lazyEnd = $this->cutDefinitionLazyLines($defLines, $defLineMap, $lazyCandidates, $trackerCuts, $outermost);
                    $lazyCandidates = [];
                    if ($lazyEnd !== null) {
                        $i = $lazyEnd;

                        break;
                    }
                }
                if (IndentationHelper::isBlankLine($defLine)) {
                    $lazyRun = false;
                    $lazyState['paragraphOpen'] = false;
                    $lazyState['headingOpen'] = false;
                    // Spaces past the body indent are part of a code block.
                    $defLines[] = $lazyState['inFence'] ? $defLine : '';
                    $viewBytes += strlen($defLines[array_key_last($defLines)]) + 1;
                    $defLineMap[] = $this->sourceLineFor($lineMap, $i);
                    $i++;

                    continue;
                }

                // Check for continuation marker `: +` - creates new dd for same term.
                // Must match the term loop's check, which accepts any number of spaces.
                if (preg_match('/^:[ \t]+\+$/', $defLine)) {
                    $lazyEnd = $this->cutDefinitionLazyLines($defLines, $defLineMap, $lazyCandidates, $trackerCuts, $outermost);
                    if ($override === null && $trackerCuts !== [] && min(array_keys($trackerCuts)) < count($defLines)) {
                        $override = ['block' => count($allDefBlocks), 'cut' => min(array_keys($trackerCuts))];
                        $override['line'] = $trackerCuts[$override['cut']];
                    }
                    $lazyCandidates = [];
                    $trackerCuts = [];
                    $oneSpaceLine = false;
                    $deeperLine = false;
                    if ($defLines !== []) {
                        $allDefBlocks[] = ['lines' => $defLines, 'map' => $defLineMap, 'openFence' => $lazyState['inFence']];
                        $defLines = [];
                        $defLineMap = [];
                        $viewBytes = 0;
                    }
                    if ($lazyEnd !== null) {
                        $i = $lazyEnd;

                        break;
                    }
                    // A fence or comment left open ends with its description.
                    $lazyState['paragraphOpen'] = false;
                    $lazyState['headingOpen'] = false;
                    $lazyState['inFence'] = false;
                    $lazyState['inComment'] = false;
                    $divFences = [];
                    $quoteDepth = 0;
                    $i++;

                    continue;
                }

                // Check for next term
                if (preg_match('/^:(?:[ \t]|$)/', $defLine)) {
                    break;
                }

                // Definition content is indented past the `:` marker. The lines keep
                // their indent until the body's common indent is known.
                if ($defLine[0] === ' ' || $defLine[0] === "\t") {
                    $lazyRun = false;
                    $lead = strspn($defLine, " \t");
                    $oneSpaceLine = $oneSpaceLine || ($lead === 1 && $defLine[0] === ' ');
                    $deeperLine = $deeperLine || $lead > 1;
                    $this->trackDefinitionLazyState($this->stripDefinitionIndent($defLine), $lazyState, $divFences, $quoteDepth);
                    $defLines[] = $defLine;
                    $viewBytes += strlen($defLine) + 1;
                    $defLineMap[] = $this->sourceLineFor($lineMap, $i);
                    $i++;
                } elseif (
                    $defLines !== [] && $defLines[array_key_last($defLines)] !== ''
                    && !$this->endsDefinitionBody($defLine)
                ) {
                    // A lazy line that interrupts a heading starts a paragraph.
                    if ($lazyState['headingOpen'] && $this->startsHeadingBlock($defLine)) {
                        $lazyState['headingOpen'] = false;
                    }
                    if ($oneSpaceLine && $deeperLine) {
                        // The tracker decides here, and it ends the body at `>` text as it always has.
                        $this->markProbeUnsure();
                        if (!$lazyState['paragraphOpen'] || $defLine[0] === '>') {
                            break;
                        }
                        $defLines[] = $defLine;
                        $viewBytes += strlen($defLine) + 1;
                        $defLineMap[] = $this->sourceLineFor($lineMap, $i);
                        $i++;

                        continue;
                    }
                    // Only an open paragraph takes a lazy line; the body parse decides for each.
                    $lazyRun = true;
                    $lazyCandidates[count($defLines)] = $i;
                    // The tracker ends the body at `>` text as it always has; only the probe reads it as prose.
                    if (!$lazyState['paragraphOpen'] || $defLine[0] === '>') {
                        $trackerCuts[count($defLines)] = $i;
                    }
                    $defLines[] = $defLine;
                    $defLineMap[] = $this->sourceLineFor($lineMap, $i);
                    $i++;
                    $viewBytes += strlen($defLine) + 1;
                    // A run the tracker cut that no probe can take back ends now, unbuffered.
                    if (
                        $trackerCuts !== [] && array_key_last($trackerCuts) >= array_key_first($lazyCandidates)
                        && (!$outermost || !$this->lazyProbeFits(count($defLines), $viewBytes))
                    ) {
                        $lazyEnd = $this->cutDefinitionLazyLines($defLines, $defLineMap, $lazyCandidates, $trackerCuts, false);
                        if ($lazyEnd !== null) {
                            $i = $lazyEnd;
                        }

                        break;
                    }
                } else {
                    break;
                }
            }

            // Add final block
            if ($lazyEnd === null) {
                $lazyEnd = $this->cutDefinitionLazyLines($defLines, $defLineMap, $lazyCandidates, $trackerCuts, $outermost);
                if ($lazyEnd !== null) {
                    $i = $lazyEnd;
                }
            }
            if ($override === null && $trackerCuts !== [] && min(array_keys($trackerCuts)) < count($defLines)) {
                $override = ['block' => count($allDefBlocks), 'cut' => min(array_keys($trackerCuts))];
                $override['line'] = $trackerCuts[$override['cut']];
            }
            if (
                $override !== null
                && !$this->reserveLazyBody([...array_merge(...array_column(array_slice($allDefBlocks, $override['block']), 'lines')), ...$defLines])
            ) {
                // The descriptions go back to the tracker's answer: they end at its first cut.
                $this->markProbeUnsure();
                if ($override['block'] < count($allDefBlocks)) {
                    $allDefBlocks = array_slice($allDefBlocks, 0, $override['block'] + 1);
                    $defLines = $allDefBlocks[$override['block']]['lines'];
                    $defLineMap = $allDefBlocks[$override['block']]['map'];
                    array_pop($allDefBlocks);
                }
                array_splice($defLines, $override['cut']);
                array_splice($defLineMap, $override['cut']);
                $i = $override['line'];
            }
            if ($defLines !== []) {
                $allDefBlocks[] = ['lines' => $defLines, 'map' => $defLineMap, 'openFence' => $lazyState['inFence']];
            }

            // Create definition node(s)
            if ($allDefBlocks !== []) {
                foreach ($allDefBlocks as $blockData) {
                    $def = new DefinitionDescription();
                    $defAttributes = [];
                    $block = $blockData['lines'];
                    $blockLineMap = $blockData['map'];

                    // Skip leading/trailing blank lines
                    while ($block !== [] && $block[0] === '') {
                        array_shift($block);
                        array_shift($blockLineMap);
                    }
                    // Blank lines at the end of an unclosed fence are part of its content.
                    while (!$blockData['openFence'] && $block !== [] && end($block) === '') {
                        array_pop($block);
                        array_pop($blockLineMap);
                    }
                    $rawBlock = $block;
                    $block = array_map($this->stripDefinitionIndent(...), $block);

                    // Check if last line is a standalone attribute block for the dd.
                    // A body that ends inside an unclosed fence keeps its last
                    // line as code content, even when it looks like attributes.
                    $blockCount = count($block);
                    // A last line inside an unclosed fence or comment is no attribute block.
                    // Braced inline markup (`{+added+}`, `{"quoted"}`) and braces that parse to no attribute are text.
                    $lineAttributes = $blockCount > 0 && preg_match('/^\{([^{}]+)\}\s*$/', $block[$blockCount - 1], $attrMatch)
                        && preg_match('/^([-+=^~*_"\'])(?s:.*)\1$/', $attrMatch[1]) !== 1
                        ? AttributeParser::parse($attrMatch[1])
                        : [];
                    // The body parse decides whether the line stays a standalone attribute line.
                    $outerBody = $this->definitionBody;
                    $this->definitionBody = [
                        'depth' => $this->nestingDepth + 1,
                        'lines' => $block,
                        'raw' => $rawBlock,
                        'last' => $lineAttributes !== [] ? $blockCount - 1 : null,
                        'trailing' => false,
                    ];

                    $trailing = false;
                    if ($block !== []) {
                        // Block warnings use the index inside the reparsed body,
                        // so shift them to the body's first source line.
                        $previousOffset = $this->lineOffset;
                        $firstSourceLine = $blockLineMap[0] ?? -1;
                        if ($firstSourceLine >= 0) {
                            $this->lineOffset = $firstSourceLine;
                        }
                        try {
                            $this->parseBlocks($def, $block, 0, $blockLineMap);
                        } finally {
                            $this->lineOffset = $previousOffset;
                            $trailing = ($this->definitionBody['trailing'] ?? false) === true;
                            $this->definitionBody = $outerBody;
                        }
                    }
                    $this->definitionBody = $outerBody;
                    if ($trailing) {
                        $defAttributes = $lineAttributes;
                    }

                    // Apply definition attributes
                    if ($defAttributes !== []) {
                        foreach ($defAttributes as $key => $value) {
                            $def->setAttribute((string)$key, $value);
                        }
                    }
                    $defSourceLine = $blockLineMap[0] ?? -1;
                    if ($this->trackSourceLines && $defSourceLine >= 0 && $def->getAttribute('data-source-line') === null) {
                        $def->setAttribute('data-source-line', (string)($defSourceLine + 1));
                    }
                    $defList->appendChild($def);
                }
            } else {
                // Term with no definition content - create empty dd, anchored
                // to its term's line (there is no content line of its own).
                $def = new DefinitionDescription();
                $lastTerm = end($terms);
                $defSourceLine = $lastTerm === false ? -1 : $lastTerm['sourceLine'];
                if ($this->trackSourceLines && $defSourceLine >= 0) {
                    $def->setAttribute('data-source-line', (string)($defSourceLine + 1));
                }
                $defList->appendChild($def);
            }

            // A line neither loop consumed would restart this loop forever.
            if ($i === $iterationStart) {
                break;
            }
        }

        if (count($defList->getChildren()) === 0) {
            return null;
        }

        // Apply the saved attributes to the definition list
        if ($defListAttributes !== []) {
            $defList->setAttributes($defListAttributes);
        }
        $parent->appendChild($defList);

        return $i - $start;
    }

    /**
     * Split lines into blocks separated by blank lines
     *
     * @param array<string> $lines
     *
     * @return array<array<string>>
     */
    protected function splitByBlankLines(array $lines): array
    {
        $blocks = [];
        $current = [];

        // Skip leading blank lines using index (avoid O(n) array_shift)
        $start = 0;
        $count = count($lines);
        while ($start < $count && $lines[$start] === '') {
            $start++;
        }

        for ($i = $start; $i < $count; $i++) {
            $line = $lines[$i];
            if ($line === '') {
                if ($current !== []) {
                    $blocks[] = $current;
                    $current = [];
                }
            } else {
                $current[] = $line;
            }
        }

        // Don't forget the last block
        if ($current !== []) {
            $blocks[] = $current;
        }

        return $blocks;
    }

    /**
     * Try to parse a line block (preserves line breaks)
     *
     * | Line one
     * | Line two
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseLineBlock(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Line block lines start with | followed by space (not |---|)
        // Must distinguish from tables which have | at both start and end
        if (!preg_match('/^\|\s(.*)$/', $line, $matches)) {
            return null;
        }

        // Make sure it's not a table (tables have | at start and end outside of code spans)
        if ($this->tableParser->isTableRow($line)) {
            return null;
        }

        // Line blocks should have at least 2 consecutive lines starting with |
        // A single line like `| `a |`` should be a paragraph, not a line block
        $count = count($lines);
        $hasSecondLine = ($start + 1 < $count) && preg_match('/^\|/', $lines[$start + 1]);
        if (!$hasSecondLine) {
            return null;
        }

        $lineBlock = new LineBlock();
        $contentLines = [];
        $i = $start;
        $count = count($lines);

        while ($i < $count) {
            $currentLine = $lines[$i];

            if (preg_match('/^\|\s(.*)$/', $currentLine, $matches)) {
                $contentLines[] = $matches[1];
                $i++;
            } elseif (preg_match('/^\|$/', $currentLine)) {
                // Empty line block line
                $contentLines[] = '';
                $i++;
            } else {
                break;
            }
        }

        // Parse each line as a paragraph with hard breaks between them
        $paragraph = new Paragraph();
        foreach ($contentLines as $index => $contentLine) {
            $inlineLineMap = $this->blockInlineLineMap([$start + $index]);
            $this->inlineParser->parse($paragraph, $contentLine, $inlineLineMap[0] ?? $start + $index, $inlineLineMap);
            if ($index < count($contentLines) - 1) {
                $paragraph->appendChild(new HardBreak());
            }
        }
        $lineBlock->appendChild($paragraph);
        // djot.js reads these lines as a paragraph, so a container keeps the lazy line after them.
        if ($this->continuationLines !== null) {
            $last = $i < $count && !IndentationHelper::isBlankLine($lines[$i]) ? $i : $i - 1;
            for ($index = $start + 1; $index <= $last; $index++) {
                $this->continuationLines[$this->sourceLineFor($this->blockLineMap, $index)] = true;
            }
        }

        $this->applyPendingAttributes($lineBlock);
        $parent->appendChild($lineBlock);

        return $i - $start;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseTable(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];
        $count = count($lines);

        // Use TableParser to check if this is a valid table row
        if (!$this->tableParser->isTableRow($line)) {
            // Check if it's a potential table row with unclosed code span
            // that might be closed by continuation rows
            if (!$this->tableParser->isPotentialTableRowWithUnclosedCodeSpan($line)) {
                return null;
            }

            // Look ahead for continuation rows that might close the code span
            if (!$this->canCloseCodeSpanWithContinuations($lines, $start, $count)) {
                return null;
            }
        }

        // Indentation before a later row is insignificant too; parse the rows shifted left.
        $end = $start + 1;
        $indented = false;
        while ($end < $count) {
            $lead = strspn($lines[$end], " \t");
            if (!in_array($lines[$end][$lead] ?? '', ['|', '+'], true)) {
                break;
            }
            $indented = $indented || $lead > 0;
            $end++;
        }
        if ($indented) {
            $rows = array_map(static fn (string $row): string => ltrim($row, " \t"), array_slice($lines, $start, $end - $start));

            $this->tableLineOffset += $start;
            try {
                return $this->tryParseTable($parent, $rows, 0);
            } finally {
                $this->tableLineOffset -= $start;
            }
        }

        $table = new Table();
        $i = $start;
        $alignments = [];
        $headerFound = false;
        $hasRowspans = false;
        $indexedSpans = $this::class === self::class && $this->mayHaveTableRowspans
            && $this->canIndexTableSpans($lines, $start);
        /** @var array<int, array{cell: \Djot\Node\Block\TableCell, row: int, column: int}> $columnOrigins */
        $columnOrigins = [];
        $unitEligible = $this::class === self::class && $this->mayHaveTableRowspans && !$indexedSpans;
        $unitSpans = null;

        while ($i < $count) {
            CycleCollection::checkpoint();
            $currentLine = $lines[$i];

            // Strip row attributes for validation (|...|{.class} → |...|)
            $lineWithoutRowAttrs = $this->tableParser->stripRowAttributes($currentLine);

            // Trailing whitespace after the closing pipe is insignificant
            // (parity with carve-js / carve-rs). An escaped closing pipe ends no row.
            if (!preg_match('/^\|.*\|[ \t]*$/', $lineWithoutRowAttrs)) {
                break;
            }
            // Later rows follow the first row's rules: no escaped closing pipe, none inside a code span.
            if (
                $i > $start && !$this->tableParser->isTableRow($currentLine)
                && !(
                    $this->tableParser->isPotentialTableRowWithUnclosedCodeSpan($currentLine)
                    && $this->canCloseCodeSpanWithContinuations($lines, $i, $count)
                )
            ) {
                break;
            }

            // Check if this is a separator row (attributes ignored on separator rows)
            if ($this->tableParser->isSeparatorRow($lineWithoutRowAttrs)) {
                $alignments = $this->tableParser->parseTableAlignments($lineWithoutRowAttrs);
                $headerFound = true;

                // Store separator widths for round-trip preservation
                $separatorWidths = $this->tableParser->parseSeparatorWidths($lineWithoutRowAttrs);
                $table->setSeparatorWidths($separatorWidths);

                // Mark previous row as header and apply alignments to it
                $children = $table->getChildren();
                if ($children !== []) {
                    $lastRowIndex = count($children) - 1;
                    $lastRow = $children[$lastRowIndex];
                    unset($children);
                    if ($lastRow instanceof TableRow) {
                        // Recreate as header row with alignments
                        $headerRow = new TableRow(true);
                        // Preserve row attributes from original row
                        $headerRow->setAttributes($lastRow->getAttributes());
                        $cellIndex = 0;
                        foreach ($lastRow->getChildren() as $cell) {
                            if ($cell instanceof TableCell) {
                                $alignment = $alignments[$cellIndex] ?? TableCell::ALIGN_DEFAULT;
                                // Preserve rowspan and colspan from original cell
                                $headerCell = new TableCell(
                                    true,
                                    $alignment,
                                    $cell->getRowspan(),
                                    $cell->getColspan(),
                                );
                                // Preserve cell attributes from original cell
                                $headerCell->setAttributes($cell->getAttributes());
                                foreach ($cell->getChildren() as $child) {
                                    $headerCell->appendChild($child);
                                }
                                $headerRow->appendChild($headerCell);
                                $cellIndex++;
                            }
                        }
                        // Replace last row
                        $table->replaceChild($lastRowIndex, $headerRow);
                        $unitSpans?->replaceRow($headerRow, $lastRowIndex);
                        if ($indexedSpans) {
                            $oldCells = $lastRow->getChildren();
                            $newCells = $headerRow->getChildren();
                            $replacements = [];
                            foreach ($oldCells as $idx => $oldCell) {
                                $replacement = $newCells[$idx] ?? null;
                                if ($replacement instanceof TableCell) {
                                    $replacements[spl_object_id($oldCell)] = $replacement;
                                }
                            }
                            foreach ($columnOrigins as &$origin) {
                                $origin['cell'] = $replacements[spl_object_id($origin['cell'])] ?? $origin['cell'];
                            }
                            unset($origin);
                        }
                    }
                }
                $i++;

                continue;
            }

            // Extract row attributes (|...|{.class})
            $rowAttributes = $this->tableParser->extractRowAttributes($currentLine);

            // A subclass that splits cells its own way keeps the row search for warning columns.
            $exactColumns = $this->collectWarnings && $this->tableParser->usesDefaultCellSplitting() && $this->usesDefaultWarningColumns();
            // Parse cells with their attributes
            $cellsWithAttrs = $exactColumns
                ? $this->tableParser->parseTableCellsWithPositions($currentLine)
                : $this->tableParser->parseTableCellsWithAttributes($currentLine);

            // Store cell contents and attributes for potential merging
            $mergedCells = array_map(fn ($c) => $c['content'], $cellsWithAttrs);
            $cellAttributes = array_map(fn ($c) => $c['attributes'], $cellsWithAttrs);
            $baseLineForRow = $this->tableLineOffset + $i;
            // Per merged cell: the row line, the authored column of each joined segment and the offset of each joining space.
            /** @var array<int, array{lines: list<int>, breaks: list<int>, columns: list<array{int, int, int}|null>}> $cellSources */
            $cellSources = [];
            $cellColumns = $exactColumns
                ? $this->tableCellColumns($baseLineForRow, $currentLine, $cellsWithAttrs)
                : [];

            $i++;

            // mergeCellContents() trims every base cell with trim(), not only of spaces and tabs.
            if ($cellColumns !== [] && $i < $count && $this->tableParser->isContinuationRow($lines[$i])) {
                foreach ($cellColumns as $idx => $column) {
                    $raw = $mergedCells[$idx] ?? '';
                    if ($column !== null) {
                        $cellColumns[$idx][0] = $column[0] + strspn($raw, " \t\n\r\0\x0B") - strspn($raw, " \t");
                    }
                }
            }

            // Check for continuation rows (lines starting with +)
            while ($i < $count && $this->tableParser->isContinuationRow($lines[$i])) {
                $continuationColumns = [];
                if ($exactColumns) {
                    // Same split as parseContinuationCells(), with the positions.
                    $continuationLine = ltrim($lines[$i]);
                    $split = $this->tableParser->splitTableCells('|' . substr($continuationLine, 1));
                    $continuationCells = $split['cells'];
                    // mergeCellContents() trims segments with trim(), so skip the same whitespace.
                    $continuationColumns = $this->tableCellColumns(
                        $this->tableLineOffset + $i,
                        $continuationLine,
                        array_map(
                            static fn (string $content, int $offset, int $escapes): array => [
                                'content' => $content,
                                'offset' => $offset,
                                'escapes' => $escapes,
                            ],
                            $split['cells'],
                            $split['offsets'],
                            $split['escapes'],
                        ),
                        " \t\n\r\0\x0B",
                    );
                } else {
                    $continuationCells = $this->tableParser->parseContinuationCells($lines[$i]);
                }
                foreach ($this->collectWarnings ? $continuationCells : [] as $idx => $continuation) {
                    if (trim($continuation) === '') {
                        continue;
                    }
                    $base = trim($mergedCells[$idx] ?? '');
                    if ($base === '') {
                        $cellSources[$idx] = [
                            'lines' => [$this->tableLineOffset + $i],
                            'breaks' => [],
                            'columns' => [$continuationColumns[$idx] ?? null],
                        ];

                        continue;
                    }
                    $cellSources[$idx] ??= ['lines' => [$baseLineForRow], 'breaks' => [], 'columns' => [$cellColumns[$idx] ?? null]];
                    $cellSources[$idx]['lines'][] = $this->tableLineOffset + $i;
                    $cellSources[$idx]['breaks'][] = strlen($base);
                    $cellSources[$idx]['columns'][] = $continuationColumns[$idx] ?? null;
                }
                $mergedCells = $this->tableParser->mergeCellContents($mergedCells, $continuationCells);
                $i++;
            }

            // Rebuild cellsWithAttrs with merged content
            $mergedCellsWithAttrs = [];
            foreach ($mergedCells as $idx => $content) {
                $mergedCellsWithAttrs[] = [
                    'content' => $content,
                    'attributes' => $cellAttributes[$idx] ?? [],
                    'source' => $cellSources[$idx] ?? null,
                    'column' => $cellColumns[$idx] ?? null,
                ];
            }

            // Process colspan markers (<) - must process before creating cells
            // Cells marked with < are merged into the cell to their left
            $processedCells = [];
            $colspanAccumulator = 1;

            for ($cellIdx = count($mergedCellsWithAttrs) - 1; $cellIdx >= 0; $cellIdx--) {
                $cellData = $mergedCellsWithAttrs[$cellIdx];
                if ($this->tableParser->isColspanMarker($cellData['content'])) {
                    // This cell is a colspan marker, add to accumulator
                    $colspanAccumulator++;
                } else {
                    // Regular cell, apply accumulated colspan
                    $cellData['colspan'] = $colspanAccumulator;
                    $processedCells[] = $cellData;
                    $colspanAccumulator = 1;
                }
            }

            // Leading colspan markers (`<` with no cell to their left) cannot
            // merge: each becomes an empty cell rather than being dropped
            // (djot-js / carve parity).
            while ($colspanAccumulator > 1) {
                $processedCells[] = ['content' => '', 'attributes' => [], 'colspan' => 1];
                $colspanAccumulator--;
            }

            $processedCells = array_reverse($processedCells);
            if ($unitEligible) {
                foreach ($processedCells as $cellData) {
                    if ($cellData['colspan'] !== 1) {
                        $unitEligible = false;
                        $unitSpans = null;

                        break;
                    }
                }
            }

            // Parse regular row
            $row = new TableRow(false);
            if ($rowAttributes) {
                $row->setAttributes($rowAttributes);
            }

            // Store row data for rowspan processing
            // Track column positions for cells accounting for rowspan markers
            /** @var list<array{type: 'cell', cell: \Djot\Node\Block\TableCell, colPosition: int}|array{type: 'rowspan_marker', colPosition: int, origin: \Djot\Node\Block\TableCell}> $rowCellData */
            $rowCellData = [];
            $colPosition = 0;

            // getChildren() hands back a copy-on-write alias of the table's internal child
            // array. Holding it alive across the appendChild() below would force PHP to copy
            // the entire array on every row (turning a plain table into O(rows^2)), so it is
            // released with unset() right before the append - see the note there.
            $tableChildren = $table->getChildren();
            $currentRowIndex = count($tableChildren); // Index where current row will be added

            foreach ($processedCells as $index => $cellData) {
                $colspan = $cellData['colspan'];

                // Check for rowspan marker
                if ($this->tableParser->isRowspanMarker($cellData['content'])) {
                    // A rowspan marker with no cell above to extend (first row, or
                    // a column with no origin) cannot merge: it becomes an empty
                    // cell rather than being dropped (djot-js / carve parity).
                    $cellAbove = null;
                    if ($indexedSpans) {
                        $origin = $columnOrigins[$colPosition] ?? null;
                        if ($origin !== null && $origin['row'] + $origin['cell']->getRowspan() >= $currentRowIndex) {
                            $cellAbove = $origin['cell'];
                        }
                    }
                    if ($unitEligible && $unitSpans === null) {
                        $unitSpans = new UnitTableSpanIndex();
                        foreach ($tableChildren as $previousIndex => $previousRow) {
                            if ($previousRow instanceof TableRow) {
                                $unitSpans->addRow($previousRow, $previousIndex);
                            }
                        }
                    }
                    if ($unitSpans !== null) {
                        $cellAbove = $unitSpans->findOrigin($colPosition, $currentRowIndex);
                    }
                    for ($prevRowIdx = $currentRowIndex - 1; !$indexedSpans && $unitSpans === null && $prevRowIdx >= 0; $prevRowIdx--) {
                        if (!($tableChildren[$prevRowIdx] instanceof TableRow)) {
                            continue;
                        }
                        $cellAbove = $this->findCellAtColumnForRowspan(
                            $tableChildren,
                            $prevRowIdx,
                            $colPosition,
                            $currentRowIndex,
                        );
                        if ($cellAbove !== null) {
                            break;
                        }
                    }

                    if ($cellAbove === null) {
                        $alignment = $alignments[$index] ?? TableCell::ALIGN_DEFAULT;
                        $cell = new TableCell(false, $alignment, 1, $colspan);
                        if (!$indexedSpans) {
                            $row->appendChild($cell);
                        }
                        $rowCellData[] = [
                            'type' => 'cell',
                            'cell' => $cell,
                            'colPosition' => $colPosition,
                        ];
                        $colPosition += $colspan;

                        continue;
                    }

                    // Mark this position for rowspan processing
                    $rowCellData[] = [
                        'type' => 'rowspan_marker',
                        'colPosition' => $colPosition,
                        'origin' => $cellAbove,
                    ];
                    $colPosition += $colspan;
                } else {
                    $alignment = $alignments[$index] ?? TableCell::ALIGN_DEFAULT;
                    $cell = new TableCell(false, $alignment, 1, $colspan);
                    if ($cellData['attributes']) {
                        $cell->setAttributes($cellData['attributes']);
                    }
                    $trimmedContent = $this->tableParser->trimCellContent($cellData['content']);
                    if ($trimmedContent !== '' && $this->isPlainText($trimmedContent)) {
                        $cell->appendChild(new Text($trimmedContent));
                    } else {
                        $source = $cellData['source'] ?? null;
                        $cellLines = $source['lines'] ?? [$baseLineForRow];
                        $cellLineMap = $this->blockInlineLineMap($cellLines);
                        if ($cellLineMap === null && $source !== null) {
                            // Segment lines need not be consecutive, so the map is spelled out.
                            $cellLineMap = array_map(fn (int $line): int => $line + $this->lineOffset, $cellLines);
                        }
                        $starts = [];
                        foreach ($this->collectWarnings ? $source['columns'] ?? [$cellData['column'] ?? null] : [] as $segment => $column) {
                            if ($column !== null) {
                                $starts[$cellLineMap[$segment] ?? $cellLines[0] + $this->lineOffset + $segment] = [$column[0] - 1, $column[1], $column[2]];
                            }
                        }
                        $outerFrame = $this->tableCellFrame;
                        // A cell parsed from an inline callback reenters the same inline parser.
                        $outerInlineState = $this->collectWarnings && $this->inlineParser->isParsing() ? $this->inlineParser->saveWarningState() : null;
                        $this->tableCellFrame = $starts === [] ? null : [
                            'id' => ++$this->tableCellFrameIds,
                            'text' => $trimmedContent,
                            'starts' => $starts,
                            'walk' => [],
                            'claimed' => false,
                            'searched' => [],
                            'columns' => [],
                        ];
                        try {
                            $this->inlineParser->parse(
                                $cell,
                                $trimmedContent,
                                $cellLineMap[0] ?? $cellLines[0],
                                $cellLineMap,
                                endsLine: false,
                                segmentBreaks: $source['breaks'] ?? null,
                            );
                        } finally {
                            $this->tableCellFrame = $outerFrame;
                            if ($outerInlineState !== null) {
                                $this->inlineParser->restoreWarningState($outerInlineState);
                            } elseif ($this->collectWarnings) {
                                $this->inlineParser->clearWarningState();
                            }
                        }
                    }
                    if (!$indexedSpans) {
                        $row->appendChild($cell);
                    }
                    $rowCellData[] = [
                        'type' => 'cell',
                        'cell' => $cell,
                        'colPosition' => $colPosition,
                    ];
                    $colPosition += $colspan;
                }
            }

            // Process rowspan markers - find cells above that should span down
            // We need to track column positions considering rowspan markers in previous rows.
            // $tableChildren / $currentRowIndex were captured before the cell loop above
            // (the table's child array is unchanged until the appendChild() below).

            // Track which cells have already been extended in this row
            // (multiple ^ markers under a colspan should only extend once)
            $extendedCells = [];
            $unitExtended = [];
            $occupiedColumns = [];

            foreach ($rowCellData as $cellInfo) {
                if ($cellInfo['type'] === 'rowspan_marker') {
                    $targetCol = $cellInfo['colPosition'];
                    if ($indexedSpans) {
                        $cellFound = $cellInfo['origin'];
                        $cellId = spl_object_id($cellFound);
                        if (!isset($extendedCells[$cellId])) {
                            $cellFound->setRowspan($cellFound->getRowspan() + 1);
                            $extendedCells[$cellId] = true;
                            $hasRowspans = true;
                            $originStart = ($columnOrigins[$targetCol] ?? [])['column'] ?? $targetCol;
                            for ($col = $originStart; $col < $originStart + $cellFound->getColspan(); $col++) {
                                $occupiedColumns[$col] = true;
                            }
                        }

                        continue;
                    }

                    if ($unitSpans !== null) {
                        $cellFound = $cellInfo['origin'];
                        $cellId = spl_object_id($cellFound);
                        if (!isset($extendedCells[$cellId])) {
                            $cellFound->setRowspan($cellFound->getRowspan() + 1);
                            $extendedCells[$cellId] = true;
                            $unitExtended[] = $cellFound;
                            $hasRowspans = true;
                        }

                        continue;
                    }

                    // Look in previous rows for the cell that spans into this column
                    for ($prevRowIdx = $currentRowIndex - 1; $prevRowIdx >= 0; $prevRowIdx--) {
                        $prevRow = $tableChildren[$prevRowIdx];
                        if (!($prevRow instanceof TableRow)) {
                            continue;
                        }

                        // Calculate which column position each cell occupies in this row
                        // considering that some positions may be occupied by rowspans from above
                        $cellFound = $this->findCellAtColumnForRowspan(
                            $tableChildren,
                            $prevRowIdx,
                            $targetCol,
                            $currentRowIndex,
                        );

                        if ($cellFound !== null) {
                            // Only extend each cell once per row (handles multiple ^ under colspan)
                            $cellId = spl_object_id($cellFound);
                            if (!isset($extendedCells[$cellId])) {
                                $cellFound->setRowspan($cellFound->getRowspan() + 1);
                                $extendedCells[$cellId] = true;
                                $hasRowspans = true;
                            }

                            break;
                        }
                    }
                }
            }

            // Remove cells that overlap with spanning cells from previous rows
            // This handles the case where a cell has both rowspan and colspan,
            // and the intersection area contains content that should be dropped
            // Only needed when rowspans exist (avoids O(n²) scan for simple tables)
            if ($unitSpans !== null) {
                $occupiedColumns = $unitSpans->overlappingColumns($unitExtended, $colPosition);
                $remove = [];
                foreach ($rowCellData as $cellInfo) {
                    if ($cellInfo['type'] === 'cell' && isset($occupiedColumns[$cellInfo['colPosition']])) {
                        $remove[] = $cellInfo['cell'];
                    }
                }
                $row->removeChildren($remove);
                $unitSpans->addRow($row, $currentRowIndex);
            }
            if ($hasRowspans && !$indexedSpans && $unitSpans === null) {
                $this->removeOverlappingCells($table, $row, $rowCellData, $currentRowIndex);
            }

            if ($indexedSpans) {
                foreach ($rowCellData as $cellInfo) {
                    if ($cellInfo['type'] === 'cell' && !isset($occupiedColumns[$cellInfo['colPosition']])) {
                        $row->appendChild($cellInfo['cell']);
                    }
                }
                $column = 0;
                foreach ($row->getChildren() as $cell) {
                    if (!($cell instanceof TableCell)) {
                        continue;
                    }
                    while (isset($occupiedColumns[$column])) {
                        $column++;
                    }
                    for ($col = $column; $col < $column + $cell->getColspan(); $col++) {
                        $columnOrigins[$col] = ['cell' => $cell, 'row' => $currentRowIndex, 'column' => $column];
                    }
                    $column += $cell->getColspan();
                }
            }

            // Release the copy-on-write alias taken above so appendChild() mutates the
            // child array in place instead of duplicating it; keeps table parsing linear.
            unset($tableChildren);
            $table->appendChild($row);
        }

        // A separator-only table is valid (creates empty table)
        // Only return null if we didn't parse anything at all
        if (count($table->getChildren()) === 0 && !$headerFound) {
            return null;
        }

        $this->applyPendingAttributes($table);
        $parent->appendChild($table);

        // Caption parsing is now handled by tryParseCaption

        return $i - $start;
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    private function canIndexTableSpans(array $lines, int $start): bool
    {
        $count = count($lines);
        $hasCaret = false;
        $canContinue = false;
        for ($i = $start; $i < $count; $i++) {
            if ($canContinue && $this->tableParser->isContinuationRow($lines[$i])) {
                if (str_contains($lines[$i], '^')) {
                    $hasCaret = true;

                    break;
                }

                continue;
            }
            $line = $this->tableParser->stripRowAttributes($lines[$i]);
            if (!preg_match('/^\|.*\|[ \t]*$/', $line)) {
                break;
            }
            $canContinue = !$this->tableParser->isSeparatorRow($line);
            if (str_contains($lines[$i], '^')) {
                $hasCaret = true;

                break;
            }
        }
        if (!$hasCaret) {
            return false;
        }
        $width = null;
        $hasMarkers = false;
        for ($i = $start; $i < $count; $i++) {
            $line = $this->tableParser->stripRowAttributes($lines[$i]);
            if (!preg_match('/^\|.*\|[ \t]*$/', $line)) {
                break;
            }
            if ($this->tableParser->isSeparatorRow($line)) {
                continue;
            }
            $cells = array_map(static fn (array $cell): string => $cell['content'], $this->tableParser->parseTableCellsWithAttributes($lines[$i]));
            while ($i + 1 < $count && $this->tableParser->isContinuationRow($lines[$i + 1])) {
                $i++;
                $cells = $this->tableParser->mergeCellContents($cells, $this->tableParser->parseContinuationCells($lines[$i]));
            }
            $width ??= count($cells);
            if (count($cells) !== $width || ($cells !== [] && $this->tableParser->isColspanMarker($cells[0]))) {
                return false;
            }
            $markers = 0;
            foreach ($cells as $content) {
                if ($this->tableParser->isRowspanMarker($content)) {
                    $markers++;
                }
            }
            if ($markers !== 0 && $markers !== $width) {
                return false;
            }
            $hasMarkers = $hasMarkers || $markers !== 0;
        }

        return $hasMarkers;
    }

    /**
     * Find a cell at a specific column position that can span into the target row.
     *
     * This method handles the complexity of finding cells when previous rows
     * may have rowspan markers (missing cells) and rowspans from even earlier rows.
     *
     * @param array<\Djot\Node\Node> $tableRows All rows parsed so far
     * @param int $rowIndex The row index to search in
     * @param int $targetCol The column position to find
     * @param int $targetRowIndex The row index we're trying to extend into
     *
     * @return \Djot\Node\Block\TableCell|null The cell if found and valid for extension
     */
    protected function findCellAtColumnForRowspan(
        array $tableRows,
        int $rowIndex,
        int $targetCol,
        int $targetRowIndex,
    ): ?TableCell {
        $row = $tableRows[$rowIndex];
        if (!($row instanceof TableRow)) {
            return null;
        }

        // Build a map of which columns are occupied by cells from this row
        // or by rowspans from earlier rows
        $columnOccupancy = $this->buildColumnOccupancyMap($tableRows, $rowIndex);

        // Find which cell (if any) from this row occupies the target column
        $cells = $row->getChildren();
        $cellColPosition = 0;

        foreach ($cells as $cell) {
            if (!($cell instanceof TableCell)) {
                continue;
            }

            // Skip columns that are occupied by rowspans from earlier rows
            while (isset($columnOccupancy[$cellColPosition]) && $columnOccupancy[$cellColPosition] !== $rowIndex) {
                $cellColPosition++;
            }

            $colspan = $cell->getColspan();
            $rowspan = $cell->getRowspan();

            // Check if this cell covers the target column
            if ($cellColPosition <= $targetCol && $targetCol < $cellColPosition + $colspan) {
                // Check if this cell's rowspan already reaches the target row
                $rowsSpanned = $rowIndex + $rowspan;
                if ($rowsSpanned >= $targetRowIndex) {
                    return $cell;
                }
            }

            $cellColPosition += $colspan;
        }

        return null;
    }

    /**
     * Build a map of which row's cell occupies each column position.
     *
     * @param array<\Djot\Node\Node> $tableRows All rows parsed so far
     * @param int $upToRowIndex Build occupancy up to this row index
     *
     * @return array<int, int> Map of column position => row index that occupies it
     */
    protected function buildColumnOccupancyMap(array $tableRows, int $upToRowIndex): array
    {
        $occupancy = [];

        for ($rowIdx = 0; $rowIdx <= $upToRowIndex; $rowIdx++) {
            $row = $tableRows[$rowIdx] ?? null;
            if (!($row instanceof TableRow)) {
                continue;
            }

            $cells = $row->getChildren();
            $colPos = 0;

            foreach ($cells as $cell) {
                if (!($cell instanceof TableCell)) {
                    continue;
                }

                // Skip columns already occupied by earlier rowspans
                while (isset($occupancy[$colPos]) && $occupancy[$colPos] + $this->getCellRowspanAt($tableRows, $occupancy[$colPos], $colPos) > $rowIdx) {
                    $colPos++;
                }

                $colspan = $cell->getColspan();
                $rowspan = $cell->getRowspan();

                // Mark columns as occupied by this cell's row
                for ($c = 0; $c < $colspan; $c++) {
                    $occupancy[$colPos + $c] = $rowIdx;
                }

                $colPos += $colspan;
            }
        }

        return $occupancy;
    }

    /**
     * Get the rowspan of a cell at a specific row and column position.
     *
     * @param array<\Djot\Node\Node> $tableRows All rows
     * @param int $rowIdx Row index
     * @param int $colPos Column position
     */
    protected function getCellRowspanAt(array $tableRows, int $rowIdx, int $colPos): int
    {
        $row = $tableRows[$rowIdx] ?? null;
        if (!($row instanceof TableRow)) {
            return 1;
        }

        $cells = $row->getChildren();
        $currentCol = 0;

        foreach ($cells as $cell) {
            if (!($cell instanceof TableCell)) {
                continue;
            }

            $colspan = $cell->getColspan();
            if ($currentCol <= $colPos && $colPos < $currentCol + $colspan) {
                return $cell->getRowspan();
            }
            $currentCol += $colspan;
        }

        return 1;
    }

    /**
     * Remove cells from a row that overlap with spanning cells from previous rows.
     *
     * This handles the edge case where a cell has both rowspan and colspan:
     * when a rowspan marker extends such a cell, cells in the "intersection"
     * area of the current row must be removed to avoid invalid overlapping HTML.
     *
     * @param \Djot\Node\Block\Table $table The table being built
     * @param \Djot\Node\Block\TableRow $row The current row
     * @param array<array{type: string, colPosition: int, cell?: \Djot\Node\Block\TableCell}> $rowCellData Cell data with positions
     * @param int $currentRowIndex The index where this row will be added
     */
    protected function removeOverlappingCells(
        Table $table,
        TableRow $row,
        array $rowCellData,
        int $currentRowIndex,
    ): void {
        $tableChildren = $table->getChildren();
        if ($tableChildren === []) {
            return;
        }

        // Build a set of column positions that are occupied by spanning cells from previous rows
        $occupiedColumns = [];

        foreach ($tableChildren as $rowIdx => $prevRow) {
            if (!($prevRow instanceof TableRow)) {
                continue;
            }

            $colPos = 0;
            foreach ($prevRow->getChildren() as $cell) {
                if (!($cell instanceof TableCell)) {
                    continue;
                }

                // Skip columns occupied by even earlier rowspans
                while (isset($occupiedColumns[$colPos])) {
                    $colPos++;
                }

                $colspan = $cell->getColspan();
                $rowspan = $cell->getRowspan();

                // Check if this cell's span reaches into the current row
                if ($rowIdx + $rowspan > $currentRowIndex) {
                    // Mark all columns covered by this cell as occupied
                    for ($c = 0; $c < $colspan; $c++) {
                        $occupiedColumns[$colPos + $c] = true;
                    }
                }

                $colPos += $colspan;
            }
        }

        if ($occupiedColumns === []) {
            return;
        }

        // Find cells in the current row that are in occupied positions and remove them
        $cellsToRemove = [];
        foreach ($rowCellData as $cellInfo) {
            if ($cellInfo['type'] === 'cell' && isset($cellInfo['cell'])) {
                $cellColPos = $cellInfo['colPosition'];
                if (isset($occupiedColumns[$cellColPos])) {
                    $cellsToRemove[] = $cellInfo['cell'];
                }
            }
        }

        // Remove the overlapping cells from the row
        foreach ($cellsToRemove as $cellToRemove) {
            $row->removeChild($cellToRemove);
        }
    }

    /**
     * Check if a row with unclosed code spans can be closed by continuation rows.
     *
     * This looks ahead for continuation rows and checks if merging their content
     * would result in balanced code spans.
     *
     * @param array<string> $lines All lines
     * @param int $start Starting line index
     * @param int $count Total line count
     *
     * @return bool True if continuation rows can close the code spans
     */
    protected function canCloseCodeSpanWithContinuations(array $lines, int $start, int $count): bool
    {
        $baseLine = $lines[$start];

        // Parse cells from base row (using raw parsing that ignores code span issues)
        $baseCells = $this->tableParser->parseTableCellsRaw($baseLine);
        if ($baseCells === []) {
            return false;
        }

        $mergedCells = $baseCells;
        $i = $start + 1;

        // Look for continuation rows
        while ($i < $count && $this->tableParser->isContinuationRow($lines[$i])) {
            $continuationCells = $this->tableParser->parseContinuationCells($lines[$i]);
            $mergedCells = $this->tableParser->mergeCellContents($mergedCells, $continuationCells);
            $i++;
        }

        // Check if we found any continuations and if merged content is valid
        if ($i === $start + 1) {
            // No continuation rows found
            return false;
        }

        return $this->tableParser->mergedCellsAreValid($mergedCells);
    }

    /**
     * Parse a footnote definition where it occurs. A later definition of the
     * same label replaces an earlier one. Without a parent the lines are only skipped.
     *
     * @param array<string> $lines
     * @param int $start
     * @param \Djot\Node\Node|null $parent
     * @param array<int>|null $lineMap
     */
    protected function tryParseFootnoteDefinition(array $lines, int $start, ?Node $parent = null, ?array $lineMap = null): ?int
    {
        $line = ltrim($lines[$start], " \t");

        // Match footnote definition: [^label]: content (requires whitespace after colon)
        if (!preg_match('/^\[\^([^\]]+)\]:(?:[ \t]+(.*))?[ \t]*$/', $line, $matches)) {
            return null;
        }

        [$contentLines, $contentLineMap, $end] = $this->collectFootnoteLines($lines, $start, $matches[2] ?? '');

        if ($parent === null) {
            return $end - $start;
        }

        // The note body must neither take nor leave attributes of the blocks around it.
        $pending = [$this->pendingAttributes, $this->pendingAttributeSourceLines];
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];
        $footnote = new Footnote(StringUtil::normalizeLabel($matches[1]));
        if ($contentLines) {
            $map = $lineMap === null ? $contentLineMap : array_map(
                static fn (int $k): int => $lineMap[$k] ?? -1,
                $contentLineMap,
            );
            $this->parseBlocks($footnote, $contentLines, 0, $map);
        }
        [$this->pendingAttributes, $this->pendingAttributeSourceLines] = $pending;
        $this->footnotes[$footnote->getLabel()] = $footnote;

        return $end - $start;
    }

    /**
     * Collect the content lines of the footnote definition at $start.
     *
     * @param array<string> $lines
     * @param int $start Index of the definition's marker line.
     * @param string $content Text after the marker on that line.
     *
     * @return array{array<string>, array<int>, int} Content lines, their line indexes, and the index after the definition.
     */
    private function collectFootnoteLines(array $lines, int $start, string $content): array
    {
        // Determine base indentation (2 spaces for footnotes)
        $baseIndent = 2;

        $contentLines = [];
        $contentLineMap = [];
        // What the lazy-line tracker reads: the lines without that column shift.
        $trackLines = [];
        if (trim($content) !== '') {
            // A list opened on the marker line keeps its column, which decides
            // what the lines below it continue.
            $trackLines[] = $content;
            $column = strlen($lines[$start]) - strlen($content);
            if ($column > $baseIndent && $this->listParser->parseListItemMarker($content) !== null) {
                $content = str_repeat(' ', $column - $baseIndent) . $content;
            }
            $contentLines[] = $content;
            $contentLineMap[] = $start;
        }
        $state = [
            'inFence' => false,
            'fenceChar' => '',
            'fenceLength' => 0,
            'inComment' => false,
            'commentLength' => 0,
            'paragraphOpen' => false,
            'headingOpen' => false,
        ];
        $containers = [];
        $trackedLines = 0;
        $count = count($lines);
        $j = $start + 1;
        $end = $j;
        while ($j < $count) {
            $nextLine = $lines[$j];
            if (IndentationHelper::isBlankLine($nextLine)) {
                // Add blank line to preserve structure
                $contentLines[] = '';
                $trackLines[] = '';
                $contentLineMap[] = $j;
                $j++;

                continue;
            }
            // An indented line belongs to the note; up to two spaces (or a tab) are stripped.
            if (preg_match('/^(?:[ ]{1,' . $baseIndent . '}|\t)(.*)$/', $nextLine, $contMatch)) {
                $contentLines[] = $contMatch[1];
                $trackLines[] = $contMatch[1];
            } elseif (
                $this->containersLeaveParagraphOpen($trackLines, $trackedLines, $state, $containers) === true
                && !$this->opensBlock($nextLine)
            ) {
                // An open paragraph takes a line that omits the indentation. The line
                // leaves it open, so the tracker has nothing to learn from it.
                $contentLines[] = ltrim($nextLine, " \t");
                $trackLines[] = ltrim($nextLine, " \t");
                $trackedLines++;
            } else {
                break;
            }
            $contentLineMap[] = $j;
            $j++;
            $end = $j;
        }

        // Remove trailing blank lines
        $lineCount = count($contentLines);
        while ($lineCount > 0 && $contentLines[$lineCount - 1] === '') {
            array_pop($contentLines);
            array_pop($contentLineMap);
            $lineCount--;
        }

        return [$contentLines, $contentLineMap, $end];
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param int $sourceLine
     */
    private function tryParseReferenceDefinitionAtLine(array $lines, int $start, int $sourceLine): ?int
    {
        $previousLine = $this->referenceSourceLine;
        $this->referenceSourceLine = $sourceLine;
        try {
            return $this->tryParseReferenceDefinition($lines, $start);
        } finally {
            $this->referenceSourceLine = $previousLine;
        }
    }

    /**
     * Collect reference definitions during the block pass.
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseReferenceDefinition(array $lines, int $start): ?int
    {
        $line = ltrim($lines[$start], " \t");

        // Match reference definition: [label]: url
        // URL must be a single non-whitespace token; see extractReferences().
        if (!preg_match('/^\[([^\]]*)\]:(?:[ \t]+(\S*))?[ \t]*$/', $line, $matches)) {
            return null;
        }

        $url = trim($matches[2] ?? '');
        $indent = strspn($lines[$start], " \t");

        // Collect continuation lines: each is one more URL chunk, without
        // whitespace inside, indented past the definition's own `[`.
        $i = $start + 1;
        $count = count($lines);

        while ($i < $count) {
            $nextLine = $lines[$i];
            if (IndentationHelper::isBlankLine($nextLine)) {
                break;
            }
            // Check if next line starts a new reference definition
            if (preg_match('/^\[([^\]]*)\]:(?=[ \t]|$)/', ltrim($nextLine, " \t"))) {
                break;
            }
            if ($this->startsNewBlock($nextLine)) {
                break;
            }
            if (strspn($nextLine, " \t") > $indent && preg_match('/^\s+(\S+)[ \t]*$/', $nextLine, $contMatch)) {
                $url .= $contMatch[1];
                $i++;
            } else {
                break;
            }
        }

        $label = preg_replace('/\s+/', ' ', trim($matches[1])) ?? '';
        // An empty label is a definition no reference can use, as in djot.js.
        if ($this->collectingReferences && $label !== '') {
            $this->references[$label] = new ReferenceDefinition(
                $url,
                $this->pendingAttributes,
                $this->referenceSourceLine,
            );
        }
        $this->pendingAttributes = [];
        $this->pendingAttributeSourceLines = [];

        return $i - $start;
    }

    /**
     * Skip abbreviation definitions (already extracted in first pass)
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseAbbreviationDefinition(array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Match abbreviation definition: *[abbr]: definition (requires whitespace after colon)
        if (!preg_match('/^\*\[([^\]]+)\]:(?=[ \t]|$)/', $line)) {
            return null;
        }
        $this->probeUnsure = $this->continuationLines !== null;

        // Collect continuation lines
        $i = $start + 1;
        $count = count($lines);

        while ($i < $count) {
            $nextLine = $lines[$i];
            if (IndentationHelper::isBlankLine($nextLine)) {
                break;
            }
            // Check if next line starts a new abbreviation definition
            if (preg_match('/^\*\[([^\]]+)\]:(?=[ \t]|$)/', $nextLine)) {
                break;
            }
            if ($this->startsNewBlock($nextLine)) {
                break;
            }
            if (preg_match('/^\s+(.+)$/', $nextLine)) {
                $i++;
            } else {
                break;
            }
        }

        return $i - $start;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     * @param string|null $firstLine
     */
    protected function tryParseParagraph(
        Node $parent,
        array $lines,
        int $start,
        ?array $lineMap = null,
        ?string $firstLine = null,
    ): int {
        $line = $firstLine ?? $lines[$start];
        // Strip leading whitespace from first line (matching JS reference)
        $content = ltrim($line);
        $inlineLineMap = [$this->sourceLineFor($lineMap, $start)];

        $i = $start + 1;
        $count = count($lines);

        // Track brace nesting incrementally. Re-scanning the whole (growing)
        // $content on every continuation line made paragraph parsing O(n^2) in
        // the number of lines; carrying the state forward keeps it linear.
        $braceState = $this->scanBraceState($content, self::INITIAL_BRACE_STATE);

        while ($i < $count) {
            $nextLine = $lines[$i];

            if (IndentationHelper::isBlankLine($nextLine) || $this->isDefinitionAttributeLine($lines, $i)) {
                break;
            }

            // An unclosed brace in the content so far suppresses block
            // interruption (e.g. `text{a=x` then `# not-a-heading`).
            if ($braceState['depth'] <= 0 && $this->startsNewBlock($nextLine, $lines, $i)) {
                break;
            }

            // Strip leading whitespace from continuation lines (matching JS reference)
            $nextLine = ltrim($nextLine);
            $segment = "\n" . $nextLine;
            $content .= $segment;
            $inlineLineMap[] = $this->sourceLineFor($lineMap, $i);
            if ($this->continuationLines !== null) {
                $this->continuationLines[$inlineLineMap[array_key_last($inlineLineMap)]] = true;
            }
            $braceState = $this->scanBraceState($segment, $braceState);
            $i++;
        }

        $paragraph = new Paragraph();
        $this->inlineParser->parse($paragraph, $content, $inlineLineMap[0], $inlineLineMap);
        $this->applyPendingAttributes($paragraph);
        $parent->appendChild($paragraph);

        return $i - $start;
    }

    /**
     * Try to parse a caption line (^ caption text).
     *
     * Captions apply to the immediately preceding block:
     * - Table → adds <caption> element
     * - Paragraph with single Image → wraps in <figure> with <figcaption>
     * - BlockQuote → wraps in <figure> with <figcaption>
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCaption(Node $parent, array $lines, int $start): ?int
    {
        $line = $lines[$start];

        // Caption syntax: `^ caption text` (caret followed by space)
        if (!preg_match('/^\^ (.*)$/', $line, $matches)) {
            return null;
        }

        $captionLines = [$matches[1]];
        $i = $start + 1;
        $count = count($lines);

        // Caption can continue on non-blank lines that don't start a new block
        while ($i < $count) {
            $nextLine = $lines[$i];
            if (IndentationHelper::isBlankLine($nextLine) || $this->isDefinitionAttributeLine($lines, $i)) {
                break;
            }
            // Stop at block-level elements
            if ($this->startsNewBlock($nextLine) && !preg_match('/^\^ /', $nextLine)) {
                break;
            }
            // Stop at new table
            if (preg_match('/^\|/', $nextLine)) {
                break;
            }
            $captionLines[] = $nextLine;
            $i++;
        }

        $captionText = implode("\n", $captionLines);
        $captionLineMap = $this->blockInlineLineMap(range($start, $i - 1));
        $captionLine = $captionLineMap[0] ?? $start;

        // Get the last child to attach the caption to
        $children = $parent->getChildren();
        if (!$children) {
            // No preceding block to attach caption to - treat as regular paragraph
            return null;
        }

        $lastChild = $children[count($children) - 1];

        $linesConsumed = $i - $start;

        // Handle Table - add caption directly to table
        if ($lastChild instanceof Table) {
            $caption = new Caption();
            $this->inlineParser->parse($caption, $captionText, $captionLine, $captionLineMap);
            $lastChild->setCaption($caption);
            $this->markAttachedCaption($parent, $start, $i);

            return $linesConsumed;
        }

        // Handle BlockQuote - wrap in figure
        if ($lastChild instanceof BlockQuote) {
            $figure = new Figure();

            // Transfer attributes from blockquote to figure
            foreach ($lastChild->getAttributes() as $key => $value) {
                $figure->setAttribute((string)$key, $value);
                $lastChild->removeAttribute((string)$key);
            }

            // Create caption
            $caption = new Caption();
            $this->inlineParser->parse($caption, $captionText, $captionLine, $captionLineMap);

            // Build figure: blockquote + caption
            $figure->appendChild($lastChild);
            $figure->appendChild($caption);

            // Replace blockquote with figure in parent
            $parent->replaceChild(count($children) - 1, $figure);
            $this->markAttachedCaption($parent, $start, $i);

            return $linesConsumed;
        }

        // Handle Paragraph containing only an Image - wrap in figure
        if ($lastChild instanceof Paragraph) {
            $paragraphChildren = $lastChild->getChildren();
            if (count($paragraphChildren) === 1 && $paragraphChildren[0] instanceof Image) {
                $image = $paragraphChildren[0];

                $figure = new Figure();

                // Transfer attributes from image to figure
                foreach ($image->getAttributes() as $key => $value) {
                    if ($key !== 'src' && $key !== 'alt' && $key !== 'title') {
                        $figure->setAttribute((string)$key, $value);
                        $image->removeAttribute((string)$key);
                    }
                }

                // Create caption
                $caption = new Caption();
                $this->inlineParser->parse($caption, $captionText, $captionLine, $captionLineMap);

                // Build figure: image + caption
                $figure->appendChild($image);
                $figure->appendChild($caption);

                // Replace paragraph with figure in parent
                $parent->replaceChild(count($children) - 1, $figure);
                $this->markAttachedCaption($parent, $start, $i);

                return $linesConsumed;
            }
        }

        // No valid preceding block for caption - treat as regular paragraph
        return null;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param int $start
     * @param int $end The line after the caption.
     */
    private function markAttachedCaption(Node $parent, int $start, int $end): void
    {
        // An attached caption's lines belong to its container even where they look lazy; a lazy
        // caption opener never reaches here, firstNonLazyLine() leaves it to the tracker.
        if ($this->continuationLines !== null) {
            for ($line = $start; $line < $end; $line++) {
                $this->continuationLines[$this->sourceLineFor($this->blockLineMap, $line)] = true;
            }
        }
        if ($this->itemBlockStarts !== null && $this->itemBlockStarts['item'] === $parent) {
            unset($this->itemBlockStarts['starts'][$start]);
        }
    }

    protected function appendToLastParagraph(Node $parent, string $content, int $line): void
    {
        $children = $parent->getChildren();
        $lastChild = $children[count($children) - 1] ?? null;

        if ($lastChild instanceof Paragraph) {
            $this->inlineParser->parse($lastChild, ' ' . $content, $line);
        }
    }

    /**
     * Determine whether a continuation line should interrupt the current block (paragraph etc.).
     *
     * @param string $line The continuation line being inspected
     * @param array<string>|null $lines All source lines, when lookahead is available (prose
     *     interruption only). When null, a lone marker keeps the legacy "interrupts" behavior.
     * @param int $index Index of $line within $lines (so the next line is $lines[$index + 1])
     */
    protected function startsNewBlock(string $line, ?array $lines = null, int $index = -1): bool
    {
        // Quick check: empty lines don't start blocks
        if ($line === '' || !isset($line[0])) {
            return false;
        }

        // Caption `^ text` can always interrupt paragraphs (special case for figure captions)
        // Quick first-char check before regex
        if ($line[0] === '^' && isset($line[1]) && $line[1] === ' ') {
            return true;
        }

        // Fenced comments `%%%` can always interrupt paragraphs
        // Comments should be invisible and not require extra formatting
        if ($line[0] === '%' && isset($line[1], $line[2]) && $line[1] === '%' && $line[2] === '%') {
            return true;
        }

        // When enabled, block elements can interrupt paragraphs without a blank line
        if ($this->blocksInterruptParagraphs) {
            return $this->startsNewBlockSignificant($line, $lines, $index);
        }

        // Standard djot behavior:
        // NO block elements can interrupt paragraphs - they all require a blank line
        // See: https://djot.net - "Paragraphs can never be interrupted by other block-level elements"
        return false;
    }

    /**
     * Check if line starts a new block in significantNewlines mode
     *
     * In this mode, more elements can interrupt paragraphs:
     * - Block quotes (>)
     * - Ordered lists (1. 2. etc)
     * - Code fences (```)
     * - Fenced divs (:::)
     *
     * @param string $line The continuation line being inspected
     * @param array<string>|null $lines All source lines, when prose lookahead is
     *     available; null keeps the legacy "lone marker interrupts" behavior.
     * @param int $index Index of $line within $lines
     */
    protected function startsNewBlockSignificant(string $line, ?array $lines = null, int $index = -1): bool
    {
        if ($line === '') {
            return false;
        }

        // Use first-char switch to avoid unnecessary regex checks
        $first = $line[0];

        switch ($first) {
            case '#':
                // Headings: #{1,6}\s
                return preg_match('/^#{1,6}\s/', $line) === 1;
            case '-':
            case '*':
            case '+':
                // Unordered lists or thematic breaks. blocksInterruptParagraphs
                // is an opt-in markdown/chat-like mode, so a line-leading marker
                // interrupts without a blank line (it would otherwise drop a
                // genuine single-line or lazily-wrapped list).
                // Marker-adjacent attributes (`-{.x} item`) sit between the marker
                // and the separating space, so skip an optional `{...}` block before
                // looking for the content.
                $afterMarker = substr($line, 1);
                if (preg_match('/^\{([^{}]+)\}/', $afterMarker, $attrMatch) === 1) {
                    // An invalid brace group (`-{1} x`) opens no list, as in ListParser.
                    $afterMarker = AttributeParser::isValid($attrMatch[1]) ? substr($afterMarker, strlen($attrMatch[0])) : '';
                }
                if (isset($afterMarker[0]) && ($afterMarker[0] === ' ' || $afterMarker[0] === "\t")) {
                    // An empty list item (marker followed by only whitespace)
                    // cannot interrupt an OPEN PARAGRAPH (CommonMark/djot rule) -
                    // it folds into the paragraph instead of opening a stray empty
                    // <li>. Paragraph interruption is the only caller that passes
                    // $lines for lookahead; in every other context (heading
                    // termination, etc.) an empty marker still starts a new block.
                    if ($lines === null || trim(substr($afterMarker, 1)) !== '') {
                        return true; // Unordered list
                    }
                }

                // Thematic breaks still interrupt: *\s*\*\s*\* or -\s*-\s*-
                return preg_match('/^(\*\s*\*\s*\*|-\s*-\s*-)/', $line) === 1;
            case '|':
                // Tables: a single "| a | b |" row is already a valid table, but
                // a pipe in prose ("a\n| b als Oder.") is not a row, so validate
                // before interrupting to avoid splitting prose into stray blocks.
                return $this->tableParser->isTableRow($line);
            case '>':
                // Block quotes (single-line and lazily-wrapped quotes interrupt).
                return true;
            case '`':
                // Code fences: `{3,}
                return isset($line[1], $line[2]) && $line[1] === '`' && $line[2] === '`';
            case ':':
                return $this->fencedBlockParser->parseDivFenceOpener($line) !== null;
            case '%':
                // Fenced comments: %{3,}
                return isset($line[1], $line[2]) && $line[1] === '%' && $line[2] === '%';
            default:
                // Only 1. or 1) can interrupt paragraphs (CommonMark rule)
                // Prevents "1985. That year..." from becoming a list. When
                // interrupting an open paragraph (lookahead via $lines), an empty
                // item ("1. " with no content) cannot interrupt either, so require
                // a non-space char after the marker; other contexts keep starting
                // a block on a bare empty marker.
                if ($first === '1') {
                    // Allow optional marker-adjacent attributes: `1.{.x} item`.
                    $pattern = $lines === null
                        ? '/^1[.)](?:\{[^{}]+\})?\s/'
                        : '/^1[.)](?:\{[^{}]+\})?\s+\S/';

                    return preg_match($pattern, $line) === 1;
                }

                return false;
        }
    }

    /**
     * Decide whether an indented line under an already-open list item should
     * open a nested block (vs. be folded in as plain continuation text).
     *
     * - nestedBlocksInLists (deprecated, broad): any block element.
     * - nestedListsWithoutBlankLine: list markers only (compact sublists), the
     *   narrow subset that always nests a sublist marker without lookahead.
     * - blocksInterruptParagraphs: any block interrupts the item's lead
     *   paragraph, mirroring top-level interruption including the lone-marker
     *   lookahead. A list is a block, so sublists are covered here too (the
     *   lookahead folds an ambiguous lone "- x" / "> x" in as continuation),
     *   which makes nestedListsWithoutBlankLine a subset of this behavior.
     *
     * @param string $trimmed The left-trimmed candidate line.
     * @param array<string> $lines All lines being parsed (lookahead context).
     * @param int $index Index of the candidate line within $lines.
     */
    protected function allowsImmediateNestedBlock(string $trimmed, array $lines, int $index): bool
    {
        if ($this->nestedBlocksInLists) {
            return $this->isBlockElementStart($trimmed);
        }

        $isListMarker = $this->listParser->parseListItemMarker($trimmed) !== null;

        // Narrow subset: always nest a sublist marker, no lookahead.
        if ($this->nestedListsWithoutBlankLine && $isListMarker) {
            return true;
        }

        if ($this->blocksInterruptParagraphs) {
            // Use the SAME lone-marker-aware decision the top-level
            // paragraph-interruption path uses, so an indented "> 5" / "| x" / a
            // sublist marker under a list item is treated identically to top
            // level, while unambiguous openers (#, code fence, :::, ---) and
            // real (multi-item) sublists interrupt.
            return $this->startsNewBlockSignificant($trimmed, $lines, $index);
        }

        return false;
    }

    /**
     * Check if line starts a block element that should terminate list content collection.
     *
     * This is different from startsNewBlock() which is about paragraph interruption.
     * Block elements at column 0 (or less than list indent) should always break out
     * of list content collection, regardless of significantNewlines mode.
     *
     * @param string $line The trimmed line to check
     */
    protected function isBlockElementStart(string $line): bool
    {
        // Headings
        if (preg_match('/^#{1,6}(?:[ \t]|$)/', $line)) {
            return true;
        }

        // Code fences (``` or ~~~)
        if (preg_match('/^[`~]{3,}/', $line)) {
            return true;
        }

        // Fenced divs (::: but not definition list :)
        if ($this->fencedBlockParser->parseDivFenceOpener($line) !== null) {
            return true;
        }

        // Comment fences (%%%)
        if (preg_match('/^%{3,}/', $line)) {
            return true;
        }

        // Thematic breaks (---, ***, ___)
        if (preg_match('/^([-*_])[ \t]*\1[ \t]*\1/', $line)) {
            return true;
        }

        // Block quotes
        if (preg_match('/^>/', $line)) {
            return true;
        }

        // Tables (starting with |)
        if (preg_match('/^\|/', $line)) {
            return true;
        }

        // Definition list terms (: followed by a space or tab, or bare :)
        if (preg_match('/^:(?:[ \t]|$)/', $line)) {
            return true;
        }

        // List markers (bullet, ordered, and task). Delegate to the canonical
        // list-marker parser so nested-block detection recognizes every marker
        // form it supports - including "(1)", "(a)", and roman numerals such as
        // "iv." - instead of a narrower subset that silently degraded those into
        // plain paragraph text.
        if ($this->listParser->parseListItemMarker($line) !== null) {
            return true;
        }

        return false;
    }

    /**
     * Check if text has an unclosed brace (for attribute blocks)
     */
    protected function hasUnclosedBrace(string $text): bool
    {
        return $this->scanBraceState($text, self::INITIAL_BRACE_STATE)['depth'] > 0;
    }

    /**
     * Scan a text segment for brace nesting, carrying state across segments.
     *
     * Used to detect an unclosed attribute brace in a paragraph (`text{a=x`)
     * without re-scanning the whole accumulated content on every continuation
     * line. Quote state, brace depth and a dangling backslash (an escape that
     * straddles the segment boundary) are threaded through so scanning a string
     * in one call or split across calls yields the identical result.
     *
     * @param string $segment
     * @param array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool} $state
     *
     * @return array{depth: int, inQuote: bool, quoteChar: string, pendingEscape: bool}
     */
    protected function scanBraceState(string $segment, array $state): array
    {
        $depth = $state['depth'];
        $inQuote = $state['inQuote'];
        $quoteChar = $state['quoteChar'];
        $len = strlen($segment);
        $i = 0;

        // A backslash at the end of the previous segment escapes this segment's
        // first character.
        if ($state['pendingEscape'] && $len > 0) {
            $i = 1;
        }
        $pendingEscape = false;

        for (; $i < $len; $i++) {
            $char = $segment[$i];

            // Handle escape sequences
            if ($char === '\\') {
                if ($i + 1 < $len) {
                    $i++;

                    continue;
                }

                // Trailing backslash escapes the next segment's first character.
                $pendingEscape = true;

                break;
            }

            // Handle quotes
            if (!$inQuote && ($char === '"' || $char === "'")) {
                $inQuote = true;
                $quoteChar = $char;

                continue;
            }

            if ($inQuote && $char === $quoteChar) {
                $inQuote = false;

                continue;
            }

            // Count braces only outside quotes
            if (!$inQuote) {
                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                }
            }
        }

        return ['depth' => $depth, 'inQuote' => $inQuote, 'quoteChar' => $quoteChar, 'pendingEscape' => $pendingEscape];
    }

    /**
     * @return array<string>
     */
    protected function splitLines(string $input): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $input));
        // The final line terminator ends the last line; it does not start another.
        if (count($lines) > 1 && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * Validate reference definitions vs usage
     * Generates warnings for unused references.
     * Note: Undefined references are warned about inline during parsing.
     */
    protected function validateReferences(): void
    {
        // Check for unused reference definitions (defined but never used)
        // Skip heading auto-references (URLs start with #)
        // Skip footnote definitions (labels start with ^)
        foreach ($this->references as $label => $def) {
            if (
                !isset($this->usedReferences[$label])
                && !str_starts_with($def->url, '#')
                && !str_starts_with((string)$label, '^')
            ) {
                $this->addWarning(
                    "Reference '{$label}' defined but never used",
                    $def->line,
                    1,
                    false,
                    'reference',
                    null,
                );
            }
        }
    }

    public function defersReferences(): bool
    {
        return $this->collectingReferences;
    }

    public function deferReference(Link $node, string $label, int $line, int $column): void
    {
        $this->deferredReferences[spl_object_id($node)] = compact('node', 'label', 'line', 'column');
    }

    public function transferDeferredReference(Link $link, Image $image): void
    {
        $key = spl_object_id($link);
        if (!isset($this->deferredReferences[$key])) {
            return;
        }
        $reference = $this->deferredReferences[$key];
        unset($this->deferredReferences[$key]);
        $reference['node'] = $image;
        $this->deferredReferences[spl_object_id($image)] = $reference;
    }

    private function resolveDeferredReferences(bool $final = true): void
    {
        foreach ($this->deferredReferences as $key => $reference) {
            $definition = $this->references[$reference['label']] ?? null;
            if ($definition === null) {
                if (!$final) {
                    continue;
                }
                unset($this->deferredReferences[$key]);
                $this->addUndefinedReferenceWarning(
                    $reference['label'],
                    $reference['line'],
                    $reference['column'],
                    true,
                );

                continue;
            }
            unset($this->deferredReferences[$key]);
            $node = $reference['node'];
            if ($node instanceof Link) {
                $node->setDestination($definition->url);
            } else {
                $node->setSource($definition->url);
            }
            $this->markReferenceUsed($reference['label'], $reference['line']);
            if (preg_match('/^#(.+)$/', $definition->url, $matches)) {
                $this->trackAnchorLink($matches[1], $reference['line'], $reference['column']);
            }
            $attributesByTarget = [];
            $parent = $node->getParent();
            foreach ($definition->attributes as $key => $value) {
                $target = $node instanceof Image && $parent instanceof Figure && !in_array($key, ['src', 'alt', 'title'], true)
                    ? $parent
                    : $node;
                $targetId = spl_object_id($target);
                $attributesByTarget[$targetId]['node'] = $target;
                $attributesByTarget[$targetId]['attributes'][$key] = $value;
            }
            foreach ($attributesByTarget as $entry) {
                $target = $entry['node'];
                $inlineAttributes = $target->getAttributes();
                foreach ($inlineAttributes as $key => $value) {
                    $target->removeAttribute((string)$key);
                }
                $target->setAttributes($entry['attributes']);
                foreach ($inlineAttributes as $key => $value) {
                    if ($key === 'class') {
                        foreach (preg_split('/\s+/', trim($value)) ?: [] as $class) {
                            $target->addClass($class);
                        }
                    } else {
                        $target->setAttribute((string)$key, $value);
                    }
                }
            }
        }
    }

    public function getReference(string $label): ?ReferenceDefinition
    {
        return $this->references[$label] ?? null;
    }

    /**
     * Mark a reference as used (for validation warnings)
     * Only tracks when collectWarnings is enabled.
     */
    public function markReferenceUsed(string $label, int $line): void
    {
        if ($this->collectWarnings && !isset($this->usedReferences[$label])) {
            $this->usedReferences[$label] = $line;
        }
    }

    public function hasFootnote(string $label): bool
    {
        return isset($this->footnotes[$label]);
    }

    /**
     * Get all abbreviation definitions
     *
     * @return array<string, string> Map of abbreviation text to definition
     */
    public function getAbbreviations(): array
    {
        return $this->abbreviations;
    }

    /**
     * Get the definition for a specific abbreviation
     */
    public function getAbbreviation(string $abbr): ?string
    {
        return $this->abbreviations[$abbr] ?? null;
    }

    /**
     * Add warning for undefined reference (called from InlineParser)
     */
    public function addUndefinedReferenceWarning(string $ref, int $line, int $column, bool $sourceMapped = false): void
    {
        $message = "Undefined reference '{$ref}'";
        $suggestion = "Define with [{$ref}]: url or use inline link";
        if ($sourceMapped) {
            $this->addSourceWarning($message, $line, $column, 'reference', $suggestion);
        } else {
            $this->addWarning($message, $line, $column, false, 'reference', $suggestion);
        }
    }

    /**
     * Add warning for undefined footnote (called from InlineParser)
     */
    public function addUndefinedFootnoteWarning(string $label, int $line, int $column, bool $sourceMapped = false): void
    {
        $before = count($this->warnings);
        if ($sourceMapped) {
            $this->addSourceWarning("Undefined footnote '{$label}'", $line, $column);
        } else {
            $this->addWarning("Undefined footnote '{$label}'", $line, $column, false);
        }
        if (count($this->warnings) > $before) {
            $this->undefinedFootnoteWarnings[] = [$label, $this->warnings[$before]];
        }
    }

    public function addUnattachedAttributeWarning(int $line, int $column, bool $sourceMapped = false): void
    {
        if ($sourceMapped) {
            $this->addSourceWarning('Ignoring unattached attribute', $line, $column, 'attribute');

            return;
        }
        $this->addWarning('Ignoring unattached attribute', $line, $column, false, 'attribute');
    }

    /**
     * Authored column of each cell's first content character, the escaped pipes in the cell and
     * the byte offset where the cell ends, null where the row is not the tail of its source line.
     *
     * Recording the column while splitting the row keeps marker text in an earlier
     * cell from claiming a later cell's position, and avoids searching the row per cell.
     *
     * @param int $localLine
     * @param string $row
     * @param array<array{content: string, offset?: int, escapes?: int}> $cells
     * @param string $whitespace Leading characters trimmed from each cell's content
     *
     * @return array<int, array{int, int, int}|null>
     */
    private function tableCellColumns(int $localLine, string $row, array $cells, string $whitespace = " \t"): array
    {
        // Content without document coordinates (parseBlockContent()) keeps the marker search.
        if ($this->blockLineMap !== null && $this->sourceLineFor($this->blockLineMap, $localLine) < 0) {
            return array_fill(0, count($cells), null);
        }
        $sourceLine = $this->blockInlineLineMap([$localLine])[0] ?? $localLine + $this->lineOffset;
        $source = $this->sourceLines[$sourceLine] ?? '';
        $rowStart = strlen($source) - strlen($row);
        if ($rowStart < 0 || substr_compare($source, $row, $rowStart) !== 0) {
            return array_fill(0, count($cells), null);
        }
        $columns = [];
        foreach ($cells as $cell) {
            $offset = $cell['offset'] ?? null;
            $escapes = $cell['escapes'] ?? 0;
            // The cell's bytes run from its offset to the delimiter, each escaped pipe taking two.
            $columns[] = $offset === null ? null : [
                $rowStart + $offset + strspn($cell['content'], $whitespace) + 1,
                $escapes,
                $rowStart + $offset + strlen($cell['content']) + $escapes,
            ];
        }

        return $columns;
    }

    /**
     * Map a position in normalized inline text back to its authored column.
     *
     * Block parsers remove markers and indentation before inline parsing. The
     * remaining line is still a byte-for-byte substring of the source line, so
     * its first occurrence supplies the missing column offset.
     */
    public function sourceColumn(int $sourceLine, string $inlineLine, int $inlineColumn): int
    {
        $source = $this->sourceLines[$sourceLine] ?? '';
        $offset = $inlineLine === '' ? false : strpos($source, $inlineLine);

        return ($offset === false ? 0 : $offset) + $inlineColumn;
    }

    /**
     * Exact table cell columns need this class's own warning search and InlineParser itself;
     * with any subclass or override, warnings keep the marker search.
     */
    private function usesDefaultWarningColumns(): bool
    {
        $this->defaultWarningColumns ??= (new ReflectionMethod($this, 'sourceWarningColumn'))->getDeclaringClass()->getName() === self::class;

        return $this->defaultWarningColumns && $this->inlineParser::class === InlineParser::class;
    }

    /**
     * The table cell about to be parsed, for the inline parse of exactly its text: its id
     * and, per source line, the authored column where it starts.
     *
     * Only one parse gets it, and only for the text its offsets were computed for; any
     * other parse keeps the marker search.
     *
     * @internal
     *
     * @param string $text
     *
     * @return array{int, array<int, int>}|null
     */
    public function claimTableCellFrame(string $text): ?array
    {
        if ($this->tableCellFrame === null || $this->tableCellFrame['claimed'] || $this->tableCellFrame['text'] !== $text) {
            return null;
        }
        $this->tableCellFrame['claimed'] = true;

        return [
            $this->tableCellFrame['id'],
            array_map(static fn (array $start): int => $start[0] + 1, $this->tableCellFrame['starts']),
        ];
    }

    /**
     * Warning column in the claimed table cell, mapping escaped pipes back to the source.
     *
     * Only used while sourceWarningColumn() is not overridden. Outside that cell (another
     * frame, a line it does not cover) or where the source does not hold the marker at the
     * exact position, sourceWarningColumn() searches as before, within the cell.
     *
     * @internal
     *
     * @param int $frameId
     * @param int $sourceLine
     * @param string $marker
     * @param int $fallback
     * @param string|null $lineMarker The part of the marker on this line, which the exact position must hold
     */
    public function tableCellWarningColumn(int $frameId, int $sourceLine, string $marker, int $fallback, ?string $lineMarker = null): int
    {
        if (($this->tableCellFrame['id'] ?? null) !== $frameId || !isset($this->tableCellFrame['starts'][$sourceLine])) {
            return $this->sourceWarningColumn($sourceLine, $marker, $fallback);
        }
        // Position and length tell markers apart without keeping a copy of their text.
        $key = $fallback . ':' . strlen($marker);
        if (isset($this->tableCellFrame['columns'][$sourceLine][$key])) {
            return $this->tableCellFrame['columns'][$sourceLine][$key];
        }
        $offset = $this->tableCellSourceOffset($sourceLine, $fallback - 1);
        $verified = !isset($this->tableCellFrame['searched'][$sourceLine])
            && $this->markerAt($this->sourceLines[$sourceLine] ?? '', $offset, $lineMarker ?? $marker);
        if (!$verified) {
            // Never move the cursor back; the rest of the line keeps the search, within this cell.
            $this->tableCellFrame['searched'][$sourceLine] = true;
            [$start, , $end] = $this->tableCellFrame['starts'][$sourceLine];
            $found = strpos($this->sourceLines[$sourceLine] ?? '', $marker, max($start, $this->warningColumnCursors[$sourceLine] ?? 0));
            $column = $found !== false && $found + strlen($marker) <= $end
                ? $this->sourceWarningColumn($sourceLine, $marker, $found + 1)
                : $fallback;
        } else {
            // The marker is verified there; an earlier parse of the line may have left the cursor past it.
            $column = $offset + 1;
            $this->warningColumnCursors[$sourceLine] = max($this->warningColumnCursors[$sourceLine] ?? 0, $column);
        }
        $this->tableCellFrame['columns'][$sourceLine][$key] = $column;

        return $column;
    }

    /**
     * Whether the source spells the marker's start at the offset: its text up to the first
     * pipe, and that pipe authored as `|` or `\|`.
     *
     * Checking only up to the first pipe keeps nested references, which share most of their
     * text, from walking every escaped pipe again at each level.
     *
     * @param string $source
     * @param int $offset
     * @param string $marker
     */
    private function markerAt(string $source, int $offset, string $marker): bool
    {
        $pipe = strpos($marker, '|');
        $run = $pipe === false ? strlen($marker) : $pipe;
        if ($offset < 0 || $offset + $run > strlen($source)) {
            return false;
        }
        if ($run > 0 && substr_compare($source, $marker, $offset, $run) !== 0) {
            return false;
        }
        $next = $source[$offset + $run] ?? '';

        return $pipe === false || $next === '|' || ($next === '\\' && ($source[$offset + $run + 1] ?? '') === '|');
    }

    public function sourceWarningColumn(int $sourceLine, string $marker, int $fallback): int
    {
        $source = $this->sourceLines[$sourceLine] ?? '';
        $cursor = $this->warningColumnCursors[$sourceLine] ?? 0;
        $fallbackOffset = $fallback - 1;
        $offset = $fallbackOffset >= $cursor && substr($source, $fallbackOffset, strlen($marker)) === $marker
            ? $fallbackOffset
            : strpos($source, $marker, $cursor);
        if ($offset === false) {
            return $fallback;
        }
        $this->warningColumnCursors[$sourceLine] = $offset + 1;

        return $offset + 1;
    }

    /**
     * Map an offset that counts each escaped pipe of the current cell as one byte back to the source line.
     *
     * Warnings mostly come in order, so the walk resumes where the last one stopped.
     *
     * @param int $sourceLine
     * @param int $offset
     */
    private function tableCellSourceOffset(int $sourceLine, int $offset): int
    {
        [$start, $escapes] = $this->tableCellFrame['starts'][$sourceLine] ?? [0, 0, 0];
        [$content, $position, $escape, $left] = $this->tableCellFrame['walk'][$sourceLine] ?? [$start, $start, -1, $escapes];
        if ($offset < $content) {
            [$content, $position, $escape, $left] = [$start, $start, -1, $escapes];
        }
        $source = $this->sourceLines[$sourceLine] ?? '';
        // Only the cell's own escaped pipes are walked, so the search never leaves the cell.
        while ($left > 0) {
            if ($escape < $position) {
                // Same left-to-right pairing as TableParser::splitTableCells().
                $escape = (int)strpos($source, '\\|', $position);
            }
            if ($content + $escape - $position >= $offset) {
                break;
            }
            $content += $escape - $position + 1;
            $position = $escape + 2;
            $left--;
        }
        if ($this->tableCellFrame !== null) {
            $this->tableCellFrame['walk'][$sourceLine] = [$content, $position, $escape, $left];
        }

        return $position + $offset - $content;
    }

    public function getLineOffset(): int
    {
        return $this->lineOffset;
    }

    public function collectsWarnings(): bool
    {
        return $this->collectWarnings;
    }

    /**
     * Track an anchor link for validation (called from InlineParser)
     * Only tracks when collectWarnings is enabled.
     */
    public function trackAnchorLink(string $fragment, int $line, int $column): void
    {
        if ($this->collectWarnings) {
            $this->anchorLinks[] = [
                'fragment' => $fragment,
                'line' => $line,
                'column' => $column,
            ];
        }
    }

    /**
     * Validate anchor links point to existing IDs in the document
     *
     * Checks all links with `#fragment` destinations against:
     * - Heading IDs (from heading auto-references)
     * - Explicit `{#id}` attributes on any element
     */
    protected function validateAnchorLinks(Document $document): void
    {
        if ($this->anchorLinks === []) {
            return;
        }

        // Collect all known anchor targets
        $knownIds = $this->headingIds;

        // From explicit {#id} attributes on any node in the AST
        $this->collectExplicitIds($document, $knownIds);

        // Validate each tracked anchor link
        foreach ($this->anchorLinks as $anchor) {
            if (!isset($knownIds[$anchor['fragment']])) {
                $this->addWarning(
                    "Broken anchor link '#{$anchor['fragment']}' — no element with this ID exists",
                    $anchor['line'],
                    $anchor['column'],
                    false,
                    'anchor',
                    null,
                );
            }
        }
    }

    /**
     * Recursively collect explicit {#id} attributes from the AST
     *
     * @param \Djot\Node\Node $node
     * @param array<string, bool> $ids
     */
    protected function collectExplicitIds(Node $node, array &$ids): void
    {
        if ($node->hasAttribute('id')) {
            $id = $node->getAttribute('id');
            if ($id !== null && $id !== '') {
                $ids[$id] = true;
            }
        }

        foreach ($node->getChildren() as $child) {
            $this->collectExplicitIds($child, $ids);
        }
    }

    /**
     * Get the inline parser for registering custom patterns
     */
    public function getInlineParser(): InlineParser
    {
        return $this->inlineParser;
    }

    /**
     * Check if text contains only plain characters (no inline markup triggers).
     *
     * Used to skip the inline parser for simple table cell content,
     * creating a Text node directly instead.
     */
    protected function isPlainText(string $text): bool
    {
        // Can't shortcut if custom patterns or abbreviations are registered
        if ($this->inlineParser->getInlinePatterns() || $this->abbreviations) {
            return false;
        }

        // Check for any character that triggers inline parsing
        return strpbrk($text, '\\`*_[{^~<$:!"\'-.\n') === false;
    }
}
