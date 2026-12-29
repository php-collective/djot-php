<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\Node\Block\TableCell;
use Djot\Renderer\HeadingIdTracker;
use Djot\Util\StringUtil;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use RuntimeException;

/**
 * Converts HTML to Djot markup
 *
 * Useful for importing HTML content from CMS systems, WYSIWYG editors,
 * or web scraping into Djot format.
 *
 * Key Djot requirements handled:
 * - Blank lines required around block elements (headings, code blocks, lists)
 * - Nested lists require blank line before the nested portion
 *
 * SECURITY: this converter is NOT a sanitizer. Its output is Djot markup that
 * may still contain content derived from the input; render untrusted input with
 * safe mode enabled on the downstream renderer. By default the converter IGNORES
 * the `data-djot-src` / `data-djot-raw` round-trip attributes on the input (they
 * would otherwise be re-emitted verbatim as raw Djot, letting a crafted attribute
 * smuggle a raw-HTML block -> live <script> into the output). Only enable
 * round-trip extraction via the constructor flag when the HTML is TRUSTED (e.g.
 * produced by djot itself for a faithful round-trip).
 */
class HtmlToDjot
{
    /**
     * Nesting depth past which imported HTML is flattened to text, well below libxml's limit of 256.
     *
     * @var int
     */
    protected const MAX_HTML_DEPTH = 128;

    /**
     * @var array<string>
     */
    protected const VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /**
     * Elements whose dropped tags become a space, so flattened words stay apart.
     *
     * @var array<string>
     */
    protected const FLATTEN_BREAK_ELEMENTS = [
        'address', 'article', 'aside', 'blockquote', 'br', 'dd', 'div', 'dl', 'dt', 'figcaption',
        'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr',
        'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'td', 'th',
        'tr', 'ul',
    ];

    protected int $inlineQuoteDepth = 0;

    /**
     * When true, trust and re-emit the `data-djot-src` / `data-djot-raw`
     * round-trip attributes on the input. Default false: untrusted HTML must not
     * be able to smuggle raw Djot (incl. a raw-HTML block) through them.
     */
    protected bool $trustedRoundTrip = false;

    public function __construct(bool $trustedRoundTrip = false)
    {
        $this->trustedRoundTrip = $trustedRoundTrip;
    }

    protected int $listDepth = 0;

    protected bool $inPre = false;

    protected bool $preserveTextWhitespace = false;

    /**
     * Collected reference definitions for round-trip support
     * Maps reference label => url
     *
     * @var array<string, string>
     */
    protected array $referenceDefinitions = [];

    /**
     * Generated reference definitions: label => [url, title]. They come before the
     * others, which a destination with whitespace can turn into paragraph text.
     *
     * @var array<string, array{string, string}>
     */
    protected array $generatedReferenceDefinitions = [];

    /**
     * Lowercased labels the input uses or this conversion generated, so a
     * generated label matches no other reference.
     *
     * @var array<string, true>
     */
    protected array $reservedReferenceLabels = [];

    /**
     * Generated label per destination and title, so equal images share one.
     *
     * @var array<string, string>
     */
    protected array $generatedReferenceLabels = [];

    /**
     * Next suffix to try per generated label base, so labels stay linear to find.
     *
     * @var array<string, int>
     */
    protected array $referenceLabelSuffixes = [];

    /**
     * Collected footnote definitions for round-trip support
     * Maps footnote label => content
     *
     * @var array<string, string>
     */
    protected array $footnoteDefinitions = [];

    /**
     * Collected abbreviation definitions for round-trip support
     *
     * Stores complete definition lines in Djot format: "*[ABBR]: Definition"
     *
     * @var array<string>
     */
    protected array $abbreviationDefinitions = [];

    /**
     * Abbreviation definition lookup for round-trip preservation.
     *
     * @var array<string, string>
     */
    protected array $abbreviationMap = [];

    /**
     * Attributes to skip when converting (these don't translate well to Djot)
     *
     * @var array<string>
     */
    protected array $skipAttributes = [
        'style', // CSS doesn't map to Djot
        'onclick', 'onload', 'onmouseover', 'onmouseout', 'onsubmit', // JS events
        'xmlns', // XML namespace
        'role', // ARIA (could be kept, but often noise)
    ];

    /**
     * Convert HTML to Djot markup
     */
    public function convert(string $html): string
    {
        // Reset state
        $this->listDepth = 0;
        $this->inPre = false;
        $this->preserveTextWhitespace = false;
        $this->referenceDefinitions = [];
        $this->generatedReferenceDefinitions = [];
        $this->reservedReferenceLabels = [];
        $this->referenceLabelSuffixes = [];
        $this->generatedReferenceLabels = [];
        $this->footnoteDefinitions = [];
        $this->abbreviationDefinitions = [];
        $this->abbreviationMap = [];

        // Wrap in root element if needed
        if (!preg_match('/<(html|body|div)[^>]*>/i', $html)) {
            $html = '<div>' . $html . '</div>';
        }

        $doc = $this->loadHtml('<?xml encoding="UTF-8">', $html, '');

        // Extract abbreviation definitions from template element (round-trip support)
        $this->extractAbbreviationDefinitions($doc);
        $this->reserveReferenceLabels($doc);

        $djot = $this->processNode($doc);

        // Prepend abbreviation definitions at the start
        if ($this->abbreviationDefinitions !== []) {
            $abbrevs = implode("\n", $this->abbreviationDefinitions) . "\n\n";
            $djot = $abbrevs . $djot;
        }

        // Append reference definitions collected during conversion
        if ($this->referenceDefinitions !== [] || $this->generatedReferenceDefinitions !== []) {
            // Ensure blank line before reference definitions
            $refs = "\n\n";
            foreach ($this->generatedReferenceDefinitions as $label => [$url, $title]) {
                if ($title !== '') {
                    $refs .= '{title=' . $this->quoteAttributeValue($title) . "}\n";
                }
                $refs .= '[' . $label . ']: ' . $url . "\n";
            }
            foreach ($this->referenceDefinitions as $label => $url) {
                $refs .= '[' . $label . ']: ' . $url . "\n";
            }
            $djot .= $refs;
        }

        // Append footnote definitions collected during conversion
        if ($this->footnoteDefinitions !== []) {
            // Ensure blank line before footnote definitions
            $notes = "\n\n";
            foreach ($this->footnoteDefinitions as $label => $content) {
                $notes .= $this->formatFootnoteDefinition($label, $content) . "\n";
            }
            $djot .= $notes;
        }

        // Clean up
        $djot = $this->cleanup($djot);

        return $djot;
    }

    /**
     * Parse HTML without losing content past libxml's nesting limit.
     *
     * libxml stops at depth 256 and drops the rest of the document. When that
     * happens the markup is parsed again with elements past MAX_HTML_DEPTH
     * flattened to their text, and as a last resort with every tag removed.
     */
    protected function loadHtml(string $prefix, string $html, string $suffix): DOMDocument
    {
        $doc = $this->parseHtml($prefix . $html . $suffix, $tooDeep);
        foreach ([self::MAX_HTML_DEPTH, 0] as $depth) {
            if (!$tooDeep) {
                break;
            }
            $doc = $this->parseHtml($prefix . $this->flattenDeepHtml($html, $depth) . $suffix, $tooDeep);
        }

        return $doc;
    }

