<?php

declare(strict_types=1);

namespace Djot\Parser;

use Djot\Node\Block\Paragraph;
use Djot\Node\Inline\Abbreviation;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\Delete;
use Djot\Node\Inline\Emphasis;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Highlight;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Insert;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Math;
use Djot\Node\Inline\RawInline;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Strong;
use Djot\Node\Inline\Subscript;
use Djot\Node\Inline\Superscript;
use Djot\Node\Inline\Symbol;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\BacktickRunIndex;
use Djot\Util\StringUtil;
use LengthException;
use WeakMap;

/**
 * Inline parser for Djot
 *
 * Handles emphasis, strong, links, images, code spans, etc.
 */
class InlineParser
{
    /**
     * Characters that can begin a non-plain-text inline construct (escape, code
     * span, emphasis, link, autolink, math, smart quote/dash, attributes, ...).
     *
     * Any run of bytes containing none of these is plain text and is bulk-copied
     * in a single strcspn() scan instead of going through the per-character
     * dispatch in parseInlines(). Keep this in sync with the `$char === ...`
     * branches in that method.
     *
     * @var string
     */
    private const INLINE_SPECIAL_CHARS = "\\\n\$`:![<_*^~{\"'-.";

    /**
     * Maximum inline-recursion depth before remaining text is emitted literally
     * (DoS guard, see parseInlines()). Far deeper than any real document.
     *
     * @var int
     */
    protected const MAX_INLINE_DEPTH = 100;

    /**
     * Current inline-recursion depth (see self::MAX_INLINE_DEPTH).
     */
    protected int $inlineDepth = 0;

    /**
     * Whether the text of an image is being read: its alt keeps dashes and ellipses as written.
     */
    private bool $inImageText = false;

    /**
     * Set by parse() for the parseInlines() call it makes.
     */
    private bool $colonQuoteRootNext = false;

    /**
     * The text whose quotes after a `:`, `/` or `=` may pair as in djot.js, or null.
     */
    private ?string $colonQuoteText = null;

    /**
     * The characters before and after $colonQuoteText, empty at a line edge.
     *
     * @var array{string, string}
     */
    private array $colonQuoteEdges = ['', ''];

    /**
     * Colon quotes before this offset of $colonQuoteText may pair: the text before it is plain, with few
     * double quotes. -1 until the first quote asks.
     */
    private int $colonQuoteLimit = -1;

    /**
     * The quotes of $colonQuoteText that djot.js keeps open, by kind, oldest first.
     *
     * @var array<string, list<array{int, \Djot\Node\Inline\Text}>>
     */
    private array $colonQuoteOpeners = [];

    /**
     * Whether the end of the text passed to parse() is the end of a line.
     */
    protected bool $textEndsLine = true;

    /**
     * @var array<array{type: string, char: string, pos: int, node: \Djot\Node\Node}>
     */
    protected array $delimiterStack = [];

    /**
     * Current source line number for error reporting (0-indexed)
     */
    protected int $currentLine = 0;

    protected string $sourceText = '';

    /**
     * @var list<int>
     */
    private array $lineBreakOffsets = [];

    private int $warningLineIndex = 0;

    /**
     * @var list<string>
     */
    protected array $sourceTextLines = [];

    /**
     * @var list<int>
     */
    protected array $sourceLineMap = [];

    /**
     * @var list<int>
     */
    protected array $sourceColumnMap = [];

    /**
     * Id of the table cell this parse maps exactly, see BlockParser::claimTableCellFrame().
     */
    protected ?int $tableCellFrame = null;

    protected int $textOrigin = 0;

    /**
     * Custom inline patterns: array of [pattern => callback]
     * Callback receives (string $match, array $groups, InlineParser $parser)
     * and should return a Node or null
     *
     * @var array<string, callable(string, array<string>, self): ?\Djot\Node\Node>
     */
    protected array $customPatterns = [];

    /**
     * Cached anchored patterns for custom inline patterns
     *
     * @var array<string, string>
     */
    protected array $anchoredPatternCache = [];

    /**
     * Cached abbreviation regex pattern (built once per document)
     */
    protected ?string $abbreviationPattern = null;

    private bool $wordAbbreviations = false;

    /**
     * Memoized per-text check: does the text contain any link/span trigger
     * (`](`, `][`, `]{`)? Lets parseLink skip the O(n) bracket-depth scan for
     * trigger-free text, so a deeply nested `[[[[x]]]]` run stays linear.
     */
    protected ?string $linkTriggerText = null;

    protected bool $linkTriggerPresent = false;

    private ?string $bracketText = null;

    /**
     * @var array<int, int|null>
     */
    private array $bracketEnds = [];

    /**
     * Bracket openers whose pair holds another bracket pair, outside code spans and autolinks.
     *
     * @var array<int, true>
     */
    private array $bracketNested = [];

    private int|false $lastBracketCloser = false;

    private ?string $delimiterScanText = null;

    /**
     * @var array<string, array<int, true>>
     */
    private array $delimiterNoCloseFrom = [];

    /**
     * @var array<string, array{int, int}>
     */
    private array $openingDelimiterRuns = [];

    private ?string $attributeScanText = null;

    /**
     * @var array<int, int|null>
     */
    private array $attributeEnds = [];

    /**
     * @var array<int, true>
     */
    private array $invalidAttributeStarts = [];

    protected int $attributeWordBoundary = 0;

    protected int $attributeWordBeforeEmpty = 0;

    protected int $attributeWordBoundaryEnd = -1;

    private ?string $destinationScanText = null;

    /**
     * @var array<int, int|null>
     */
    private array $destinationEnds = [];

    private ?string $backtickScanText = null;

    private ?BacktickRunIndex $backtickRuns = null;

    private ?string $bracedCloserText = null;

    /**
     * @var array<string, array<int>>
     */
    private array $bracedClosers = [];

    /**
     * @var array<string, array<int, int>>
     */
    private array $bracedCloserByOpener = [];

    private ?string $quotePairText = null;

    /**
     * @var array<int, int>
     */
    private array $quotePairEnds = [];

    /**
     * @var array<int, true>
     */
    private array $quotePairsWithDelimiters = [];

    private ?string $terminatorText = null;

    private ?string $plainCloseBraceText = null;

    private int $plainCloseBraceOrigin = 0;

    /**
     * Plain braces found in outer texts, by offset in the whole inline text.
     *
     * @var array<int, true>
     */
    private array $plainCloseBracesAt = [];

    /**
     * @var array<int, true>
     */
    private array $plainCloseBraces = [];

    /**
     * @var array<string, int|false>
     */
    private array $lastTerminators = [];

    /**
     * Cached abbreviation keys for the current pattern
     *
     * @var array<string, string>|null
     */
    protected ?array $cachedAbbreviations = null;

    private ?AbbreviationMatcher $abbreviationMatcher = null;

    private bool $abbreviationPatternValid = true;

    /**
     * Smart quote characters (configurable via SmartQuotesExtension for locale support)
     */
    protected string $openDoubleQuote = "\u{201C}";

    protected string $closeDoubleQuote = "\u{201D}";

    protected string $openSingleQuote = "\u{2018}";

    protected string $closeSingleQuote = "\u{2019}";

    /**
     * Apostrophe character (always U+2019 RIGHT SINGLE QUOTATION MARK)
     *
     * Not configurable via extension — apostrophes are language-independent.
     */
    protected string $apostrophe = "\u{2019}";

    /**
     * @var \WeakMap<\Djot\Node\Inline\Text, int>
     */
    protected WeakMap $abbreviationSegments;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Text, bool>
     */
    protected WeakMap $apostropheNodes;

    /**
     * Single quotes whose closer the heuristics read as an apostrophe; they stay left quotes.
     *
     * @var \WeakMap<\Djot\Node\Inline\Text, bool>
     */
    private WeakMap $colonClosedQuotes;

    protected int $abbreviationRun = 0;

    protected bool $abbreviationQuoteRun = false;

    protected ?Text $singleQuoteOpener = null;

    protected bool $singleQuoteOpen = false;

    protected bool $demoteSingleQuote = false;

    /**
     * Quote openers not yet closed, for djot.js's form of unmatched quotes.
     *
     * @var array<\Djot\Node\Inline\Text>
     */
    private array $doubleQuoteOpeners = [];

    /**
     * @var array<\Djot\Node\Inline\Text>
     */
    private array $explicitDoubleQuoteOpeners = [];

    /**
     * @var list<int>
     */
    private array $explicitSingleQuoteDepths = [];

    /**
     * @var list<int>
     */
    private array $explicitDoubleQuoteDepths = [];

    /**
     * @var array<\Djot\Node\Inline\Text>
     */
    private array $singleQuoteOpeners = [];

    private bool $inLink = false;

    protected int $lastQuoteEnd = -1;

    protected string $lastQuoteContext = '';

    public function __construct(protected BlockParser $blockParser)
    {
    }

    /**
     * Register a custom inline pattern
     *
     * The pattern should be a regex that matches from the current position.
     * It will be anchored to the start automatically.
     *
     * Example - @mentions:
     * ```php
     * $parser->addInlinePattern('/@([a-zA-Z0-9_]+)/', function($match, $groups, $parser) {
     *     if ($parser->isInsideLink()) {
     *         return new Text($match);
     *     }
     *     $link = new Link('https://example.com/users/' . $groups[1]);
     *     $link->appendChild(new Text('@' . $groups[1]));
     *     return $link;
     * });
     * ```
     *
     * Example - [[wiki-links]]:
     * ```php
     * $parser->addInlinePattern('/\[\[([^\]]+)\]\]/', function($match, $groups, $parser) {
     *     $link = new Link('/wiki/' . rawurlencode($groups[1]));
     *     $link->appendChild(new Text($groups[1]));
     *     return $link;
     * });
     * ```
     *
     * @param string $pattern Regex pattern (without anchors)
     * @param callable(string, array<string>, self): ?\Djot\Node\Node $callback
     */
    public function addInlinePattern(string $pattern, callable $callback): void
    {
        $this->customPatterns[$pattern] = $callback;
    }

    /**
     * Remove a custom inline pattern
     */
    public function removeInlinePattern(string $pattern): void
    {
        unset($this->customPatterns[$pattern]);
    }

    /**
     * Get all registered custom patterns
     *
     * @return array<string, callable>
     */
    public function getInlinePatterns(): array
    {
        return $this->customPatterns;
    }

    /**
     * Set locale-specific smart quote characters
     *
     * Apostrophes (mid-word and before digits) always remain U+2019
     * regardless of this setting.
     */
    public function setQuoteCharacters(
        string $openDoubleQuote,
        string $closeDoubleQuote,
        string $openSingleQuote,
        string $closeSingleQuote,
    ): void {
        $this->openDoubleQuote = $openDoubleQuote;
        $this->closeDoubleQuote = $closeDoubleQuote;
        $this->openSingleQuote = $openSingleQuote;
        $this->closeSingleQuote = $closeSingleQuote;
    }

    /**
     * Get the current smart quote characters
     *
     * @return array{openDouble: string, closeDouble: string, openSingle: string, closeSingle: string}
     */
    public function getQuoteCharacters(): array
    {
        return [
            'openDouble' => $this->openDoubleQuote,
            'closeDouble' => $this->closeDoubleQuote,
            'openSingle' => $this->openSingleQuote,
            'closeSingle' => $this->closeSingleQuote,
        ];
    }

    /**
     * Parse inline content
     *
     * @param \Djot\Node\Node $parent
     * @param string $text
     * @param int $sourceLine Source line number (0-indexed) for error reporting
     * @param list<int>|null $sourceLineMap Original source line for each line in $text
     * @param int|null $sourceColumn Authored column where the first line starts
     * @param bool $endsLine False when the text ends before a delimiter on the same line (table cell)
     * @param list<int>|null $segmentBreaks Offsets of the joining spaces that stand for line breaks (table continuation rows)
     */
    public function parse(
        Node $parent,
        string $text,
        int $sourceLine = 0,
        ?array $sourceLineMap = null,
        ?int $sourceColumn = null,
        bool $endsLine = true,
        ?array $segmentBreaks = null,
    ): void {
        $text = StringUtil::scrubPlaceholder($text);
        $this->textEndsLine = $endsLine;
        $this->abbreviationSegments = new WeakMap();
        $this->apostropheNodes = new WeakMap();
        $this->colonClosedQuotes = new WeakMap();
        $this->abbreviationRun = 0;
        $this->abbreviationQuoteRun = false;
        $this->singleQuoteOpener = null;
        $this->singleQuoteOpen = false;
        $this->demoteSingleQuote = false;
        $this->doubleQuoteOpeners = [];
        $this->plainCloseBracesAt = [];
        $this->plainCloseBraceText = null;
        $this->explicitDoubleQuoteOpeners = [];
        $this->explicitSingleQuoteDepths = [];
        $this->explicitDoubleQuoteDepths = [];
        $this->singleQuoteOpeners = [];
        $this->lastQuoteEnd = -1;
        $this->lastQuoteContext = '';
        $this->delimiterStack = [];
        $this->currentLine = $sourceLine;
        if ($this->blockParser->collectsWarnings()) {
            if ($sourceLineMap !== null && ($sourceLineMap[0] ?? -1) < 0) {
                $sourceLineMap = null;
            }
            $this->sourceText = $text;
            $this->warningLineIndex = 0;
            if ($segmentBreaks) {
                $this->sourceTextLines = [];
                $previous = 0;
                foreach ($segmentBreaks as $break) {
                    $this->sourceTextLines[] = substr($text, $previous, $break - $previous);
                    $previous = $break + 1;
                }
                $this->sourceTextLines[] = substr($text, $previous);
                $this->lineBreakOffsets = $segmentBreaks;
            } else {
                $this->sourceTextLines = explode("\n", $text);
                $this->lineBreakOffsets = [];
                $offset = 0;
                foreach ($this->sourceTextLines as $line) {
                    $offset += strlen($line);
                    $this->lineBreakOffsets[] = $offset++;
                }
                array_pop($this->lineBreakOffsets);
            }
            $mappedStart = $sourceLine + ($sourceLineMap === null ? $this->blockParser->getLineOffset() : 0);
            $this->sourceLineMap = $sourceLineMap ?? range($mappedStart, $mappedStart + count($this->sourceTextLines) - 1);
            $this->sourceColumnMap = [];
            // An explicit column belongs to the caller, and a subclass may rewrite the text; both keep the search.
            $cell = $sourceColumn === null && static::class === self::class ? $this->blockParser->claimTableCellFrame($text) : null;
            $this->tableCellFrame = $cell[0] ?? null;
            foreach ($this->sourceTextLines as $index => $line) {
                $mappedLine = $this->sourceLineMap[$index] ?? $mappedStart;
                $this->sourceColumnMap[] = $cell[1][$mappedLine] ?? ($index === 0 && $sourceColumn !== null
                    ? $sourceColumn
                    : $this->blockParser->sourceColumn($mappedLine, $line, 1));
            }
        }
        // A subclass may parse other text before calling parent::parseInlines(), so the flag is put back.
        $outerRootNext = $this->colonQuoteRootNext;
        $this->colonQuoteRootNext = true;
        try {
            $this->parseInlines($parent, $text, 0);
        } finally {
            $this->colonQuoteRootNext = $outerRootNext;
        }
        if (
            $this->singleQuoteOpen && $this->demoteSingleQuote && $this->singleQuoteOpener !== null
            && !isset($this->colonClosedQuotes[$this->singleQuoteOpener])
        ) {
            $this->singleQuoteOpener->setContent($this->apostrophe);
        }
        // An unmatched single quote is an apostrophe, as in djot.js.
        foreach ($this->singleQuoteOpeners as $opener) {
            if (!isset($this->colonClosedQuotes[$opener])) {
                $opener->setContent($this->apostrophe);
            }
        }
        if ($this->blockParser->getAbbreviations() !== []) {
            $this->resolveAbbreviationSegments($parent);
        }
    }

