<?php

declare(strict_types=1);

namespace Djot\Renderer;

use Djot\Event\RenderEvent;
use Djot\Node\Block\BlockNode;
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
use Djot\Node\Inline\Mention;
use Djot\Node\Inline\RawInline;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Strong;
use Djot\Node\Inline\Subscript;
use Djot\Node\Inline\Superscript;
use Djot\Node\Inline\Symbol;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Renderer\Utility\AbbreviationBudgetTrait;
use Djot\Renderer\Utility\EventDispatcherTrait;
use Djot\SafeMode;
use Djot\Util\StringUtil;
use Djot\Util\UrlSafety;
use WeakMap;

/**
 * Renders AST to Markdown (CommonMark compatible where possible)
 *
 * This renderer converts Djot AST to Markdown syntax. The output is designed
 * for consumption by Markdown parsers, not Djot parsers. For round-trip
 * stability, the Markdown output should be re-parsed by a Markdown parser.
 *
 * Syntax mapping (Djot → Markdown):
 * - Emphasis: `_text_` → `*text*`
 * - Strong: `*text*` → `**text**`
 *
 * Note: Some Djot features don't have direct Markdown equivalents
 * and will be rendered as HTML or approximated.
 */
class MarkdownRenderer implements RendererInterface
{
    use AbbreviationBudgetTrait;
    use EventDispatcherTrait;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<int, array{?string, ?string}>>|null
     */
    private ?WeakMap $siblingBoundaries = null;

    /**
     * Djot footnote label => label written to Markdown.
     *
     * @var array<string, string>
     */
    private array $footnoteLabels = [];

    /**
     * Whether the next inline output starts a Markdown line, where a block marker would open a block.
     */
    private bool $atLineStart = false;

    /**
     * Marks text that starts a line. A control character, so render() strips any left outside a paragraph.
     *
     * @var string
     */
    private const LINE_START = "\x00";

    /**
     * A hard break, told apart from the same spaces in text or raw HTML by a marker that render() strips.
     *
     * @var string
     */
    private const HARD_BREAK = " \v \n";

    /**
     * Marker before a `<` of text and after a footnote reference: finish() looks at what was written next and
     * escapes the `<` that would open a tag and the `(` that would turn the reference into a link.
     *
     * @var string
     */
    private const NEXT_MATTERS = "\x02";

    /**
     * Marker before code. Written twice if the code holds a tag or link, which must stay code for every reader.
     *
     * @var string
     */
    private const CODE_START = "\x03";

    /**
     * Markers around a link, an image and raw HTML, whose URLs are no bare URLs.
     *
     * @var string
     */
    private const LINK_START = "\x05";

    /**
     * @var string
     */
    private const LINK_END = "\x04";

    /**
     * Marker before a line break in code.
     *
     * @var string
     */
    private const CODE_LINE_END = "\x07";

    /**
     * Marker for code without content. Its two backticks could open other code, so they are left out next to a tag or link.
     *
     * @var string
     */
    private const EMPTY_CODE = "\x08";

    /**
     * Marker at the start of a text line like `:- | -:`, which makes a GFM table of the line before it. The table
     * splits at each `|`, also inside code, so finish() escapes the line if code holds a tag or link.
     *
     * @var string
     */
    private const DELIMITER_ROW = "\x06";

    /**
     * Marker of the list block rendered right before the current node, null if another block came between.
     */
    private ?string $precedingListMarker = null;

    /**
     * Marker the last rendered list block used, null for an HTML list.
     */
    private ?string $renderedListMarker = null;

    /**
     * Whether the inline output so far ends with a code span, whose closing fence a following one would extend.
     */
    private bool $endsWithCode = false;

    private bool $codeFollowsCode = false;

    /**
     * Bytes of titles taken from the title attribute; a reference definition repeats its title at every use.
     */
    private int $attributeTitleBytes = 0;

    private int $attributeTitleBudget = 0;

    protected int $listDepth = 0;

    protected bool $inBlockQuote = false;

    /**
     * Inside a GFM table cell, whose writer escapes every `|` itself.
     */
    protected bool $inGfmTableCell = false;

    /**
     * The line written so far holds a backtick, escaped or not, which MarkdownToDjot
     * could pair with one that an image alt writes. The alt spans themselves pair.
     */
    protected bool $backtickOnLine = false;

    protected SoftBreakMode $softBreakMode = SoftBreakMode::Newline;

    protected bool $inLinkText = false;

    protected bool $inHeading = false;

    /**
     * Set in footnotes, whose first line may stand on its own.
     */
    private bool $joinCodeLines = false;

    /**
     * Set in blocks that some readers take as one paragraph with the next block, which may hold a tag or link as code.
     */
    private bool $isMerged = false;

    protected ?SafeMode $safeMode = null;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Text|\Djot\Node\Inline\Symbol, list<int>>|null
     */
    private ?WeakMap $urlBreaks = null;

    /**
     * Safe mode decides about raw HTML and URL schemes. Text needs no safe mode, it is always escaped.
     */
    public function setSafeMode(?SafeMode $safeMode): self
    {
        $this->safeMode = $safeMode;

        return $this;
    }

    public function getSafeMode(): ?SafeMode
    {
        return $this->safeMode;
    }

    /**
     * Set how soft breaks are rendered
     *
     * @param \Djot\Renderer\SoftBreakMode $mode Newline (default) or Space
     */
    public function setSoftBreakMode(SoftBreakMode $mode): self
    {
        $this->softBreakMode = $mode;

        return $this;
    }

    /**
     * Get the current soft break mode
     */
    public function getSoftBreakMode(): SoftBreakMode
    {
        return $this->softBreakMode;
    }

    public function render(Document $document): string
    {
        $this->resetAbbreviationBudget($document->getSourceLength());
        // A render listener may render another document with this renderer, so the
        // per-render state starts fresh and the outer render gets its own back.
        $outer = [
            $this->siblingBoundaries, $this->footnoteLabels, $this->atLineStart,
            $this->precedingListMarker, $this->renderedListMarker, $this->endsWithCode,
            $this->codeFollowsCode, $this->listDepth, $this->inBlockQuote,
            $this->attributeTitleBytes, $this->attributeTitleBudget, $this->inGfmTableCell,
            $this->backtickOnLine, $this->inLinkText, $this->urlBreaks, $this->inHeading, $this->joinCodeLines,
            $this->isMerged,
        ];
        $this->siblingBoundaries = new WeakMap();
        $this->footnoteLabels = $this->mapFootnoteLabels($document);
        $this->atLineStart = false;
        $this->precedingListMarker = null;
        $this->renderedListMarker = null;
        $this->endsWithCode = false;
        $this->codeFollowsCode = false;
        $this->listDepth = 0;
        $this->inBlockQuote = false;
        $this->inGfmTableCell = false;
        $this->backtickOnLine = false;
        $this->inLinkText = false;
        $this->urlBreaks = null;
        $this->inHeading = false;
        $this->joinCodeLines = false;
        $this->isMerged = false;
        $this->attributeTitleBytes = 0;
        // The same bound as abbreviation expansion.
        $this->attributeTitleBudget = max(self::ABBREVIATION_BUDGET_BASE, self::ABBREVIATION_BUDGET_FACTOR * $document->getSourceLength());

        try {
            $markdown = $this->finish($this->renderChildren($document));
        } finally {
            [
                $this->siblingBoundaries, $this->footnoteLabels, $this->atLineStart,
                $this->precedingListMarker, $this->renderedListMarker, $this->endsWithCode,
                $this->codeFollowsCode, $this->listDepth, $this->inBlockQuote,
                $this->attributeTitleBytes, $this->attributeTitleBudget, $this->inGfmTableCell,
                $this->backtickOnLine, $this->inLinkText, $this->urlBreaks, $this->inHeading, $this->joinCodeLines,
                $this->isMerged,
            ] = $outer;
        }

        $markdown = trim($markdown) . "\n";

        // The internal non-breaking-space placeholder becomes a literal
        // non-breaking space (U+00A0). Markdown is a re-parseable round-trip
        // format, so unlike the display renderers it keeps the real nbsp: that
        // survives a re-render as `&nbsp;` and is never mistaken for a Markdown
        // indented-code-block prefix the way ordinary leading spaces would be.
        // Done as the final step, after trimming, so placeholder-derived leading
        // indentation (e.g. in a line block) survives.
        return str_replace(StringUtil::NBSP_PLACEHOLDER, "\u{00A0}", $markdown);
    }