    protected function parseHtml(string $markup, ?bool &$tooDeep): DOMDocument
    {
        $doc = new DOMDocument();
        $doc->encoding = 'UTF-8';

        // Suppress warnings for malformed HTML
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $doc->loadHTML($markup, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $tooDeep = false;
        foreach (libxml_get_errors() as $error) {
            if ($error->level === LIBXML_ERR_FATAL && stripos($error->message, 'depth') !== false) {
                $tooDeep = true;

                break;
            }
        }
        libxml_clear_errors();

        return $doc;
    }

    /**
     * Drop the tags of elements nested deeper than $maxDepth, keeping their text.
     */
    protected function flattenDeepHtml(string $html, int $maxDepth): string
    {
        $stack = [];

        return preg_replace_callback(
            '/<!--.*?(?:-->|$)|<[!?][^>]*>'
            . '|<(script|style|noscript|textarea|title|xmp)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>(.*?)(?:<\/\1\s*>|$)'
            . '|<(\/?)([a-zA-Z][^\s\/>]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/is',
            function (array $match) use (&$stack, $maxDepth): string {
                $tooDeep = count($stack) >= $maxDepth;
                if (($match[1] ?? '') !== '') {
                    if (!$tooDeep) {
                        return $match[0];
                    }

                    // Inner text must stay text when the flattened markup is parsed again.
                    return match (strtolower($match[1])) {
                        'script', 'style', 'noscript' => '',
                        'xmp' => htmlspecialchars($match[2], ENT_NOQUOTES | ENT_HTML5, 'UTF-8'),
                        default => str_replace('<', '&lt;', $match[2]),
                    };
                }
                if (!isset($match[4])) {
                    return $match[0];
                }

                $name = strtolower($match[4]);
                $separator = in_array($name, self::FLATTEN_BREAK_ELEMENTS, true) ? ' ' : '';
                if ($match[3] === '/') {
                    for ($i = count($stack) - 1; $i >= 0; $i--) {
                        if ($stack[$i][0] === $name) {
                            $dropped = $stack[$i][1];
                            array_splice($stack, $i);

                            return $dropped ? $separator : $match[0];
                        }
                    }

                    return $match[0];
                }

                if (!in_array($name, self::VOID_ELEMENTS, true) && !str_ends_with($match[5], '/')) {
                    $stack[] = [$name, $tooDeep];
                }

                return $tooDeep ? $separator : $match[0];
            },
            $html,
        ) ?? strip_tags($html);
    }

    /**
     * Extract abbreviation definitions from template element
     */
    protected function extractAbbreviationDefinitions(DOMDocument $doc): void
    {
        $templates = $doc->getElementsByTagName('template');
        foreach ($templates as $template) {
            if ($template->hasAttribute('data-djot-abbreviations')) {
                $content = $template->textContent;
                $lines = explode("\n", $content);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $this->abbreviationDefinitions[] = $line;
                        if (preg_match('/^\*\[([^\]]+)\]:\s*(.*)$/', $line, $matches) === 1) {
                            $this->abbreviationMap[$matches[1]] = $matches[2];
                        }
                    }
                }
                // Remove the template element so it's not processed
                $template->parentNode?->removeChild($template);

                break;
            }
        }
    }

    /**
     * Convert an HTML file to Djot
     *
     * @throws \RuntimeException If file cannot be read
     */
    public function convertFile(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Failed to read file: {$path}");
        }

        return $this->convert($content);
    }

    /**
     * @phpstan-impure
     */
    protected function processNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            $text = $node->textContent;
            if ($this->inPre) {
                // Verbatim code context: never normalize or escape.
                return $text;
            }
            if (!$this->preserveTextWhitespace) {
                // Normalize whitespace outside pre blocks
                $text = preg_replace('/\s+/', ' ', $text) ?? $text;
            }

            return $this->escapeDjotText($text, $this->isBlockLineStart($node));
        }

        if (!($node instanceof DOMElement)) {
            // Process children for other node types
            return $this->processChildren($node);
        }

        $tagName = strtolower($node->tagName);

        $djotSrc = $this->extractRoundTripSource($node, $tagName);
        if ($djotSrc !== null) {
            return $djotSrc;
        }

        if ($tagName === 'section' && $this->isInlineOnlyEndnotesSection($node)) {
            return '';
        }

        return match ($tagName) {
            'section' => $this->processSection($node),
            'html', 'body' => $this->processBlock($node),
            'article', 'main', 'header', 'footer', 'nav', 'aside',
            'address', 'dialog', 'fieldset', 'form', 'hgroup', 'menu', 'search' => $this->processGenericBlockContainer($node),
            'details' => $this->processDetails($node),
            'div' => $this->processDiv($node),
            'p' => $this->processParagraph($node),
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->processHeading($node),
            'strong', 'b' => $this->processInlineFormatting($node, '*', '*'),
            'em', 'i' => $this->processInlineFormatting($node, '_', '_'),
            'u', 'ins' => $this->processInlineFormatting($node, '{+', '+}'),
            's', 'strike', 'del' => $this->processInlineFormatting($node, '{-', '-}'),
            'mark' => $this->processInlineFormatting($node, '{=', '=}'),
            'sup' => $this->processInlineFormatting($node, '^', '^'),
            'sub' => $this->processInlineFormatting($node, '~', '~'),
            'kbd' => $this->processSemanticSpan($node, 'kbd'),
            'dfn' => $this->processSemanticSpan($node, 'dfn'),
            'abbr' => $this->processSemanticSpan($node, 'abbr'),
            'samp' => $this->processSemanticSpan($node, 'samp'),
            'var' => $this->processSemanticSpan($node, 'var'),
            'q' => $this->processInlineQuote($node),
            'code' => $this->processCode($node),
            'pre' => $this->processPreBlock($node),
            'a' => $this->processLink($node),
            'img' => $this->processImage($node),
            'br' => $this->inPre ? "\n" : "\\\n",
            'hr' => $this->processHr($node),
            'blockquote' => $this->processBlockquote($node),
            'ul', 'ol' => $this->processList($node),
            'li' => $this->processListItem($node),
            'table' => $this->processTable($node),
            'dl' => $this->processDefinitionList($node),
            'span' => $this->processSpan($node),
            'math' => $this->processMath($node),
            'figure' => $this->processFigure($node),
            'figcaption' => '', // Handled by figure
            'caption' => '', // Handled by table
            'thead', 'tbody', 'tfoot', 'tr', 'th', 'td' => $this->processChildren($node), // Handled by table
            'script', 'style', 'noscript' => '', // Skip these
            default => $this->processChildren($node),
        };
    }

    protected function processChildren(DOMNode $node): string
    {
        $output = '';
        foreach ($node->childNodes as $child) {
            $output = $this->appendInline($output, $this->processNode($child));
        }

        return $output;
    }

    /**
     * Append an inline piece to a buffer, inserting a separator first when the
     * junction would otherwise merge two same-delimiter runs. Shared by every
     * site that concatenates inline output (paragraphs, implicit blocks, list
     * items) so the round-trip behaves the same everywhere.
     */
    protected function appendInline(string $buffer, string $piece): string
    {
        if ($piece === '') {
            return $buffer;
        }

        if ($buffer !== '' && $this->needsInlineSeparator($buffer, $piece)) {
            $buffer .= '{}';
        }

        return $buffer . $piece;
    }

    /**
     * Two adjacent inline runs that share a delimiter (`_a__b_`, `*a**b*`,
     * `` `a``b` ``) merge into a single malformed token on the next parse. An
     * empty attribute group `{}` between them keeps them separate without
     * affecting the rendered output.
     */
    protected function needsInlineSeparator(string $left, string $right): bool
    {
        $last = substr($left, -1);
        if ($last === '' || $last !== $right[0]) {
            return false;
        }

        if (!in_array($last, ['_', '*', '~', '^', '`'], true)) {
            return false;
        }

        // A trailing escaped delimiter (`\_`) is literal text, not a real one.
        return substr($left, -2) !== '\\' . $last;
    }

    /**
     * Block-level elements that should break implicit paragraphs
     *
     * @var array<string>
     */
    protected array $blockElements = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'blockquote',
        'ul', 'ol', 'li', 'table', 'dl', 'hr', 'div', 'section',
        'article', 'header', 'footer', 'nav', 'aside', 'figure', 'main',
        'address', 'details', 'dialog', 'fieldset', 'form', 'hgroup', 'menu', 'search',
    ];

    protected function processBlock(DOMNode $node): string
    {
        $content = '';
        $inlineBuffer = '';

        foreach ($node->childNodes as $child) {
            $isBlock = false;

            if ($child instanceof DOMElement) {
                $tagName = strtolower($child->tagName);
                $isBlock = in_array($tagName, $this->blockElements, true);
            }

            if ($isBlock) {
                // Flush any accumulated inline content as an implicit paragraph
                $inlineText = trim($inlineBuffer);
                if ($inlineText !== '') {
                    $content .= $inlineText . "\n\n";
                }
                $inlineBuffer = '';

                // Process the block element
                $content .= $this->processNode($child);
            } else {
                // Accumulate inline content
                $inlineBuffer = $this->appendInline($inlineBuffer, $this->processNode($child));
            }
        }

        // Flush any remaining inline content
        $inlineText = trim($inlineBuffer);
        if ($inlineText !== '') {
            $content .= $inlineText . "\n\n";
        }

        $content = trim($content);

        // Keep the block boundary so a following sibling is not glued on.
        return $content === '' ? '' : $content . "\n\n";
    }

    /**
     * Process section elements, handling explicit IDs for round-trip support
     */
    protected function processSection(DOMElement $node): string
    {
        // Check if this is a footnotes section (doc-endnotes)
        if ($node->getAttribute('role') === 'doc-endnotes') {
            return $this->processEndnotesSection($node);
        }

        // Check if section has an explicit ID from round-trip mode
        $hasExplicitId = $node->hasAttribute('data-djot-explicit-id');
        $sectionId = $node->getAttribute('id');

        // Find the first heading inside this section
        $firstHeading = null;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                    $firstHeading = $child;

                    break;
                }
            }
        }

        // If we have an explicit ID and a heading, combine ID with heading's attributes
        $prefix = '';
        if ($hasExplicitId && $sectionId !== '' && $firstHeading !== null) {
            // Get heading's attributes (class, etc.) excluding id
            $headingAttrs = $this->getElementAttributes($firstHeading, ['id', 'data-djot-explicit-id', 'data-djot-source-level']);

            // Build combined attribute block with ID first
            $attrParts = ['#' . $sectionId];
            if ($headingAttrs !== '') {
                // Add other attributes (already formatted with . prefix for classes)
                $attrParts[] = $headingAttrs;
            }
            $prefix = '{' . implode(' ', $attrParts) . "}\n";

            // Mark that we've handled the heading's attributes
            $firstHeading->setAttribute('data-djot-attrs-handled', '1');
        } elseif ($sectionId !== '' && $firstHeading !== null && !$this->sectionIdIsAutoGenerated($sectionId, $firstHeading)) {
            // No round-trip annotation, but the section id differs from the slug
            // Djot derives from the heading text: it is an explicit `{#id}` that
            // must be preserved. Auto-derived ids are left implicit so the next
            // parse regenerates them identically.
            $headingAttrs = $this->getElementAttributes($firstHeading, ['id', 'data-djot-source-level']);
            $attrParts = ['#' . $sectionId];
            if ($headingAttrs !== '') {
                $attrParts[] = $headingAttrs;
            }
            $prefix = '{' . implode(' ', $attrParts) . "}\n";
            $firstHeading->setAttribute('data-djot-attrs-handled', '1');
        }

        // Process section content as a normal block
        $content = $this->processBlock($node);

        return $prefix . $content;
    }

    /**
     * Whether a section id is the slug Djot would auto-generate from the heading
     * text, and therefore safe to leave implicit (it regenerates identically).
     *
     * When the heading text has no usable slug (empty, all-punctuation, or a
     * non-transliterable script) Djot falls back to a generated `s-N` id. Only
     * ids matching that pattern are auto in this case; any other id is an
     * explicit `{#id}` that must be preserved.
     */
    protected function sectionIdIsAutoGenerated(string $sectionId, DOMElement $heading): bool
    {
        $autoId = (new HeadingIdTracker())->normalizeId(trim($heading->textContent));
        if ($autoId !== '') {
            return $sectionId === $autoId;
        }

        return preg_match('/^s-\d+$/', $sectionId) === 1;
    }

    protected function processDiv(DOMElement $node): string
    {
        // Check for admonition div (round-trip support)
        if ($node->hasAttribute('data-djot-admonition-type')) {
            return $this->processAdmonition($node);
        }

        // Check for line block (round-trip support)
        if ($this->hasClass($node, 'line-block')) {
            return $this->processLineBlock($node);
        }

        $classes = $this->getElementClassList($node);
        $fenceClass = array_shift($classes);

        // Check for wrapper div unwrapping: if div has NO class but has attrs
        // and single block child, apply attrs to the child instead of fenced div
        if ($fenceClass === null || $fenceClass === '') {
            $singleChild = $this->getSingleBlockChild($node);
            if ($singleChild !== null) {
                $attrs = $this->formatBlockAttributes($node);
                if ($attrs !== '') {
                    $content = trim($this->processNode($singleChild));

                    return $attrs . $content . "\n";
                }
            }
        }

        if ($fenceClass === null || $fenceClass === '') {
            $attrs = $this->formatBlockAttributes($node);
            if ($attrs === '') {
                return $this->processBlock($node);
            }

            $content = trim($this->processChildren($node));
            $output = $attrs . ":::\n";
            if ($content !== '') {
                $output .= $content . "\n";
            }

            return $output . ":::\n\n";
        }
        if ($fenceClass === 'djot-content' && $classes === [] && $node->getAttribute('id') === '') {
            $hasExtraAttrs = false;
            /** @var \DOMAttr $attr */
            foreach ($node->attributes as $attr) {
                if ($attr->name !== 'class' && !in_array($attr->name, $this->skipAttributes, true) && !str_starts_with($attr->name, 'data-djot-')) {
                    $hasExtraAttrs = true;

                    break;
                }
            }
            if (!$hasExtraAttrs) {
                return $this->processBlock($node);
            }
        }

        $content = trim($this->processChildren($node));
        $parts = [];
        $id = $node->getAttribute('id');
        if ($id !== '') {
            $parts[] = '#' . $id;
        }
        foreach ($classes as $class) {
            $parts[] = '.' . $class;
        }
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;
            if ($name === 'id' || $name === 'class' || in_array($name, $this->skipAttributes, true) || str_starts_with($name, 'data-djot-')) {
                continue;
            }
            $value = $attr->value;
            $parts[] = $value === '' ? $name : $name . '=' . $this->quoteAttributeValue($value);
        }
        $attrs = $parts === [] ? '' : '{' . implode(' ', $parts) . "}\n";
        $output = $attrs . '::: ' . $fenceClass . "\n";
        if ($content !== '') {
            $output .= $content . "\n";
        }

        return $output . ":::\n\n";
    }

    /**
     * Process admonition div (with data-djot-admonition-type) for round-trip
     */
    protected function processAdmonition(DOMElement $node): string
    {
        $type = $node->getAttribute('data-djot-admonition-type');
        $customTitle = $node->getAttribute('data-djot-admonition-title');

        // Build attributes (excluding admonition-specific classes and data attributes)
        $parts = [];
        $id = $node->getAttribute('id');
        if ($id !== '') {
            $parts[] = '#' . $id;
        }

        // Add custom title if provided
        if ($customTitle !== '') {
            $parts[] = 'title=' . $this->quoteAttributeValue($customTitle);
        }

        // Get remaining classes (exclude 'admonition' and the type)
        $classes = $this->getElementClassList($node);
        foreach ($classes as $class) {
            if ($class !== 'admonition' && $class !== $type) {
                $parts[] = '.' . $class;
            }
        }

        // Add other attributes (excluding special ones)
        $skipAttrs = ['id', 'class', 'data-djot-admonition-type', 'data-djot-admonition-title', ...$this->skipAttributes];
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;
            if (in_array($name, $skipAttrs, true) || str_starts_with($name, 'data-djot-')) {
                continue;
            }
            $value = $attr->value;
            $parts[] = $value === '' ? $name : $name . '=' . $this->quoteAttributeValue($value);
        }

        // Process content, excluding the title element
        $content = $this->processAdmonitionContent($node);

        $attrs = $parts === [] ? '' : '{' . implode(' ', $parts) . "}\n";
        $output = $attrs . '::: ' . $type . "\n";
        if ($content !== '') {
            $output .= $content . "\n";
        }

        return $output . ":::\n\n";
    }

    /**
     * Process admonition content, excluding the title element
     */
    protected function processAdmonitionContent(DOMElement $node): string
    {
        $output = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                // Skip the title element (p.admonition-title or summary)
                if ($tag === 'p' && $this->hasClass($child, 'admonition-title')) {
                    continue;
                }
                if ($tag === 'summary') {
                    continue;
                }
            }
            $output .= $this->processNode($child);
        }

        return trim($output);
    }

    /**
     * Process details element (potentially collapsible admonition)
     */
    protected function processDetails(DOMElement $node): string
    {
        // Check for collapsible admonition (round-trip support)
        if ($node->hasAttribute('data-djot-admonition-type')) {
            return $this->processCollapsibleAdmonition($node);
        }

        return $this->processGenericBlockContainer($node);
    }

    protected function processGenericBlockContainer(DOMElement $node): string
    {
        $tagName = strtolower($node->tagName);
        $attrs = $this->formatBlockAttributes($node);

        if ($tagName !== 'details' && $attrs === '') {
            return $this->processBlock($node);
        }

        $content = trim($this->processBlock($node));
        $output = $attrs . '::: ' . $tagName . "\n";
        if ($content !== '') {
            $output .= $content . "\n";
        }

        return $output . ":::\n\n";
    }

    /**
     * Process collapsible admonition (details element with data-djot-admonition-type)
     */
    protected function processCollapsibleAdmonition(DOMElement $node): string
    {
        $type = $node->getAttribute('data-djot-admonition-type');
        $customTitle = $node->getAttribute('data-djot-admonition-title');
        $isOpen = $node->hasAttribute('open');

        // Build attributes
        $parts = [];
        $id = $node->getAttribute('id');
        if ($id !== '') {
            $parts[] = '#' . $id;
        }

        // Add collapsible attribute
        $parts[] = $isOpen ? 'collapsible=open' : 'collapsible';

        // Add custom title if provided
        if ($customTitle !== '') {
            $parts[] = 'title=' . $this->quoteAttributeValue($customTitle);
        }

        // Get remaining classes (exclude 'admonition' and the type)
        $classes = $this->getElementClassList($node);
        foreach ($classes as $class) {
            if ($class !== 'admonition' && $class !== $type) {
                $parts[] = '.' . $class;
            }
        }

        // Add other attributes (excluding special ones)
        $skipAttrs = ['id', 'class', 'open', 'data-djot-admonition-type', 'data-djot-admonition-title', ...$this->skipAttributes];
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;
            if (in_array($name, $skipAttrs, true) || str_starts_with($name, 'data-djot-')) {
                continue;
            }
            $value = $attr->value;
            $parts[] = $value === '' ? $name : $name . '=' . $this->quoteAttributeValue($value);
        }

        // Process content, excluding the summary (title) element
        $content = $this->processAdmonitionContent($node);

        // Collapsible admonitions always have at least the 'collapsible' attribute
        $attrs = '{' . implode(' ', $parts) . "}\n";
        $output = $attrs . '::: ' . $type . "\n";
        if ($content !== '') {
            $output .= $content . "\n";
        }

        return $output . ":::\n\n";
    }

    /**
     * Process line block div (with class "line-block") for round-trip
     */
    protected function processLineBlock(DOMElement $node): string
    {
        // Build attributes (excluding 'line-block' class)
        $parts = [];
        $id = $node->getAttribute('id');
        if ($id !== '') {
            $parts[] = '#' . $id;
        }

        // Get remaining classes (exclude 'line-block')
        $classes = $this->getElementClassList($node);
        foreach ($classes as $class) {
            if ($class !== 'line-block') {
                $parts[] = '.' . $class;
            }
        }

        // Add other attributes (excluding special ones)
        $skipAttrs = ['id', 'class', ...$this->skipAttributes];
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;
            if (in_array($name, $skipAttrs, true) || str_starts_with($name, 'data-djot-')) {
                continue;
            }
            $value = $attr->value;
            $parts[] = $value === '' ? $name : $name . '=' . $this->quoteAttributeValue($value);
        }

        // Extract lines from the content - handle <br> as line separators
        $lines = $this->extractLineBlockLines($node);

        $attrs = $parts === [] ? '' : '{' . implode(' ', $parts) . "}\n";
        $output = $attrs;

        foreach ($lines as $line) {
            $output .= '| ' . $line . "\n";
        }

        return $output . "\n";
    }

    /**
     * Extract lines from a line block, handling <br> elements as separators
     *
     * @return array<string>
     */
    protected function extractLineBlockLines(DOMElement $node): array
    {
        $lines = [];
        $currentLine = '';

        $processNode = function (DOMNode $child) use (&$lines, &$currentLine): void {
            if ($child instanceof DOMText) {
                $text = $child->textContent;
                // Normalize whitespace but preserve content
                $text = preg_replace('/\s+/', ' ', $text) ?? $text;
                $currentLine .= $text;
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'br') {
                    // <br> marks end of current line
                    $lines[] = trim($currentLine);
                    $currentLine = '';
                } else {
                    // Process other elements inline (strong, em, etc.)
                    $currentLine .= $this->processNode($child);
                }
            }
        };

        // Find inner content (may be wrapped in <p> or direct children)
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                // Process paragraph's children
                foreach ($child->childNodes as $pChild) {
                    $processNode($pChild);
                }

                if (trim($currentLine) !== '') {
                    $lines[] = trim($currentLine);
                    $currentLine = '';
                }
            } else {
                $processNode($child);
            }
        }

        // Don't forget the last line if any content remains
        if (trim($currentLine) !== '') {
            $lines[] = trim($currentLine);
        }

        return $lines;
    }

    /**
     * Check if an element has a specific class
     */
    protected function hasClass(DOMElement $node, string $className): bool
    {
        $classes = $this->getElementClassList($node);

        return in_array($className, $classes, true);
    }

    /**
     * @return list<string>
     */
    protected function getElementClassList(DOMElement $node): array
    {
        $classes = trim($node->getAttribute('class'));
        if ($classes === '') {
            return [];
        }

        $classList = preg_split('/\s+/', $classes) ?: [];

        return array_values(array_filter($classList, static fn (string $class): bool => $class !== ''));
    }

    protected function quoteAttributeValue(string $value): string
    {
        if ($value !== '' && preg_match('/^[A-Za-z0-9._:-]+$/', $value) === 1) {
            return $value;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    protected function quoteLinkTitle(string $title): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $title) . '"';
    }

    protected function processParagraph(DOMElement $node): string
    {
        $content = trim($this->processChildren($node));
        if ($content === '') {
            return '';
        }

        // A table cell is one line, and escapes its pipes itself.
        if ($content[0] !== '|' || !$this->isInsideTableCell($node)) {
            $content = $this->escapeBlockStart($content);
        }

        $attrs = $this->formatBlockAttributes($node);

        return $attrs . $content . "\n\n";
    }

    protected function isInsideTableCell(DOMElement $node): bool
    {
        for ($parent = $node->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if (in_array(strtolower($parent->tagName), ['td', 'th'], true)) {
                return true;
            }
        }

        return false;
    }

    protected function processHeading(DOMElement $node): string
    {
        $level = (int)substr($node->tagName, 1);
        if ($node->hasAttribute('data-djot-source-level')) {
            $level = max(1, min(6, (int)$node->getAttribute('data-djot-source-level')));
        }
        $content = trim($this->processChildren($node));
        $prefix = str_repeat('#', $level) . ' ';

        // Check if attributes were already handled by processSection
        if ($node->hasAttribute('data-djot-attrs-handled')) {
            return $prefix . $content . "\n\n";
        }

        // Skip ID attribute unless it was explicitly set (marked by data-djot-explicit-id)
        // Auto-generated IDs should not be preserved in round-trip
        $skipAttrs = ['data-djot-source-level', 'data-djot-explicit-id', 'data-djot-attrs-handled'];
        if (!$node->hasAttribute('data-djot-explicit-id')) {
            $skipAttrs[] = 'id';
        }
        $attrs = $this->formatBlockAttributes($node, $skipAttrs);

        return $attrs . $prefix . $content . "\n\n";
    }

    protected function processInlineFormatting(DOMElement $node, string $open, string $close): string
    {
        $content = $this->significantInlineContent($node);
        if ($content === '') {
            return '';
        }

        $attrs = $this->formatInlineAttributes($node);

        if (preg_match('/^\s|\s$/u', $content) === 1 && strlen($open) === 1) {
            return '{' . $open . $content . $close . '}' . $attrs;
        }

        return $open . $content . $close . $attrs;
    }

    protected function significantInlineContent(DOMElement $node): string
    {
        $content = $this->processChildren($node);
        if (trim($content) === '') {
            return $content === '' ? '' : ' ';
        }

        $leading = preg_match('/^\s/u', $content) === 1 && $this->hasAdjacentInlineText($node, false);
        $trailing = preg_match('/\s$/u', $content) === 1 && $this->hasAdjacentInlineText($node, true);
        $content = trim($content);

        return ($leading ? ' ' : '') . $content . ($trailing ? ' ' : '');
    }

    protected function hasAdjacentInlineText(DOMElement $node, bool $after): bool
    {
        $sibling = $after ? $node->nextSibling : $node->previousSibling;
        while ($sibling !== null) {
            if ($sibling instanceof DOMText) {
                if ($sibling->textContent === '') {
                    $sibling = $after ? $sibling->nextSibling : $sibling->previousSibling;

                    continue;
                }

                return preg_match($after ? '/^\s/u' : '/\s$/u', $sibling->textContent) !== 1;
            }
            if ($sibling instanceof DOMElement && trim($sibling->textContent) !== '') {
                return true;
            }
            $sibling = $after ? $sibling->nextSibling : $sibling->previousSibling;
        }

        return false;
    }

    protected function processCode(DOMElement $node): string
    {
        // Check if inside a pre block (handled by processPreBlock)
        $parent = $node->parentNode;
        if ($parent instanceof DOMElement && strtolower($parent->tagName) === 'pre') {
            return $node->textContent;
        }

        $content = $node->textContent;

        $backticks = StringUtil::findSafeCodeFence($content, 1);
        $attrs = $this->formatInlineAttributes($node);

        // A space directly before an initial backtick or after a final
        // backtick is always padding in Djot. Such significant spaces cannot
        // be represented by one verbatim span. Generate a safe code element
        // with escaped text rather than copying raw input HTML.
        if (str_starts_with($content, ' `') || str_ends_with($content, '` ')) {
            $safeAttrs = '';
            foreach (['id', 'class', 'title'] as $name) {
                if ($node->hasAttribute($name)) {
                    $safeAttrs .= ' ' . $name . '="'
                        . htmlspecialchars($node->getAttribute($name), ENT_QUOTES | ENT_HTML5) . '"';
                }
            }
            $html = '<code' . $safeAttrs . '>' . htmlspecialchars($content, ENT_QUOTES | ENT_HTML5) . '</code>';
            $fence = StringUtil::findSafeCodeFence($html, 1);

            return $fence . $html . $fence . '{=html}';
        }

        // Add only the padding needed to separate a boundary backtick from
        // the fence. Djot strips the two ends independently.
        if (strlen($backticks) > 1) {
            $left = str_starts_with($content, '`') ? ' ' : '';
            $right = str_ends_with($content, '`') ? ' ' : '';

            return $backticks . $left . $content . $right . $backticks . $attrs;
        }

        return $backticks . $content . $backticks . $attrs;
    }

    protected function processPreBlock(DOMElement $node): string
    {
        $this->inPre = true;

        // Get content (may be wrapped in code tag)
        $code = $this->findFirstDirectChildByTagName($node, 'code');
        $content = $code ? $code->textContent : $node->textContent;

        // Detect language from class
        $language = '';
        if ($code instanceof DOMElement) {
            $classList = $this->getElementClassList($code);
            foreach ($classList as $class) {
                if (str_starts_with($class, 'language-') && $class !== 'language-') {
                    $language = substr($class, 9);

                    break;
                }
            }

            if ($language === '' && $classList !== []) {
                $language = $classList[0];
            }
        }

        $backticks = StringUtil::findSafeCodeFence($content, 3);
        $this->inPre = false;

        // Get attributes from pre element (skip class on code since used for language)
        $attrs = $this->formatBlockAttributes($node);

        return $attrs . "\n" . $backticks . $language . "\n" . rtrim($content) . "\n" . $backticks . "\n\n";
    }

    protected function extractRoundTripSource(DOMElement $node, string $tagName): ?string
    {
        // Untrusted HTML must not be able to smuggle raw Djot through a
        // `data-djot-src` attribute (it is emitted verbatim, so a crafted value
        // could inject a raw-HTML block -> live <script>). Only honor it when the
        // caller explicitly trusts the source.
        if (!$this->trustedRoundTrip) {
            return null;
        }

        if (!$node->hasAttribute('data-djot-src')) {
            return null;
        }

        if ($tagName !== 'pre' && !in_array($tagName, $this->blockElements, true)) {
            return null;
        }

        $source = html_entity_decode($node->getAttribute('data-djot-src'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return rtrim($source, "\n") . "\n\n";
    }

    protected function processLink(DOMElement $node): string
    {
        if ($this->linkRequiresRawHtmlFallback($node)) {
            return $this->processRawHtmlInlineElement($node);
        }

        if ($node->hasAttribute('data-djot-heading-ref')) {
            $target = $node->getAttribute('data-djot-heading-ref');
            $displayText = $node->getAttribute('data-djot-heading-ref-display');
            if ($displayText === '') {
                $displayText = trim($this->processChildren($node));
            }

            return $displayText === $target
                ? '[[' . $target . ']]'
                : '[[' . $target . '|' . $displayText . ']]';
        }

        // Check for regular footnote reference (round-trip support)
        if ($node->hasAttribute('data-djot-footnote-label')) {
            $label = $node->getAttribute('data-djot-footnote-label');

            return '[^' . $label . ']';
        }

        // Footnote reference emitted without round-trip annotations (the default
        // DjotConverter output): `<a href="#fnN" role="doc-noteref">`. The numeric
        // label is recovered from the href and matches the definition collected by
        // processEndnotesSection(), so the pair round-trips to `[^N]` / `[^N]:`.
        // Annotated inline footnotes also carry this role but are reconstructed
        // from their own attribute below, so they are excluded here.
        if (
            $node->getAttribute('role') === 'doc-noteref'
            && !$node->hasAttribute('data-djot-inline-footnote-html')
        ) {
            $ref = ltrim($node->getAttribute('href'), '#');
            if (str_starts_with($ref, 'fn')) {
                return '[^' . substr($ref, 2) . ']';
            }
        }

        if ($node->hasAttribute('data-djot-inline-footnote-html')) {
            $html = $node->getAttribute('data-djot-inline-footnote-html');
            preg_match('/^\s+/u', $html, $leadingWhitespaceMatch);
            preg_match('/\s+$/u', $html, $trailingWhitespaceMatch);

            $leadingWhitespace = $leadingWhitespaceMatch[0] ?? '';
            $trailingWhitespace = $trailingWhitespaceMatch[0] ?? '';
            $trimmedHtml = preg_replace('/^\s+|\s+$/u', '', $html) ?? $html;
            $content = $this->convertInlineFragmentToDjot($trimmedHtml);
            $content = $leadingWhitespace . $content . $trailingWhitespace;
            $cssClass = $node->getAttribute('data-djot-inline-footnote-class');
            if ($cssClass === '') {
                $cssClass = 'fn';
            }

            return '[' . $content . ']{.' . $cssClass . '}';
        }

        $href = $node->getAttribute('href');
        $text = $this->significantInlineContent($node);
        $title = $node->getAttribute('title');

        if ($text === '') {
            // Raw href used as label still needs full escaping.
            $text = $this->escapeLinkOrImageLabel($href);
        }
        // A non-empty label is already fully escaped: literal `]` from text nodes
        // is neutralized in escapeDjotText(), while structural `]` produced by
        // child elements (a nested image or link) must stay intact. Escaping the
        // whole label here would corrupt that child markup (e.g. an inner
        // `![alt](src)` would become `![alt\](src)`).

        // Check for @mention (round-trip support for MentionsExtension)
        if ($node->hasAttribute('data-username')) {
            $username = $node->getAttribute('data-username');
            // Verify the link text matches @username pattern
            if ($text === '@' . $username) {
                return '@' . $username;
            }
        }

        // Check for #tag (round-trip support for MentionsExtension)
        if ($node->hasAttribute('data-tag')) {
            $tag = $node->getAttribute('data-tag');
            if ($node->textContent === '#' . $tag) {
                return '#' . $tag;
            }
        }

        // Check for autolink (round-trip support)
        if ($node->hasAttribute('data-djot-autolink')) {
            // Skip href and data-djot-autolink since they're in the autolink syntax
            $attrs = $this->formatInlineAttributes($node, ['href', 'data-djot-autolink']);

            // Email autolinks have mailto: prefix - strip it for output
            if (str_starts_with($href, 'mailto:')) {
                $email = substr($href, 7);

                return '<' . $email . '>' . $attrs;
            }

            return '<' . $href . '>' . $attrs;
        }

        // Check for reference link (round-trip support)
        if ($node->hasAttribute('data-djot-ref')) {
            $refLabel = $node->getAttribute('data-djot-ref');
            // Skip href, title, and data-djot-ref since they're in the reference syntax
            $attrs = $this->formatInlineAttributes($node, ['href', 'title', 'data-djot-ref']);

            if ($refLabel === '' && !$this->isSafeReferenceLabel($text)) {
                if ($title !== '') {
                    return '[' . $text . '](' . $href . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
                }

                return '[' . $text . '](' . $href . ')' . $attrs;
            }

            if ($refLabel !== '' && !$this->isSafeReferenceLabel($refLabel)) {
                if ($title !== '') {
                    return '[' . $text . '](' . $href . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
                }

                return '[' . $text . '](' . $href . ')' . $attrs;
            }

            // Collect reference definition
            // For collapsed reference (empty label), use the link text as label
            $defLabel = $refLabel === '' ? $text : $refLabel;
            if (!isset($this->referenceDefinitions[$defLabel])) {
                $this->referenceDefinitions[$defLabel] = $href;
            }

            // Output reference link syntax
            if ($refLabel === '') {
                // Collapsed reference [text][]
                return '[' . $text . '][]' . $attrs;
            }

            return '[' . $text . '][' . $refLabel . ']' . $attrs;
        }

        // Skip href and title since they're in the link syntax
        $attrs = $this->formatInlineAttributes($node, ['href', 'title']);

        if ($title !== '') {
            return '[' . $text . '](' . $href . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
        }

        return '[' . $text . '](' . $href . ')' . $attrs;
    }

    protected function processImage(DOMElement $node): string
    {
        $src = $node->getAttribute('src');
        $rawAlt = $node->getAttribute('alt');
        $title = $node->getAttribute('title');

        if ($this->requiresRawImageFallback($rawAlt)) {
            return $this->processRawHtmlInlineElement($node);
        }

        $alt = $this->escapeLinkOrImageLabel($rawAlt);

        // Check for reference image (round-trip support)
        if ($node->hasAttribute('data-djot-ref')) {
            $refLabel = $node->getAttribute('data-djot-ref');
            // Skip src, alt, title, and data-djot-ref since they're in the reference syntax
            $attrs = $this->formatInlineAttributes($node, ['src', 'alt', 'title', 'data-djot-ref']);

            // The collapsed form takes its label from the alt, so an alt with
            // punctuation (escaped, it no longer matches; raw, it can form markup)
            // gets a generated label, with the destination and title in its definition.
            // A destination with whitespace has no definition form and stays as before.
            if ($refLabel === '' && $this->escapeImageAlt($rawAlt) !== $rawAlt && preg_match('/\s/', $src) !== 1) {
                $definition = [$src, str_replace(["\r\n", "\r", "\n"], ' ', $title)];
                $key = $definition[0] . "\n" . $definition[1];
                $label = $this->generatedReferenceLabels[$key] ??= $this->generateReferenceLabel($rawAlt);
                $this->generatedReferenceDefinitions[$label] = $definition;

                return '![' . $this->escapeImageAlt($rawAlt) . '][' . $label . ']' . $attrs;
            }

            if ($refLabel === '' && !$this->isSafeReferenceLabel($alt)) {
                if ($title !== '') {
                    return '![' . $alt . '](' . $src . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
                }

                return '![' . $alt . '](' . $src . ')' . $attrs;
            }

            // An explicit label is separate from the alt, which is plain text as for
            // inline images; a collapsed label is the alt itself and stays as it was.
            if ($refLabel !== '') {
                $alt = $this->escapeImageAlt($rawAlt);
            }

            if ($refLabel !== '' && !$this->isSafeReferenceLabel($refLabel)) {
                if ($title !== '') {
                    return '![' . $alt . '](' . $src . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
                }

                return '![' . $alt . '](' . $src . ')' . $attrs;
            }

            // Collect reference definition
            // For collapsed reference (empty label), use the alt text as label
            $defLabel = $refLabel === '' ? $alt : $refLabel;
            if (!isset($this->referenceDefinitions[$defLabel])) {
                $this->referenceDefinitions[$defLabel] = $src;
            }

            // Output reference image syntax
            if ($refLabel === '') {
                // Collapsed reference ![alt][]
                return '![' . $alt . '][]' . $attrs;
            }

            return '![' . $alt . '][' . $refLabel . ']' . $attrs;
        }

        // A reference image keeps its label as written above; inline alt text is
        // plain text, escaped so no inline syntax forms in it.
        $alt = $this->escapeImageAlt($rawAlt);
        // Skip src, alt, title since they're in the image syntax
        $attrs = $this->formatInlineAttributes($node, ['src', 'alt', 'title']);

        if ($title !== '') {
            return '![' . $alt . '](' . $src . ' ' . $this->quoteLinkTitle($title) . ')' . $attrs;
        }

        return '![' . $alt . '](' . $src . ')' . $attrs;
    }

    protected function processHr(DOMNode $node): string
    {
        $char = '-';
        if ($node instanceof DOMElement && $node->hasAttribute('data-char')) {
            $char = $node->getAttribute('data-char');
        }

        return "\n\n" . str_repeat($char, 3) . "\n\n";
    }

    protected function processBlockquote(DOMElement $node): string
    {
        // Check for attribution (footer or cite element)
        $attribution = $this->extractBlockquoteAttribution($node);

        // Process content excluding attribution elements, preserving paragraph breaks
        $parts = [];
        $inline = '';
        foreach ($node->childNodes as $child) {
            // Skip footer and cite elements (handled as attribution)
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'footer' || $tag === 'cite') {
                    continue;
                }
                if (in_array($tag, $this->blockElements, true)) {
                    $inline = trim($inline);
                    if ($inline !== '') {
                        $parts[] = $inline;
                        $inline = '';
                    }
                    $part = rtrim($this->processNode($child), "\n");
                    if ($part !== '') {
                        $parts[] = $part;
                    }

                    continue;
                }
            }

            $inline = $this->appendInline($inline, $this->processNode($child));
        }
        $inline = trim($inline);
        if ($inline !== '') {
            $parts[] = $inline;
        }

        $content = implode("\n\n", $parts);
        $lines = explode("\n", $content);

        $quoted = [];
        foreach ($lines as $line) {
            $quoted[] = $line === '' ? '>' : '> ' . rtrim($line);
        }

        // Add attribution as final quoted line with blank line before
        if ($attribution !== null) {
            $quoted[] = '>';
            foreach (explode("\n", $attribution) as $line) {
                $quoted[] = $line === '' ? '>' : '> ' . rtrim($line);
            }
        }

        $attrs = $this->formatBlockAttributes($node);

        return $attrs . "\n" . implode("\n", $quoted) . "\n\n";
    }

    /**
     * Extract attribution from blockquote (footer or cite element)
     */
    protected function extractBlockquoteAttribution(DOMElement $node): ?string
    {
        // Look for footer or cite as direct child
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if ($tag === 'footer' || $tag === 'cite') {
                $text = trim($this->processChildren($child));
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return null;
    }

    /**
     * Process MathML element to Djot math syntax
     *
     * Attempts to extract LaTeX from:
     * 1. alttext attribute
     * 2. annotation element with encoding="application/x-tex" or "LaTeX"
     * 3. Falls back to text content
     */
    protected function processMath(DOMElement $node): string
    {
        $isDisplay = $node->getAttribute('display') === 'block';

        // Try alttext attribute first (common in MathJax output)
        $latex = $node->getAttribute('alttext');
        if ($latex !== '') {
            return $this->renderMath($latex, $isDisplay);
        }

        // Look for annotation element with LaTeX encoding
        $annotations = $node->getElementsByTagName('annotation');
        foreach ($annotations as $annotation) {
            $encoding = $annotation->getAttribute('encoding');
            if (stripos($encoding, 'tex') !== false || stripos($encoding, 'latex') !== false) {
                $latex = trim($annotation->textContent);
                if ($latex !== '') {
                    return $this->renderMath($latex, $isDisplay);
                }
            }
        }

        // Fall back to rendered MathML text, excluding annotation payloads.
        $text = trim($this->extractMathText($node));
        if ($text !== '') {
            return $this->renderMath($text, $isDisplay);
        }

        return '';
    }

    protected function renderMath(string $content, bool $isDisplay): string
    {
        $delimiter = $isDisplay ? '$$' : '$';
        $backticks = StringUtil::findSafeCodeFence($content, 1);

        return $delimiter . $backticks . $content . $backticks . $delimiter;
    }

    protected function extractMathText(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->textContent;
        }

        if ($node instanceof DOMElement) {
            $tag = strtolower($node->tagName);
            if ($tag === 'annotation' || $tag === 'annotation-xml') {
                return '';
            }
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->extractMathText($child);
        }

        return $text;
    }

    protected function processList(DOMElement $node): string
    {
        $this->listDepth++;
        $isOrdered = strtolower($node->tagName) === 'ol';
        $isTaskList = $node->getAttribute('class') === 'task-list';
        $output = '';
        $counter = 1;

        // Get start attribute for ordered lists
        if ($isOrdered && $node->hasAttribute('start')) {
            $counter = (int)$node->getAttribute('start');
        }

        // Get marker from data attribute (for round-trip fidelity)
        $marker = $node->getAttribute('data-marker');
        if ($isOrdered) {
            $marker = $marker ?: '.';
        } else {
            $marker = $marker ?: '-';
        }

        // Add leading newline for top-level lists to ensure blank line before
        if ($this->listDepth === 1) {
            // Add list-level attributes (skip 'start', 'data-marker', 'class' for task-list)
            $skipAttrs = $isOrdered ? ['start', 'data-marker'] : ['data-marker'];
            if ($isTaskList) {
                $skipAttrs[] = 'class';
            }
            $listAttrs = $this->formatBlockAttributes($node, $skipAttrs);
            $output .= $listAttrs . "\n";
        }

        // A loose list wraps each item's content in a <p>; preserve that by
        // separating items with a blank line so the next parse stays loose
        // rather than collapsing into a tight list.
        $isLoose = $this->isLooseList($node);
        $renderedItems = 0;

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'li') {
                if ($child->hasAttribute('data-djot-inline-footnote')) {
                    continue;
                }

                if ($isLoose && $renderedItems > 0) {
                    $output .= "\n";
                }
                $renderedItems++;

                $indent = str_repeat('  ', $this->listDepth - 1);

                // Check for task list item (has checkbox input)
                $checkbox = '';
                $checkboxInput = $this->getDirectCheckboxInput($child);
                if ($isTaskList || $checkboxInput !== null) {
                    $isChecked = $checkboxInput?->hasAttribute('checked') ?? false;
                    $checkbox = $isChecked ? '[x] ' : '[ ] ';
                }

                $prefix = $isOrdered ? $counter . $marker . ' ' : $marker . ' ' . $checkbox;

                // Process list item content, separating nested lists from other content
                $contentParts = [];
                $inlineBuffer = '';
                $nestedContent = '';

                foreach ($child->childNodes as $liChild) {
                    if ($liChild instanceof DOMElement) {
                        $childTag = strtolower($liChild->tagName);
                        if ($childTag === 'ul' || $childTag === 'ol') {
                            // Process nested list separately
                            $nestedContent .= $this->processNode($liChild);
                        } elseif ($childTag === 'input' && $liChild->getAttribute('type') === 'checkbox') {
                            // Skip checkbox inputs (handled via $checkbox prefix)
                            continue;
                        } elseif (in_array($childTag, $this->blockElements, true)) {
                            $this->flushListItemInlineBuffer($contentParts, $inlineBuffer);
                            $content = trim($this->processNode($liChild));
                            if ($content !== '') {
                                $contentParts[] = $content;
                            }
                        } else {
                            $inlineBuffer = $this->appendInline($inlineBuffer, $this->processNode($liChild));
                        }
                    } else {
                        $inlineBuffer = $this->appendInline($inlineBuffer, $this->processNode($liChild));
                    }
                }

                $this->flushListItemInlineBuffer($contentParts, $inlineBuffer);

                // Add list item attributes on next line (indented)
                $liAttrs = $this->getElementAttributes($child);
                $continuation = $indent . str_repeat(' ', strlen($prefix));

                if ($contentParts === []) {
                    $output .= $indent . $prefix . "\n";
                    if ($liAttrs !== '') {
                        $output .= $continuation . '{' . $liAttrs . "}\n";
                    }
                } else {
                    $firstPart = array_shift($contentParts);
                    $firstPartLines = preg_split('/\R/', $firstPart) ?: [''];
                    $firstLine = array_shift($firstPartLines);

                    if ($this->isListItemBlockPart($firstPart)) {
                        $output .= $indent . $prefix . "\n\n";
                        if ($liAttrs !== '') {
                            $output .= $continuation . '{' . $liAttrs . "}\n";
                        }
                        $output .= $this->indentListItemPart($firstPart, $continuation) . "\n";
                    } else {
                        $output .= $indent . $prefix . $firstLine . "\n";
                        if ($liAttrs !== '') {
                            $output .= $continuation . '{' . $liAttrs . "}\n";
                        }
                        foreach ($firstPartLines as $line) {
                            if (trim($line) !== '') {
                                $output .= $continuation . $line . "\n";
                            }
                        }
                    }

                    foreach ($contentParts as $part) {
                        $output .= "\n" . $this->indentListItemPart($part, $continuation) . "\n";
                    }
                }

                // Add nested list content with blank line before it (required by Djot)
                if ($nestedContent !== '') {
                    $output .= "\n" . $nestedContent;
                }

                $counter++;
            }
        }

        $this->listDepth--;

        // Add trailing newline for top-level lists
        return $output . ($this->listDepth === 0 ? "\n" : '');
    }

    protected function processListItem(DOMElement $node): string
    {
        return $this->processChildren($node);
    }

    /**
     * A list is loose when its items carry block-wrapped content: the Djot HTML
     * renderer emits a `<p>` directly inside each `<li>` for loose lists and bare
     * inline content for tight ones. Detecting a single such `<li>` is enough,
     * mirroring the renderer's all-or-nothing tight/loose decision.
     */
    protected function isLooseList(DOMElement $node): bool
    {
        foreach ($node->childNodes as $child) {
            if (!($child instanceof DOMElement) || strtolower($child->tagName) !== 'li') {
                continue;
            }
            if ($child->hasAttribute('data-djot-inline-footnote')) {
                continue;
            }
            foreach ($child->childNodes as $liChild) {
                if ($liChild instanceof DOMElement && strtolower($liChild->tagName) === 'p') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $contentParts
     * @param string $inlineBuffer
     */
    protected function flushListItemInlineBuffer(array &$contentParts, string &$inlineBuffer): void
    {
        $inlineContent = trim($inlineBuffer);
        if ($inlineContent !== '') {
            $contentParts[] = $inlineContent;
        }
        $inlineBuffer = '';
    }

    protected function isListItemBlockPart(string $content): bool
    {
        return str_contains($content, "\n")
            || str_starts_with($content, '>')
            || str_starts_with($content, '```')
            || str_starts_with($content, ':::')
            || str_starts_with($content, '|')
            || str_starts_with($content, '#');
    }

    protected function indentListItemPart(string $content, string $indent): string
    {
        $lines = preg_split('/\R/', $content) ?: [];
        $output = [];

        foreach ($lines as $line) {
            $output[] = $line === '' ? '' : $indent . $line;
        }

        return implode("\n", $output);
    }

    /**
     * Check if a list item contains a checkbox input
     */
    protected function getDirectCheckboxInput(DOMElement $li): ?DOMElement
    {
        foreach ($li->childNodes as $child) {
            if (
                $child instanceof DOMElement
                && strtolower($child->tagName) === 'input'
                && $child->getAttribute('type') === 'checkbox'
            ) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Remove checkbox input from content when processing task list items
     */
    protected function processListItemContent(DOMElement $li, bool $isTaskList): string
    {
        $content = '';
        foreach ($li->childNodes as $child) {
            // Skip checkbox inputs in task lists
            if ($isTaskList && $child instanceof DOMElement) {
                if ($child->tagName === 'input' && $child->getAttribute('type') === 'checkbox') {
                    continue;
                }
            }
            $content .= $this->processNode($child);
        }

        return $content;
    }

    protected function processTable(DOMElement $node): string
    {
        $rows = [];
        $headerRow = null;
        $columnCount = 0;
        $captionText = '';
        $alignments = [];

        // Find caption element if present
        $captionElement = $this->findFirstDirectChildByTagName($node, 'caption');
        if ($captionElement instanceof DOMElement) {
            $captionText = trim($this->processChildren($captionElement));
        }

        // Find all rows
        $trElements = $this->getDirectTableRows($node);

        foreach ($trElements as $rowIndex => $tr) {
            $cells = [];
            $allCellsAreHeaders = true;

            $columnIndex = 0;
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement) {
                    $tag = strtolower($cell->tagName);
                    if ($tag === 'th' || $tag === 'td') {
                        // Get cell content with cell attributes
                        $cellContent = $this->serializeTableCellContent($cell);
                        $cellAttrs = $this->getElementAttributes($cell);
                        if ($cellAttrs !== '') {
                            // Cell attributes go after opening pipe: |{.class} content |
                            $cells[] = '{' . $cellAttrs . '} ' . $cellContent;
                        } else {
                            $cells[] = $cellContent;
                        }
                        if ($tag !== 'th') {
                            $allCellsAreHeaders = false;
                        }
                        if (!isset($alignments[$columnIndex])) {
                            $alignments[$columnIndex] = $this->extractTableCellAlignment($cell);
                        }
                        $columnIndex++;
                    }
                }
            }

            if ($cells) {
                $columnCount = max($columnCount, count($cells));

                // Get row attributes
                $rowAttrs = $this->getElementAttributes($tr);
                $rowAttrSuffix = $rowAttrs !== '' ? '{' . $rowAttrs . '}' : '';

                $row = '| ' . implode(' | ', $cells) . ' |' . $rowAttrSuffix;

                if ($rowIndex === 0 && $allCellsAreHeaders) {
                    $headerRow = $row;
                } else {
                    $rows[] = $row;
                }
            }
        }

        // Table-level attributes (excluding data-djot-col-widths which is for round-trip)
        $tableAttrs = $this->formatBlockAttributes($node, ['data-djot-col-widths']);
        $output = $tableAttrs . "\n";

        if ($headerRow !== null) {
            $output .= $headerRow . "\n";

            // Use original separator widths if available for round-trip
            $separator = [];
            $colWidthsAttr = $node->getAttribute('data-djot-col-widths');
            if ($colWidthsAttr !== '') {
                $colWidths = array_map('intval', explode(',', $colWidthsAttr));
                foreach ($colWidths as $width) {
                    // Use exact width from original for round-trip fidelity
                    $separator[] = $this->buildTableSeparator($width, $alignments[count($separator)] ?? TableCell::ALIGN_DEFAULT);
                }
                // Fill remaining columns with default width
                $separatorCount = count($separator);
                while ($separatorCount < $columnCount) {
                    $separator[] = $this->buildTableSeparator(3, $alignments[$separatorCount] ?? TableCell::ALIGN_DEFAULT);
                    $separatorCount++;
                }
            } else {
                for ($i = 0; $i < $columnCount; $i++) {
                    $separator[] = $this->buildTableSeparator(3, $alignments[$i] ?? TableCell::ALIGN_DEFAULT);
                }
            }

            $output .= '|' . implode('|', $separator) . '|' . "\n";
        }

        $output .= implode("\n", $rows) . "\n";

        // Add caption after table
        if ($captionText !== '') {
            $output .= $this->formatCaptionText($captionText);
        }

        return $output . "\n";
    }

    /**
     * @return list<\DOMElement>
     */
    protected function getDirectTableRows(DOMElement $table): array
    {
        $rows = [];

        foreach ($table->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;

                continue;
            }

            if (!in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                continue;
            }

            foreach ($child->childNodes as $row) {
                if ($row instanceof DOMElement && strtolower($row->tagName) === 'tr') {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    protected function serializeTableCellContent(DOMElement $cell): string
    {
        $hasBlockChildren = false;

        foreach ($cell->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), $this->blockElements, true)) {
                $hasBlockChildren = true;

                break;
            }
        }

        $content = $hasBlockChildren ? $this->processBlock($cell) : $this->processChildren($cell);
        $content = trim($content);

        $content = preg_replace('/\s+/', ' ', $content) ?? $content;

        return str_replace('|', '\|', $content);
    }

    protected function findFirstDirectChildByTagName(DOMElement $node, string $tagName): ?DOMElement
    {
        $tagName = strtolower($tagName);

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === $tagName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Get single block child element if div is a wrapper
     *
     * Returns the child element if:
     * - There is exactly one element child (ignoring whitespace text nodes)
     * - The child is a block-level element
     */
    protected function getSingleBlockChild(DOMElement $node): ?DOMElement
    {
        $elementChild = null;

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                // Allow whitespace-only text nodes
                if (trim($child->textContent) !== '') {
                    return null; // Has significant text content, not a wrapper
                }

                continue;
            }

            if ($child instanceof DOMElement) {
                if ($elementChild !== null) {
                    return null; // More than one element child
                }
                $elementChild = $child;
            }
        }

        // Check if the child is a block element
        if ($elementChild !== null) {
            $tag = strtolower($elementChild->tagName);
            if (in_array($tag, $this->blockElements, true)) {
                return $elementChild;
            }
        }

        return null;
    }

    protected function processDefinitionList(DOMElement $node): string
    {
        // Definition list level attributes
        $dlAttrs = $this->formatBlockAttributes($node);
        $output = $dlAttrs !== '' ? $dlAttrs : "\n";
        $lastWasTerm = false;
        $ddCount = 0;

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'dt') {
                    // Term: `: term` format
                    $term = $this->escapeBlockStart(trim($this->processChildren($child)));
                    // Indent continuation lines so the term (and the dd after it) stays in the list.
                    $output .= ': ' . str_replace("\n", "\n  ", $term) . "\n";
                    // dt attributes on next line
                    $dtAttrs = $this->getElementAttributes($child);
                    if ($dtAttrs !== '') {
                        $output .= '{' . $dtAttrs . "}\n";
                    }
                    $lastWasTerm = true;
                    $ddCount = 0;
                } elseif ($tag === 'dd') {
                    // Definition: indented content after blank line
                    if ($lastWasTerm) {
                        $output .= "\n";
                    } elseif ($ddCount > 0) {
                        // Multiple dd elements for same term - use continuation marker
                        $output .= ": +\n\n";
                    }
                    $content = trim($this->processChildren($child));
                    // Indent definition content
                    $lines = explode("\n", $content);
                    foreach ($lines as $line) {
                        $output .= '  ' . $line . "\n";
                    }
                    // Output dd attributes as last indented line (after content)
                    $ddAttrs = $this->getElementAttributes($child);
                    if ($ddAttrs !== '') {
                        $output .= '  {' . $ddAttrs . "}\n";
                    }
                    // Add blank line after dd for visual separation
                    $output .= "\n";
                    $lastWasTerm = false;
                    $ddCount++;
                }
            }
        }

        return $output . "\n";
    }

    protected function extractTableCellAlignment(DOMElement $cell): string
    {
        $style = $cell->getAttribute('style');
        if ($style !== '' && preg_match('/text-align\s*:\s*(left|right|center)\s*;?/i', $style, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return TableCell::ALIGN_DEFAULT;
    }

    protected function buildTableSeparator(int $width, string $alignment): string
    {
        // Width represents the number of dashes in the separator
        // For alignment markers, we add colons around the dashes
        // Minimum is 1 dash for center, 2 for others (Djot allows 2-dash separators)
        return match ($alignment) {
            TableCell::ALIGN_LEFT => ':' . str_repeat('-', max(2, $width)),
            TableCell::ALIGN_RIGHT => str_repeat('-', max(2, $width)) . ':',
            TableCell::ALIGN_CENTER => ':' . str_repeat('-', max(1, $width)) . ':',
            default => str_repeat('-', max(2, $width)),
        };
    }

    protected function processSpan(DOMElement $node): string
    {
        // Check for escaped text (round-trip support)
        if ($node->hasAttribute('data-djot-escaped')) {
            return '\\' . $node->textContent;
        }

        // Check for raw inline content (round-trip support). Only honor it for
        // trusted input: `data-djot-raw` is re-emitted verbatim as a raw inline
        // span (`` `...`{=html} ``), so a crafted attribute on untrusted HTML
        // could smuggle live markup. Untrusted input falls through to ordinary
        // span processing (getElementAttributes drops the data-djot-* attribute).
        if ($this->trustedRoundTrip && $node->hasAttribute('data-djot-raw')) {
            return $this->processRawInline($node);
        }

        $content = $this->processChildren($node);

        if ($node->hasAttribute('data-tag')) {
            $tag = $node->getAttribute('data-tag');
            if ($node->textContent === '#' . $tag) {
                return '#' . $tag;
            }
        }

        // Use getElementAttributes to get all attributes including data-*
        $attrs = $this->getElementAttributes($node);

        // If span has any attributes, convert to Djot span syntax
        if ($attrs !== '') {
            return '[' . $content . ']{' . $attrs . '}';
        }

        return $content;
    }

    /**
     * Process raw inline span (with data-djot-raw) for round-trip
     */
    protected function processRawInline(DOMElement $node): string
    {
        $format = $node->getAttribute('data-djot-raw');

        // For HTML format, get the innerHTML (raw HTML content)
        // For other formats, get the text content (was HTML-escaped)
        if ($format === 'html') {
            $content = $this->getInnerHtml($node);
        } else {
            $content = $node->textContent;
        }

        // Find the appropriate backtick fence
        $backticks = StringUtil::findSafeCodeFence($content, 1);

        return $backticks . $content . $backticks . '{=' . $format . '}';
    }

    protected function processRawHtmlInlineElement(DOMElement $node): string
    {
        $clone = $node->cloneNode(true);
        if ($clone instanceof DOMElement) {
            $this->stripDjotDataAttributes($clone);
        }

        $html = $clone instanceof DOMElement ? $clone->ownerDocument?->saveHTML($clone) : null;
        if (!is_string($html)) {
            $html = '';
        }

        $backticks = StringUtil::findSafeCodeFence($html, 1);

        return $backticks . $html . $backticks . '{=html}';
    }

    protected function linkRequiresRawHtmlFallback(DOMElement $node): bool
    {
        foreach ($node->childNodes as $child) {
            if (
                $child instanceof DOMElement
                && strtolower($child->tagName) === 'img'
                && $this->requiresRawImageFallback($child->getAttribute('alt'))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every label the input could use: reference attributes, and the alt, text
     * and href a collapsed or empty reference takes its label from.
     */
    protected function reserveReferenceLabels(DOMDocument $doc): void
    {
        $nodes = (new DOMXPath($doc))->query('//*[@data-djot-ref]');
        foreach ($nodes ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            foreach ([$node->getAttribute('data-djot-ref'), $node->getAttribute('alt'), $node->textContent, $node->getAttribute('href')] as $label) {
                $this->reservedReferenceLabels[strtolower(trim($label))] = true;
            }
        }
    }

    /**
     * ASCII letters and digits of the alt, with a numeric suffix when taken.
     */
    protected function generateReferenceLabel(string $alt): string
    {
        $base = substr((string)preg_replace('/[^A-Za-z0-9]+/', '', $alt), 0, 40);
        if ($base === '') {
            $base = 'image';
        }
        $key = strtolower($base);
        $n = $this->referenceLabelSuffixes[$key] ?? 1;
        $label = $n === 1 ? $base : $base . '-' . $n;
        while (isset($this->reservedReferenceLabels[strtolower($label)]) || isset($this->referenceDefinitions[$label])) {
            $label = $base . '-' . ++$n;
        }
        $this->referenceLabelSuffixes[$key] = $n + 1;
        $this->reservedReferenceLabels[strtolower($label)] = true;

        return $label;
    }

    protected function isSafeReferenceLabel(string $label): bool
    {
        return strpbrk($label, '[]\\') === false;
    }

    protected function stripDjotDataAttributes(DOMElement $node): void
    {
        $toRemove = [];
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            if (str_starts_with($attr->name, 'data-djot-')) {
                $toRemove[] = $attr->name;
            }
        }

        foreach ($toRemove as $name) {
            $node->removeAttribute($name);
        }

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $this->stripDjotDataAttributes($child);
            }
        }
    }

    /**
     * Process semantic HTML elements to Djot span syntax
     *
     * Converts semantic HTML inline elements to Djot span syntax
     * for round-trip support with SemanticSpanExtension.
     *
     * @param \DOMElement $node The semantic element
     * @param string $type The element type (kbd, dfn, abbr, samp, var)
     */
    protected function processSemanticSpan(DOMElement $node, string $type): string
    {
        $content = $this->processChildren($node);

        // Preserve definition-based abbreviations when the round-trip template
        // already restored the matching abbreviation definition.
        if ($type === 'abbr') {
            $title = $node->getAttribute('title');
            if (($this->abbreviationMap[$content] ?? null) === $title) {
                return $content;
            }
        }

        // Build attribute parts
        $attrParts = [];

        // For abbr and dfn, the title attribute becomes the attribute value
        $title = $node->getAttribute('title');
        if ($title !== '' && ($type === 'abbr' || $type === 'dfn')) {
            // Escape quotes and backslashes in title
            $escapedTitle = str_replace(['\\', '"'], ['\\\\', '\\"'], $title);
            $attrParts[] = $type . '="' . $escapedTitle . '"';
        } else {
            // For kbd or title-less dfn/abbr, use the attribute name as a flag.
            $attrParts[] = $type;
        }

        // Add any other attributes (id, class, data-*)
        $otherAttrs = $this->getElementAttributes($node, ['title']);
        if ($otherAttrs !== '') {
            $attrParts[] = $otherAttrs;
        }

        return '[' . $content . ']{' . implode(' ', $attrParts) . '}';
    }

    /**
     * Process inline quote element to Djot
     *
     * Converts <q> to quoted text. If the q element has a cite attribute,
     * it's preserved as an attribute on a span.
     */
    protected function processInlineQuote(DOMElement $node): string
    {
        $depth = $this->inlineQuoteDepth++;
        $content = $this->processChildren($node);
        $this->inlineQuoteDepth--;
        $content = preg_replace('/(?<!\\\\)"/', '\\"', $content) ?? $content;
        $quoted = $depth % 2 === 0
            ? "\u{201C}" . $content . "\u{201D}"
            : "\u{2018}" . $content . "\u{2019}";

        // If there's a cite attribute, wrap in span with the attribute
        $cite = $node->getAttribute('cite');
        if ($cite !== '') {
            $escapedCite = str_replace(['\\', '"'], ['\\\\', '\\"'], $cite);

            return '[' . $quoted . ']{cite="' . $escapedCite . '"}';
        }

        return $quoted;
    }

    /**
     * Get the innerHTML of an element
     */
    protected function getInnerHtml(DOMElement $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $node->ownerDocument?->saveHTML($child) ?? '';
        }

        return $html;
    }

    protected function processFigure(DOMElement $node): string
    {
        $output = "\n";

        // Find img, blockquote, and figcaption
        $img = $this->findFirstDirectChildByTagName($node, 'img');
        $blockquote = $this->findFirstDirectChildByTagName($node, 'blockquote');
        $caption = $this->findFirstDirectChildByTagName($node, 'figcaption');

        if ($this->hasOnlySupportedFigureContent($node) && $img instanceof DOMElement) {
            $output .= $this->processImage($img) . "\n";
        } elseif ($this->hasOnlySupportedFigureContent($node) && $blockquote instanceof DOMElement) {
            $output .= $this->processBlockquote($blockquote);
            // Remove the trailing blank line since caption follows immediately
            $output = rtrim($output) . "\n";
        } else {
            return $this->processGenericFigureContent($node);
        }

        if ($caption instanceof DOMElement) {
            $output .= $this->formatCaptionText(trim($this->processChildren($caption)));
        }

        return $output . "\n\n";
    }

    protected function hasOnlySupportedFigureContent(DOMElement $node): bool
    {
        $contentChildren = [];
        foreach ($node->childNodes as $child) {
            if (!($child instanceof DOMElement)) {
                if (trim($child->textContent) !== '') {
                    return false;
                }

                continue;
            }

            if (strtolower($child->tagName) === 'figcaption') {
                continue;
            }

            $contentChildren[] = strtolower($child->tagName);
        }

        if (count($contentChildren) !== 1) {
            return false;
        }

        return in_array($contentChildren[0], ['img', 'blockquote'], true);
    }

    protected function processGenericFigureContent(DOMElement $node): string
    {
        $output = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'figcaption') {
                $captionText = trim($this->processChildren($child));
                if ($captionText !== '') {
                    $output .= $captionText . "\n\n";
                }

                continue;
            }

            $output .= $this->processNode($child);
        }

        return $output;
    }

    /**
     * Format element attributes as Djot block attribute syntax.
     * Returns empty string if no relevant attributes.
     *
     * @param \DOMElement $node The element to extract attributes from
     * @param array<string> $skipAttrs Additional attributes to skip for this element
     *
     * @return string Djot attribute block like "{#id .class key=value}\n" or ""
     */
    protected function formatBlockAttributes(DOMElement $node, array $skipAttrs = []): string
    {
        $attrs = $this->getElementAttributes($node, $skipAttrs);
        if (!$attrs) {
            return '';
        }

        return '{' . $attrs . "}\n";
    }

    /**
     * Format element attributes as Djot inline attribute syntax.
     * Returns empty string if no relevant attributes.
     *
     * @param \DOMElement $node The element to extract attributes from
     * @param array<string> $skipAttrs Additional attributes to skip for this element
     *
     * @return string Djot inline attributes like "{#id .class}" or ""
     */
    protected function formatInlineAttributes(DOMElement $node, array $skipAttrs = []): string
    {
        $attrs = $this->getElementAttributes($node, $skipAttrs);
        if (!$attrs) {
            return '';
        }

        return '{' . $attrs . '}';
    }

    /**
     * Extract and format attributes from a DOM element.
     *
     * @param \DOMElement $node The element to extract attributes from
     * @param array<string> $skipAttrs Additional attributes to skip
     *
     * @return string Formatted attributes (without braces) or empty string
     */
    protected function getElementAttributes(DOMElement $node, array $skipAttrs = []): string
    {
        $parts = [];
        $allSkip = array_merge($this->skipAttributes, $skipAttrs);

        // Process id first
        $id = $node->getAttribute('id');
        if ($id !== '') {
            $parts[] = '#' . $id;
        }

        // Process class (if not skipped)
        if (!in_array('class', $allSkip, true)) {
            $class = $node->getAttribute('class');
            if ($class !== '') {
                $classes = preg_split('/\s+/', trim($class));
                if ($classes) {
                    foreach ($classes as $c) {
                        if ($c !== '') {
                            $parts[] = '.' . $c;
                        }
                    }
                }
            }
        }

        // Process other attributes
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;

            // Skip already processed and skip-list attributes
            if ($name === 'id' || $name === 'class') {
                continue;
            }
            if (in_array($name, $allSkip, true)) {
                continue;
            }
            if (str_starts_with($name, 'data-djot-')) {
                continue;
            }

            $value = $attr->value;
            if ($value === '') {
                // Boolean attribute
                $parts[] = $name;
            } else {
                $parts[] = $name . '=' . $this->quoteAttributeValue($value);
            }
        }

        return implode(' ', $parts);
    }

    protected function formatCaptionText(string $captionText): string
    {
        $lines = preg_split('/\R/', $captionText) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            return '';
        }

        $firstLine = array_shift($lines);
        $output = '^ ' . $firstLine . "\n";

        foreach ($lines as $line) {
            $output .= $line . "\n";
        }

        return $output;
    }

    protected function convertInlineFragmentToDjot(string $html): string
    {
        // Propagate the trust setting so a trusted round-trip parent keeps
        // honoring inner round-trip attributes in the recursive sub-conversion
        // (and an untrusted parent keeps ignoring them).
        $converter = new self($this->trustedRoundTrip);
        $converter->preserveTextWhitespace = true;
        // Labels generated in the fragment are the document's: unique, and defined at its end.
        $converter->reservedReferenceLabels = &$this->reservedReferenceLabels;
        $converter->referenceLabelSuffixes = &$this->referenceLabelSuffixes;
        $converter->generatedReferenceLabels = &$this->generatedReferenceLabels;
        $converter->generatedReferenceDefinitions = &$this->generatedReferenceDefinitions;

        $doc = $this->loadHtml('<?xml encoding="UTF-8"><span>', $html, '</span>');

        $root = $doc->documentElement;
        if (!$root instanceof DOMElement) {
            return '';
        }

        return $converter->processChildren($root);
    }

    protected function isInlineOnlyEndnotesSection(DOMElement $node): bool
    {
        if ($node->getAttribute('role') !== 'doc-endnotes') {
            return false;
        }

        $ol = $this->findFirstDirectChildByTagName($node, 'ol');
        if (!$ol instanceof DOMElement) {
            return false;
        }

        $listItems = $this->getDirectChildElementsByTagName($ol, 'li');
        if ($listItems === []) {
            return false;
        }

        foreach ($listItems as $listItem) {
            if (!$listItem->hasAttribute('data-djot-inline-footnote')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Process the footnotes endnotes section and extract definitions
     */
    protected function processEndnotesSection(DOMElement $node): string
    {
        // Find the <ol> containing footnote definitions
        $ol = $this->findFirstDirectChildByTagName($node, 'ol');
        if (!$ol instanceof DOMElement) {
            return '';
        }

        // Process each <li> footnote definition
        $listItems = $this->getDirectChildElementsByTagName($ol, 'li');
        foreach ($listItems as $li) {
            // Skip inline footnotes (handled separately)
            if ($li->hasAttribute('data-djot-inline-footnote')) {
                continue;
            }

            // Get footnote label from data attribute
            $label = $li->getAttribute('data-djot-footnote-label');
            if ($label === '') {
                // Fallback: extract from id attribute (fn1 -> 1)
                $id = $li->getAttribute('id');
                if (str_starts_with($id, 'fn')) {
                    $label = substr($id, 2);
                } else {
                    continue;
                }
            }

            // Extract content, removing the backlink
            $content = $this->processFootnoteContent($li);
            if ($content !== '') {
                $this->footnoteDefinitions[$label] = $content;
            }
        }

        // Return empty - footnote definitions are appended at the end
        return '';
    }

    /**
     * @return list<\DOMElement>
     */
    protected function getDirectChildElementsByTagName(DOMElement $node, string $tagName): array
    {
        $matches = [];
        $tagName = strtolower($tagName);

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === $tagName) {
                $matches[] = $child;
            }
        }

        return $matches;
    }

    /**
     * Process footnote content, removing backlinks
     */
    protected function processFootnoteContent(DOMElement $li): string
    {
        // Clone the node so we can remove backlinks without affecting the original
        $clone = $li->cloneNode(true);

        // Remove all backlink elements
        $ownerDocument = $clone->ownerDocument;
        if ($ownerDocument !== null) {
            $xpath = new DOMXPath($ownerDocument);
            /** @var \DOMNodeList<\DOMElement> $backlinks */
            $backlinks = $xpath->query('.//a[@role="doc-backlink"]', $clone);
            foreach ($backlinks as $backlink) {
                $backlink->parentNode?->removeChild($backlink);
            }
        }

        // Process the remaining content
        $content = trim($this->processBlock($clone));

        return $content;
    }

    protected function formatFootnoteDefinition(string|int $label, string $content): string
    {
        $lines = explode("\n", $content);
        $firstLine = $lines[0];
        $lines = array_slice($lines, 1);
        $formatted = '[^' . $label . ']: ' . $firstLine;

        foreach ($lines as $line) {
            $formatted .= "\n  " . $line;
        }

        return $formatted;
    }

    protected function escapeLinkOrImageLabel(string $text): string
    {
        return str_replace(
            ['\\', '[', ']'],
            ['\\\\', '\[', '\]'],
            $text,
        );
    }

    /**
     * Alt text is plain text: every ASCII punctuation character is escaped, so no
     * inline syntax (symbols, smart punctuation, code, math) forms, and other
     * characters stay literal. A newline would end up as a break in the label.
     */
    protected function escapeImageAlt(string $alt): string
    {
        $alt = str_replace(["\r\n", "\r", "\n"], ' ', $alt);

        return (string)preg_replace('/[!-\/:-@\[-`{-~]/', '\\\\$0', $alt);
    }

    /**
     * Escape text extracted from HTML so Djot-significant characters survive as
     * literal text on the next Djot parse.
     *
     * HTML that originates outside Djot (WYSIWYG editors, CMS exports, pasted
     * content) routinely carries characters such as `*`, `_`, `[` or a leading
     * `-` as ordinary prose. Without escaping, the round-trip Djot would re-parse
     * them as emphasis, links or list markers and silently change the document.
     */
    protected function escapeDjotText(string $text, bool $atLineStart): string
    {
        // `]` is escaped alongside `[` so that a literal bracket in text never
        // closes an enclosing link/span label early on the next parse. Structural
        // `]` emitted by child-element processors is not text and is unaffected.
        // `}` too: after a quote it forms a forced closer (`"}`) that eats the brace.
        $escaped = preg_replace('/[\\\\`*\[\]{}~^<]/', '\\\\$0', $text) ?? $text;
        $firstPunctuation = true;
        $escaped = preg_replace_callback(
            '/\x{2014}|\x{2013}|\x{2026}|---|--|\.\.\./u',
            static function (array $match) use ($atLineStart, &$firstPunctuation, $escaped): string {
                $isLeading = $atLineStart && $firstPunctuation && str_starts_with($escaped, $match[0]);
                $firstPunctuation = false;

                return match ($match[0]) {
                    "\u{2014}" => $isLeading ? "\u{2014}" : '---',
                    "\u{2013}" => $isLeading ? "\u{2013}" : '--',
                    "\u{2026}" => '...',
                    '---' => '\-\-\-',
                    '--' => '\-\-',
                    default => '\.\.\.',
                };
            },
            $escaped,
        ) ?? $escaped;

        // Djot emphasis works intraword (`snake_case_names` parses as
        // snake<em>case</em>names), so every `_` is escaped.
        $escaped = str_replace('_', '\\_', $escaped);

        if ($atLineStart) {
            $escaped = $this->escapeLeadingBlockMarker($escaped);
        }

        return $escaped;
    }

    /**
     * Keep the content of a paragraph or definition term from opening a block.
     *
     * Text nodes are escaped one by one, so the trimmed, joined content can still
     * start a block; generated inline syntax (a `#tag`) must stay as it is.
     */
    protected function escapeBlockStart(string $term): string
    {
        if (preg_match('/^(?:[-*][ \t]*){3,}$/', $term) === 1) {
            // Hyphen runs here are generated dashes: write them as the dash characters.
            // Same split as smart dashes: all em, else all en, else ems then ens.
            $neutral = preg_replace_callback('/-+/', static function (array $run): string {
                $n = strlen($run[0]);
                if ($n === 1) {
                    return '\\-';
                }
                if ($n % 3 === 0) {
                    return str_repeat("\u{2014}", intdiv($n, 3));
                }
                if ($n % 2 === 0) {
                    return str_repeat("\u{2013}", intdiv($n, 2));
                }
                $ens = $n % 3 === 2 ? 1 : 2;

                return str_repeat("\u{2014}", intdiv($n - 2 * $ens, 3)) . str_repeat("\u{2013}", $ens);
            }, $term) ?? $term;

            return $neutral === $term ? '\\' . $term : $neutral;
        }
        if (str_starts_with($term, '|') || preg_match('/^[*+-](?:[ \t]|$)/', $term) === 1) {
            return '\\' . $term;
        }
        if (preg_match('/^(?:#{1,6}(?:[ \t]|$)|>(?:[ \t]|$)|:(?:[ \t]|$|::))/', $term) === 1) {
            return '\\' . $term;
        }
        $marker = '(?:\d+|[A-Za-z]|[ivxlcdmIVXLCDM]+)';
        if (preg_match('/^(?:' . $marker . '[.)]|\(' . $marker . '\))(?:\s|$)/', $term) === 1) {
            return $this->escapeLeadingBlockMarker($term);
        }

        return $term;
    }

    /**
     * Escape a leading block-level marker so a paragraph that happens to begin
     * with `-`, `+`, `#`, `>`, `:` or `1.` is not re-parsed as a list, heading,
     * blockquote, definition list or fenced div.
     *
     * Runs after inline escaping, so a leading inline marker (for example `*`)
     * has already been neutralized and is no longer a block concern here.
     */
    protected function escapeLeadingBlockMarker(string $text): string
    {
        if (preg_match('/^(\d+|[A-Za-z]|[ivxlcdmIVXLCDM]+)[.)](\s|$)/', $text, $matches) === 1) {
            return $matches[1] . '\\' . substr($text, strlen($matches[1]));
        }

        // `(1) x` and `(a) x` open lists.
        if (preg_match('/^\((?:\d+|[A-Za-z]|[ivxlcdmIVXLCDM]+)\)(?:\s|$)/', $text) === 1) {
            return '\\' . $text;
        }

        // A leading colon opens a definition-list item (`: term`) and a run of
        // three or more opens a fenced div (`::: name`); escaping the first
        // colon neutralizes both.
        if (preg_match('/^[-+#>:]/', $text) === 1) {
            return '\\' . $text;
        }

        return $text;
    }

    /**
     * Determine whether a text node begins a Djot line at column zero, where a
     * leading block marker would be significant. True only for the first inline
     * child of a block container that renders its content flush left.
     */
    protected function isBlockLineStart(DOMText $node): bool
    {
        // Walk up through inline wrappers (`<span>`, `<em>`, ...): pasted HTML
        // often opens a paragraph with `<span>- x</span>`, where the marker is
        // still at column zero once the wrapper produces no leading syntax.
        $current = $node;
        while (true) {
            if ($current->previousSibling !== null) {
                return false;
            }

            $parent = $current->parentNode;
            if (!$parent instanceof DOMElement) {
                return false;
            }

            $tag = strtolower($parent->tagName);
            if (!$this->isInlineWrapperTag($tag)) {
                // First non-inline ancestor: a line start only if it lays its
                // content out flush left (paragraph, list item, ...), not a
                // heading or table cell whose Djot syntax prefixes the content.
                return in_array($tag, [
                    'p', 'li', 'dd', 'dt', 'div', 'section', 'blockquote',
                    'article', 'main', 'aside', 'header', 'footer', 'figcaption',
                ], true);
            }

            $current = $parent;
        }
    }

    protected function isInlineWrapperTag(string $tag): bool
    {
        return in_array($tag, [
            'span', 'a', 'em', 'strong', 'b', 'i', 'u', 's', 'strike', 'del',
            'ins', 'mark', 'sub', 'sup', 'small', 'kbd', 'code', 'samp', 'var',
            'dfn', 'abbr', 'q', 'cite', 'time', 'bdi', 'bdo', 'label', 'font',
        ], true);
    }

    protected function requiresRawImageFallback(string $alt): bool
    {
        // The raw-HTML fallback re-emits the original element verbatim (a
        // `{=html}` block), so untrusted HTML could smuggle live script /
        // event handlers (`<img onerror=...>`) through it. Only trusted input
        // may use it; otherwise fall through to safe `![alt](src)` processing.
        if (!$this->trustedRoundTrip) {
            return false;
        }

        return strpbrk($alt, '[]\\') !== false;
    }

    protected function cleanup(string $djot): string
    {
        // Remove leading whitespace from lines (except in code blocks and indented content)
        $lines = explode("\n", $djot);
        $inCodeBlock = false;
        $inDefinitionList = false;
        $inList = false;
        $inFootnote = false;
        $result = [];

        foreach ($lines as $line) {
            // Track code blocks
            if (str_starts_with(trim($line), '```')) {
                $inCodeBlock = !$inCodeBlock;
                $result[] = $line;

                continue;
            }

            if ($inCodeBlock) {
                $result[] = $line;

                continue;
            }

            if (preg_match('/^\[\^[^\]]+\]:\s*/', $line) === 1) {
                $result[] = $line;
                $inDefinitionList = false;
                $inList = false;
                $inFootnote = true;

                continue;
            }

            // Track definition lists (`: term` starts one)
            if (str_starts_with($line, ': ')) {
                $inDefinitionList = true;
                $inList = false;
                $inFootnote = false;
                $result[] = $line;

                continue;
            }

            // Preserve indentation for list items and track list context
            if (preg_match('/^(\s*)([-*+]|\d+\.)\s/', $line, $m)) {
                $result[] = $line;
                $inDefinitionList = false;
                $inList = true;
                $inFootnote = false;

                continue;
            }

            // Preserve indented attribute blocks after list items (li attributes)
            if ($inList && preg_match('/^\s+\{[^{}]+\}\s*$/', $line)) {
                $result[] = $line;

                continue;
            }

            // Preserve indented continuation lines inside list items
            if ($inList && preg_match('/^\s{2,}\S/', $line)) {
                $result[] = $line;

                continue;
            }

            // Preserve indentation for definition content (indented lines after `: term`)
            if ($inDefinitionList && preg_match('/^  /', $line)) {
                $result[] = $line;

                continue;
            }

            // Preserve standalone attribute blocks in definition lists (dt/dd attributes)
            if ($inDefinitionList && preg_match('/^\{[^{}]+\}\s*$/', $line)) {
                $result[] = $line;

                continue;
            }

            if ($inFootnote && preg_match('/^\s{2,}\S/', $line)) {
                $result[] = $line;

                continue;
            }

            // Blank line (or whitespace-only line) ends definition list context but not list context
            if (trim($line) === '') {
                $result[] = $inFootnote ? '  ' : ''; // Normalize to empty string unless footnote continuation needs indentation

                continue;
            }

            // Regular line - trim leading whitespace and reset contexts
            $result[] = ltrim($line);
            $inDefinitionList = false;
            $inList = false;
            $inFootnote = false;
        }

        $djot = implode("\n", $result);

        // Normalize multiple blank lines to max 2 (must run after line processing)
        $djot = preg_replace("/\n{3,}/", "\n\n", $djot) ?? $djot;

        // Remove leading/trailing whitespace
        $djot = trim($djot);

        return $djot . "\n";
    }
}