    protected function parseInlines(Node $parent, string $text, int $origin = 0): void
    {
        // Inline-nesting DoS guard: deeply nested inline constructs (e.g. a bomb
        // of nested links `[[[...](#)](#)...`) recurse through parseInlines and
        // rescan balanced brackets at each level, which is ~O(n^2). Beyond this
        // depth the remaining text is emitted literally instead of recursing
        // further. Far deeper than any real document.
        if ($this->inlineDepth >= self::MAX_INLINE_DEPTH) {
            if ($text !== '') {
                $parent->appendChild(new Text($text));
            }

            return;
        }

        $outerBracketText = $this->bracketText;
        $outerBracketEnds = $this->bracketEnds;
        $outerBracketNested = $this->bracketNested;
        $outerLastCloser = $this->lastBracketCloser;
        $outerTriggerText = $this->linkTriggerText;
        $outerTriggerPresent = $this->linkTriggerPresent;
        $outerDelimiterText = $this->delimiterScanText;
        $outerDelimiterFailures = $this->delimiterNoCloseFrom;
        $outerDelimiterRuns = $this->openingDelimiterRuns;
        $outerQuotePairText = $this->quotePairText;
        $outerQuotePairEnds = $this->quotePairEnds;
        $outerQuotePairsWithDelimiters = $this->quotePairsWithDelimiters;
        $outerBracedCloserByOpener = $this->bracedCloserByOpener;
        $outerDoubleQuoteCount = count($this->doubleQuoteOpeners);
        $outerExplicitSingleCount = count($this->explicitSingleQuoteDepths);
        $outerExplicitDoubleCount = count($this->explicitDoubleQuoteDepths);
        $outerAttributeText = $this->attributeScanText;
        $outerAttributeEnds = $this->attributeEnds;
        $outerInvalidAttributes = $this->invalidAttributeStarts;
        $outerDestinationText = $this->destinationScanText;
        $outerDestinationEnds = $this->destinationEnds;
        $outerBacktickText = $this->backtickScanText;
        $outerBacktickRuns = $this->backtickRuns;
        $outerTerminatorText = $this->terminatorText;
        $outerTerminators = $this->lastTerminators;
        $outerPlainCloseBraceText = $this->plainCloseBraceText;
        $outerPlainCloseBraceOrigin = $this->plainCloseBraceOrigin;
        $outerPlainCloseBraces = $this->plainCloseBraces;
        $outerWordBoundary = $this->attributeWordBoundary;
        $outerWordBeforeEmpty = $this->attributeWordBeforeEmpty;
        $outerWordBoundaryEnd = $this->attributeWordBoundaryEnd;
        $outerColonQuoteText = $this->colonQuoteText;
        $outerColonQuoteLimit = $this->colonQuoteLimit;
        $outerColonQuoteOpeners = $this->colonQuoteOpeners;
        $outerColonQuoteEdges = $this->colonQuoteEdges;
        $edges = $this->colonQuoteEdges($parent, $text, $this->colonQuoteRootNext);
        $this->colonQuoteText = $edges === null ? null : $text;
        $this->colonQuoteEdges = $edges ?? ['', ''];
        $this->colonQuoteLimit = -1;
        $this->colonQuoteOpeners = [];
        $this->colonQuoteRootNext = false;
        $this->attributeWordBoundary = count($parent->getChildren());
        $this->attributeWordBeforeEmpty = $this->attributeWordBoundary;
        $this->attributeWordBoundaryEnd = -1;
        $this->inlineDepth++;
        $previousOrigin = $this->textOrigin;
        $this->textOrigin = $origin;
        $outerInLink = $this->inLink;
        $this->inLink = $outerInLink || $parent instanceof Link;
        try {
            $this->parseInlinesImpl($parent, $text);
        } finally {
            $this->inLink = $outerInLink;
            $this->textOrigin = $previousOrigin;
            $this->colonQuoteText = $outerColonQuoteText;
            $this->colonQuoteEdges = $outerColonQuoteEdges;
            $this->colonQuoteLimit = $outerColonQuoteLimit;
            $this->colonQuoteOpeners = $outerColonQuoteOpeners;
            $this->bracketText = $outerBracketText;
            $this->bracketEnds = $outerBracketEnds;
            $this->bracketNested = $outerBracketNested;
            $this->lastBracketCloser = $outerLastCloser;
            $this->linkTriggerText = $outerTriggerText;
            $this->linkTriggerPresent = $outerTriggerPresent;
            $this->delimiterScanText = $outerDelimiterText;
            $this->delimiterNoCloseFrom = $outerDelimiterFailures;
            $this->openingDelimiterRuns = $outerDelimiterRuns;
            $this->quotePairText = $outerQuotePairText;
            $this->quotePairEnds = $outerQuotePairEnds;
            $this->quotePairsWithDelimiters = $outerQuotePairsWithDelimiters;
            $this->bracedCloserByOpener = $outerBracedCloserByOpener;
            // Keep the measured direction of a lone quote in emphasis (PR #304).
            if (count($this->doubleQuoteOpeners) > $outerDoubleQuoteCount && !($parent instanceof Emphasis && $text === '"')) {
                self::truncateStack($this->doubleQuoteOpeners, $outerDoubleQuoteCount);
            }
            if (count($this->explicitSingleQuoteDepths) > $outerExplicitSingleCount) {
                self::truncateStack($this->explicitSingleQuoteDepths, $outerExplicitSingleCount);
            }
            if (count($this->explicitDoubleQuoteDepths) > $outerExplicitDoubleCount) {
                self::truncateStack($this->explicitDoubleQuoteDepths, $outerExplicitDoubleCount);
            }
            $this->attributeScanText = $outerAttributeText;
            $this->attributeEnds = $outerAttributeEnds;
            $this->invalidAttributeStarts = $outerInvalidAttributes;
            $this->destinationScanText = $outerDestinationText;
            $this->destinationEnds = $outerDestinationEnds;
            $this->backtickScanText = $outerBacktickText;
            $this->backtickRuns = $outerBacktickRuns;
            $this->terminatorText = $outerTerminatorText;
            $this->lastTerminators = $outerTerminators;
            $this->plainCloseBraceText = $outerPlainCloseBraceText;
            $this->plainCloseBraceOrigin = $outerPlainCloseBraceOrigin;
            $this->plainCloseBraces = $outerPlainCloseBraces;
            $this->attributeWordBoundary = $outerWordBoundary;
            $this->attributeWordBeforeEmpty = $outerWordBeforeEmpty;
            $this->attributeWordBoundaryEnd = $outerWordBoundaryEnd;
            $this->inlineDepth--;
        }
    }

    /**
     * Whether an inline parse is running, so a nested one reenters it.
     *
     * @internal
     */
    public function isParsing(): bool
    {
        return $this->inlineDepth > 0;
    }

    /**
     * Whether the text being parsed is the text of a link.
     *
     * A custom pattern that creates links should return a `Text` node then, because HTML links cannot nest.
     */
    public function isInsideLink(): bool
    {
        return $this->inLink;
    }

    /**
     * Drop the last parse's warning state, so its source text is not kept alive.
     *
     * @internal
     */
    public function clearWarningState(): void
    {
        $this->sourceText = '';
        $this->lineBreakOffsets = [];
        $this->warningLineIndex = 0;
        $this->sourceTextLines = [];
        $this->sourceLineMap = [];
        $this->sourceColumnMap = [];
        $this->tableCellFrame = null;
    }