    protected function renderNode(Node $node): string
    {
        // Dispatch render events
        $eventName = 'render.' . $node->getType();
        $event = new RenderEvent($node);
        $this->dispatchEvent($eventName, $event);
        $this->dispatchEvent('render.*', $event);

        $atLineStart = $this->atLineStart;
        $precededByCode = $this->endsWithCode;
        if (!$node instanceof Span) {
            $this->atLineStart = false;
            $this->endsWithCode = false;
        }

        if ($event->isDefaultPrevented()) {
            $result = StringUtil::stripControlCharacters($event->getHtml() ?? '');
            $this->endsWithCode = $result === '' && $precededByCode;

            return $result;
        }

        if ($this->safeMode?->getRawHtmlMode() === SafeMode::RAW_HTML_ESCAPE) {
            // As code, so no part of the HTML is read as Markdown either.
            if ($node instanceof RawInline && $node->getFormat() === 'html' && $node->getContent() !== '') {
                $node = new Code($node->getContent());
            } elseif ($node instanceof RawBlock && $node->getFormat() === 'html' && trim($node->getContent()) !== '') {
                $node = new CodeBlock($node->getContent(), 'html');
            }
        }

        $this->codeFollowsCode = $node instanceof Code && $precededByCode;
        $result = match (true) {
            $node instanceof Document => $this->renderChildren($node),
            $node instanceof Paragraph => $this->renderParagraph($node),
            $node instanceof Heading => $this->renderHeading($node),
            $node instanceof CodeBlock => $this->renderCodeBlock($node),
            $node instanceof Comment => '', // Skip comments
            $node instanceof RawBlock => $this->renderRawBlock($node),
            $node instanceof BlockQuote => $this->renderBlockQuote($node),
            $node instanceof ListBlock => $this->renderList($node),
            $node instanceof ListItem => $this->renderListItem($node),
            $node instanceof DefinitionList => $this->renderDefinitionList($node),
            $node instanceof DefinitionTerm => $this->renderDefinitionTerm($node),
            $node instanceof DefinitionDescription => $this->renderDefinitionDescription($node),
            $node instanceof ThematicBreak => str_repeat($node->char, 3) . "\n\n",
            $node instanceof Div => $this->renderDiv($node),
            $node instanceof Table => $this->renderTable($node),
            $node instanceof LineBlock => $this->renderLineBlock($node),
            $node instanceof Footnote => $this->renderFootnote($node),
            // renderParagraph() checks the line from the marker on, as a block marker can span several nodes.
            $node instanceof Text => $atLineStart
                ? self::LINE_START . $this->markDelimiterRow($this->escapeTextNode($node))
                : $this->escapeTextNode($node),
            // Keep the backslash so the literal stays literal when re-parsed as
            // Markdown: a bare `.` from `\.` would turn `1\. x` back into an
            // ordered list. EscapedText only ever holds escaped ASCII
            // punctuation, all of which CommonMark allows a `\` before.
            $node instanceof EscapedText => ($node->getContent() === '<' ? self::NEXT_MATTERS : '') . '\\' . StringUtil::stripControlCharacters($node->getContent()),
            $node instanceof Figure => $this->renderFigure($node),
            $node instanceof Caption => $this->renderCaption($node),
            $node instanceof Abbreviation => $this->renderAbbreviation($node),
            $node instanceof Emphasis => $this->renderEmphasis($node),
            $node instanceof Strong => $this->renderStrong($node),
            $node instanceof Code => $this->renderCode($node),
            $node instanceof Link => $this->renderLink($node),
            $node instanceof Image => $this->renderImage($node),
            $node instanceof HardBreak => $this->lineBreak(self::HARD_BREAK),
            $node instanceof SoftBreak => $this->lineBreak(match ($this->softBreakMode) {
                SoftBreakMode::Newline => "\n",
                SoftBreakMode::Space => ' ',
                SoftBreakMode::Break => self::HARD_BREAK,
            }),
            $node instanceof Superscript => $this->renderSuperscript($node),
            $node instanceof Subscript => $this->renderSubscript($node),
            $node instanceof Highlight => $this->renderHighlight($node),
            $node instanceof Insert => $this->renderInsert($node),
            $node instanceof Delete => $this->renderDelete($node),
            $node instanceof Span => $this->renderSpan($node),
            $node instanceof Math => $this->renderMath($node),
            // `x:https://e.x` holds the symbol `:https:`, which can only break before its last colon.
            $node instanceof Symbol => ($atLineStart && trim($node->getName(), '-') === '' ? self::DELIMITER_ROW : '') . ':' . StringUtil::stripControlCharacters($node->getName()) . (isset($this->urlBreaks[$node]) ? '\\:' : ':'),
            // A reference without a note is escaped, so no note label can capture it.
            $node instanceof FootnoteRef => '[^' . $this->footnoteRefLabel($this->footnoteLabel($node->getLabel())) . ']' . self::NEXT_MATTERS,
            $node instanceof RawInline => $this->renderRawInline($node),
            default => $this->renderChildren($node),
        };
        if ($node instanceof Code) {
            $this->endsWithCode = true;
        } elseif (!$node instanceof Span) {
            $this->endsWithCode = $result === '' && $precededByCode;
        }

        return $result;
    }

    /**
     * Blocks are joined with at most one blank line between them. Only the
     * newlines at a block's edges are touched: blank lines inside a block (code
     * or raw HTML content) are literal. Trailing newlines are held back in
     * $pending so each piece is appended once.
     */
    protected function renderChildren(Node $node): string
    {
        $output = '';
        $pending = 0;
        // An untitled div adds no Markdown of its own, so lists on either side of its edges still meet.
        $listMarker = $node instanceof Div ? $this->precedingListMarker : null;
        $outerBacktick = $this->backtickOnLine;
        // Tracked per piece: rescanning the output for each child is quadratic.
        $lineBacktick = $outerBacktick;
        foreach ($node->getChildren() as $child) {
            $this->precedingListMarker = $listMarker;
            // A nested list would take the next paragraph as its own text; these blocks end it by themselves.
            $needsBlank = $listMarker !== null && !$child instanceof ListBlock && !$child instanceof BlockQuote
                && !$child instanceof CodeBlock && !$child instanceof Heading && !$child instanceof ThematicBreak;
            $this->backtickOnLine = !$child instanceof BlockNode && $pending === 0 && $lineBacktick;
            try {
                $piece = $this->renderNode($child);
            } finally {
                $this->backtickOnLine = $outerBacktick;
            }
            if ($child instanceof ListBlock || $child instanceof Div) {
                $listMarker = $this->renderedListMarker;
            } elseif (trim($piece) !== '') {
                // A block that renders only whitespace adds nothing between two lists.
                $listMarker = null;
            }
            // render() strips control characters (CR included); strip them here so the edge counts match the result.
            if ($child instanceof BlockNode) {
                $piece = $this->finish($piece);
            }
            $leading = $child instanceof BlockNode ? strspn($piece, "\n") : 0;
            $body = rtrim($leading > 0 ? substr($piece, $leading) : $piece, "\n");
            if ($body === '') {
                $pending = $child instanceof BlockNode ? min(2, $pending + strlen($piece)) : $pending + strlen($piece);

                continue;
            }
            if ($child instanceof BlockNode) {
                // A nested container keeps its first block's leading separator for the outer join; render() trims the document.
                $separator = $needsBlank ? 2 : min(2, $pending + $leading);
                $trailing = min(2, strlen($piece) - $leading - strlen($body));
            } else {
                $separator = $pending;
                $trailing = strlen($piece) - strlen($body);
            }
            $output .= str_repeat("\n", $separator) . $body;
            $pending = $trailing;
            $lastBreak = strrpos($body, "\n");
            if ($separator > 0 || $lastBreak !== false) {
                $lineBacktick = $this->hasBacktick($lastBreak === false ? $body : substr($body, $lastBreak + 1));
            } elseif (!$lineBacktick) {
                $lineBacktick = $this->hasBacktick($body);
            }
        }
        if ($node instanceof Div) {
            $this->renderedListMarker = $listMarker;
        }

        return $output . str_repeat("\n", $pending);
    }

    protected function renderParagraph(Paragraph $node): string
    {
        return $this->renderText($node) . "\n\n";
    }

    /**
     * The inline content of $node as the text of a paragraph.
     */
    private function renderText(Paragraph|Caption $node): string
    {
        $this->atLineStart = true;
        $content = $this->renderChildren($node);
        $this->atLineStart = false;
        $content = preg_replace_callback(
            '/' . self::LINE_START . '([^\n]*)/',
            fn (array $match): string => str_ends_with($match[1], " \v ")
                ? substr($this->escapeLineStart(str_replace([self::LINE_START, "\v"], '', $match[1])), 0, -2) . " \v "
                : $this->escapeLineStart(str_replace(self::LINE_START, '', $match[1])),
            $content,
        ) ?? $content;

        return $this->keepOuterBreaks($content);
    }

    /**
     * Markdown ignores a hard break at the edge of a paragraph, and one on a line of its own ends the paragraph.
     */
    private function keepOuterBreaks(string $content): string
    {
        $body = rtrim($content, " \v\n");
        $breaks = substr_count($content, self::HARD_BREAK, strlen($body));

        // Possessive and in runs, since a long line would exceed the PCRE limits.
        $body = preg_replace_callback(
            '/^[\x00-\x05 \t]*+((?:' . StringUtil::NBSP_PLACEHOLDER . '|[\x00-\x05 \t]++)*+)(?<= )' . substr(self::HARD_BREAK, 1) . '/m',
            // The last space belongs to the break.
            static fn (array $match): string => substr($match[1], 0, -1) . '<br>',
            $body,
        ) ?? $body;
        // Content that prints nothing can leave a line blank, and a closing tag after that would open an HTML block.
        $body = preg_replace('/(\A|\n)(?:[\x00-\x05\x0B \t]*+\n)++/', '$1', $body, -1, $count) ?? $body;
        if ($count > 0) {
            $body = $this->escapeDelimiterRows($body);
        }
        // Alone on the first line, the tag would open an HTML block. For some readers a no-break space does not count.
        $body = preg_replace('/\A((?:<br>(?:[\x00-\x08\x0B \t]|' . StringUtil::NBSP_PLACEHOLDER . ')*+)++)\n\s*/', '$1', $body) ?? $body;

        return $body . str_repeat('<br>', $breaks);
    }

    protected function lineBreak(string $break): string
    {
        if ($this->inHeading) {
            return $break === self::HARD_BREAK ? '<br>' : ' ';
        }
        $this->atLineStart = str_ends_with($break, "\n");

        return $break;
    }

    /**
     * Escape a block marker at the start of a Markdown line, where it would open
     * a list, block quote or setext heading that the Djot text does not have.
     */
    protected function escapeLineStart(string $text): string
    {
        // A bullet needs whitespace after it, a setext underline or thematic break owns
        // the whole line, and `>` opens a block quote before anything.
        return preg_replace(
            '/^([ \t]*' . self::DELIMITER_ROW . '?)(?:([-+])(?=[ \t]|$)|([-=])(?=[-= \t]*$)|(>)|(\d{1,9})([.)])(?=[ \t]|$))/',
            '$1$5\\\\$2$3$4$6',
            $text,
        ) ?? $text;
    }

    private function escapeDelimiterRows(string $markdown): string
    {
        return preg_replace('/' . self::DELIMITER_ROW . '(?=[\x00-\x08\x0B \t:|-]*$)/m', '\\\\', $markdown) ?? $markdown;
    }

    private function markDelimiterRow(string $line): string
    {
        return str_contains($line, '|')
            ? preg_replace('/^([ \t]*)(?=[:|-][ \t:|-]*$)/', '$1' . self::DELIMITER_ROW, $line) ?? $line
            : $line;
    }

    protected function renderHeading(Heading $node): string
    {
        $prefix = str_repeat('#', $node->getLevel()) . ' ';

        $outer = $this->inHeading;
        $this->inHeading = true;
        try {
            $content = $this->renderChildren($node);
        } finally {
            $this->inHeading = $outer;
        }

        // An ATX heading is one line; code spans and titles can hold line breaks too.
        return $prefix . str_replace("\n", ' ', $content) . "\n\n";
    }

    private function renderMerged(Node $node): string
    {
        $outer = $this->isMerged;
        $this->isMerged = true;
        try {
            return $this->finish($node instanceof Footnote ? $this->renderWithJoinedCode($node) : $this->renderChildren($node));
        } finally {
            $this->isMerged = $outer;
        }
    }

    private function renderWithJoinedCode(Node $node): string
    {
        $outer = $this->joinCodeLines;
        $this->joinCodeLines = true;
        try {
            return $this->renderChildren($node);
        } finally {
            $this->joinCodeLines = $outer;
        }
    }

    protected function renderCodeBlock(CodeBlock $node): string
    {
        $language = StringUtil::stripControlCharacters($node->getLanguage() ?? '');
        // Removed characters could join backticks into a longer run than the fence.
        $content = StringUtil::stripControlCharacters($node->getContent());

        $backticks = StringUtil::findSafeCodeFence($content, 3);

        // The payload carries its own terminator, so only supply one when it does
        // not - the same tolerance the HTML renderer already has. Appending
        // unconditionally doubled the last newline and grew a blank line before
        // the closing fence on every round trip.
        $terminator = ($content === '' || str_ends_with($content, "\n")) ? '' : "\n";

        return $backticks . $language . "\n" . $content . $terminator . $backticks . "\n\n";
    }

    protected function renderBlockQuote(BlockQuote $node): string
    {
        $this->inBlockQuote = true;
        $content = $this->renderChildren($node);
        $this->inBlockQuote = false;

        // Prefix each line with >
        $lines = explode("\n", trim($content));
        $quoted = array_map(fn ($line) => '> ' . $line, $lines);

        return implode("\n", $quoted) . "\n\n";
    }

    protected function renderList(ListBlock $node): string
    {
        $precedingMarker = $this->precedingListMarker;
        // CommonMark list numbers have at most nine digits.
        if ($node->getListType() === ListBlock::TYPE_ORDERED && strlen((string)$node->getStart()) > 9) {
            $output = $this->renderHtmlOrderedList($node);
            $this->renderedListMarker = null;

            return $output;
        }

        // CommonMark joins two lists with the same marker into one, so the second one switches marker.
        if ($node->getListType() === ListBlock::TYPE_ORDERED) {
            $listMarker = $node->getMarker() === ')' ? ')' : '.';
            if ($listMarker === $precedingMarker) {
                $listMarker = $listMarker === '.' ? ')' : '.';
            }
        } else {
            $listMarker = $node->getMarker() ?? '-';
            if ($listMarker === $precedingMarker) {
                $listMarker = $listMarker === '-' ? '*' : '-';
            }
        }

        $this->listDepth++;
        $output = '';
        $counter = $node->getStart();

        foreach ($node->getChildren() as $child) {
            if ($child instanceof ListItem) {
                if ($node->getListType() === ListBlock::TYPE_ORDERED) {
                    // Only the first number sets the start; a later one past nine digits would end the list.
                    $prefix = min($counter, 999999999) . $listMarker . ' ';
                    $contentIndent = strlen($prefix);
                    $counter++;
                } elseif ($node->getListType() === ListBlock::TYPE_TASK) {
                    $checkbox = $child->getChecked() ? '[x] ' : '[ ] ';
                    $prefix = $listMarker . ' ' . $checkbox;
                    $contentIndent = strlen($listMarker) + 1;
                } else {
                    $prefix = $listMarker . ' ';
                    $contentIndent = strlen($prefix);
                }

                $content = trim($this->renderChildren($child));
                if (!$node->isTight() && $output !== '') {
                    $output .= "\n";
                }
                // Handle multi-line list items
                $lines = explode("\n", $content);
                $firstLine = array_shift($lines);
                $output .= $prefix . $firstLine . "\n";

                if ($lines) {
                    // The parent item indents a nested list, so only this item's
                    // own marker width counts here. A task checkbox is content.
                    $continuation = str_repeat(' ', $contentIndent);
                    foreach ($lines as $i => $line) {
                        // A lone empty line needs no indent. A run of them keeps it, so
                        // render()'s blank-line normalization cannot shorten literal content.
                        $inRun = $line === '' && (($lines[$i - 1] ?? null) === '' || ($lines[$i + 1] ?? null) === '');
                        $output .= ($line === '' && !$inRun ? '' : $continuation . $line) . "\n";
                    }
                }
            }
        }

        $this->listDepth--;
        $this->renderedListMarker = $listMarker;

        return $output . ($this->listDepth === 0 ? "\n" : '');
    }

    protected function renderHtmlOrderedList(ListBlock $node): string
    {
        // Each <li> holds standalone Markdown, so nested lists end with their own blank line.
        $outerDepth = $this->listDepth;
        $this->listDepth = 0;
        $output = '<ol start="' . $node->getStart() . '">' . "\n";
        foreach ($node->getChildren() as $child) {
            $content = trim($this->renderChildren($child));
            $output .= '<li>' . "\n\n" . ($content === '' ? '' : $content . "\n\n") . '</li>' . "\n";
        }
        $this->listDepth = $outerDepth;

        return $output . '</ol>' . "\n\n";
    }