    /**
     * The state warning positions are computed from, for a caller to restore around a reentrant parse.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function saveWarningState(): array
    {
        return [
            'currentLine' => $this->currentLine,
            'sourceText' => $this->sourceText,
            'lineBreakOffsets' => $this->lineBreakOffsets,
            'warningLineIndex' => $this->warningLineIndex,
            'sourceTextLines' => $this->sourceTextLines,
            'sourceLineMap' => $this->sourceLineMap,
            'sourceColumnMap' => $this->sourceColumnMap,
            'tableCellFrame' => $this->tableCellFrame,
        ];
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $state From saveWarningState()
     */
    public function restoreWarningState(array $state): void
    {
        foreach ($state as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /**
     * @return array{line: int, column: int}
     */
    protected function warningLocation(int $pos, string $marker): array
    {
        if (!$this->blockParser->collectsWarnings()) {
            return ['line' => $this->currentLine, 'column' => $pos + 1];
        }
        $absolute = $this->textOrigin + $pos;
        $breaks = $this->lineBreakOffsets;
        $lineIndex = $this->warningLineIndex;
        if ($lineIndex > 0 && $breaks[$lineIndex - 1] >= $absolute) {
            $low = 0;
            $high = $lineIndex;
            while ($low < $high) {
                $mid = intdiv($low + $high, 2);
                if ($breaks[$mid] < $absolute) {
                    $low = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
            $lineIndex = $low;
        } else {
            while (isset($breaks[$lineIndex]) && $breaks[$lineIndex] < $absolute) {
                $lineIndex++;
            }
        }
        $this->warningLineIndex = $lineIndex;
        $previousBreak = $breaks[$lineIndex - 1] ?? -1;
        $column = $absolute - $previousBreak;
        $sourceLine = $this->sourceLineMap[$lineIndex] ?? ($this->currentLine + $lineIndex);

        $fallback = ($this->sourceColumnMap[$lineIndex] ?? 1) + $column - 1;

        return [
            'line' => $sourceLine,
            'column' => $this->tableCellFrame !== null
                // A cell's later segments sit on other lines, so only this line's part of the marker can be checked.
                ? $this->blockParser->tableCellWarningColumn(
                    $this->tableCellFrame,
                    $sourceLine,
                    $marker,
                    $fallback,
                    isset($breaks[$lineIndex]) ? substr($marker, 0, max(0, $breaks[$lineIndex] - $absolute)) : $marker,
                )
                : $this->blockParser->sourceWarningColumn($sourceLine, $marker, $fallback),
        ];
    }

    protected function parseInlinesImpl(Node $parent, string $text): void
    {
        $length = strlen($text);
        $pos = 0;
        $textBuffer = '';
        $literalBrace = -1;
        $literalHyphen = -1;

        while ($pos < $length) {
            // Fast path: bulk-copy a run of plain text in a single C-level scan,
            // bypassing the per-character dispatch below. Skipped when custom
            // inline patterns are registered, since those may match anywhere.
            if ($this->customPatterns === []) {
                $plain = strcspn($text, self::INLINE_SPECIAL_CHARS, $pos);
                if ($plain > 0) {
                    $textBuffer .= substr($text, $pos, $plain);
                    $pos += $plain;
                    if ($pos >= $length) {
                        break;
                    }
                }
            }

            $char = $text[$pos];
            $nextChar = $text[$pos + 1] ?? '';

            // A backslash at the very end of the content (no following
            // character) still produces a hard break
            if ($char === '\\' && $pos + 1 >= $length) {
                $this->flushText($parent, rtrim($textBuffer, " \t"));
                $textBuffer = '';
                $parent->appendChild(new HardBreak());
                $pos++;

                continue;
            }

            // Check for escape sequences
            if ($char === '\\' && $pos + 1 < $length) {
                $escaped = $text[$pos + 1];
                if ($escaped === "\n") {
                    // Hard break
                    $this->flushText($parent, rtrim($textBuffer, " \t"));
                    $textBuffer = '';
                    $parent->appendChild(new HardBreak());
                    $pos += 2;

                    continue;
                }
                // Check for hard break: \TAB or \ followed by optional whitespace then newline
                if ($escaped === "\t" || $escaped === ' ') {
                    // Look ahead for end of line (optional trailing whitespace then newline)
                    $lookAhead = $pos + 2;
                    while ($lookAhead < $length && ($text[$lookAhead] === ' ' || $text[$lookAhead] === "\t")) {
                        $lookAhead++;
                    }
                    $atLineEnd = $lookAhead < $length
                        ? $text[$lookAhead] === "\n"
                        : $this->textEndsLine && $this->inlineDepth === 1;
                    if ($atLineEnd) {
                        // This is a hard break - strip trailing whitespace from text buffer
                        $textBuffer = rtrim($textBuffer, " \t");
                        $this->flushText($parent, $textBuffer);
                        $textBuffer = '';
                        $parent->appendChild(new HardBreak());
                        $pos = $lookAhead + 1;

                        continue;
                    }
                    // Not at end of line - treat as escaped space/tab
                    if ($escaped === ' ') {
                        // Non-breaking space - use placeholder that renderer converts to &nbsp;
                        // The placeholder keeps it apart from a literal NBSP in the source
                        $textBuffer .= StringUtil::NBSP_PLACEHOLDER;
                        $pos += 2;

                        continue;
                    }
                    // A tab is not escapable: the backslash stays literal.
                    $textBuffer .= '\\' . $escaped;
                    $pos += 2;

                    continue;
                }
                if (ctype_punct($escaped)) {
                    // Create EscapedText node for round-trip support
                    $this->flushText($parent, $textBuffer);
                    $textBuffer = '';
                    $parent->appendChild(new EscapedText($escaped));
                    $pos += 2;

                    continue;
                }
            }

            // Check custom patterns first (before built-in syntax)
            $customResult = $this->tryCustomPatterns($text, $pos);
            if ($customResult !== null) {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $parent->appendChild($customResult['node']);
                $pos = $customResult['pos'];

                continue;
            }

            // Soft break (newline)
            if ($char === "\n") {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $parent->appendChild(new SoftBreak());
                $pos++;

                continue;
            }

            // Math: $`...` or $$`...`
            if ($char === '$') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseMath($text, $pos);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
                // Not math, add to buffer
                $textBuffer .= $char;
                $pos++;

                continue;
            }

            // Inline code (or raw inline `...`{=format})
            if ($char === '`') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseCodeSpan($text, $pos);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Symbol :name:
            if ($char === ':') {
                $result = $this->parseSymbol($text, $pos);
                if ($result !== null) {
                    $this->flushText($parent, $textBuffer);
                    $textBuffer = '';
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Image: ![alt](src)
            if ($char === '!' && $nextChar === '[') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseImage($text, $pos);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Footnote reference: [^label]
            if ($char === '[' && $nextChar === '^') {
                $result = $this->parseFootnoteRef($text, $pos);
                if ($result !== null) {
                    $this->flushText($parent, $textBuffer);
                    $textBuffer = '';
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Link: [text](url) or [text][ref]
            if ($char === '[') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseLink($text, $pos);
                if ($result !== null) {
                    // Check if this is an unclosed link (special handling)
                    if (isset($result['unclosed_link'])) {
                        // Output [ then parse linkText in isolation then output ](
                        $parent->appendChild(new Text('['));
                        $this->parseInlines($parent, $result['link_text'], $this->textOrigin + $pos + 1);
                        $parent->appendChild(new Text(']('));
                        $pos = $result['continue_pos'];

                        continue;
                    }
                    // At this point, result has node/pos (not unclosed_link)
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Autolink: <url> or <email>
            if ($char === '<') {
                $result = $this->parseAutolink($text, $pos);
                if ($result !== null) {
                    $this->flushText($parent, $textBuffer);
                    $textBuffer = '';
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            if ($literalBrace >= 0 && $literalBrace === $pos - 1 && str_contains('_*^~', $char)) {
                $textBuffer .= $char;
                $pos++;

                continue;
            }

            // Emphasis: _text_
            if ($char === '_') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseDelimited($text, $pos, '_', Emphasis::class);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Strong: *text*
            if ($char === '*') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseDelimited($text, $pos, '*', Strong::class);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Superscript: ^text^ or {^text^}
            if ($char === '^') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseDelimited($text, $pos, '^', Superscript::class);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Subscript: ~text~
            if ($char === '~') {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseDelimited($text, $pos, '~', Subscript::class);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
            }

            // Explicit quote direction overrides the quote heuristic.
            if (
                $char === '{' && ($nextChar === '"' || $nextChar === "'")
                && ($text[$pos + 1 + strspn($text, $nextChar, $pos + 1)] ?? '') !== '}'
            ) {
                $this->emitSmartQuote($parent, $textBuffer, $text, $pos + 1, $nextChar, true);
                $this->lastQuoteEnd = $this->textOrigin + $pos + 2;
                $pos += 2;

                continue;
            }

            // Special braced syntax: {=highlight=}, {+insert+}, {-delete-}, or inline attributes {.class}
            if ($char === '{') {
                // First check for inline attributes that apply to preceding word
                $attrResult = $this->parseInlineAttributes($text, $pos, $textBuffer, $parent);
                if ($attrResult !== null) {
                    $textBuffer = $attrResult['textBuffer'];
                    $pos = $attrResult['pos'];

                    continue;
                }

                // Then try special braced syntax
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseBracedInline($text, $pos);
                if ($result !== null) {
                    $parent->appendChild($result['node']);
                    $pos = $result['pos'];

                    continue;
                }
                // A failed delete opener keeps its hyphen literal; custom patterns still see it.
                if ($nextChar === '-') {
                    $textBuffer .= '{';
                    $pos++;
                    $literalHyphen = $pos;

                    continue;
                }
                $literalBrace = $pos;
                $literalEnd = $nextChar === '-' ? $pos + 1 : $this->failedAttributeLiteralEnd($text, $pos);
                if ($literalEnd > $pos + 1) {
                    $textBuffer .= substr($text, $pos, $literalEnd - $pos);
                    $pos = $literalEnd;

                    continue;
                }
            }

            // Smart quotes
            if ($char === '"' || $char === "'") {
                if ($nextChar === '}') {
                    $this->emitSmartQuote($parent, $textBuffer, $text, $pos, $char, false);
                    $this->lastQuoteEnd = $this->textOrigin + $pos + 2;
                    $pos += 2;
                } else {
                    $this->emitSmartQuote($parent, $textBuffer, $text, $pos, $char);
                    $pos++;
                }

                continue;
            }

            // Smart dashes
            if ($char === '-' && $nextChar === '-' && $pos !== $literalHyphen && !$this->inImageText) {
                $this->flushText($parent, $textBuffer);
                $textBuffer = '';
                $result = $this->parseSmartDash($text, $pos);
                $textBuffer .= $result['text'];
                $pos = $result['pos'];

                continue;
            }

            // Ellipsis
            if ($char === '.' && !$this->inImageText && substr($text, $pos, 3) === '...') {
                $textBuffer .= "\u{2026}";
                $pos += 3;

                continue;
            }

            // Regular character
            $textBuffer .= $char;
            $pos++;
        }

        $this->flushText($parent, $textBuffer);
    }

    protected function flushText(Node $parent, string $text, bool $quoteSegment = false): void
    {
        $abbreviations = $this->blockParser->getAbbreviations();
        $this->abbreviationQuoteRun = $this->abbreviationQuoteRun || $quoteSegment;
        if ($text !== '' && $abbreviations !== [] && !$this->abbreviationQuoteRun) {
            $this->flushTextWithAbbreviations($parent, $text, $abbreviations);
        } elseif ($text !== '') {
            $node = new Text($text);
            $parent->appendChild($node);
            if ($this->blockParser->getAbbreviations() !== []) {
                $this->abbreviationSegments[$node] = $this->abbreviationRun;
            }
        }
        if (!$quoteSegment) {
            $this->abbreviationQuoteRun = false;
            $this->abbreviationRun++;
        }
    }

    /**
     * Resolve quote-only flushes after demotion, rebuilding each child list once.
     */
    protected function resolveAbbreviationSegments(Node $parent): void
    {
        $children = array_values($parent->getChildren());
        $parent->removeChildren($children);
        $parts = [];
        $run = null;
        foreach ($children as $child) {
            $childRun = $child instanceof Text ? ($this->abbreviationSegments[$child] ?? null) : null;
            if ($parts !== [] && ($childRun === null || $childRun !== $run)) {
                $this->flushTextWithAbbreviations($parent, implode('', $parts), $this->blockParser->getAbbreviations());
                $parts = [];
            }
            if ($child instanceof Text && $childRun !== null) {
                $parts[] = $child->getContent();
                $run = $childRun;
            } else {
                $this->resolveAbbreviationSegments($child);
                $parent->appendChild($child);
            }
        }
        if ($parts !== []) {
            $this->flushTextWithAbbreviations($parent, implode('', $parts), $this->blockParser->getAbbreviations());
        }
    }

    /**
     * Flush text while replacing abbreviations with Abbreviation nodes
     *
     * @param \Djot\Node\Node $parent
     * @param string $text
     * @param array<string, string> $abbreviations
     */
    protected function flushTextWithAbbreviations(Node $parent, string $text, array $abbreviations): void
    {
        if ($this->cachedAbbreviations !== $abbreviations) {
            $keys = array_map(static fn (string|int $key): string => (string)$key, array_keys($abbreviations));
            $this->wordAbbreviations = $this::class === self::class;
            foreach ($keys as $key) {
                if (preg_match('/^[A-Za-z0-9]+$/D', $key) !== 1) {
                    $this->wordAbbreviations = false;

                    break;
                }
            }
            $this->abbreviationMatcher = null;
            $this->abbreviationPatternValid = true;
            if (!$this->wordAbbreviations) {
                usort($keys, static fn (string $a, string $b): int => strlen($b) - strlen($a));
                $escaped = array_map(static fn (string $key): string => preg_quote($key, '/'), $keys);
                $this->abbreviationPattern = '/\b(' . implode('|', $escaped) . ')\b/u';
                if (
                    $this::class === self::class && strlen($this->abbreviationPattern) >= 8192
                    && @preg_match($this->abbreviationPattern, '') === false
                ) {
                    $this->abbreviationPatternValid = false;
                    $validKeys = !in_array('', $keys, true);
                    foreach ($keys as $key) {
                        if (preg_match('//u', $key) !== 1) {
                            $validKeys = false;

                            break;
                        }
                    }
                    if ($validKeys) {
                        try {
                            $this->abbreviationMatcher = new AbbreviationMatcher($keys);
                        } catch (LengthException) {
                            $this->abbreviationMatcher = null;
                        }
                    }
                }
            }
            $this->cachedAbbreviations = $abbreviations;
        }

        if ($this->abbreviationMatcher !== null) {
            $parts = $this->abbreviationMatcher->split($text);
        } elseif (!$this->abbreviationPatternValid) {
            $parts = false;
        } elseif ($this->wordAbbreviations) {
            $matched = preg_match_all('/\b[A-Za-z0-9]++\b/u', $text, $words, PREG_OFFSET_CAPTURE);
            $parts = $matched === false ? false : [];
            if ($parts !== false) {
                $cursor = 0;
                foreach ($words[0] as [$word, $at]) {
                    if (!isset($abbreviations[$word])) {
                        continue;
                    }
                    if ($at > $cursor) {
                        $parts[] = substr($text, $cursor, $at - $cursor);
                    }
                    $parts[] = $word;
                    $cursor = $at + strlen($word);
                }
                if ($cursor < strlen($text)) {
                    $parts[] = substr($text, $cursor);
                }
            }
        } else {
            $parts = preg_split((string)$this->abbreviationPattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        }

        if ($parts === false) {
            // Fallback: just output as plain text
            $parent->appendChild(new Text($text));

            return;
        }

        foreach ($parts as $part) {
            if (isset($abbreviations[$part])) {
                // This is an abbreviation match
                $abbr = new Abbreviation($abbreviations[$part]);
                $abbr->appendChild(new Text($part));
                $parent->appendChild($abbr);
            } else {
                // Regular text
                $parent->appendChild(new Text($part));
            }
        }
    }

    /**
     * Try to match custom inline patterns at the current position
     *
     * @return array{node: \Djot\Node\Node, pos: int}|null
     */
    protected function tryCustomPatterns(string $text, int $pos): ?array
    {
        if ($this->customPatterns === []) {
            return null;
        }

        foreach ($this->customPatterns as $pattern => $callback) {
            // Cache the anchored pattern (use \G to match at offset position)
            if (!isset($this->anchoredPatternCache[$pattern])) {
                // Without NO_START_OPT the JIT searches the rest of the text for a required character at every position.
                $this->anchoredPatternCache[$pattern] = '/(*NO_START_OPT)' . substr($pattern, 1, -1) . '/A';
            }

            // Use offset parameter to avoid substr() allocation
            if (preg_match($this->anchoredPatternCache[$pattern], $text, $matches, 0, $pos)) {
                $node = $callback($matches[0], $matches, $this);
                if ($node !== null) {
                    return [
                        'node' => $node,
                        'pos' => $pos + strlen($matches[0]),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return array{node: \Djot\Node\Inline\Code|\Djot\Node\Inline\RawInline, pos: int}|null
     */
    protected function parseCodeSpan(string $text, int $pos): ?array
    {
        // Count opening backticks
        $openBackticks = 0;
        $length = strlen($text);

        while ($pos + $openBackticks < $length && $text[$pos + $openBackticks] === '`') {
            $openBackticks++;
        }

        $contentStart = $pos + $openBackticks;
        $searchPos = $contentStart;

        // Find matching closing backticks
        // Handle edge case: backticks at end of text with no content after
        if ($searchPos >= $length) {
            return [
                'node' => new Code(''),
                'pos' => $length,
            ];
        }

        while ($searchPos < $length) {
            $closePos = strpos($text, str_repeat('`', $openBackticks), $searchPos);
            if ($closePos === false) {
                // No closing backticks found - in djot, unclosed code spans
                // extend to end of paragraph content, without its trailing spaces
                $remaining = rtrim(substr($text, $contentStart), ' ');

                return [
                    'node' => new Code($remaining),
                    'pos' => $length,
                ];
            }

            // Make sure we have exactly the right number of backticks (not more)
            // Check both before and after the match
            $afterClose = $closePos + $openBackticks;
            $beforeClose = $closePos > 0 ? $text[$closePos - 1] : '';
            $afterChar = $afterClose < $length ? $text[$afterClose] : '';

            // Skip if this is inside a longer run of backticks
            if ($beforeClose === '`' || $afterChar === '`') {
                // Move past this backtick run to find the next potential match
                $searchPos = $closePos + strspn($text, '`', $closePos);

                continue;
            }

            // Found exact match
            $content = substr($text, $contentStart, $closePos - $contentStart);

            // Djot removes padding independently at either end when it sits
            // next to a backtick in the verbatim content.
            if (str_starts_with($content, ' `')) {
                $content = substr($content, 1);
            }
            if (str_ends_with($content, '` ')) {
                $content = substr($content, 0, -1);
            }

            // Check for raw inline format: `...`{=format}
            // Format must be ONLY {=format} with no other attributes
            $endPos = $afterClose;
            $hasRawInlineAttempt = $afterClose < $length && $text[$afterClose] === '{'
                && $afterClose + 1 < $length && $text[$afterClose + 1] === '=';
            if ($hasRawInlineAttempt) {
                $formatEnd = strpos($text, '}', $afterClose);
                if ($formatEnd !== false) {
                    $format = substr($text, $afterClose + 2, $formatEnd - $afterClose - 2);
                    // Only accept pure format (alphanumeric/hyphen), reject if mixed with other attributes
                    if (preg_match('/^[a-zA-Z0-9-]+$/', $format)) {
                        $endPos = $formatEnd + 1;

                        return [
                            'node' => new RawInline($content, $format),
                            'pos' => $endPos,
                        ];
                    }
                    // Mixed attributes like {=html #id} - treat attribute block as literal text
                    // Don't parse as trailing attributes either
                }
            }

            $code = new Code($content);

            // Check for trailing attributes: `code`{.class}{.more}
            // But NOT if there was a {= pattern (failed raw inline attempt should be literal)
            if (!$hasRawInlineAttempt && $endPos < $length && $text[$endPos] === '{') {
                $endPos = $this->applyConsecutiveAttributes($code, $text, $endPos);
            }

            return [
                'node' => $code,
                'pos' => $endPos,
            ];
        }

        return [
            'node' => new Code(substr($text, $contentStart)),
            'pos' => $length,
        ];
    }

    /**
     * Index nested pairs and failed openers in one scan, using Djot's escapes.
     */
    protected function findBalancedBracketEnd(string $text, int $open): ?int
    {
        if (array_key_exists($open, $this->bracketEnds)) {
            return $this->bracketEnds[$open];
        }
        $starts = [$open];
        $length = strlen($text);
        $at = $open + 1;
        while ($at < $length) {
            $at += strcspn($text, '[]\\`<', $at);
            if ($at >= $length) {
                break;
            }
            $char = $text[$at];
            if ($char === '\\' && $at + 1 < $length) {
                $at += 2;

                continue;
            }
            if ($char === '`') {
                $codeEnd = $this->findVerbatimEnd($text, $at);
                if ($codeEnd !== null) {
                    $at = $codeEnd;

                    continue;
                }
            }
            if ($char === '<') {
                $autolinkEnd = $this->findAutolinkEnd($text, $at);
                if ($autolinkEnd !== null) {
                    $at = $autolinkEnd;

                    continue;
                }
            }
            if ($char === '[') {
                $this->bracketNested[$starts[count($starts) - 1]] = true;
                $starts[] = $at;
            } elseif ($char === ']') {
                $start = array_pop($starts);
                $this->bracketEnds[$start] = $at;
                if ($starts === []) {
                    return $at;
                }
                if ($at + 1 < $length && $text[$at + 1] === '(') {
                    $destinationEnd = $this->cachedLinkDestinationEnd($text, $at + 1);
                    if ($destinationEnd !== null) {
                        $at = $destinationEnd;

                        continue;
                    }
                } elseif ($at + 1 < $length && $text[$at + 1] === '{') {
                    $attributeEnd = $this->findAttributeEnd($text, $at + 1);
                    if ($attributeEnd !== null && $this->isValidAttrPayload(substr($text, $at + 2, $attributeEnd - $at - 2))) {
                        $at = $attributeEnd + 1;

                        continue;
                    }
                }
            }
            $at++;
        }
        foreach ($starts as $start) {
            $this->bracketEnds[$start] = null;
        }

        return null;
    }

    /**
     * @return array{node: \Djot\Node\Inline\Link|\Djot\Node\Inline\Span, pos: int}|array{unclosed_link: true, link_text: string, continue_pos: int}|null
     */
    protected function parseLink(string $text, int $pos): ?array
    {
        $length = strlen($text);

        if ($text !== $this->bracketText) {
            $this->bracketText = $text;
            $this->bracketEnds = [];
            $this->bracketNested = [];
            $this->lastBracketCloser = strrpos($text, ']');
        }
        if ($this->lastBracketCloser === false || $this->lastBracketCloser <= $pos) {
            return null;
        }

        // A link, reference, or inline span can only form when the matched `]`
        // is directly followed by `(`, `[`, or `{`. If the text contains none of
        // `](`, `][`, `]{`, nothing can start here, so skip the bracket-depth
        // scan below -- otherwise a deeply nested run like `[[[[x]]]]` is
        // O(n^2). The presence check is memoized per text.
        if ($text !== $this->linkTriggerText) {
            $this->linkTriggerText = $text;
            $this->linkTriggerPresent = strpos($text, '](') !== false
                || strpos($text, '][') !== false
                || strpos($text, ']{') !== false;
        }
        if (!$this->linkTriggerPresent) {
            return null;
        }

        $textEnd = $this->findBalancedBracketEnd($text, $pos);
        if ($textEnd === null) {
            return null;
        }

        $linkText = substr($text, $pos + 1, $textEnd - $pos - 1);
        $afterBracket = $textEnd + 1;

        // Inline link: [text](url) or [text](url){.class}
        if ($afterBracket < $length && $text[$afterBracket] === '(') {
            $urlStart = $afterBracket + 1;
            $destinationEnd = $this->cachedLinkDestinationEnd($text, $afterBracket);
            if ($destinationEnd !== null) {
                $urlEnd = $destinationEnd - 1;
                $url = substr($text, $urlStart, $urlEnd - $urlStart);
                // A line break and the indentation after it are dropped, as in djot.js; other spaces are kept.
                $url = preg_replace('/(?:\r\n|\r|\n)[ \t]*/', '', $url) ?? $url;
                // Process escape sequences in URL (e.g., \* -> *)
                $url = preg_replace('/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]\^_`{|}~])/', '$1', $url) ?? $url;
                $link = new Link($url);
                $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);

                // Track anchor links for validation
                if (preg_match('/^#(.+)$/', $url, $anchorMatch)) {
                    $location = $this->warningLocation($pos, substr($text, $pos, $destinationEnd - $pos));
                    $this->blockParser->trackAnchorLink($anchorMatch[1], $location['line'], $location['column']);
                }

                $endPos = $urlEnd + 1;

                // Check for attributes after link: [text](url){.class}{.more}
                if ($endPos < $length && $text[$endPos] === '{') {
                    $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
                }

                return [
                    'node' => $link,
                    'pos' => $endPos,
                ];
            }

            // Unclosed parenthesis - not a valid link
            // Parse [text] as isolated inline content, then continue from after (
            // This prevents emphasis from crossing the [text]( boundary
            return [
                'unclosed_link' => true,
                'link_text' => $linkText,
                'continue_pos' => $urlStart, // Position after (
            ];
        }

        // Reference link: [text][ref] or [text][]{.class}
        if ($afterBracket < $length && $text[$afterBracket] === '[') {
            $refEnd = $this->findBalancedBracketEnd($text, $afterBracket);
            if ($refEnd !== null) {
                // A reference label cannot hold another bracket pair, as in djot.js.
                if (isset($this->bracketNested[$afterBracket])) {
                    return null;
                }
                $ref = substr($text, $afterBracket + 1, $refEnd - $afterBracket - 1);

                // For empty reference [text][], use link text as reference
                // In this case, normalize to strip formatting markers
                if ($ref === '') {
                    $ref = $this->normalizeReferenceLabel($linkText);
                } else {
                    // Explicit reference [text][ref] - only normalize whitespace, keep formatting chars
                    $ref = preg_replace('/\s+/', ' ', trim($ref)) ?? $ref;
                }

                // Store original bracket content before normalization
                $originalRefBracket = substr($text, $afterBracket + 1, $refEnd - $afterBracket - 1);

                if ($this->blockParser->defersReferences()) {
                    $location = $this->warningLocation($pos, substr($text, $pos, $refEnd - $pos + 1));
                    $link = new Link();
                    $link->setReferenceLabel($originalRefBracket === '' ? '' : $ref);
                    $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);
                    $endPos = $this->applyConsecutiveAttributes($link, $text, $refEnd + 1);
                    $this->blockParser->deferReference($link, $ref, $location['line'], $location['column']);

                    return ['node' => $link, 'pos' => $endPos];
                }

                $refDef = $this->blockParser->getReference($ref);
                if ($refDef !== null) {
                    // Track reference usage for validation
                    $this->blockParser->markReferenceUsed($ref, $this->currentLine);

                    $link = new Link($refDef->url);
                    // Store reference info for round-trip support
                    $link->setReferenceLabel($originalRefBracket === '' ? '' : $ref);
                    $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);

                    // Track anchor links for validation
                    if (preg_match('/^#(.+)$/', $refDef->url, $anchorMatch)) {
                        $location = $this->warningLocation($pos, substr($text, $pos, $refEnd - $pos + 1));
                        $this->blockParser->trackAnchorLink($anchorMatch[1], $location['line'], $location['column']);
                    }

                    // Apply attributes from reference definition first
                    foreach ($refDef->attributes as $key => $value) {
                        if ($key === 'class') {
                            $link->addClass((string)$value);
                        } else {
                            $link->setAttribute((string)$key, (string)$value);
                        }
                    }

                    $endPos = $refEnd + 1;

                    // Check for attributes after reference link (override definition attrs)
                    if ($endPos < $length && $text[$endPos] === '{') {
                        $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
                    }

                    return [
                        'node' => $link,
                        'pos' => $endPos,
                    ];
                }

                // Reference not found - create link without href (null) and warn
                $location = $this->warningLocation($pos, substr($text, $pos, $refEnd - $pos + 1));
                $this->blockParser->addUndefinedReferenceWarning($ref, $location['line'], $location['column'], true);

                $link = new Link(null);
                // Store reference info for round-trip support
                $link->setReferenceLabel($originalRefBracket === '' ? '' : $ref);
                $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);

                $endPos = $refEnd + 1;

                // Check for attributes after reference link
                if ($endPos < $length && $text[$endPos] === '{') {
                    $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
                }

                return [
                    'node' => $link,
                    'pos' => $endPos,
                ];
            }
        }

        // Inline span [text]{attrs}. A bracketed run forms a <span> only when
        // the directly-abutting block is a valid attribute block: one that
        // yields an attribute, or an empty/whitespace/comment-only block (kept
        // so a default-attribute extension can target [x]{} / [x]{ }). A block
        // carrying unrecognized content ({???}, {=y=}) is not an attribute
        // block, so the brackets and block render literally - the bracket text
        // is still inline-parsed, e.g. [*x*]{???} -> [<strong>x</strong>]{???}.
        if ($afterBracket < $length && $text[$afterBracket] === '{') {
            $attrEnd = $this->findAttributeEnd($text, $afterBracket);
            if ($attrEnd !== null && !($this::class === self::class && $this->attributeScanText === $text && isset($this->invalidAttributeStarts[$afterBracket]))) {
                $attrStr = substr($text, $afterBracket + 1, $attrEnd - $afterBracket - 1);
                if ($this->isValidAttrPayload($attrStr)) {
                    $span = new Span();
                    // Apply the gating block, then absorb any further
                    // consecutive attribute blocks.
                    $this->applyAttributesToNode($span, $attrStr);
                    $endPos = $this->applyConsecutiveAttributes($span, $text, $attrEnd + 1);
                    $this->parseInlines($span, $linkText, $this->textOrigin + $pos + 1);

                    return [
                        'node' => $span,
                        'pos' => $endPos,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return array{node: \Djot\Node\Inline\Image, pos: int}|null
     */
    protected function parseImage(string $text, int $pos): ?array
    {
        // Skip the !
        $outerImageText = $this->inImageText;
        $this->inImageText = true;
        try {
            $result = $this->parseLink($text, $pos + 1);
        } finally {
            $this->inImageText = $outerImageText;
        }
        if ($result === null) {
            return null;
        }

        // Unclosed links can't be images
        if (isset($result['unclosed_link'])) {
            return null;
        }

        $link = $result['node'];
        if (!$link instanceof Link) {
            return null;
        }

        // Extract alt text from link children
        $alt = $this->extractText($link);

        $image = new Image($link->getDestination() ?? '', $alt, $link->getTitle());

        $this->blockParser->transferDeferredReference($link, $image);

        // Transfer reference label for round-trip support
        if ($link->getReferenceLabel() !== null) {
            $image->setReferenceLabel($link->getReferenceLabel());
        }

        // Transfer attributes from link to image
        foreach ($link->getAttributes() as $key => $value) {
            $image->setAttribute((string)$key, $value);
        }

        return [
            'node' => $image,
            'pos' => $result['pos'],
        ];
    }

    protected function extractText(Node $node): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            // Escaped characters and verbatim content are text in the alt attribute, as in djot.js.
            if (
                $child instanceof Text || $child instanceof EscapedText || $child instanceof Code
                || $child instanceof Math || $child instanceof RawInline
            ) {
                $text .= $child->getContent();
            } elseif ($child instanceof Image) {
                $text .= $child->getAlt();
            } elseif ($child instanceof SoftBreak || $child instanceof HardBreak) {
                $text .= "\n";
            } else {
                $text .= $this->extractText($child);
            }
        }

        return $text;
    }

    /**
     * @return array{node: \Djot\Node\Inline\Link, pos: int}|null
     */
    protected function parseAutolink(string $text, int $pos): ?array
    {
        $length = strlen($text);
        $end = $this->findAutolinkCloser($text, $pos);
        if ($end === null) {
            return null;
        }

        $content = substr($text, $pos + 1, $end - $pos - 1);

        // URL autolink
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:[^\s<>]*$/', $content)) {
            $link = new Link($content);
            $link->setAutolink(true);
            $link->appendChild(new Text($content));

            $endPos = $end + 1;

            // Check for trailing attributes: <url>{.class}{.more}
            if ($endPos < $length && $text[$endPos] === '{') {
                $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
            }

            return [
                'node' => $link,
                'pos' => $endPos,
            ];
        }

        // Email autolink
        if (filter_var($content, FILTER_VALIDATE_EMAIL)) {
            $link = new Link('mailto:' . $content);
            $link->setAutolink(true);
            $link->appendChild(new Text($content));

            $endPos = $end + 1;

            // Check for trailing attributes: <email>{.class}{.more}
            if ($endPos < $length && $text[$endPos] === '{') {
                $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
            }

            return [
                'node' => $link,
                'pos' => $endPos,
            ];
        }

        return null;
    }

    /**
     * @phpstan-template T of array<mixed>
     *
     * @phpstan-param T $stack
     * @phpstan-param-out T $stack
     *
     * @param array<mixed> $stack
     * @param int $length
     *
     * @return void
     */
    private static function truncateStack(array &$stack, int $length): void
    {
        // Pop rather than splice: a splice copies the whole stack.
        for ($size = count($stack); $size > $length; $size--) {
            array_pop($stack);
        }
    }

    private function quotePairEnd(string $text, int $pos): ?int
    {
        if ($this->quotePairText !== $text) {
            $this->quotePairText = $text;
            $this->quotePairEnds = [];
            $this->quotePairsWithDelimiters = [];
            $this->bracedCloserByOpener = [];
            if (strpbrk($text, "\"'{") === false) {
                return null;
            }
            $length = strlen($text);
            $openerTypes = [];
            $openerPositions = [];
            $openerEnds = [];
            $openerDelimiters = [];
            $openerPrevious = [];
            $lastByType = [];
            $delimiterCount = 0;
            $lastBracket = strrpos($text, ']');
            /** @var list<array{int, int, bool}> $brackets Open `[`: position, opener count before it, reference label. */
            $brackets = [];
            /** @var array<string, int> $nextBracedCloser */
            $nextBracedCloser = [];
            // Without `](`, `][` or `]{` no bracket forms a link, as parseLink() checks too.
            $linkTrigger = str_contains($text, '](') || str_contains($text, '][') || str_contains($text, ']{');
            for ($i = 0; $i < $length; $i++) {
                $char = $text[$i];
                if ($char === '\\') {
                    $i++;

                    continue;
                }
                if ($char === '`') {
                    $end = $this->findVerbatimEnd($text, $i);
                    if ($end !== null) {
                        // A raw format is no opener of a highlight.
                        if (($text[$i - 1] ?? '') !== '$' && preg_match('/\G\{=[a-zA-Z0-9-]+\}/', $text, $format, 0, $end) === 1) {
                            $i = $end + strlen($format[0]) - 1;

                            continue;
                        }
                        $attributesEnd = $this->attachedAttributesEnd($text, $end);
                        $delimiterCount += $attributesEnd > $end ? 1 : 0;
                        $i = $attributesEnd - 1;

                        continue;
                    }
                }
                if ($char === ':' && preg_match('/\G:[a-zA-Z0-9_+\-]+:/', $text, $symbol, 0, $i) === 1) {
                    $delimiterCount++;
                    $i = $this->attachedAttributesEnd($text, $i + strlen($symbol[0])) - 1;

                    continue;
                }
                // Quotes in attributes, autolinks, link destinations and reference labels pair with
                // nothing outside, and openers in a link's text close with it, as in djot.js.
                $skipEnd = null;
                $isLabel = false;
                if ($char === '{') {
                    $skipEnd = $this->inlineAttributeEnd($text, $i);
                    // Further blocks attach only where the first one makes a span of the word before it.
                    if (
                        $skipEnd !== null && $i > 0 && !ctype_space($text[$i - 1])
                        && trim($this->removeAttributeComments(substr($text, $i + 1, $skipEnd - $i - 2))) !== ''
                    ) {
                        $skipEnd = $this->attachedAttributesEnd($text, $skipEnd);
                    }
                } elseif ($char === '<') {
                    $skipEnd = $this->findAutolinkEnd($text, $i);
                    $skipEnd = $skipEnd === null ? null : $this->attachedAttributesEnd($text, $skipEnd);
                } elseif ($char === ']' && $brackets !== []) {
                    // Index the brackets from the outermost open one, so nested pairs are scanned once.
                    $this->bracketEnd($text, $brackets[0][0]);
                    [$openPos, $openerCount, $isLabel] = array_pop($brackets);
                    // The parser reads the text before `](` on its own even if the destination never ends.
                    $isolated = !$isLabel && ($text[$i + 1] ?? '') === '(' && $this->bracketEnd($text, $openPos) === $i;
                    $skipEnd = $isLabel ? $this->attachedAttributesEnd($text, $i + 1) : $this->linkTargetEnd($text, $openPos, $i);
                    // A reference label is scanned as text: its quotes may close an earlier opener.
                    if (!$isLabel && $skipEnd === $i + 2 && $text[$i + 1] === '[') {
                        $brackets[] = [$i + 1, $openerCount, true];
                    }
                    if ($skipEnd !== null || $isolated) {
                        for ($j = count($openerTypes) - 1; $j >= $openerCount; $j--) {
                            $lastByType[$openerTypes[$j]] = $openerPrevious[$j];
                            array_pop($openerTypes);
                            array_pop($openerPositions);
                            array_pop($openerEnds);
                            array_pop($openerDelimiters);
                            array_pop($openerPrevious);
                        }
                    }
                    // A braced closer in the destination ends markup opened before the link, and the link with it.
                    if ($isolated && $skipEnd !== null) {
                        $destinationEnd = $this->findLinkDestinationEnd($text, $i + 1);
                        foreach ($lastByType as $type => $opener) {
                            if ($opener === null || $type[0] !== '{') {
                                continue;
                            }
                            if (($nextBracedCloser[$type] ?? -1) < $i) {
                                $found = strpos($text, $type[1] . '}', $i);
                                while ($found !== false && $this->isEscapedAt($text, $found)) {
                                    $found = strpos($text, $type[1] . '}', $found + 1);
                                }
                                $nextBracedCloser[$type] = $found === false ? $length : $found;
                            }
                            if ($nextBracedCloser[$type] < $destinationEnd) {
                                $skipEnd = null;

                                break;
                            }
                        }
                    }
                }
                if ($skipEnd !== null) {
                    // Markup between two quotes counts like a delimiter for their direction.
                    $delimiterCount += $char === ']' && $isLabel ? 0 : 1;
                    $i = $skipEnd - 1;

                    continue;
                }
                if ($char === '[' && ($text[$i + 1] ?? '') !== '^') {
                    if ($linkTrigger && $lastBracket !== false && $lastBracket > $i) {
                        $brackets[] = [$i, count($openerTypes), false];
                    }

                    continue;
                }
                // Any `[` left here opens a footnote reference.
                if ($char === '[' && $lastBracket !== false && $lastBracket >= $i + 2) {
                    $end = strpos($text, ']', $i + 2);
                    if ($end !== false) {
                        $i = $end;

                        continue;
                    }
                }
                $explicitOpen = $char === '{' && isset($text[$i + 1]) && str_contains("_*^~+=-\"'", $text[$i + 1]);
                if ($explicitOpen) {
                    $i++;
                    $char = $text[$i];
                } elseif (!str_contains("_*^~+=-\"'", $char)) {
                    continue;
                }
                $explicitClose = !$explicitOpen && ($text[$i + 1] ?? '') === '}'
                    && !($char === '_' && isset($this->plainCloseBraces($text)[$i + 1]));
                if ($char === '-' && !$explicitOpen && !$explicitClose) {
                    $runEnd = $i + strspn($text, '-', $i);
                    $i = ($text[$runEnd] ?? '') === '}' ? $runEnd - 2 : $runEnd - 1;

                    continue;
                }
                if (str_contains('_*^~', $char) || ($explicitOpen && $char === '=')) {
                    $delimiterCount++;
                }
                if (str_contains('+=-', $char) && !$explicitOpen && !$explicitClose) {
                    continue;
                }
                $previous = $text[$i - 1] ?? '';
                $next = $text[$i + 1] ?? '';
                $canClose = $explicitClose || (!$explicitOpen && ($i === 0 || !ctype_space($previous)));
                $type = ($explicitOpen || $explicitClose ? '{' : '') . $char;
                $matching = $canClose ? ($lastByType[$type] ?? null) : null;
                if ($matching !== null && $openerEnds[$matching] !== $i - 1) {
                    $start = $openerPositions[$matching];
                    if ($char === '"' || $char === "'") {
                        if ($delimiterCount > $openerDelimiters[$matching]) {
                            $this->quotePairsWithDelimiters[$i] = true;
                        }
                        // Each byte is assigned once, including bytes in nested pairs.
                        for ($at = $start + 1; $at <= $i; $at++) {
                            if (isset($this->quotePairEnds[$at])) {
                                $at = $this->quotePairEnds[$at];
                            } else {
                                $this->quotePairEnds[$at] = $i;
                            }
                        }
                    } elseif ($explicitClose) {
                        $this->bracedCloserByOpener[$char][$start] = $i;
                    }
                    // Pop rather than splice: a splice copies the whole stack on every closer.
                    for ($j = count($openerTypes) - 1; $j >= $matching; $j--) {
                        $lastByType[$openerTypes[$j]] = $openerPrevious[$j];
                        array_pop($openerTypes);
                        array_pop($openerPositions);
                        array_pop($openerEnds);
                        array_pop($openerDelimiters);
                        array_pop($openerPrevious);
                    }

                    if ($explicitClose) {
                        $i++;
                    }
                    if ($char !== '"' && $char !== "'") {
                        // A bracket left open inside finished markup starts no link after it.
                        while ($brackets !== [] && $brackets[array_key_last($brackets)][0] > $start) {
                            array_pop($brackets);
                        }
                        $attributesEnd = $this->attachedAttributesEnd($text, $i + 1);
                        $delimiterCount += $attributesEnd > $i + 1 ? 1 : 0;
                        $i = $attributesEnd - 1;
                    }

                    continue;
                }
                $singleCanOpen = $char !== "'" || $i === 0 || str_contains(" \t\r\n\"'-([", $previous);
                if ($explicitOpen || (!$explicitClose && $next !== '' && !ctype_space($next) && $singleCanOpen)) {
                    $openerPrevious[] = $lastByType[$type] ?? null;
                    $lastByType[$type] = count($openerTypes);
                    $openerTypes[] = $type;
                    $openerPositions[] = $explicitOpen ? $i - 1 : $i;
                    $openerEnds[] = $i;
                    $openerDelimiters[] = $delimiterCount;
                }
                if ($explicitClose) {
                    $i++;
                }
            }
        }

        return $this->quotePairEnds[$pos] ?? null;
    }

    /**
     * End (exclusive) of the destination, reference label or attributes after the `]` at $close
     * when the parser reads `[` at $open to it as a link or span, else null.
     */
    private function linkTargetEnd(string $text, int $open, int $close): ?int
    {
        $next = $text[$close + 1] ?? '';
        if (($next !== '(' && $next !== '[' && $next !== '{') || $this->bracketEnd($text, $open) !== $close) {
            return null;
        }
        if ($next === '(') {
            $destinationEnd = $this->findLinkDestinationEnd($text, $close + 1);

            return $destinationEnd === null ? null : $this->attachedAttributesEnd($text, $destinationEnd);
        }
        if ($next === '{') {
            $attributesEnd = $this->attachedAttributesEnd($text, $close + 1);

            return $attributesEnd > $close + 1 ? $attributesEnd : null;
        }

        // The label itself is scanned on: only the `[` that opens it is skipped.
        return $this->bracketEnd($text, $close + 1, true) === null ? null : $close + 2;
    }

    /**
     * End of the attribute blocks applyConsecutiveAttributes() takes at $pos ($pos if none).
     */
    private function attachedAttributesEnd(string $text, int $pos): int
    {
        $length = strlen($text);
        while ($pos < $length && $text[$pos] === '{') {
            $attrEnd = $this->findAttributeEnd($text, $pos);
            if (
                $attrEnd === null || isset($this->invalidAttributeStarts[$pos])
                || !$this->isValidAttrPayload(substr($text, $pos + 1, $attrEnd - $pos - 1))
            ) {
                break;
            }
            $pos = $attrEnd + 1;
        }

        return $pos;
    }

    /**
     * findBalancedBracketEnd() with its per-text cache reset for $text, as parseLink() does;
     * null as well for a bracket holding another pair if $simple.
     */
    private function bracketEnd(string $text, int $open, bool $simple = false): ?int
    {
        if ($text !== $this->bracketText) {
            $this->bracketText = $text;
            $this->bracketEnds = [];
            $this->bracketNested = [];
            $this->lastBracketCloser = strrpos($text, ']');
        }
        $end = $this->findBalancedBracketEnd($text, $open);

        return $simple && isset($this->bracketNested[$open]) ? null : $end;
    }

    /**
     * Parse delimited inline elements like _emphasis_ or *strong*
     *
     * @param string $text
     * @param int $pos
     * @param string $delimiter
     * @param class-string<\Djot\Node\Node> $nodeClass
     *
     * @return array{node: \Djot\Node\Node, pos: int}|null
     */
    protected function parseDelimited(string $text, int $pos, string $delimiter, string $nodeClass): ?array
    {
        $length = strlen($text);

        // Check if this can be an opener (not preceded by whitespace for closer detection)
        $prevChar = $pos > 0 ? $text[$pos - 1] : ' ';
        $nextChar = $text[$pos + 1] ?? ' ';

        // Can't open if followed by whitespace
        if (ctype_space($nextChar)) {
            return null;
        }

        $plainBraces = $delimiter === '_' ? $this->plainCloseBraces($text) : [];

        // Can't open if followed by } (closer marker in djot)
        if ($nextChar === '}' && !isset($plainBraces[$pos + 1])) {
            return null;
        }

        // Find closing delimiter, skipping over attribute blocks and code spans
        // First, measure the consecutive opening run. strspn is a C-level scan;
        // a PHP char-by-char loop here made a long delimiter run (`****...`)
        // O(n^2), since every opener re-counts the run from its position.
        if ($this->delimiterScanText !== $text) {
            $this->delimiterScanText = $text;
            $this->delimiterNoCloseFrom = [];
            $this->openingDelimiterRuns = [];
        }
        $run = $this->openingDelimiterRuns[$delimiter] ?? null;
        if ($run !== null && $pos >= $run[0] && $pos < $run[1]) {
            $openingRunEnd = $run[1];
        } else {
            $openingRunEnd = $pos + strspn($text, $delimiter, $pos);
            $this->openingDelimiterRuns[$delimiter] = [$pos, $openingRunEnd];
        }
        if (isset($this->delimiterNoCloseFrom[$delimiter][$pos])) {
            return null;
        }
        // If the opening run extends to end of string (all delimiters), no valid emphasis
        if ($openingRunEnd >= $length) {
            return null;
        }
        // A closer needs the delimiter to appear again after the opening run.
        // Without this, every opener scans the whole tail looking for a close
        // that is not there (the other half of the O(n^2)).
        $firstClose = strpos($text, $delimiter, $openingRunEnd);
        if ($firstClose === false) {
            for ($opener = $pos; $opener < $openingRunEnd; $opener++) {
                $this->delimiterNoCloseFrom[$delimiter][$opener] = true;
            }

            return null;
        }
        // Skip the opening run to look for content and closing run
        $lastOpeningPos = $openingRunEnd - 1;
        if (ctype_space($text[$openingRunEnd]) || ($text[$openingRunEnd] === '}' && !isset($plainBraces[$openingRunEnd]))) {
            $lastOpeningPos--;
        }
        $openers = range($pos, $lastOpeningPos);
        $searchPos = $openingRunEnd;
        $bulkScan = $firstClose - $openingRunEnd >= 32;
        $significant = $delimiter . '{`<]\\:';
        $literalBrace = -1;
        while ($searchPos < $length) {
            if (isset($this->delimiterNoCloseFrom[$delimiter][$searchPos])) {
                break;
            }
            if ($bulkScan) {
                $searchPos += strcspn($text, $significant, $searchPos);
                if ($searchPos >= $length) {
                    break;
                }
            }
            $char = $text[$searchPos];

            if ($char === ':' && preg_match('/\G:[a-zA-Z0-9_+\-]+:/', $text, $symbol, 0, $searchPos) === 1) {
                $searchPos += strlen($symbol[0]);

                continue;
            }

            // Only valid attributes can hide delimiters inside their payload.
            if ($char === '{') {
                $attrEnd = $this->findAttributeEnd($text, $searchPos);
                if (
                    $attrEnd !== null
                    && !($this->attributeScanText === $text && isset($this->invalidAttributeStarts[$searchPos]))
                    && AttributeParser::isValid(substr($text, $searchPos + 1, $attrEnd - $searchPos - 1))
                ) {
                    $searchPos = $attrEnd + 1;

                    continue;
                }
                $literalBrace = $searchPos;
            }

            // Skip over code spans `...`
            if ($char === '`') {
                $codeEnd = $this->findVerbatimEnd($text, $searchPos);
                if ($codeEnd !== null) {
                    $searchPos = $codeEnd;

                    continue;
                }
            }

            // Skip over autolinks <...>
            if ($char === '<') {
                $autolinkEnd = $this->findAutolinkEnd($text, $searchPos);
                if ($autolinkEnd !== null) {
                    $searchPos = $autolinkEnd;

                    continue;
                }
            }

            // Skip over link destinations ](...)
            // This prevents emphasis delimiters inside URLs from closing emphasis
            // that started before the link. e.g. _[link](url_bar)_ should work.
            if ($char === ']' && $searchPos + 1 < $length && $text[$searchPos + 1] === '(') {
                $destEnd = $this->findLinkDestinationEnd($text, $searchPos + 1);
                if ($destEnd !== null) {
                    $searchPos = $destEnd;

                    continue;
                }
            }

            // Skip escape sequences
            if ($char === '\\' && $searchPos + 1 < $length) {
                $searchPos += 2;

                continue;
            }

            if ($char === $delimiter) {
                if ($literalBrace === $searchPos - 1) {
                    $searchPos++;

                    continue;
                }
                $before = $text[$searchPos - 1] ?? ' ';
                $after = $text[$searchPos + 1] ?? ' ';
                if ($after === '}' && isset($plainBraces[$searchPos + 1])) {
                    $after = '';
                }
                $lastOpener = $openers[count($openers) - 1];
                $canClose = !ctype_space($before) && $after !== '}' && $lastOpener !== $searchPos - 1;
                $quoteEnd = $this->quotePairEnd($text, $pos);
                if ($quoteEnd !== null && $quoteEnd < $searchPos) {
                    break;
                }
                if ($canClose) {
                    $closingRunEnd = $searchPos + strspn($text, $delimiter, $searchPos);
                    $closerCount = $closingRunEnd - $searchPos;
                    if (($text[$closingRunEnd] ?? '') === '}' && !isset($plainBraces[$closingRunEnd])) {
                        $closerCount--;
                    }
                    $openerCount = count($openers);
                    if ($closerCount < $openerCount) {
                        for ($closer = 0; $closer < $closerCount; $closer++) {
                            array_pop($openers);
                        }
                        $searchPos += $closerCount;

                        continue;
                    }
                    $actualClose = $searchPos + $openerCount - 1;
                    $content = substr($text, $pos + 1, $actualClose - $pos - 1);

                    $node = new $nodeClass();
                    $this->parseInlines($node, $content, $this->textOrigin + $pos + 1);

                    $endPos = $actualClose + 1;

                    // Check for trailing attributes: _text_{.class}{.more}
                    if ($endPos < $length && $text[$endPos] === '{') {
                        $endPos = $this->applyConsecutiveAttributes($node, $text, $endPos);
                    }

                    return [
                        'node' => $node,
                        'pos' => $endPos,
                    ];
                }
                if (!ctype_space($after) && $after !== '}') {
                    $openers[] = $searchPos;
                }
            }

            $searchPos++;
        }

        // Cache each unmatched opener; later openers in the same run may still match.
        foreach ($openers as $opener) {
            $this->delimiterNoCloseFrom[$delimiter][$opener] = true;
        }

        return null;
    }

    /**
     * Parse braced inline syntax: {=highlight=}, {+insert+}, {-delete-}, {'} and {"}
     *
     * @return array{node: \Djot\Node\Node, pos: int}|null
     */
    protected function parseBracedInline(string $text, int $pos): ?array
    {
        $length = strlen($text);
        if ($pos + 2 >= $length) {
            return null;
        }

        $marker = $text[$pos + 1];

        // Handle braced quotes: {'} or {"} followed by optional quotes then }
        // {''} = left single quote + right single quote
        // {""} = left double quote + right double quote
        // {'} = right single quote only, {"} = right double quote only
        if ($marker === "'" || $marker === '"') {
            // Count consecutive quotes
            $quoteCount = 1;
            $quotePos = $pos + 2;
            while ($quotePos < $length && $text[$quotePos] === $marker) {
                $quoteCount++;
                $quotePos++;
            }
            // Must be followed by closing }
            if ($quotePos < $length && $text[$quotePos] === '}') {
                // Generate quotes based on count
                $openQuote = $marker === "'" ? $this->openSingleQuote : $this->openDoubleQuote;
                $closeQuote = $marker === "'" ? $this->closeSingleQuote : $this->closeDoubleQuote;

                // For pairs like {''}, output left + right
                // For single {'}, output apostrophe (always U+2019), {"} output close double
                if ($quoteCount === 1) {
                    $result = $marker === "'" ? $this->apostrophe : $closeQuote;
                } elseif ($quoteCount === 2) {
                    $result = $openQuote . $closeQuote;
                } else {
                    // For more, alternate open/close
                    $result = '';
                    for ($i = 0; $i < $quoteCount; $i++) {
                        $result .= ($i % 2 === 0) ? $openQuote : $closeQuote;
                    }
                }

                $endsOpen = $quoteCount > 1 && $quoteCount % 2 !== 0;
                if ($marker === "'") {
                    $this->singleQuoteOpen = $endsOpen;
                    $this->singleQuoteOpener = null;
                    $this->demoteSingleQuote = false;
                }
                // A lone forced closer (`{'}`, `{"}`) closes the open quote.
                if ($quoteCount === 1) {
                    if ($marker === "'") {
                        array_pop($this->singleQuoteOpeners);
                    } else {
                        array_pop($this->doubleQuoteOpeners);
                    }
                }
                $this->lastQuoteEnd = $this->textOrigin + $quotePos + 1;
                $this->lastQuoteContext = $marker === '"'
                    ? ($endsOpen ? '“' : '”') : ($endsOpen ? '‘' : '’');

                return [
                    'node' => new Text($result),
                    'pos' => $quotePos + 1,
                ];
            }
        }

        $nodeClass = match ($marker) {
            '=' => Highlight::class,
            '+' => Insert::class,
            '-' => Delete::class,
            '~' => Subscript::class,
            '^' => Superscript::class,
            '_' => Emphasis::class,
            '*' => Strong::class,
            default => null,
        };

        if ($nodeClass === null) {
            return null;
        }

        // Find closing: marker}
        // For braced syntax, we allow spaces inside (unlike bare delimiters)
        if (!$this->hasTerminatorAfter($text, $marker . '}', $pos + 2)) {
            return null;
        }
        // Build the cached opener-to-closer index before selecting this opener.
        $this->findBracedCloser($text, $marker, $pos + 2);
        $searchPos = $this->bracedCloserByOpener[$marker][$pos] ?? null;
        // A closer right after the opener closes no span (`{==}`); a later one may.
        if ($searchPos === $pos + 2) {
            $searchPos = $this->findBracedCloser($text, $marker, $pos + 3);
        }
        if ($searchPos !== null) {
            $content = substr($text, $pos + 2, $searchPos - $pos - 2);
            $node = new $nodeClass();
            $this->parseInlines($node, $content, $this->textOrigin + $pos + 2);

            $endPos = $searchPos + 2;

            // Check for trailing attributes: {=text=}{.class}{.more}
            // But NOT if it's another braced inline like {=text=}{=more=}
            if ($endPos < $length && $text[$endPos] === '{') {
                $nextChar = $text[$endPos + 1] ?? '';
                // Braced inline markers that should NOT be treated as attributes
                if (!in_array($nextChar, ['=', '+', '-', '~', '^', '_', '*'], true)) {
                    $endPos = $this->applyConsecutiveAttributes($node, $text, $endPos);
                }
            }

            return [
                'node' => $node,
                'pos' => $endPos,
            ];
        }

        return null;
    }

    /**
     * The UTF-8 character starting at byte $pos, or '' at the end or on an invalid sequence.
     * Matching a `/u` regex at an offset into the whole text validates all of it on every
     * call, which made quote-heavy paragraphs superlinear.
     */
    private function charAt(string $text, int $pos): string
    {
        if (!isset($text[$pos])) {
            return '';
        }
        $lead = ord($text[$pos]);
        if ($lead < 0x80) {
            return $text[$pos];
        }
        $char = substr($text, $pos, $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : 2));

        return preg_match('/^.\z/us', $char) === 1 ? $char : '';
    }

    /**
     * Braces in `_}` that end a failed attribute key, as in `{ _2_}`.
     *
     * djot.js reparses a failed attribute without the brace it failed on, so
     * that `_` is a plain delimiter instead of an explicit closer. Nested texts
     * also see the braces of attributes that began in an outer text.
     *
     * @return array<int, true>
     */
    private function plainCloseBraces(string $text): array
    {
        if ($this->plainCloseBraceText === $text && $this->plainCloseBraceOrigin === $this->textOrigin) {
            return $this->plainCloseBraces;
        }
        $this->plainCloseBraceText = $text;
        $this->plainCloseBraceOrigin = $this->textOrigin;
        $this->plainCloseBraces = [];
        if (!str_contains($text, '_}')) {
            return [];
        }
        $length = strlen($text);
        if ($this->plainCloseBracesAt !== []) {
            for ($at = strpos($text, '_}'); $at !== false; $at = strpos($text, '_}', $at + 2)) {
                if (isset($this->plainCloseBracesAt[$this->textOrigin + $at + 1])) {
                    $this->plainCloseBraces[$at + 1] = true;
                }
            }
        }
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '\\') {
                $i++;

                continue;
            }
            if ($char === '`') {
                $end = $this->findVerbatimEnd($text, $i);
                if ($end !== null) {
                    $i = $end - 1;
                }

                continue;
            }
            if ($char !== '{' || str_contains("_*^~+=-\"'", $text[$i + 1] ?? '')) {
                continue;
            }
            $state = 'scan';
            for ($j = $i + 1; $j < $length; $j++) {
                $c = $text[$j];
                if ($c === "\n" || $c === "\r") {
                    break;
                }
                if ($state === 'quoted' || $state === 'comment') {
                    // A brace ends a comment, and with it the attribute.
                    if ($state === 'comment' && $c === '}') {
                        break;
                    }
                    if ($state === 'quoted' && $c === '\\') {
                        if (($text[$j + 1] ?? "\n") === "\n" || $text[$j + 1] === "\r") {
                            break;
                        }
                        $j++;
                    } elseif ($c === ($state === 'quoted' ? '"' : '%')) {
                        $state = $state === 'quoted' ? 'quoted-end' : 'scan';
                    }

                    continue;
                }
                $blank = $c === ' ' || $c === "\t";
                $keyChar = ctype_alnum($c) || $c === '_' || $c === ':' || $c === '-';
                if ($state === 'key' && $c === '}') {
                    if ($text[$j - 1] === '_') {
                        $this->plainCloseBraces[$j] = true;
                        $this->plainCloseBracesAt[$this->textOrigin + $j] = true;
                    }

                    break;
                }
                $state = match ($state) {
                    'scan' => $blank ? 'scan' : ($c === '#' ? 'id' : ($c === '.' ? 'class' : ($c === '%' ? 'comment' : ($keyChar ? 'key' : 'fail')))),
                    'quoted-end' => $blank ? 'scan' : 'fail',
                    'value' => $c === '"' ? 'quoted' : ($keyChar ? 'bare' : 'fail'),
                    'id', 'class', 'bare' => $blank ? 'scan' : ($keyChar ? $state : 'fail'),
                    'key' => $c === '=' ? 'value' : ($keyChar ? 'key' : 'fail'),
                    default => $keyChar ? 'bare' : 'fail',
                };
                if ($state === 'fail') {
                    break;
                }
            }
            $i = $j - 1;
        }

        return $this->plainCloseBraces;
    }

    /**
     * End of the text djot.js keeps literal after an attribute at $pos fails.
     *
     * djot.js feeds a candidate attribute in slices that end at special characters and,
     * when the attribute fails, reparses the slices it had accepted one by one, so no
     * smart dash or ellipsis forms there (`{1--}` stays as written). Only the plain case
     * (keys, values, classes, ids and blanks) is modeled; otherwise this returns $pos.
     */
    private function failedAttributeLiteralEnd(string $text, int $pos): int
    {
        $length = strlen($text);
        $state = 'scan';
        $fail = $length;
        for ($i = $pos + 1; $i < $length; $i++) {
            $c = $text[$i];
            $blank = $c === ' ' || $c === "\t";
            $keyChar = ctype_alnum($c) || $c === '_' || $c === ':' || $c === '-';
            $next = match ($state) {
                'scan' => $blank ? 'scan' : ($c === '#' ? 'id' : ($c === '.' ? 'class' : ($keyChar ? 'key' : 'fail'))),
                'id', 'class', 'bare' => $blank ? 'scan' : ($keyChar ? $state : 'fail'),
                'key' => $c === '=' ? 'value' : ($keyChar ? 'key' : 'fail'),
                default => $keyChar ? 'bare' : 'fail',
            };
            if ($next === 'fail') {
                // A quote, comment or line break is not the plain case, nor a brace that would close the attribute.
                if (str_contains("\"%\n\r", $c) || ($c === '}' && $state !== 'key' && $state !== 'value')) {
                    return $pos;
                }
                $fail = $i;

                break;
            }
            $state = $next;
        }
        $end = $pos + 1;
        for ($i = $pos + 1; $i < $fail; $i++) {
            if (str_contains('"\'()*+.:<=[\\]^_`${}~-', $text[$i])) {
                $end = $i + 1;
            }
        }
        if ($fail === $length) {
            $end = $length;
        }

        return strspn($text, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 #.=-', $pos + 1, $end - $pos - 1) === $end - $pos - 1
            ? $end
            : $pos;
    }

    protected function emitSmartQuote(
        Node $parent,
        string &$buffer,
        string $text,
        int $pos,
        string $quote,
        ?bool $forced = null,
    ): void {
        $prev = '';
        if ($pos > 0) {
            $tail = substr($text, max(0, $pos - 4), min(4, $pos));
            $tail = preg_replace('/^[\\x80-\\xBF]+/', '', $tail) ?? '';
            preg_match('/.\z/us', $tail, $match);
            $prev = $match[0] ?? $text[$pos - 1];
        }
        if ($this->lastQuoteEnd === $this->textOrigin + $pos) {
            $prev = $this->lastQuoteContext;
        }
        $next = $this->charAt($text, $pos + 1);
        $space = static fn (string $c): bool => $c !== '' && str_contains(" \t\n\r\u{00A0}", $c);
        $alnum = static fn (string $c): bool => preg_match('/^[\p{L}\p{N}]$/u', $c) === 1;
        $opening = $prev === '' || $space($prev) || str_contains('([{-–—/=:', $prev)
            || $prev === '“' || $prev === '‘';
        if (
            in_array($prev, ['-', '–', '—'], true)
            && ($next === '' || $space($next) || str_contains("\"'.,;:!?)]", $next))
        ) {
            $opening = false;
        }
        // An unforced quote after `{` follows an escaped brace, which is plain text: it may close.
        if ($forced === null && $prev === '{' && ($quote === '"' ? $this->doubleQuoteOpeners : $this->singleQuoteOpeners) !== []) {
            $opening = false;
        }
        $opening = $forced ?? $opening;
        if ($forced === null && $opening && ($quote === '"' ? $this->doubleQuoteOpeners !== [] : $this->singleQuoteOpeners !== [])) {
            $this->quotePairEnd($text, $pos);
            if (isset($this->quotePairsWithDelimiters[$pos])) {
                $opening = false;
            }
        }
        // A quote right after one of these closes the opener djot.js pairs it with. The quote after a double one
        // still reads it as the heuristics do.
        $pairs = $forced === null && $this->colonQuoteText === $text && $pos < $this->colonQuoteLimit($text);
        $colonOpener = $pairs && $buffer !== '' && str_contains(':/=', $buffer[-1])
            ? $this->lastColonQuoteOpener($quote)[1] ?? null : null;
        // Other glyphs tell an apostrophe from a closing single quote, which djot.js does not.
        if (
            $quote === "'" && $colonOpener !== null && $this->closeSingleQuote === $this->apostrophe
            && $this->singleQuoteOpeners !== [] && $this->singleQuoteOpeners[count($this->singleQuoteOpeners) - 1] === $colonOpener
        ) {
            // Before a letter or digit the heuristics read an apostrophe and keep the opener for a later quote.
            if ($alnum($next)) {
                $this->colonClosedQuotes[$colonOpener] = true;
            } else {
                $opening = false;
            }
        }
        $apostrophe = false;
        $closesSpan = $forced === false || !$space($prev);
        $glyph = $opening ? $this->openDoubleQuote : $this->closeDoubleQuote;
        if ($quote === "'") {
            $apostrophe = $forced === null && (ctype_digit($next) || (!$opening && $alnum($next)));
            if ($opening && $forced === null && $alnum($next)) {
                // Seven letters are enough: every elision word below is shorter.
                $word = '';
                $end = $pos + 1;
                for ($letters = 0; $letters < 7; $letters++) {
                    $char = $this->charAt($text, $end);
                    if (preg_match('/^\p{L}$/u', $char) !== 1) {
                        break;
                    }
                    $word .= $char;
                    $end += strlen($char);
                }
                $quoted = ($text[$end] ?? '') === "'" && !$alnum($this->charAt($text, $end + 1));
                $elision = in_array(strtolower($word), [
                    'tis', 'tisn', 'twas', 'twasn', 'twere', 'twill', 'twould',
                    'em', 'cause', 'til', 'n', 'bout',
                ], true) && !$quoted;
                // The official doubled-quote shape keeps its nested opener.
                $doubled = $pos > 0 && $text[$pos - 1] === "'" && $prev === '‘';
                $apostrophe = $apostrophe || $elision || ($this->singleQuoteOpen && !$doubled);
            }
            $glyph = $apostrophe ? $this->apostrophe
                : ($opening ? $this->openSingleQuote : $this->closeSingleQuote);
            if (!$apostrophe && !$opening && $closesSpan) {
                $this->singleQuoteOpen = false;
                $this->singleQuoteOpener = null;
            }
        }
        // An unmatched double quote is a left one, as in djot.js; forced quotes keep their direction.
        // It also opens, so a later `"` can close it (`foo"bar"` gives foo“bar”).
        if ($quote === '"' && !$opening && $forced === null && $this->doubleQuoteOpeners === []) {
            $glyph = $this->openDoubleQuote;
            $opening = true;
        }
        if ($quote === '"' && $colonOpener !== null) {
            $glyph = $this->closeDoubleQuote;
        }
        $this->flushText($parent, $buffer, true);
        $buffer = '';
        $node = new Text($glyph);
        $parent->appendChild($node);
        if ($quote === '"' && $colonOpener !== null) {
            $colonOpener->setContent($this->openDoubleQuote);
        }
        if ($pairs) {
            $this->matchColonQuote($text, $pos, $quote, $node);
        }
        if ($quote === '"') {
            if ($forced === true) {
                $this->explicitDoubleQuoteOpeners[] = $node;
                $this->explicitDoubleQuoteDepths[] = count($this->doubleQuoteOpeners);
            } elseif ($forced === false) {
                array_pop($this->explicitDoubleQuoteOpeners);
                $depth = array_pop($this->explicitDoubleQuoteDepths);
                if ($depth !== null && count($this->doubleQuoteOpeners) > $depth) {
                    self::truncateStack($this->doubleQuoteOpeners, $depth);
                }
            } elseif ($opening && $colonOpener !== null && end($this->doubleQuoteOpeners) === $colonOpener) {
                array_pop($this->doubleQuoteOpeners);
            } elseif ($opening) {
                $this->doubleQuoteOpeners[] = $node;
            } else {
                array_pop($this->doubleQuoteOpeners);
            }
        } elseif ($forced === true) {
            $this->explicitSingleQuoteDepths[] = count($this->doubleQuoteOpeners);
        } elseif ($forced === false) {
            $depth = array_pop($this->explicitSingleQuoteDepths);
            if ($depth !== null && count($this->doubleQuoteOpeners) > $depth) {
                self::truncateStack($this->doubleQuoteOpeners, $depth);
            }
            if ($depth === null) {
                array_pop($this->singleQuoteOpeners);
            }
        } elseif (!$opening) {
            // djot.js lets an apostrophe inside a word close an open single quote too.
            $closed = array_pop($this->singleQuoteOpeners);
            if ($closed !== null && $closed === $this->singleQuoteOpener) {
                $this->singleQuoteOpen = false;
                $this->singleQuoteOpener = null;
            }
        } elseif (!$apostrophe) {
            $this->singleQuoteOpeners[] = $node;
        }
        if ($apostrophe) {
            $this->apostropheNodes[$node] = true;
        }
        if ($this->blockParser->getAbbreviations() !== []) {
            $this->abbreviationSegments[$node] = $this->abbreviationRun;
        }
        if ($quote === "'" && $opening && !$apostrophe && !$this->singleQuoteOpen) {
            $this->singleQuoteOpen = true;
            $this->singleQuoteOpener = $node;
            $this->demoteSingleQuote = $forced === null && $alnum($next)
                && $this->textOrigin + $pos !== 0 && $prev !== '“';
        }
        $this->lastQuoteEnd = $this->textOrigin + $pos + 1;
        $this->lastQuoteContext = $opening && ($quote === '"' || !$apostrophe)
            ? ($quote === '"' ? '“' : '‘') : ($quote === '"' ? '”' : '’');
    }

    /**
     * The characters around the text of $parent when its quotes may pair as in djot.js, or null.
     *
     * @return array{string, string}|null
     */
    private function colonQuoteEdges(Node $parent, string $text, bool $root): ?array
    {
        if (preg_match('/[:\/=]["\']/', $text) !== 1) {
            return null;
        }
        // Only a whole paragraph's text: djot.js reads other roots with context this parser lacks.
        if ($root) {
            return $parent instanceof Paragraph ? ['', ''] : null;
        }
        // In a container, a quote left open outside it could take the closer.
        if (
            $parent->getChildren() !== [] || $this->doubleQuoteOpeners !== [] || $this->singleQuoteOpeners !== []
            || $this->explicitDoubleQuoteDepths !== [] || $this->explicitSingleQuoteDepths !== []
        ) {
            return null;
        }

        return match ($parent::class) {
            Strong::class => ['*', '*'],
            Emphasis::class => ['_', '_'],
            Superscript::class => ['^', '^'],
            Subscript::class => ['~', '~'],
            Highlight::class => ['=', '='],
            Insert::class => ['+', '+'],
            Delete::class => ['-', '-'],
            Link::class, Span::class => ['[', ']'],
            default => null,
        };
    }

    /**
     * Where colon quotes stop pairing: at the first markup or symbol, or after the 17th double quote.
     */
    private function colonQuoteLimit(string $text): int
    {
        if ($this->colonQuoteLimit < 0) {
            $length = strlen($text);
            $limit = $length;
            if (preg_match('/:[a-zA-Z0-9_+\-]+:/', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                $limit = $match[0][1];
            }
            $quotes = 0;
            $at = 0;
            while (($at += strcspn($text, '\\`$[]<>_*^~{}"', $at, $limit - $at)) < $limit) {
                if ($text[$at] !== '"') {
                    $limit = $at;

                    break;
                }
                if (++$quotes === 17) {
                    $limit = $at + 1;

                    break;
                }
                $at++;
            }
            $this->colonQuoteLimit = $limit;
        }

        return $this->colonQuoteLimit;
    }

    /**
     * The innermost quote of its kind that djot.js keeps open.
     *
     * @return array{int, \Djot\Node\Inline\Text}|null
     */
    private function lastColonQuoteOpener(string $quote): ?array
    {
        $openers = $this->colonQuoteOpeners[$quote] ?? [];

        return $openers === [] ? null : $openers[count($openers) - 1];
    }

    /**
     * Follows djot.js's matching of the quote at $pos in plain text.
     */
    private function matchColonQuote(string $text, int $pos, string $quote, Text $node): void
    {
        $space = static fn (string $c): bool => $c === '' || str_contains(" \t\r\n", $c);
        $before = $pos > 0 ? $text[$pos - 1] : $this->colonQuoteEdges[0];
        $after = $text[$pos + 1] ?? $this->colonQuoteEdges[1];
        $top = $this->lastColonQuoteOpener($quote);
        if ($top !== null && $top[0] !== $pos - 1 && !$space($before)) {
            array_pop($this->colonQuoteOpeners[$quote]);
            // A pair drops the openers inside it.
            $other = $quote === '"' ? "'" : '"';
            while (($this->lastColonQuoteOpener($other)[0] ?? -1) > $top[0]) {
                array_pop($this->colonQuoteOpeners[$other]);
            }
        } elseif (!$space($after) && ($quote === '"' || $space($before) || str_contains('"\'-([', $before))) {
            $this->colonQuoteOpeners[$quote][] = [$pos, $node];
        }
    }

    /**
     * @return array{text: string, pos: int}
     */
    protected function parseSmartDash(string $text, int $pos): array
    {
        $length = strlen($text);
        $dashCount = 0;

        while ($pos + $dashCount < $length && $text[$pos + $dashCount] === '-') {
            $dashCount++;
        }
        $end = $pos + $dashCount;
        // Before `}` the last hyphen is left to close a `{-` span, as djot.js does.
        $suffix = '';
        if (($text[$end] ?? '') === '}') {
            $dashCount--;
            $suffix = '-';
        }

        // Convert dashes according to djot algorithm:
        // 1. If divisible by 3, all em-dashes
        // 2. If divisible by 2, all en-dashes
        // 3. Otherwise, em-dashes first, then en-dashes, with minimal en-dashes
        $emDash = "\u{2014}"; // —
        $enDash = "\u{2013}"; // –

        if ($dashCount <= 1) {
            return [
                'text' => str_repeat('-', $dashCount) . $suffix,
                'pos' => $end,
            ];
        }

        if ($dashCount % 3 === 0) {
            // All em-dashes
            return [
                'text' => str_repeat($emDash, (int)($dashCount / 3)) . $suffix,
                'pos' => $end,
            ];
        }

        if ($dashCount % 2 === 0) {
            // All en-dashes
            return [
                'text' => str_repeat($enDash, (int)($dashCount / 2)) . $suffix,
                'pos' => $end,
            ];
        }

        // Mixed: find combination emCount*3 + enCount*2 = dashCount with minimal enCount
        // Start with max em-dashes and find the remainder for en-dashes
        $emCount = (int)($dashCount / 3);
        $remainder = $dashCount % 3;

        // remainder can be 1 or 2 (not 0, we handled that above)
        if ($remainder === 1) {
            // Can't make 1 with en-dashes, so trade one em-dash for two en-dashes
            // 3 + 1 = 4 → 2*2 = 4 ✓
            $emCount--;
            $enCount = 2;
        } else {
            // remainder is 2, which is one en-dash
            $enCount = 1;
        }

        return [
            'text' => str_repeat($emDash, $emCount) . str_repeat($enDash, $enCount) . $suffix,
            'pos' => $end,
        ];
    }

    /**
     * Parse inline attributes that apply to preceding word: word{.class}
     *
     * @return array{textBuffer: string, pos: int}|null
     */
    protected function parseInlineAttributes(string $text, int $pos, string $textBuffer, Node $parent): ?array
    {
        $length = strlen($text);

        $end = $this->inlineAttributeEnd($text, $pos);
        if ($end === null) {
            return null;
        }
        $attrEnd = $end - 1;
        $attrStr = trim(substr($text, $pos + 1, $attrEnd - $pos - 1));

        // Remove comments from attributes: % ... % or % to end
        $attrStr = $this->removeAttributeComments($attrStr);

        $wordBoundary = $pos === $this->attributeWordBoundaryEnd
            ? $this->attributeWordBeforeEmpty : $this->attributeWordBoundary;

        // Empty specifiers end the word but allow adjacent attributes to attach.
        if (trim($attrStr) === '') {
            $this->flushText($parent, $textBuffer);
            $textBuffer = '';
            $this->attributeWordBeforeEmpty = $wordBoundary;
            $this->attributeWordBoundary = count($parent->getChildren());
            $this->attributeWordBoundaryEnd = $attrEnd + 1;

            return [
                'textBuffer' => $textBuffer,
                'pos' => $attrEnd + 1,
            ];
        }

        $wordStart = $this->attributeWordStart($textBuffer);
        $wordNodes = [];
        if ($wordStart < strlen($textBuffer)) {
            $wordNodes[] = new Text(substr($textBuffer, $wordStart));
        }
        $textBuffer = substr($textBuffer, 0, $wordStart);

        // Failed delimiters and escapes can flush parts of one ordinary word.
        $removeCount = 0;
        if ($wordStart === 0) {
            $children = $parent->getChildren();
            $lastIndex = count($children) - 1;
            for ($index = $lastIndex; $index >= $wordBoundary; $index--) {
                $child = $children[$index];
                if (!($child instanceof Text || $child instanceof EscapedText)) {
                    break;
                }
                $content = $child->getContent();
                if (
                    $child instanceof Text && isset($this->apostropheNodes[$child])
                    && $index > $wordBoundary && $wordNodes !== []
                    && $children[$index - 1] instanceof Text
                    && preg_match('/[\p{L}\p{N}]$/u', $children[$index - 1]->getContent()) === 1
                    && preg_match('/^[\p{L}\p{N}]/u', $wordNodes[count($wordNodes) - 1]->getContent()) === 1
                ) {
                    $removeCount++;
                    $wordNodes[] = $child;

                    continue;
                }
                $start = $child instanceof EscapedText ? 0 : $this->attributeWordStart($content);
                if ($start === strlen($content)) {
                    break;
                }
                if ($start > 0) {
                    $wordNodes[] = new Text(substr($content, $start));
                    $child->setContent(substr($content, 0, $start));

                    break;
                }
                $removeCount++;
                $wordNodes[] = $child;
            }
            unset($children);
            for ($offset = 0; $offset < $removeCount; $offset++) {
                $parent->removeChildAt($lastIndex - $offset);
            }
        }

        // If no preceding word, attributes don't attach to anything
        // But they still consume the braces (according to the spec)
        if ($wordNodes === []) {
            if ($parent instanceof Paragraph && $parent->getChildren() === [] && $textBuffer === '') {
                $location = $this->warningLocation($pos, substr($text, $pos, $attrEnd - $pos + 1));
                $this->blockParser->addUnattachedAttributeWarning($location['line'], $location['column'], true);
            }
            // Flush text and skip attributes - they produce nothing
            $this->flushText($parent, $textBuffer);

            return [
                'textBuffer' => '',
                'pos' => $attrEnd + 1,
            ];
        }

        // Flush any text before the word
        $this->flushText($parent, $textBuffer);

        // Create a span with the word and apply attributes
        $span = new Span();
        foreach (array_reverse($wordNodes) as $wordNode) {
            $span->appendChild($wordNode);
        }
        $this->applyAttributesToNode($span, $attrStr);
        $endPos = $this->applyConsecutiveAttributes($span, $text, $attrEnd + 1);
        $parent->appendChild($span);

        return [
            'textBuffer' => '',
            'pos' => $endPos,
        ];
    }

    protected function attributeWordStart(string $text): int
    {
        $start = strlen($text);
        $quotes = $this->getConfiguredQuoteStrings();
        while ($start > 0) {
            if ($start >= 3 && substr_compare($text, StringUtil::NBSP_PLACEHOLDER, $start - 3, 3) === 0) {
                break;
            }
            if (str_contains(" \t\n\r\v\f", $text[$start - 1])) {
                break;
            }
            foreach ($quotes as $quote) {
                $length = strlen($quote);
                if ($length > 0 && $start >= $length && substr_compare($text, $quote, $start - $length, $length) === 0) {
                    break 2;
                }
            }
            $start--;
        }

        return $start;
    }

    /**
     * Get all unique configured quote strings for word boundary detection
     *
     * @return array<string>
     */
    protected function getConfiguredQuoteStrings(): array
    {
        return array_unique([
            $this->openDoubleQuote,
            $this->closeDoubleQuote,
            $this->openSingleQuote,
            $this->closeSingleQuote,
            $this->apostrophe,
        ]);
    }

    private function findAutolinkCloser(string $text, int $pos): ?int
    {
        if (!$this->hasTerminatorAfter($text, '>', $pos + 1)) {
            return null;
        }
        $end = $pos + 1 + strcspn($text, " \t\n\r\v\f<>", $pos + 1);
        if (($text[$end] ?? '') === '>') {
            return $end;
        }
        // The existing URL regex accepts a final newline before its end anchor.
        if (($text[$end] ?? '') === "\n" && ($text[$end + 1] ?? '') === '>') {
            return $end + 1;
        }

        // FILTER_VALIDATE_EMAIL rejects addresses longer than 320 bytes.
        // Keep quoted local parts, including dot-separated quoted segments.
        $emailWindow = substr($text, $pos + 1, 321);
        $emailEnd = strpos($emailWindow, '>');

        return $emailEnd === false ? null : $pos + 1 + $emailEnd;
    }

    /**
     * Find `marker}` outside verbatim spans, which take no markup.
     */
    private function findBracedCloser(string $text, string $marker, int $pos): ?int
    {
        $this->quotePairEnd($text, $pos);
        if ($this->bracedCloserText !== $text) {
            $this->bracedCloserText = $text;
            $this->bracedClosers = [];
        }
        if (!isset($this->bracedClosers[$marker])) {
            $closer = $marker . '}';
            $closers = [];
            $at = 0;
            $found = strpos($text, $closer);
            $tick = $this->findUnescapedBacktick($text, 0);
            while ($found !== false) {
                if ($tick !== null && $tick < $found) {
                    $at = (int)$this->findVerbatimEnd($text, $tick);
                    $tick = $this->findUnescapedBacktick($text, $at);
                } else {
                    if (!$this->isEscapedAt($text, $found)) {
                        $closers[] = $found;
                    }
                    $at = $found + 1;
                }
                if ($found < $at) {
                    $found = strpos($text, $closer, $at);
                }
            }
            $this->bracedClosers[$marker] = $closers;
        }
        $closers = $this->bracedClosers[$marker];
        $low = 0;
        $high = count($closers);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($closers[$middle] < $pos) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $closers[$low] ?? null;
    }

    private function findUnescapedBacktick(string $text, int $pos): ?int
    {
        while (($tick = strpos($text, '`', $pos)) !== false) {
            if (!$this->isEscapedAt($text, $tick)) {
                return $tick;
            }
            $pos = $tick + 1;
        }

        return null;
    }

    private function isEscapedAt(string $text, int $pos): bool
    {
        $slashes = 0;
        while ($pos - $slashes > 0 && $text[$pos - $slashes - 1] === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    private function hasTerminatorAfter(string $text, string $marker, int $pos): bool
    {
        if ($this->terminatorText !== $text) {
            $this->terminatorText = $text;
            $this->lastTerminators = [];
        }
        if (!array_key_exists($marker, $this->lastTerminators)) {
            $this->lastTerminators[$marker] = strrpos($text, $marker);
        }
        $last = $this->lastTerminators[$marker];

        return $last !== false && $last >= $pos;
    }

    /**
     * End (exclusive) of the inline attributes opened by the `{` at $pos, or null if
     * the braces are no attributes and stay text.
     */
    private function inlineAttributeEnd(string $text, int $pos): ?int
    {
        // Rule out braced markup such as `{"` before scanning for the closing brace.
        $first = $text[$pos + 1] ?? '';
        if ($first === '' || (!ctype_alpha($first) && !str_contains(".#%} \t\r\n", $first))) {
            return null;
        }
        // Find the closing brace, handling quoted strings
        $attrEnd = $this->findAttributeEnd($text, $pos);
        if ($attrEnd === null || ($this->attributeScanText === $text && isset($this->invalidAttributeStarts[$pos]))) {
            return null;
        }

        $rawAttrStr = substr($text, $pos + 1, $attrEnd - $pos - 1);
        $attrStr = trim($rawAttrStr);
        if (
            $rawAttrStr !== ltrim($rawAttrStr) && $attrStr !== ''
            && !preg_match('/^[.#%]|^[a-zA-Z][a-zA-Z0-9_:-]*=/', $attrStr)
        ) {
            return null;
        }

        // Check if this looks like valid attributes (starts with ., #, % comment, or key=)
        // Exclude _ * = + - ~ ^ which are braced inline markers
        if ($attrStr !== '' && !preg_match('/^[.#a-zA-Z%]/', $attrStr)) {
            return null;
        }

        // An invalid character anywhere in the spec invalidates it entirely;
        // the braces then stay literal text
        return AttributeParser::isValid($attrStr) ? $attrEnd + 1 : null;
    }

    /**
     * Find the end of an attribute block, handling quoted strings
     */
    protected function findAttributeEnd(string $text, int $pos): ?int
    {
        if ($this->attributeScanText !== $text) {
            $this->attributeScanText = $text;
            $this->attributeEnds = [];
            $this->invalidAttributeStarts = [];
        }
        if (!$this->hasTerminatorAfter($text, '}', $pos + 1)) {
            return null;
        }
        if (array_key_exists($pos, $this->attributeEnds)) {
            return $this->attributeEnds[$pos];
        }

        return $this->scanAttributeEnd($text, $pos);
    }

    /**
     * Record nested matches and failed starts outside quoted or escaped text.
     */
    protected function scanAttributeEnd(string $text, int $pos): ?int
    {
        $length = strlen($text);
        $i = $pos + 1;
        $inQuote = null;
        $openers = [$pos];
        $inComment = false;

        while ($i < $length) {
            $char = $text[$i];
            if ($inQuote === null && $char === '%') {
                $inComment = !$inComment;
                $i++;

                continue;
            }
            if ($inComment && $char !== '}') {
                $i++;

                continue;
            }

            // Handle escape sequences
            if ($char === '\\' && $i + 1 < $length) {
                $i += 2;

                continue;
            }

            // Handle quotes
            if ($inQuote !== null) {
                if ($char === $inQuote) {
                    $inQuote = null;
                }
                $i++;

                continue;
            }

            if ($char === '"' || $char === "'") {
                $inQuote = $char;
                $i++;

                continue;
            }

            if ($char === '{') {
                $opener = $openers[count($openers) - 1];
                // A nested brace outside quotes and comments invalidates the attribute.
                $this->invalidAttributeStarts[$opener] = true;
                $openers[] = $i;
            } elseif ($char === '}') {
                $opener = array_pop($openers);
                $this->attributeEnds[$opener] = $i;
                if ($openers === []) {
                    return $i;
                }
            }

            $i++;
        }

        foreach ($openers as $opener) {
            $this->attributeEnds[$opener] = null;
        }

        return null;
    }

    /**
     * End of the verbatim span opened at $pos: the next backtick run of the
     * same width, or the end of the text when the span is unclosed.
     */
    protected function findVerbatimEnd(string $text, int $pos): ?int
    {
        $width = strspn($text, '`', $pos);
        if ($width === 0) {
            return null;
        }

        return $this->findCodeSpanCloser($text, $pos + $width, $width) ?? strlen($text);
    }

    /**
     * End of the first backtick run at or after $offset that is exactly $width wide.
     */
    protected function findCodeSpanCloser(string $text, int $offset, int $width): ?int
    {
        if ($this->backtickScanText !== $text || $this->backtickRuns === null) {
            $this->backtickScanText = $text;
            $this->backtickRuns = new BacktickRunIndex($text);
        }

        return $this->backtickRuns->findExactCloser($offset, $width);
    }

    /**
     * Find the end of a link destination starting at $pos (which points to '(').
     *
     * This is a simpler version that only handles the destination part,
     * not the full link syntax. Used to skip over URL content when scanning
     * for emphasis closers.
     *
     * @return int|null Position after the closing ), or null if not found
     */
    protected function findLinkDestinationEnd(string $text, int $pos): ?int
    {
        return $this->cachedLinkDestinationEnd($text, $pos);
    }

    private function cachedLinkDestinationEnd(string $text, int $pos): ?int
    {
        $length = strlen($text);
        if ($pos >= $length || $text[$pos] !== '(') {
            return null;
        }
        if ($this->destinationScanText !== $text) {
            $this->destinationScanText = $text;
            $this->destinationEnds = [];
        }
        if (!$this->hasTerminatorAfter($text, ')', $pos + 1)) {
            return null;
        }
        if (array_key_exists($pos, $this->destinationEnds)) {
            return $this->destinationEnds[$pos];
        }
        $openers = [$pos];
        for ($i = $pos + 1; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '(') {
                $openers[] = $i;
            } elseif ($char === ')') {
                $opener = array_pop($openers);
                $this->destinationEnds[$opener] = $i + 1;
                if ($openers === []) {
                    return $i + 1;
                }
            } elseif ($char === '\\' && $i + 1 < $length) {
                $i++;
            }
        }
        foreach ($openers as $opener) {
            $this->destinationEnds[$opener] = null;
        }

        return null;
    }

    /**
     * Find the end of an autolink starting at $pos
     *
     * @return int|null Position after the closing >, or null if not a valid autolink
     */
    protected function findAutolinkEnd(string $text, int $pos): ?int
    {
        $length = strlen($text);

        if ($pos >= $length || $text[$pos] !== '<') {
            return null;
        }

        $end = $this->findAutolinkCloser($text, $pos);
        if ($end === null) {
            return null;
        }

        $content = substr($text, $pos + 1, $end - $pos - 1);

        // Check if it's a valid URL autolink
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:[^\s<>]*$/', $content)) {
            return $end + 1;
        }

        // Check if it's a valid email autolink
        if (filter_var($content, FILTER_VALIDATE_EMAIL)) {
            return $end + 1;
        }

        return null;
    }

    /**
     * Remove comments from attribute string: % ... % or % to end
     */
    protected function removeAttributeComments(string $attrStr): string
    {
        return AttributeParser::removeComments($attrStr);
    }

    /**
     * Apply attributes from a string to a node
     */
    protected function applyAttributesToNode(Node $node, string $attrStr): void
    {
        AttributeParser::applyToNode($node, $attrStr);
    }

    /**
     * Apply all consecutive attribute blocks to a node
     *
     * Per djot spec, multiple consecutive attribute blocks like {.foo}{.bar}
     * should merge. Classes combine, later values override earlier ones.
     *
     * @return int The final position after all attribute blocks
     */

    /**
     * Whether a `{...}` payload is a valid attribute block.
     *
     * Valid means it yields at least one attribute under the attribute grammar,
     * or it is empty/whitespace/comment-only - a valid empty block kept as a
     * bare <span> so a default-attribute extension can target it. A block
     * carrying unrecognized content (`{???}`, `{=y=}`) is not an attribute
     * block, so the surrounding bracketed run stays literal text.
     */
    protected function isValidAttrPayload(string $attrStr): bool
    {
        // An invalid character anywhere in the spec invalidates it entirely
        // (e.g. {#a<b}); the block then stays literal text.
        if (!AttributeParser::isValid($attrStr)) {
            return false;
        }

        if (AttributeParser::parse($attrStr) !== []) {
            return true;
        }

        return trim($this->removeAttributeComments($attrStr)) === '';
    }

    protected function applyConsecutiveAttributes(Node $node, string $text, int $startPos): int
    {
        $length = strlen($text);
        $pos = $startPos;

        while ($pos < $length && $text[$pos] === '{') {
            $attrEnd = $this->findAttributeEnd($text, $pos);
            if ($attrEnd === null || ($this::class === self::class && $this->attributeScanText === $text && isset($this->invalidAttributeStarts[$pos]))) {
                break;
            }

            $attrStr = substr($text, $pos + 1, $attrEnd - $pos - 1);
            // Stop at the first block that is not a valid attribute block; it
            // (and anything after it) stays literal instead of being silently
            // consumed, e.g. the {???} in [x]{.a}{???}.
            if (!$this->isValidAttrPayload($attrStr)) {
                break;
            }

            $this->applyAttributesToNode($node, $attrStr);
            $pos = $attrEnd + 1;
        }

        return $pos;
    }

    /**
     * Parse footnote reference [^label]
     *
     * @return array{node: \Djot\Node\Inline\FootnoteRef, pos: int}|null
     */
    protected function parseFootnoteRef(string $text, int $pos): ?array
    {
        // A footnote REFERENCE may cross a line ending, like a reference link.
        // The label is normalized before lookup, so a reference a text editor
        // has wrapped still binds to the one-line definition. The definition
        // marker itself stays single-line; that half is the block parser's.
        if (!preg_match('/\G\[\^([^\]]*)\]/', $text, $matches, 0, $pos)) {
            return null;
        }

        $label = StringUtil::normalizeLabel($matches[1]);

        // Warn if footnote is not defined
        if (!$this->blockParser->hasFootnote($label)) {
            $location = $this->warningLocation($pos, $matches[0]);
            $this->blockParser->addUndefinedFootnoteWarning($label, $location['line'], $location['column'], true);
        }

        return [
            'node' => new FootnoteRef($label),
            'pos' => $pos + strlen($matches[0]),
        ];
    }

    /**
     * Parse math: $`...` for inline, $$`...` for display
     *
     * @return array{node: \Djot\Node\Inline\Math, pos: int}|null
     */
    protected function parseMath(string $text, int $pos): ?array
    {
        $length = strlen($text);

        // Check for display math $$
        $display = ($text[$pos] ?? '') === '$' && ($text[$pos + 1] ?? '') === '$';
        $startPos = $pos + ($display ? 2 : 1);

        // Must be followed by backtick
        if ($startPos >= $length || $text[$startPos] !== '`') {
            return null;
        }

        // Count opening backticks
        $backtickCount = 0;
        while ($startPos + $backtickCount < $length && $text[$startPos + $backtickCount] === '`') {
            $backtickCount++;
        }

        $contentStart = $startPos + $backtickCount;

        // Like verbatim, unclosed math runs to the end of the inline content.
        $closeEnd = $this->findCodeSpanCloser($text, $contentStart, $backtickCount);
        if ($closeEnd === null) {
            $closePos = $length;
            $backtickCount = 0;
        } else {
            $closePos = $closeEnd - $backtickCount;
        }

        $content = substr($text, $contentStart, $closePos - $contentStart);
        if ($closeEnd === null) {
            $content = rtrim($content, ' ');
        }

        $math = new Math($content, $display);
        $endPos = $this->applyConsecutiveAttributes($math, $text, $closePos + $backtickCount);

        return [
            'node' => $math,
            'pos' => $endPos,
        ];
    }

    /**
     * Parse symbol :name:
     *
     * @return array{node: \Djot\Node\Inline\Symbol, pos: int}|null
     */
    protected function parseSymbol(string $text, int $pos): ?array
    {
        if (!preg_match('/\G:([a-zA-Z0-9_+\-]+):/', $text, $matches, 0, $pos)) {
            return null;
        }

        $symbol = new Symbol($matches[1]);
        $endPos = $pos + strlen($matches[0]);
        $length = strlen($text);

        // Check for trailing attributes: :symbol:{.class}{.more}
        if ($endPos < $length && $text[$endPos] === '{') {
            $endPos = $this->applyConsecutiveAttributes($symbol, $text, $endPos);
        }

        return [
            'node' => $symbol,
            'pos' => $endPos,
        ];
    }

    /**
     * Normalize a reference label for lookup.
     *
     * - Strip inline formatting markers (_, *, etc.)
     * - Collapse whitespace (including newlines) to single spaces
     * - Trim leading/trailing whitespace
     */
    protected function normalizeReferenceLabel(string $label): string
    {
        // Strip inline formatting markers: _ * ~ ^ + = { } ` [ ]
        // But keep the content between them
        $label = preg_replace('/[_*~^+={}`\[\]]/', '', $label) ?? $label;

        // Normalize whitespace: collapse multiple spaces/newlines to single space
        $label = preg_replace('/\s+/', ' ', $label) ?? $label;

        // Trim
        return trim($label);
    }
}