    protected function renderListItem(ListItem $node): string
    {
        return $this->renderChildren($node);
    }

    protected function renderDefinitionList(DefinitionList $node): string
    {
        // Markdown doesn't have native definition lists
        // Use HTML or approximate with bold term
        return $this->renderChildren($node) . "\n";
    }

    protected function renderDefinitionTerm(DefinitionTerm $node): string
    {
        return '**' . $this->renderMerged($node) . "**\n";
    }

    protected function renderDefinitionDescription(DefinitionDescription $node): string
    {
        return ': ' . trim($this->renderMerged($node)) . "\n";
    }

    protected function renderDiv(Div $node): string
    {
        // Divs/admonitions don't exist in Markdown; render the content. A Div's
        // quoted title (e.g. an admonition title carried as the `title`
        // attribute) would otherwise be lost - preserve it as a leading bold
        // line.
        $title = $node->getAttribute('title');
        if (is_string($title) && $title !== '') {
            $this->precedingListMarker = null;
        }
        $body = $this->renderChildren($node);
        if (is_string($title) && $title !== '') {
            return '**' . $this->escapeText($title) . "**\n\n" . ltrim($body, "\n");
        }

        return $body;
    }

    protected function renderTable(Table $node): string
    {
        // Only a table with a header row is a GFM table, where `\|` keeps a pipe inside the cell.
        $gfmTable = false;
        foreach ($node->getChildren() as $child) {
            $gfmTable = $gfmTable || ($child instanceof TableRow && $child->isHeader());
        }
        $rows = [];
        $headerRow = null;
        $width = 0;
        // Alignment per column of each row.
        $rowAlignments = [];
        // Cells that reach into the next rows, by column: first column, end column, rows left.
        $spans = [];

        foreach ($node->getChildren() as $child) {
            if ($child instanceof TableRow) {
                $cells = [];
                $alignmentsOfRow = [];
                $column = 0;
                $nextSpans = [];
                $spanIndex = 0;
                // The row is one line: a backtick in an earlier cell counts.
                $rowBacktick = false;

                foreach ($child->getChildren() as $cell) {
                    if ($cell instanceof TableCell) {
                        $this->endsWithCode = false;
                        $outerCell = $this->inGfmTableCell;
                        $outerBacktick = $this->backtickOnLine;
                        $this->inGfmTableCell = $gfmTable;
                        $this->backtickOnLine = $rowBacktick;
                        try {
                            $content = trim($this->renderChildren($cell));
                        } finally {
                            $this->inGfmTableCell = $outerCell;
                            $this->backtickOnLine = $outerBacktick;
                        }
                        $this->endsWithCode = false;
                        $rowBacktick = $rowBacktick || $this->hasBacktick($content);
                        // Columns taken from above come first. They are only written when a cell
                        // follows, so a wide span costs nothing in the rows it covers.
                        while (isset($spans[$spanIndex]) && $spans[$spanIndex][0] <= $column) {
                            [$start, $end, $rowsLeft] = $spans[$spanIndex++];
                            $column = max($column, $end);
                            if ($rowsLeft > 1) {
                                $nextSpans[] = [$start, $end, $rowsLeft - 1];
                            }
                        }
                        for ($count = count($cells); $count < $column; $count++) {
                            $cells[] = '';
                        }
                        // GFM splits the row before inline parsing and turns every `\|` back into `|`.
                        $cells[] = $gfmTable ? str_replace('|', '\\|', $content) : $content;
                        $alignmentsOfRow[$column] = $cell->getAlignment();
                        if ($cell->getRowspan() > 1) {
                            $nextSpans[] = [$column, $column + $cell->getColspan(), $cell->getRowspan() - 1];
                        }
                        // GFM has no spans: a spanned column becomes an empty cell, so later cells keep their column.
                        for ($span = 1; $span < $cell->getColspan(); $span++) {
                            $cells[] = '';
                        }
                        $column = count($cells);
                    }
                }
                for ($spanCount = count($spans); $spanIndex < $spanCount; $spanIndex++) {
                    [$start, $end, $rowsLeft] = $spans[$spanIndex];
                    if ($rowsLeft > 1) {
                        $nextSpans[] = [$start, $end, $rowsLeft - 1];
                    }
                }
                $spans = $nextSpans;

                $width = max($width, count($cells));
                $rowAlignments[] = [$child->isHeader(), $alignmentsOfRow];
                // GFM has one header row; later ones stay as body rows.
                if ($child->isHeader() && $headerRow === null) {
                    $headerRow = $cells;
                } else {
                    $rows[] = '| ' . implode(' | ', $cells) . ' |';
                }
            }
        }

        $output = '';
        if ($headerRow !== null) {
            // GFM needs one separator cell per header cell and drops body cells past the header width.
            $output .= '| ' . implode(' | ', array_pad($headerRow, $width, '')) . ' |' . "\n";

            $alignments = $this->columnAlignments($rowAlignments);
            $separators = [];
            for ($index = 0; $index < $width; $index++) {
                $separators[] = match ($alignments[$index] ?? null) {
                    TableCell::ALIGN_LEFT => ':---',
                    TableCell::ALIGN_CENTER => ':---:',
                    TableCell::ALIGN_RIGHT => '---:',
                    default => '---',
                };
            }
            $output .= '| ' . implode(' | ', $separators) . ' |' . "\n";
        }

        $output .= implode("\n", $rows) . "\n\n";
        $caption = $node->getCaption();

        return $caption === null ? $output : rtrim($output) . "\n\n" . $this->renderCaption($caption);
    }

    /**
     * Column alignments for the separator row: the first body row that has a cell at
     * a column sets it, the header fills columns no body row has.
     *
     * @param list<array{bool, array<int, string>}> $rows Header flag, alignment per column
     *
     * @return array<int, string>
     */
    private function columnAlignments(array $rows): array
    {
        $body = [];
        $header = [];
        foreach ($rows as [$isHeader, $alignments]) {
            if ($isHeader) {
                $header += $alignments;
            } else {
                $body += $alignments;
            }
        }

        return $body + $header;
    }

    protected function renderLineBlock(LineBlock $node): string
    {
        // Line blocks don't exist in Markdown, use hard breaks
        $content = $this->renderChildren($node);

        // Replace soft breaks with hard breaks
        return str_replace("\n", "  \n", trim($content)) . "\n\n";
    }

    protected function renderFootnote(Footnote $node): string
    {
        $content = trim($this->renderMerged($node));
        // A reader without footnotes takes `[^a]: url` for the definition of a link.
        if (UrlSafety::hasDangerousScheme(html_entity_decode(str_replace('\\', '', $content), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            $content = preg_replace('/$/m', ' <!-- -->', $content, 1) ?? $content;
        }
        // GFM keeps indented continuation lines in the definition.
        $content = preg_replace('/\n(?!\n)/', "\n    ", $content) ?? $content;

        return '[^' . $this->footnoteLabel($node->getLabel()) . ']: ' . $content . "\n";
    }

    /**
     * A reference without a note is text to a Markdown reader, so what could open code or a tag is escaped.
     */
    private function footnoteRefLabel(string $label): string
    {
        return strpbrk($label, '\\`<') === false ? $label : $this->escapeText($label);
    }

    protected function footnoteLabel(string $label): string
    {
        return StringUtil::stripControlCharacters($this->footnoteLabels[$label] ?? $label);
    }

    /**
     * The key GFM matches a label by, for the label as render() writes it: control
     * characters stripped, the escaped-space placeholder as a no-break space, Unicode
     * whitespace trimmed and collapsed, case folded.
     * Without ext-mbstring only ASCII and the characters that fold to ASCII are
     * folded, which covers every collision with a generated `[A-Za-z0-9_-]` label.
     */
    private function footnoteLabelKey(string $label): string
    {
        $label = str_replace(StringUtil::NBSP_PLACEHOLDER, "\u{00A0}", StringUtil::stripControlCharacters($label));
        $label = trim(preg_replace('/[\s\p{Zs}]+/u', ' ', $label) ?? $label);
        $label = str_replace(
            ['ß', 'ẞ', 'ſ', "\u{212A}", 'ﬀ', 'ﬁ', 'ﬂ', 'ﬃ', 'ﬄ', 'ﬅ', 'ﬆ'],
            ['ss', 'ss', 's', 'k', 'ff', 'fi', 'fl', 'ffi', 'ffl', 'st', 'st'],
            $label,
        );

        return function_exists('mb_convert_case') ? mb_convert_case($label, MB_CASE_FOLD, 'UTF-8') : strtolower($label);
    }

    /**
     * GFM matches footnote labels case-insensitively (with Unicode folding that
     * differs between readers) and rejects whitespace, while Djot labels are exact.
     * Keep short ASCII labels that stay distinct; rename the rest.
     *
     * @return array<string, string>
     */
    protected function mapFootnoteLabels(Document $document): array
    {
        $labels = [];
        $defined = [];
        $stack = [$document];
        while ($stack) {
            $node = array_pop($stack);
            if ($node instanceof Footnote || $node instanceof FootnoteRef) {
                $labels[$node->getLabel()] = true;
            }
            if ($node instanceof Footnote) {
                $defined[$node->getLabel()] = true;
            }
            foreach (array_reverse($node->getChildren()) as $child) {
                $stack[] = $child;
            }
        }

        $map = [];
        $used = [];
        // A reference without a note stays literal, and no renamed note may take a label GFM folds it to.
        foreach (array_keys(array_diff_key($labels, $defined)) as $label) {
            $label = (string)$label;
            $map[$label] = $label;
            $used[$this->footnoteLabelKey($label)] = true;
            // The literal label may itself end in a reference, as in `[^see [^fn]`.
            $nested = strrpos($label, '[^');
            if ($nested !== false) {
                $used[$this->footnoteLabelKey(substr($label, $nested + 2))] = true;
            }
        }
        foreach (array_keys($labels) as $label) {
            $label = (string)$label;
            if (isset($map[$label])) {
                continue;
            }
            $key = $this->footnoteLabelKey($label);
            if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $label) === 1 && !isset($used[$key])) {
                $map[$label] = $label;
                $used[$key] = true;
            }
        }
        $nextSuffix = [];
        foreach (array_keys($labels) as $label) {
            $label = (string)$label;
            if (isset($map[$label])) {
                continue;
            }
            $base = substr(trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', $label) ?? '', '_'), 0, 90);
            $base = $base !== '' ? $base : 'fn';
            $baseKey = $this->footnoteLabelKey($base);
            $candidate = $base;
            $n = $nextSuffix[$baseKey] ?? 2;
            while (isset($used[$this->footnoteLabelKey($candidate)])) {
                $candidate = $base . '_' . $n++;
            }
            $nextSuffix[$baseKey] = $n;
            $map[$label] = $candidate;
            $used[$this->footnoteLabelKey($candidate)] = true;
        }

        return $map;
    }

    protected function renderEmphasis(Emphasis $node): string
    {
        return $this->renderDelimited($node, '*', 'em');
    }

    protected function renderStrong(Strong $node): string
    {
        return $this->renderDelimited($node, '**', 'strong');
    }

    /**
     * Render a CommonMark delimiter run without changing its inline meaning.
     *
     * Padding belongs outside the run because a delimiter beside whitespace
     * cannot open or close. Ambiguous seams use inline HTML, which is verbose
     * but preserves the tree accepted by every CommonMark reader.
     */
    protected function renderDelimited(Node $node, string $delimiter, string $tag): string
    {
        $inner = $this->renderChildren($node);
        preg_match('/^\s*/u', $inner, $leadingMatch);
        preg_match('/\s*$/u', $inner, $trailingMatch);
        $leading = $leadingMatch[0] ?? '';
        $trailing = $trailingMatch[0] ?? '';
        $coreLength = strlen($inner) - strlen($leading) - strlen($trailing);
        $core = $coreLength > 0 ? substr($inner, strlen($leading), $coreLength) : '';

        if ($core === '') {
            return $inner === '' ? '' : $this->wrapInTag(str_replace(self::HARD_BREAK, '<br>', $inner), $tag);
        }

        $previous = $this->adjacentSiblingCharacter($node, false);
        $next = $this->adjacentSiblingCharacter($node, true);
        $first = $this->firstCharacter($core);
        $last = $this->lastCharacter($core);
        $parent = $node->getParent();
        $ambiguousSeam = ($previous !== null
                && !$this->isWhitespaceOrPunctuation($previous)
                && $this->isPunctuation($first))
            || ($next !== null
                && !$this->isWhitespaceOrPunctuation($next)
                && $this->isPunctuation($last))
            || (($node instanceof Emphasis || $node instanceof Strong)
                && ($parent instanceof Emphasis || $parent instanceof Strong))
            // A neighboring run of the same character would join this one.
            || $previous === $delimiter[0]
            || $next === $delimiter[0];

        if ($ambiguousSeam) {
            return $leading . '<' . $tag . '>' . $core . '</' . $tag . '>' . $trailing;
        }

        return $leading . $delimiter . $core . $delimiter . $trailing;
    }

    protected function adjacentSiblingCharacter(Node $node, bool $after): ?string
    {
        $parent = $node->getParent();
        if ($parent === null) {
            return null;
        }
        if ($this::class === self::class && !$this->hasAnyListeners()) {
            $this->siblingBoundaries ??= new WeakMap();
            if (!isset($this->siblingBoundaries[$parent])) {
                $children = $parent->getChildren();
                /** @var array<int, array{?string, ?string}> $boundaries */
                $boundaries = [];
                $previous = null;
                foreach ($children as $at => $child) {
                    $boundaries[spl_object_id($child)] = [$previous, null];
                    $text = $at + 1 < count($children) ? $this->nodeBoundaryText($child, false) : '';
                    if ($text !== '') {
                        $previous = $this->lastCharacter($text);
                    }
                }
                $next = null;
                for ($at = count($children) - 1; $at >= 0; $at--) {
                    $child = $children[$at];
                    $previous = $boundaries[spl_object_id($child)][0] ?? null;
                    $boundaries[spl_object_id($child)] = [$previous, $next];
                    $text = $at > 0 ? $this->nodeBoundaryText($child, true) : '';
                    if ($text !== '') {
                        $next = $this->firstCharacter($text);
                    }
                }
                $this->siblingBoundaries[$parent] = $boundaries;
            }
            $boundaries = $this->siblingBoundaries[$parent];
            $boundary = $boundaries[spl_object_id($node)] ?? null;
            if ($boundary === null) {
                return null;
            }
            $character = $boundary[$after ? 1 : 0] ?? null;
            if ($character === null && $parent instanceof Span) {
                return $this->adjacentSiblingCharacter($parent, $after);
            }

            return $character;
        }

        $children = $parent->getChildren();
        $index = array_search($node, $children, true);
        if (!is_int($index)) {
            return null;
        }
        for ($at = $index + ($after ? 1 : -1); isset($children[$at]); $at += $after ? 1 : -1) {
            $text = $this->nodeBoundaryText($children[$at], $after);
            if ($text !== '') {
                return $after ? $this->firstCharacter($text) : $this->lastCharacter($text);
            }
        }
        if ($parent instanceof Span) {
            return $this->adjacentSiblingCharacter($parent, $after);
        }

        return null;
    }

    protected function nodeBoundaryText(Node $node, bool $after): string
    {
        if ($node instanceof Text) {
            $content = $node->getContent();
            // escapeText() writes a backslash before these, so a neighboring run meets an escaped character.
            $escaped = strpbrk($after ? substr($content, 0, 1) : substr($content, -1), '\\`*_[]#~') !== false;
            if (!$escaped) {
                return $content;
            }

            return $after ? '\\' . $content : '\\';
        }
        if ($node instanceof EscapedText) {
            return '\\';
        }
        if ($node instanceof Code) {
            return '`';
        }
        if ($node instanceof Math) {
            return '$';
        }
        if ($node instanceof RawInline) {
            return $node->getFormat() === 'html' ? ($after ? '<' : '>') : '';
        }
        if ($node instanceof Link || $node instanceof Image) {
            return $after ? '[' : ')';
        }
        if ($node instanceof Emphasis) {
            return '*';
        }
        if ($node instanceof Strong) {
            return '**';
        }
        if ($node instanceof Delete) {
            return '~~';
        }
        $children = $node->getChildren();
        if ($children === []) {
            return $node instanceof SoftBreak || $node instanceof HardBreak ? "\n" : '';
        }
        $ordered = $after ? $children : array_reverse($children);
        foreach ($ordered as $child) {
            $text = $this->nodeBoundaryText($child, $after);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * First UTF-8 character without ext-mbstring, which the package does not require.
     */
    protected function firstCharacter(string $text): string
    {
        $text = ltrim($text, self::LINE_START . self::NEXT_MATTERS . self::CODE_START . self::LINK_START);

        return preg_match('/^./su', $text, $match) === 1 ? $match[0] : substr($text, 0, 1);
    }

    protected function lastCharacter(string $text): string
    {
        $text = rtrim($text, self::NEXT_MATTERS . self::LINK_END);

        return preg_match('/.\z/su', $text, $match) === 1 ? $match[0] : substr($text, -1);
    }

    protected function isWhitespaceOrPunctuation(string $character): bool
    {
        return preg_match('/[\s\p{P}\p{S}]/u', $character) === 1;
    }

    protected function isPunctuation(string $character): bool
    {
        return preg_match('/[\p{P}\p{S}]/u', $character) === 1;
    }

    private function looksLive(string $code): bool
    {
        return preg_match('/<[A-Za-z\/!?]|\]\(/', $code) === 1;
    }

    protected function renderCode(Code $node): string
    {
        $content = StringUtil::stripControlCharacters($node->getContent());
        if ($content === '') {
            return self::EMPTY_CODE;
        }
        $content = str_replace("\n", $this->joinCodeLines ? ' ' : self::CODE_LINE_END . "\n", $content);
        // An empty comment keeps the fences of two adjacent code spans from joining into one run.
        $separator = ($this->codeFollowsCode ? '<!-- -->' : '') . self::CODE_START . ($this->looksLive($content) ? self::CODE_START : '');

        $backticks = StringUtil::findSafeCodeFence($content, 1);

        // A backtick at either end, or a space at both ends, would be stripped by
        // CommonMark unless padded with one more space on each side.
        if (
            str_starts_with($content, '`') || str_ends_with($content, '`')
            || (str_starts_with($content, ' ') && str_ends_with($content, ' ') && trim($content, ' ') !== '')
        ) {
            return $separator . $backticks . ' ' . $content . ' ' . $backticks;
        }

        return $separator . $backticks . $content . $backticks;
    }

    /**
     * Where to break the bare URLs in link text so GFM readers do not autolink them, by text
     * node and byte offset; null when the text is written as it is. Pandoc autolinks a URL in
     * link text unless a letter or digit precedes it, and takes its source up to a space or
     * `<`, so a backslash or markup in that run shows.
     * Plain text counts a backslash anywhere in it.
     *
     * @return \WeakMap<\Djot\Node\Inline\Text|\Djot\Node\Inline\Symbol, list<int>>|null
     */
    private function urlBreaks(Node $node): ?WeakMap
    {
        $plain = true;
        foreach ($node->getChildren() as $child) {
            if (!$child instanceof Text && !$child instanceof EscapedText && !$child instanceof SoftBreak) {
                $plain = false;

                break;
            }
        }
        $parts = [];
        $this->linkTextOutline($node, $parts);
        $outline = '';
        /** @var list<array{int, int, \Djot\Node\Inline\Text|\Djot\Node\Inline\Symbol}> $texts */
        $texts = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $outline .= $part;

                continue;
            }
            $start = strlen($outline);
            $outline .= $part instanceof Symbol ? ':' . $part->getName() . ':' : $part->getContent();
            $texts[] = [$start, strlen($outline), $part];
        }
        $lower = strtolower($outline);
        if (!str_contains($lower, 'http://') && !str_contains($lower, 'https://') && !str_contains($lower, 'ftp://') && !str_contains($lower, 'www.')) {
            return null;
        }
        $starts = $this->urlStarts($outline);
        $needed = $plain ? strpbrk($outline, '\\`*_[]#~<') !== false : $this->hasEscapedUrlRun($outline, $starts);
        if (!$needed) {
            return null;
        }

        /** @var \WeakMap<\Djot\Node\Inline\Text|\Djot\Node\Inline\Symbol, list<int>> $breaks */
        $breaks = new WeakMap();
        $next = 0;
        foreach ($texts as [$start, $end, $text]) {
            $offsets = [];
            for (; isset($starts[$next]); $next++) {
                [$offset, $length] = $starts[$next];
                // Before the `:` of the scheme or the `.` after `www`.
                $at = $offset + $length - ($outline[$offset + $length - 1] === '/' ? 3 : 1);
                if ($at >= $end) {
                    break;
                }
                if ($at >= $start) {
                    $offsets[] = $at - $start;
                }
            }
            if ($offsets !== []) {
                $breaks[$text] = $offsets;
            }
        }

        return $breaks;
    }

    /**
     * Offset and length of each `http://`, `https://`, `ftp://` and `www.` not preceded by a
     * letter or digit. A plain scan, so a long text cannot exhaust the PCRE stack.
     *
     * @return list<array{int, int}>
     */
    private function urlStarts(string $outline): array
    {
        $starts = [];
        $lower = strtolower($outline);
        foreach (['://', 'www.'] as $needle) {
            $at = 0;
            while (($at = strpos($lower, $needle, $at)) !== false) {
                $offset = $needle === '://' ? -1 : $at;
                foreach ($needle === '://' ? ['https', 'http', 'ftp'] : [] as $scheme) {
                    if ($at >= strlen($scheme) && substr($lower, $at - strlen($scheme), strlen($scheme)) === $scheme) {
                        $offset = $at - strlen($scheme);

                        break;
                    }
                }
                if ($offset >= 0 && ($offset === 0 || !ctype_alnum($outline[$offset - 1]))) {
                    $starts[$offset] = [$offset, $at + strlen($needle) - $offset];
                }
                $at += strlen($needle);
            }
        }
        ksort($starts);

        return array_values($starts);
    }

    /**
     * Whether a URL pandoc autolinks in an outline of link text with markup runs into an
     * escape or into markup.
     *
     * @param string $outline
     * @param list<array{int, int}> $starts
     */
    private function hasEscapedUrlRun(string $outline, array $starts): bool
    {
        $end = 0;
        foreach ($starts as [$offset, $length]) {
            // A run that passed holds for every URL inside it.
            if ($offset < $end) {
                continue;
            }
            $from = $offset + $length;
            $run = substr($outline, $from, strcspn($outline, " \t\n\r\f\v\x01<", $from));
            $end = $from + strlen($run);
            // A `<` that escapeText() writes as `\<` stays in the run.
            $next = $outline[$end + 1] ?? ' ';
            if (($outline[$end] ?? '') === '<' && (ctype_alpha($next) || str_contains('/!?', $next))) {
                return true;
            }
            if (strpbrk($run, "\x00\\`*_[]#~") !== false) {
                return true;
            }
            // Closing `*` or `~~` and punctuation at the end of a run are not part of it.
            $close = strpos($run, "\x02");
            if ($close !== false && strspn($run, "\x02.,:;?!'\"", $close) !== strlen($run) - $close) {
                return true;
            }
        }

        return false;
    }

    /**
     * Link text as the characters it is written with: a backslash for an escape, \x01 for a node
     * written as an HTML tag, \x02 for emphasis, strong and delete, and \x00 for other markup.
     * Nodes that write nothing are left out.
     *
     * @param \Djot\Node\Node $node
     * @param list<\Djot\Node\Inline\Text|\Djot\Node\Inline\Symbol|string> $parts Filled in; a node stands for its text
     */
    private function linkTextOutline(Node $node, array &$parts): void
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Text || $child instanceof Symbol) {
                $parts[] = $child;
            } elseif ($child instanceof EscapedText) {
                $parts[] = '\\' . $child->getContent();
            } elseif ($child instanceof SoftBreak || $child instanceof HardBreak) {
                $parts[] = "\n";
            } elseif ($child instanceof Span) {
                $this->linkTextOutline($child, $parts);
            } elseif ($child instanceof RawInline) {
                $content = $this->renderRawInline($child);
                if ($content !== '') {
                    $parts[] = str_starts_with(ltrim($content, self::LINK_START), '<') ? "\x01" : "\x00";
                }
            } else {
                $marker = match (true) {
                    $child instanceof Highlight, $child instanceof Superscript, $child instanceof Subscript,
                    $child instanceof Insert, $child instanceof Abbreviation => "\x01",
                    $child instanceof Emphasis, $child instanceof Strong, $child instanceof Delete => "\x02",
                    default => "\x00",
                };
                $parts[] = $marker;
                $count = count($parts);
                $this->linkTextOutline($child, $parts);
                if ($marker === "\x02" && count($parts) === $count) {
                    // An empty emphasis, strong or delete writes nothing.
                    array_pop($parts);
                } else {
                    $parts[] = $marker;
                }
            }
        }
    }

    private function hasLink(Node $node): bool
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Link || $this->hasLink($child)) {
                return true;
            }
        }

        return false;
    }

    protected function renderLink(Link $node): string
    {
        $outerLinkText = $this->inLinkText;
        $outerBreaks = $this->urlBreaks;
        $this->urlBreaks = $this->urlBreaks($node);
        $this->inLinkText = $this->urlBreaks !== null;
        try {
            $text = $this->escapeCaret($this->renderChildren($node));
        } finally {
            $this->inLinkText = $outerLinkText;
            $this->urlBreaks = $outerBreaks;
        }
        $url = $this->sanitizeUrl($node->getDestination() ?? '');

        if ($url === '' && $node instanceof Mention) {
            $prefix = $node->getKind() === Mention::KIND_TAG ? '#' : '@';

            return $prefix . StringUtil::stripControlCharacters($node->getName());
        }
        if ($node->getDestination() === null) {
            return '[' . $text . ']()';
        }

        $link = '[' . $text . '](' . $this->destination($url, $this->title($node)) . ')';

        // Around another link this one stays text in Markdown.
        return $this->hasLink($node) ? $link : self::LINK_START . $link . self::LINK_END;
    }

    /**
     * The title of a link or image. One from the title attribute counts against the
     * expansion budget, as a reference definition repeats it at every use.
     */
    protected function title(Link|Image $node): ?string
    {
        $title = $node->getTitle();
        if ($title !== null) {
            return $title;
        }
        $title = $node->getFoldedAttribute('title');
        if ($title === null) {
            return null;
        }
        $this->attributeTitleBytes += strlen($title);

        return $this->attributeTitleBytes > $this->attributeTitleBudget ? null : $title;
    }

    private function sanitizeUrl(string $url): string
    {
        $url = UrlSafety::sanitize($url);

        return $this->safeMode !== null ? $this->safeMode->sanitizeUrl($url) : $url;
    }

    protected function renderImage(Image $node): string
    {
        $alt = $this->escapeImageAlt($node->getAlt());
        $src = $this->sanitizeUrl($node->getSource());

        return self::LINK_START . '![' . $this->escapeCaret($alt) . '](' . $this->destination($src, $this->title($node)) . ')' . self::LINK_END;
    }

    /**
     * A backtick outside the spans escapeImageAlt() writes, which pair with each other.
     */
    protected function hasBacktick(string $text): bool
    {
        return str_contains((string)preg_replace('/`[*$]+`/', '', $text), '`');
    }

    /**
     * Alt text is literal text, written so both GFM and MarkdownToDjot read it back:
     * ASCII punctuation is backslash-escaped and a line break becomes a space.
     * MarkdownToDjot reads neither an escaped nor an encoded `*` or `$` as literal,
     * so runs of them go in a code span, whose text both readers take as it is,
     * and a backtick is a character reference so it cannot pair with one. After a
     * backtick on the line a span could pair with it, so they are escaped instead.
     * In a table cell `|` is left to the cell writer, which escapes it.
     */
    protected function escapeImageAlt(string $alt): string
    {
        $alt = StringUtil::stripControlCharacters(str_replace(["\r\n", "\r", "\n"], ' ', $alt));
        $pipe = $this->inGfmTableCell;
        $span = !$this->backtickOnLine;

        return (string)preg_replace_callback(
            '/[*$]+|[!-\/:-@\[-`{-~]/',
            static function (array $match) use ($pipe, $span): string {
                if ($match[0][0] === '*' || $match[0][0] === '$') {
                    return $span ? '`' . $match[0] . '`' : (string)preg_replace('/./', '\\\\$0', $match[0]);
                }
                // An escaped backtick could pair with a span's own in MarkdownToDjot,
                // which finds code spans before it decodes character references.
                if ($match[0] === '`') {
                    return '&#96;';
                }

                return $pipe && $match[0] === '|' ? '|' : '\\' . $match[0];
            },
            $alt,
        );
    }

    /**
     * `[^` opens a footnote reference in GFM, so link or alt text starting with `^` escapes it.
     */
    protected function escapeCaret(string $text): string
    {
        return str_starts_with($text, '^') ? '\\' . $text : $text;
    }

    /**
     * Link destination plus optional title, written so a CommonMark reader gets
     * the same values back: a destination with spaces, parens, angle brackets or
     * backslashes goes in `<...>` with `\`, `<` and `>` escaped.
     */
    protected function destination(string $url, ?string $title): string
    {
        $url = StringUtil::stripControlCharacters($url);
        $title = $title === null ? null : StringUtil::stripControlCharacters($title);
        $tagLike = false;
        // With a title the pointy form is the one MarkdownToDjot reads back.
        if ($title !== null || preg_match('/[\s()<>\\\\`]/', $url) === 1) {
            $url = '<' . str_replace(['\\', '<', '>', '`', ']('], ['\\\\', self::NEXT_MATTERS . '\\<', '\\>', '\\`', '\\]('], $url) . '>';
            $tagLike = preg_match('/^<(?:[!?]|[A-Za-z][A-Za-z0-9-]*[\s>])/', $url) === 1;
        }
        // CommonMark decodes character references in both, so a literal one keeps its `&` as `&amp;`.
        $url = str_replace("\t", '&#9;', preg_replace('/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $url) ?? $url);
        // Where the link does not hold, as around another link, `<b>` would be a tag.
        if ($tagLike) {
            $url = '<&#' . ord($url[1]) . ';' . substr($url, 2);
        }
        if ($title === null) {
            return $url;
        }
        $title = str_replace(['\\', '"', '`', ']('], ['\\\\', '\\"', '\\`', '\\]('], $title);
        $title = preg_replace('/<(?=[A-Za-z\/!?])/', self::NEXT_MATTERS . '\\\\<', $title) ?? $title;
        $title = preg_replace('/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $title) ?? $title;

        // A line break would let the next line start a block, so it and a tab go in as references.
        return $url . ' "' . str_replace(["\n", "\t"], ['&#10;', '&#9;'], $title) . '"';
    }

    /**
     * A tag alone on the first line of a paragraph would open an HTML block, so a line break at its start goes before it.
     */
    private function wrapInTag(string $content, string $tag): string
    {
        $start = preg_match('/^(?:[\x00\x0B \t]|' . StringUtil::NBSP_PLACEHOLDER . ')*+\n[\x00\s]*/', $content, $match) === 1 ? $match[0] : '';

        return $start . '<' . $tag . '>' . substr($content, strlen($start)) . '</' . $tag . '>';
    }

    protected function renderSuperscript(Superscript $node): string
    {
        // Markdown doesn't have native superscript, use HTML
        return $this->wrapInTag($this->renderChildren($node), 'sup');
    }

    protected function renderSubscript(Subscript $node): string
    {
        // Markdown doesn't have native subscript, use HTML
        return $this->wrapInTag($this->renderChildren($node), 'sub');
    }

    protected function renderHighlight(Highlight $node): string
    {
        // Markdown doesn't have native highlight, use HTML
        return $this->wrapInTag($this->renderChildren($node), 'mark');
    }

    protected function renderInsert(Insert $node): string
    {
        // Use HTML ins tag
        return $this->wrapInTag($this->renderChildren($node), 'ins');
    }

    protected function renderDelete(Delete $node): string
    {
        return $this->renderDelimited($node, '~~', 'del');
    }

    protected function renderSpan(Span $node): string
    {
        // Spans with attributes don't exist in Markdown
        // Just render the content
        return $this->renderChildren($node);
    }

    protected function renderMath(Math $node): string
    {
        $content = StringUtil::stripControlCharacters($node->getContent());

        // A reader without math takes this as text with markup.
        if ($this->safeMode !== null && ($this->looksLive($content) || preg_match('/[`@]|:\/\/|www\.|\n[ \t\n]*[^\w\s\\\\{}]|\n[ \t]*\d+[.)]/i', $content) === 1)) {
            // The marker of the code goes before the first `$`, which a URL would take in too.
            return preg_replace('/^' . self::CODE_START . '++/', '$0\\$', $this->renderCode(new Code($content))) . '$';
        }

        if ($node->isDisplay()) {
            return '$$' . $content . '$$';
        }

        return '$' . $content . '$';
    }

    protected function renderRawBlock(RawBlock $node): string
    {
        if ($node->getFormat() === 'html' && $this->allowsRawHtml()) {
            $content = StringUtil::stripControlCharacters($node->getContent());

            return trim($content, "\n") === '' ? '' : $content . "\n\n";
        }

        return '';
    }

    private function allowsRawHtml(): bool
    {
        return $this->safeMode === null || $this->safeMode->getRawHtmlMode() === SafeMode::RAW_HTML_ALLOW;
    }

    protected function renderRawInline(RawInline $node): string
    {
        if ($node->getFormat() === 'html' && $this->allowsRawHtml()) {
            // Without \v, also passed on as written where Markdown reads two spaces at a line end as a hard break.
            $content = StringUtil::stripControlCharacters($node->getContent());

            $start = strspn($content, " \t\n");

            return str_ends_with($content, '>')
                ? substr($content, 0, $start) . self::LINK_START . substr($content, $start) . self::LINK_END
                : $content;
        }

        return '';
    }

    /**
     * A figure renders its target then its caption as a separate block
     * (Markdown has no figure element). A BLANK line before the caption is
     * required, not just a newline: against a block-quote target a single
     * newline would make the caption a lazy continuation of the quote and
     * swallow it.
     */
    protected function renderFigure(Figure $node): string
    {
        $output = '';
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Caption) {
                $output = rtrim($output) . "\n\n" . $this->renderCaption($child);
            } else {
                $output .= $this->renderNode($child);
            }
        }

        return $output;
    }

    protected function renderCaption(Caption $node): string
    {
        return trim($this->renderText($node)) . "\n\n";
    }

    /**
     * Markdown has no abbreviation syntax; emit inline abbr HTML so the title
     * is preserved (mirrors how subscript/superscript fall back to inline HTML).
     */
    protected function renderAbbreviation(Abbreviation $node): string
    {
        // DoS guard: once the cumulative expansion bytes would exceed the
        // budget, degrade to plain key text (no <abbr> wrapper, no title).
        // Return the children as ordinary Markdown text - NOT the HTML-escaped
        // form below, which is only correct inside the raw <abbr> element (a
        // bare `&`/`<` in the key must stay literal in Markdown output).
        if (!$this->chargeAbbreviationExpansion($node->getTitle())) {
            return $this->renderChildren($node);
        }

        // The whole element is raw inline HTML, so both the title (attribute)
        // and the text (element content) need HTML escaping, NOT Markdown text
        // escaping: a `"` in the title or a `<` in the text would otherwise
        // break the tag / be misparsed as markup downstream.
        $text = htmlspecialchars($this->renderChildren($node), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars(StringUtil::stripControlCharacters($node->getTitle()), ENT_QUOTES, 'UTF-8');

        return '<abbr title="' . $title . '">' . $text . '</abbr>';
    }

    /**
     * Escaped text with a backslash in each bare URL a GFM reader must not autolink.
     */
    private function escapeTextNode(Text $node): string
    {
        $text = $node->getContent();
        $escaped = '';
        $from = 0;
        foreach ($this->urlBreaks[$node] ?? [] as $at) {
            $escaped .= $this->escapeText(substr($text, $from, $at - $from)) . '\\';
            $from = $at;
        }

        return $escaped . $this->escapeText($from === 0 ? $text : substr($text, $from));
    }

    protected function escapeText(string $text): string
    {
        // Escape special Markdown characters in text
        // But be careful not to over-escape
        $text = StringUtil::stripControlCharacters($text);
        $escaped = preg_replace('/([\\\\`*_\[\]#~])/', '\\\\$1', $text) ?? $text;

        if ($this->inLinkText) {
            // Without the autolink, GFM readers decode a character reference in link text.
            $escaped = preg_replace('/&(?=#?[A-Za-z0-9]+;)/', '\\\\&', $escaped) ?? $escaped;
        }

        return preg_replace_callback(
            '/<([A-Za-z\/!?])?/',
            static fn (array $match): string => self::NEXT_MATTERS . (isset($match[1]) ? '\\' : '') . $match[0],
            $escaped,
        ) ?? $escaped;
    }

    /**
     * GFM readers take everything up to a space or `<` into a bare URL, also a backslash or backtick. So a space goes
     * before an escaped `<`, code or a link after one. A placeholder such as `https://<host>` needs none with `&lt;`:
     * some readers link even a bare `www.`, but an entity is never a tag.
     */
    private function separateUrls(string $markdown): string
    {
        $tag = self::NEXT_MATTERS . '\\\\<';
        $text = '(?:[^\s<' . self::NEXT_MATTERS . self::CODE_START . self::LINK_START . ']++|(?!' . $tag . ')' . self::NEXT_MATTERS . ')*+';
        $marks = self::LINK_START . self::LINK_END;
        $pattern = '/' . self::LINK_START . '(?:[^' . $marks . ']++|' . self::LINK_START . '[^' . self::LINK_END . ']*+' . self::LINK_END . ')*+' . self::LINK_END . '(*SKIP)(*F)'
            . '|' . self::CODE_START . '++\$?(`++)(?:[^`]++|(?!\1(?!`))`++)*+\1(*SKIP)(*F)'
            . '|(?<prefix>(?:https?|ftp):\/\/|www\.)(?<template>(?:' . $tag . $text . ')*+)(?<rest>' . $text . ')'
            . '(?:(?=' . $tag . '|' . self::CODE_START . '|' . self::LINK_START . '!?\[)(?<end>))?/i';

        return preg_replace_callback(
            $pattern,
            static fn (array $match): string => $match['prefix'] . preg_replace('/' . $tag . '/', '&lt;', $match['template']) . $match['rest']
                . (isset($match['end']) ? ' ' : ''),
            $markdown,
        ) ?? $markdown;
    }

    /**
     * Markdown reads a line break in code as a space, so one goes where the next line would open a block and end the code.
     *
     * @param string $markdown
     * @param bool $isStrict Whether to count what only some readers take for a block
     */
    private function joinCodeLines(string $markdown, bool $isStrict): string
    {
        $lineEnd = self::CODE_LINE_END . "\n";
        $block = $isStrict
            ? '[ \t]*+(?:[>#]|~~~|```|<(?:[!?]|\/?[A-Za-z][\w:-]*+[\s\/>' . self::CODE_LINE_END . '])|[-+*:~][ \t]|\d+[.)][ \t]|\[[^\]\s]*\]:|[=|:*_-][=|:*_ \t-]*+' . $lineEnd . ')'
            // Four columns of indentation open no block here.
            : ' {0,3}+(?:\t {0,2}+)?(?:>|#{1,6}[ \t' . self::CODE_LINE_END . ']|~~~|`{3,}+[^`\n]*+(?:\n|\z)|[-+*][ \t]|0*1[.)][ \t]|\[\^[^\]\s]+\]:'
                . '|(?:=++|[:|-][:| \t-]*+|([*_-])[ \t]*+(?:\1[ \t]*+){2,})[ \t]*+' . $lineEnd . ')';

        return preg_replace_callback(
            // The last part is a fence that would open a code block, for lack of another backtick in its line.
            '/(?:' . $lineEnd . '[ \t]*+){2,}+|' . $lineEnd . '(?=' . $block . ')|^[\x00-\x06 \t]*+`{3,}+[^`]*+/m',
            static fn (array $match): string => str_replace($lineEnd, ' ', $match[0]),
            $markdown,
        ) ?? $markdown;
    }

    /**
     * Resolve the markers, and remove control characters.
     */
    private function finish(string $markdown): string
    {
        if (str_contains($markdown, self::NEXT_MATTERS)) {
            $removed = '(?:[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F])*+';
            $markdown = preg_replace(
                [
                    '/' . self::NEXT_MATTERS . '<(?=' . $removed . '(?:[A-Za-z\/!?]|[^ \t\n<>@]*+@[^ \t\n<>]*+>))/',
                    '/\]' . self::NEXT_MATTERS . $removed . '\(/',
                    // At the start of a line this would define a note or a link.
                    '/^(\[\^[^\n]*?\])' . self::NEXT_MATTERS . $removed . ':/m',
                ],
                [self::NEXT_MATTERS . '\\\\<', ']\\(', '$1\\:'],
                $markdown,
            ) ?? $markdown;
        }
        $hasLiveCode = $this->isMerged || str_contains($markdown, self::CODE_START . self::CODE_START);
        if (str_contains($markdown, self::CODE_LINE_END)) {
            $markdown = $this->joinCodeLines($markdown, $hasLiveCode);
        }
        if ($hasLiveCode || str_contains($markdown, self::NEXT_MATTERS . '\\<')) {
            $markdown = $this->separateUrls(str_replace(self::EMPTY_CODE, '', $markdown));
        }
        $markdown = str_replace(self::EMPTY_CODE, '``', $markdown);
        if ($hasLiveCode && str_contains($markdown, self::DELIMITER_ROW)) {
            $markdown = $this->escapeDelimiterRows($markdown);
        }

        return StringUtil::stripControlCharacters($markdown);
    }
}
