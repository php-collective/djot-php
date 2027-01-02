<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\Node\Block\TableCell;
use Djot\Parser\Utility\AttributeParser;
use Djot\Renderer\HeadingIdTracker;
use Djot\Util\StringUtil;
use DOMAttr;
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
     * Not `\R`, which also matches the byte 0x85 inside UTF-8 characters
     *
     * @var string
     */
    protected const LINE_END = '/\r\n|[\r\n]/';

    /**
     * Elements whose content is no flow of blocks and inline text
     *
     * @var array<string>
     */
    protected const OPAQUE_ELEMENTS = [
        'pre', 'code', 'script', 'style', 'noscript', 'template', 'textarea', 'select', 'svg', 'math',
        'head',
        'picture', 'video', 'audio', 'object', 'iframe', 'canvas', 'ruby',
    ];

    /**
     * Nesting depth past which imported HTML is flattened to text, well below libxml's limit of 256.
     *
     * @var int
     */
    protected const MAX_HTML_DEPTH = 128;

    /**
     * @var int
     */
    protected const MAX_ATTRIBUTES = 1000;

    /**
     * Code block content, kept out of the text until cleanup() is done. Each block
     * stands as a `\x01<nonce><index>\x01` line; the nonce is random per call so
     * input text cannot forge one.
     *
     * @var list<string>
     */
    protected array $codeBlocks = [];

    /**
     * The longest div fence in a stored source, by its index in `$codeBlocks`.
     *
     * @var array<int, int>
     */
    private array $storedDivFences = [];

    protected string $codeBlockNonce = '';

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
     * Collected footnote definitions for round-trip support
     * Maps footnote label => content
     *
     * @var array<string, string>
     */
    protected array $footnoteDefinitions = [];

    /**
     * Footnote label => label written to Djot, for labels Djot cannot hold as they are.
     *
     * @var array<string>
     */
    private array $footnoteLabels = [];

    /**
     * Labels in use, with the last number added to make another one of that name unique.
     *
     * @var array<int>
     */
    private array $usedFootnoteLabels = [];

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
        $this->footnoteDefinitions = [];
        $this->codeBlocks = [];
        $this->storedDivFences = [];
        $this->codeBlockNonce = bin2hex(random_bytes(8));
        $this->abbreviationDefinitions = [];
        $this->abbreviationMap = [];

        $html = $this->escapeTextareaMarkup($this->cleanInput($html));

        // Wrap in root element if needed
        if (!preg_match('/<(html|body|div)[^>]*>/i', $html)) {
            // Without an end tag, which an unclosed textarea would take as text.
            $html = '<div>' . $html;
        }

        $doc = $this->loadHtml('<?xml encoding="UTF-8">', $html, '');

        $this->reserveFootnoteLabels($doc);

        // Extract abbreviation definitions from template element (round-trip support)
        $this->extractAbbreviationDefinitions($doc);
        $this->moveStrayContent($doc);
        $this->splitInlineAroundBlocks($doc);

        $djot = $this->processBlock($doc);

        // Prepend abbreviation definitions at the start
        if ($this->abbreviationDefinitions !== []) {
            $abbrevs = implode("\n", $this->abbreviationDefinitions) . "\n\n";
            $djot = $abbrevs . $djot;
        }

        // Append reference definitions collected during conversion
        if ($this->referenceDefinitions !== []) {
            // Ensure blank line before reference definitions
            $refs = "\n\n";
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

        return $this->restoreAttributeLineBreaks($this->restoreCodeBlocks($djot));
    }

    /**
     * Remove what makes libxml drop the rest of the document or take quadratic time.
     */
    protected function cleanInput(string $html): string
    {
        $html = str_replace(["\0", "\u{FFFE}", "\u{FFFF}"], '', $html);
        $html = $this->decodeDeclaredCharset($html);
        if (preg_match('//u', $html) !== 1) {
            // Read invalid bytes as ISO-8859-1, as libxml does in text.
            $html = (string)preg_replace_callback(
                '/(?:[\x00-\x7F]++|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
                . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++(*SKIP)(*FAIL)|[\x80-\xFF]/',
                $this->decodeLatin1Byte(...),
                $html,
            );
        }

        // A tag this long is no real markup; the attributes past the limit are dropped.
        return preg_replace_callback(
            '/<[a-z](?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+/i',
            static function (array $match): string {
                if (strlen($match[0]) < 2 * self::MAX_ATTRIBUTES) {
                    return $match[0];
                }
                $attribute = '/[\s\/]++[^\s\/=]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\']++))?+/';
                $count = preg_match_all($attribute, $match[0], $attributes, PREG_OFFSET_CAPTURE);

                return $count > self::MAX_ATTRIBUTES ? substr($match[0], 0, $attributes[0][self::MAX_ATTRIBUTES][1]) : $match[0];
            },
            $html,
        ) ?? $html;
    }

    /**
     * Read the charset of a `<meta>` here, since libxml follows it only before 2.14.
     */
    protected function decodeDeclaredCharset(string $html): string
    {
        if (stripos($html, '<meta') === false || stripos($html, 'charset') === false) {
            return $html;
        }

        $charset = null;
        $renamed = $this->replaceMarkup($html, static function (array $match) use (&$charset): string {
            $attribute = '/[\s\/]++([^\s\/=>]++)(?:\s*+=\s*+("[^"]*+"|\'[^\']*+\'|[^\s"\'>]++))?+/';
            if (preg_match('/^<meta[\s\/]/i', $match[0]) !== 1 || !preg_match_all($attribute, $match[0], $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                return $match[0];
            }
            $values = [];
            foreach ($found as $set) {
                $values += [strtolower($set[1][0]) => $set[2] ?? ['', 0]];
            }
            $text = static fn (string $name): string => html_entity_decode(trim($values[$name][0] ?? '', '"\''), ENT_QUOTES | ENT_HTML5);
            $source = isset($values['charset']) ? 'charset' : 'content';
            $pattern = $source === 'charset' ? '/^[\s"\']*+\K[\w:.-]++/' : '/charset\s*+=\s*+["\']?+\s*+\K[\w:.-]++/i';
            if (
                ($source === 'content' && strtolower(trim($text('http-equiv'))) !== 'content-type')
                || preg_match($pattern, $text($source), $declared) !== 1
            ) {
                return $match[0];
            }
            $charset ??= $declared[0];
            $value = $source === 'charset' ? '"utf-8"' : '"text/html; charset=utf-8"';

            return substr_replace($match[0], $value, $values[$source][1], strlen($values[$source][0]));
        });
        if ($charset === null || preg_match('/^utf-?8$/i', $charset) === 1) {
            return $renamed;
        }

        // Valid UTF-8 is no other charset, except for the 7-bit ones that switch with an escape byte.
        $isEscaped = preg_match('/^(?:cs)?iso-?2022/i', $charset) === 1 && str_contains($html, "\x1B");
        if (!$isEscaped && preg_match('//u', $html) === 1) {
            return $renamed;
        }
        $decoded = function_exists('iconv') ? @iconv($charset, 'UTF-8', $renamed) : false;
        if ($decoded === false && preg_match('/^(?:iso-?8859-?1|latin-?1)$/i', $charset) === 1) {
            return (string)preg_replace_callback('/[\x80-\xFF]/', $this->decodeLatin1Byte(...), $renamed);
        }

        return $decoded === false ? $renamed : $decoded;
    }

    /**
     * @param array<int, string> $match
     */
    protected function decodeLatin1Byte(array $match): string
    {
        return chr(0xC0 | ord($match[0]) >> 6) . chr(0x80 | ord($match[0]) & 0x3F);
    }

    /**
     * Put content where Djot can hold it: what sits in a table outside its cells goes before the table, as in
     * browsers, and what sits in a definition list outside its terms and descriptions into a description.
     */
    protected function moveStrayContent(DOMDocument $doc): void
    {
        $xpath = new DOMXPath($doc);
        $found = $xpath->query('//table|//thead|//tbody|//tfoot|//tr|//dl');
        foreach ($found === false ? [] : iterator_to_array($found) as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if (strtolower($node->tagName) === 'dl') {
                $this->moveIntoDescriptions($node);
            } else {
                $this->moveBeforeTable($node);
            }
        }
    }

    protected function moveBeforeTable(DOMElement $node): void
    {
        $table = $node;
        while ($table instanceof DOMElement && strtolower($table->tagName) !== 'table') {
            $table = $table->parentNode;
        }
        if (!$table instanceof DOMElement) {
            return;
        }
        $parts = ['caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th'];
        $this->unwrapAround($node, $parts);
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($this->isStray($child, $parts)) {
                $table->parentNode?->insertBefore($child, $table);
            }
        }
    }

    protected function moveIntoDescriptions(DOMElement $list): void
    {
        $this->unwrapAround($list, ['dt', 'dd']);
        $description = null;
        foreach (iterator_to_array($list->childNodes) as $child) {
            $tag = $child instanceof DOMElement ? strtolower($child->tagName) : '';
            if ($this->isStray($child, ['dt', 'dd'])) {
                if (trim($child->textContent) === '' && !($child instanceof DOMElement && ($tag === 'img' || $child->getElementsByTagName('img')->length > 0))) {
                    continue;
                }
                $description ??= $this->insertDescription($list, $child);
                $description?->appendChild($child);
            } elseif ($tag !== '') {
                $description = null;
            }
            if ($tag !== 'dt') {
                continue;
            }
            // A term is one line of text.
            foreach (iterator_to_array($child->childNodes) as $content) {
                $isBlock = $content instanceof DOMElement
                    && in_array(strtolower($content->tagName), ['ul', 'ol', 'dl', 'table', 'blockquote', 'pre', 'figure'], true);
                if ($description === null && $isBlock) {
                    $description = $this->insertDescription($list, $child->nextSibling);
                }
                $description?->appendChild($content);
            }
        }
    }

    protected function insertDescription(DOMElement $list, ?DOMNode $before): ?DOMElement
    {
        $description = $list->ownerDocument?->createElement('dd') ?: null;
        if ($description !== null) {
            $list->insertBefore($description, $before);
        }

        return $description;
    }

    /**
     * Take away a `<form>` around rows, or a `<div>` around a term and its description.
     *
     * @param \DOMElement $node
     * @param array<string> $parts
     */
    protected function unwrapAround(DOMElement $node, array $parts): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if (!$child instanceof DOMElement || !$this->isStray($child, $parts)) {
                continue;
            }
            foreach ($child->childNodes as $inner) {
                if ($inner instanceof DOMElement && in_array(strtolower($inner->tagName), $parts, true)) {
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);

                    break;
                }
            }
        }
    }

    /**
     * @param \DOMNode $node
     * @param array<string> $parts
     */
    protected function isStray(DOMNode $node, array $parts): bool
    {
        return $node instanceof DOMElement
            ? !in_array(strtolower($node->tagName), [...$parts, 'script', 'style', 'noscript', 'template'], true)
            : $node instanceof DOMText && trim($node->textContent) !== '';
    }

    /**
     * Turn `<a><h2>T</h2><p>p</p></a>` into `<h2><a>T</a></h2><p><a>p</a></p>`, for every inline element:
     * Djot has no inline markup around blocks.
     *
     * @return bool Whether $node is or holds a block
     */
    protected function splitInlineAroundBlocks(DOMNode $node): bool
    {
        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        if (in_array($tag, self::OPAQUE_ELEMENTS, true)) {
            return $tag === 'pre';
        }
        $holdsBlock = false;
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $holdsBlock = $this->splitInlineAroundBlocks($child) || $holdsBlock;
            }
        }
        if ($tag === '' || $this->isBlockTag($tag)) {
            return $holdsBlock || $tag !== '';
        }
        $parent = $node->parentNode;
        if (!$holdsBlock || $parent === null) {
            return $holdsBlock;
        }
        foreach ($node->attributes as $attribute) {
            if (str_starts_with($attribute->name, 'data-djot-')) {
                return true;
            }
        }
        $wrapper = $node->cloneNode(false);
        $isWrapped = $wrapper instanceof DOMElement && $this->wrapInlineRuns($node, $wrapper);
        // Code cannot be a link, so the link follows it with its URL as the text.
        $link = !$isWrapped && $tag === 'a' && $wrapper instanceof DOMElement && trim($wrapper->getAttribute('href')) !== ''
            && $this->holdsPreformattedText($node) ? $wrapper : null;
        while ($node->firstChild !== null) {
            $parent->insertBefore($node->firstChild, $node);
        }
        $paragraph = $link === null ? null : $node->ownerDocument?->createElement('p');
        if ($link !== null && $paragraph instanceof DOMElement) {
            $link->appendChild(new DOMText(trim($link->getAttribute('href'))));
            $paragraph->appendChild($link);
            $parent->insertBefore($paragraph, $node);
        }
        $parent->removeChild($node);

        return true;
    }

    protected function holdsPreformattedText(DOMElement $node): bool
    {
        foreach ($node->getElementsByTagName('pre') as $pre) {
            if (trim($pre->textContent) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Put a copy of $wrapper around each run of inline content in $node, inside its blocks.
     *
     * @return bool Whether there was any
     */
    protected function wrapInlineRuns(DOMElement $node, DOMElement $wrapper): bool
    {
        $isWrapped = false;
        $run = [];
        foreach (iterator_to_array($node->childNodes) as $child) {
            $tag = $child instanceof DOMElement ? strtolower($child->tagName) : '';
            if (!$this->isBlockTag($tag) && !in_array($tag, ['pre', 'script', 'style', 'template'], true)) {
                $run[] = $child;

                continue;
            }
            $isWrapped = $this->wrapRun($run, $wrapper) || $isWrapped;
            $run = [];
            if ($child instanceof DOMElement && !in_array($tag, self::OPAQUE_ELEMENTS, true)) {
                $isWrapped = $this->wrapInlineRuns($child, $wrapper) || $isWrapped;
            }
        }

        return $this->wrapRun($run, $wrapper) || $isWrapped;
    }

    /**
     * @param array<\DOMNode> $run
     * @param \DOMElement $wrapper
     */
    protected function wrapRun(array $run, DOMElement $wrapper): bool
    {
        // An empty link would show its URL.
        $hasContent = false;
        foreach ($run as $child) {
            $hasContent = $hasContent
                || ($child instanceof DOMText && trim($child->textContent) !== '')
                || ($child instanceof DOMElement && (trim($child->textContent) !== '' || $child->tagName === 'img' || $child->getElementsByTagName('img')->length > 0));
        }
        $copy = $wrapper->cloneNode(false);
        if (!$hasContent || !$copy instanceof DOMElement) {
            return false;
        }
        $run[0]->parentNode?->insertBefore($copy, $run[0]);
        foreach ($run as $child) {
            $copy->appendChild($child);
        }
        // An ID names one element.
        $wrapper->removeAttribute('id');

        return true;
    }

    protected function isBlockTag(string $tag): bool
    {
        return in_array($tag, $this->blockElements, true)
            || in_array($tag, ['html', 'body', 'dt', 'dd', 'caption', 'figcaption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'summary'], true);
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

    /**
     * The content of a textarea is text, but libxml before 2.14 reads tags in it as elements.
     * A textarea without an end tag stays as it is.
     */
    protected function escapeTextareaMarkup(string $html): string
    {
        if (stripos($html, '<textarea') === false) {
            return $html;
        }

        return $this->replaceMarkup(
            $html,
            static fn (array $match): string => strtolower($match[2] ?? '') === 'textarea' && $match[4] !== ''
                ? $match[1] . str_replace('<', '&lt;', $match[3]) . $match[4]
                : $match[0],
        );
    }

    /**
     * Call back for every comment, tag and element with raw text: the start tag, its name, the text and the end tag.
     *
     * @param string $html
     * @param callable(array<int, string>): string $callback
     */
    protected function replaceMarkup(string $html, callable $callback): string
    {
        // Every tag is matched, so that a tag in a comment, a script or an attribute value is not taken for one.
        // A slash before the end closes the tag, unless it belongs to an unquoted value.
        $attributes = '(?:[^=>\/]++|\/(?!>)|=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>][^\s>]*+)?+)*+';

        return preg_replace_callback(
            '/<!--(?:[^-]++|-(?!->))*+(?:-->|\z)|<!\[CDATA\[(?:[^\]]++|\](?!\]>))*+'
            . '|(<(script|style|title|xmp|iframe|textarea)(?=[\s\/>])' . $attributes . '(?:>|\z))((?:[^<]++|<(?!\/\2[\s\/>]))*+)(<\/\2|\z)'
            . '|<\/?[a-z]' . $attributes . '\/?+(?:>|\z)/is',
            $callback,
            $html,
        ) ?? $html;
    }

    protected function parseHtml(string $markup, ?bool &$tooDeep): DOMDocument
    {
        if (!class_exists(DOMDocument::class)) {
            throw new RuntimeException('Converting HTML to Djot requires the PHP extension "dom".');
        }
        $doc = new DOMDocument();
        $doc->encoding = 'UTF-8';

        $tooDeep = false;
        // Suppress warnings for malformed HTML
        $previousSetting = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            $doc->loadHTML($markup, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL && stripos($error->message, 'depth') !== false) {
                    $tooDeep = true;

                    break;
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousSetting);
        }

        // libxml 2.14 and later keep any character in a name, but Djot attributes cannot.
        foreach ((new DOMXPath($doc))->query('//@*') ?: [] as $attr) {
            if ($attr instanceof DOMAttr && preg_match('/^[\w:.-]+\z/u', $attr->name) !== 1) {
                $attr->ownerElement?->removeAttributeNode($attr);
            }
        }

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
                $lines = preg_split('/\r\n?|\n/', $content) ?: [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    $isDefinition = preg_match('/^\*\[([^\]]+)\]:(?:[ \t]+(.*))?$/', $line, $matches) === 1;
                    if ($isDefinition) {
                        $this->abbreviationMap[$matches[1]] = $matches[2] ?? '';
                    }
                    if ($isDefinition || ($line !== '' && $this->trustedRoundTrip)) {
                        $this->abbreviationDefinitions[] = $line;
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
            $this->appendInline($output, $this->processNode($child));
        }

        return $output;
    }

    /**
     * Append an inline piece to a buffer, inserting a separator first when the
     * junction would otherwise merge two same-delimiter runs. Shared by every
     * site that concatenates inline output (paragraphs, implicit blocks, list
     * items) so the round-trip behaves the same everywhere.
     *
     * By reference: a returned copy of the buffer for each piece takes quadratic time.
     */
    protected function appendInline(string &$buffer, string $piece): void
    {
        if ($piece === '') {
            return;
        }

        if ($buffer !== '' && $this->needsInlineSeparator($buffer, $piece)) {
            $buffer .= '{}';
        }

        $buffer .= $piece;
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
        // `$` right before a code span opens inline math (`$`x``), or makes display math of it; `!` before a link an image.
        if (($last === '$' && preg_match('/^\$?`/', $right) === 1) || ($last === '!' && $right[0] === '[')) {
            $backslashes = 0;
            for ($i = strlen($left) - 2; $i >= 0 && $left[$i] === '\\'; $i--) {
                $backslashes++;
            }

            // An odd run of backslashes escapes the character.
            return $backslashes % 2 === 0;
        }
        if ($last === '' || $last !== $right[0]) {
            return false;
        }

        if (!in_array($last, ['_', '*', '~', '^', '`'], true)) {
            return false;
        }

        // A trailing escaped delimiter (`\_`) is literal text, not a real one; a
        // backslash does not escape inside a code span, so backticks always split.
        return $last === '`' || substr($left, -2) !== '\\' . $last;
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
                $isBlock = in_array($tagName, $this->blockElements, true) || $tagName === 'html' || $tagName === 'body';
            }

            if ($isBlock) {
                // Flush any accumulated inline content as an implicit paragraph
                $inlineText = trim($inlineBuffer);
                if ($inlineText !== '') {
                    $content .= $this->escapeImplicitParagraph($node, $inlineText) . "\n\n";
                }
                $inlineBuffer = '';

                // Process the block element
                $content .= $this->processNode($child);
            } else {
                // Accumulate inline content
                $this->appendInline($inlineBuffer, $this->processNode($child));
            }
        }

        // Flush any remaining inline content
        $inlineText = trim($inlineBuffer);
        if ($inlineText !== '') {
            $content .= $this->escapeImplicitParagraph($node, $inlineText) . "\n\n";
        }

        $content = trim($content);

        // Keep the block boundary so a following sibling is not glued on.
        return $content === '' ? '' : $content . "\n\n";
    }

    /**
     * Escape the start of inline content that becomes a paragraph between blocks.
     */
    protected function escapeImplicitParagraph(DOMNode $node, string $content): string
    {
        // A table cell is one line, and escapes its pipes itself.
        return $content[0] === '|' && $node instanceof DOMElement && $this->isInsideTableCell($node) ? $content : $this->escapeBlockStart($content);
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

        $headingId = $firstHeading?->getAttribute('id') ?? '';
        if ($sectionId !== '' && $headingId !== '' && $headingId !== $sectionId) {
            // One attribute block holds one ID, so the section becomes a div.
            return $this->fencedDiv(
                AttributeParser::wrap(implode(' ', $this->identityAttributeParts($sectionId, []))) . "\n",
                '',
                trim($this->processBlock($node)),
            );
        }

        // If we have an explicit ID and a heading, combine ID with heading's attributes
        $prefix = '';
        if ($hasExplicitId && $sectionId !== '' && $firstHeading !== null) {
            // Get heading's attributes (class, etc.) excluding id
            $headingAttrs = $this->getElementAttributes($firstHeading, ['id', 'data-djot-explicit-id', 'data-djot-source-level']);

            // Build combined attribute block with ID first
            $attrParts = $this->identityAttributeParts($sectionId, []);
            if ($headingAttrs !== '') {
                // Add other attributes (already formatted with . prefix for classes)
                $attrParts[] = $headingAttrs;
            }
            $prefix = AttributeParser::wrap($this->blockAttributeLines(implode(' ', $attrParts))) . "\n";

            // Mark that we've handled the heading's attributes
            $firstHeading->setAttribute('data-djot-attrs-handled', '1');
        } elseif ($sectionId !== '' && $firstHeading !== null && !$this->sectionIdIsAutoGenerated($sectionId, $firstHeading)) {
            // No round-trip annotation, but the section id differs from the slug
            // Djot derives from the heading text: it is an explicit `{#id}` that
            // must be preserved. Auto-derived ids are left implicit so the next
            // parse regenerates them identically.
            $headingAttrs = $this->getElementAttributes($firstHeading, ['id', 'data-djot-source-level']);
            $attrParts = $this->identityAttributeParts($sectionId, []);
            if ($headingAttrs !== '') {
                $attrParts[] = $headingAttrs;
            }
            $prefix = AttributeParser::wrap($this->blockAttributeLines(implode(' ', $attrParts))) . "\n";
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
        if ($this->hasAdmonitionType($node)) {
            return $this->processAdmonition($node);
        }

        // Check for line block (round-trip support)
        if ($this->hasClass($node, 'line-block')) {
            return $this->processLineBlock($node);
        }

        $classes = $this->getElementClassList($node);
        // A fence class is a bare word; anything else goes in the attributes of a plain `:::`.
        $fenceClass = null;
        if (isset($classes[0]) && preg_match('/^[A-Za-z0-9_-]+$/', $classes[0]) === 1) {
            $fenceClass = $classes[0];
            $classes = array_slice($classes, 1);
        }

        // Check for wrapper div unwrapping: if div has NO class but has attrs
        // and single block child, apply attrs to the child instead of fenced div
        if ($fenceClass === null && $classes === []) {
            $singleChild = $this->getSingleBlockChild($node);
            if ($singleChild !== null) {
                $attrs = $this->formatBlockAttributes($node);
                if ($attrs !== '') {
                    $content = trim($this->processNode($singleChild));

                    return $attrs . $content . "\n";
                }
            }
        }

        if ($fenceClass === null && $classes === []) {
            $attrs = $this->formatBlockAttributes($node);
            if ($attrs === '') {
                return $this->processBlock($node);
            }

            return $this->fencedDiv($attrs, '', trim($this->processBlock($node)));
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

        $content = trim($this->processBlock($node));
        // Classes come first, where a fence class renders.
        $parts = $fenceClass === null
            ? [...$this->identityAttributeParts('', $classes), ...$this->identityAttributeParts($node->getAttribute('id'), [])]
            : $this->identityAttributeParts($node->getAttribute('id'), $classes);
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            $name = $attr->name;
            if ($name === 'id' || $name === 'class' || in_array($name, $this->skipAttributes, true) || str_starts_with($name, 'data-djot-')) {
                continue;
            }
            $value = $attr->value;
            $parts[] = $value === '' ? $name : $name . '=' . $this->quoteAttributeValue($value);
        }
        $attrs = $parts === [] ? '' : AttributeParser::wrap($this->blockAttributeLines(implode(' ', $parts))) . "\n";

        return $this->fencedDiv($attrs, (string)$fenceClass, $content);
    }

    /**
     * A fenced div whose fence is longer than any fence inside it, so a nested
     * bare `:::` opener cannot close it.
     */
    protected function fencedDiv(string $attrs, string $name, string $content): string
    {
        // An attribute line-break marker turns into indentation later, so it counts as such here.
        preg_match_all('/^[ \t]*(?:' . preg_quote($this->attributeLineBreakMarker(), '/') . '[ \t]*)?(:{3,})/m', $content, $matches);
        $lengths = array_map('strlen', $matches[1]);
        if ($this->storedDivFences !== []) {
            preg_match_all("/\x01{$this->codeBlockNonce}(\d+)\x01/", $content, $held);
            foreach ($held[1] as $index) {
                $lengths[] = $this->storedDivFences[(int)$index] ?? 0;
            }
        }
        $fence = str_repeat(':', max([2, ...$lengths]) + 1);
        $output = $attrs . rtrim($fence . ' ' . $name) . "\n";
        if ($content !== '') {
            $output .= $content . "\n";
        }

        return $output . $fence . "\n\n";
    }

    /**
     * The type is written as the class word of a fence, so it has to be one.
     */
    private function hasAdmonitionType(DOMElement $node): bool
    {
        $type = $node->getAttribute('data-djot-admonition-type');

        return $this->trustedRoundTrip
            ? $node->hasAttribute('data-djot-admonition-type')
            : preg_match('/^[\p{L}\p{N}_-]+\z/u', $type) === 1;
    }

    /**
     * Process admonition div (with data-djot-admonition-type) for round-trip
     */
    protected function processAdmonition(DOMElement $node): string
    {
        $type = $node->getAttribute('data-djot-admonition-type');
        $customTitle = $node->getAttribute('data-djot-admonition-title');

        // Build attributes (excluding admonition-specific classes and data attributes)
        $parts = $this->identityAttributeParts($node->getAttribute('id'), []);

        // Add custom title if provided
        if ($customTitle !== '') {
            $parts[] = 'title=' . $this->quoteAttributeValue($customTitle);
        }

        // Get remaining classes (exclude 'admonition' and the type)
        $classes = array_values(array_filter(
            $this->getElementClassList($node),
            static fn (string $class): bool => $class !== 'admonition' && $class !== $type,
        ));
        $parts = [...$parts, ...$this->identityAttributeParts('', $classes)];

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

        $attrs = $parts === [] ? '' : AttributeParser::wrap($this->blockAttributeLines(implode(' ', $parts))) . "\n";

        return $this->fencedDiv($attrs, $type, $content);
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
        if ($this->hasAdmonitionType($node)) {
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

        return $this->fencedDiv($attrs, $tagName, $content);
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
        $parts = $this->identityAttributeParts($node->getAttribute('id'), []);

        // Add collapsible attribute
        $parts[] = $isOpen ? 'collapsible=open' : 'collapsible';

        // Add custom title if provided
        if ($customTitle !== '') {
            $parts[] = 'title=' . $this->quoteAttributeValue($customTitle);
        }

        // Get remaining classes (exclude 'admonition' and the type)
        $classes = array_values(array_filter(
            $this->getElementClassList($node),
            static fn (string $class): bool => $class !== 'admonition' && $class !== $type,
        ));
        $parts = [...$parts, ...$this->identityAttributeParts('', $classes)];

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
        $attrs = AttributeParser::wrap($this->blockAttributeLines(implode(' ', $parts))) . "\n";

        return $this->fencedDiv($attrs, $type, $content);
    }

    /**
     * Process line block div (with class "line-block") for round-trip
     */
    protected function processLineBlock(DOMElement $node): string
    {
        // Build attributes (excluding 'line-block' class)
        $classes = array_values(array_filter(
            $this->getElementClassList($node),
            static fn (string $class): bool => $class !== 'line-block',
        ));
        $parts = $this->identityAttributeParts($node->getAttribute('id'), $classes);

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

        $attrs = $parts === [] ? '' : AttributeParser::wrap($this->blockAttributeLines(implode(' ', $parts))) . "\n";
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
                $currentLine .= $this->escapeDjotText($text, false);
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
        return $this->isShorthandName($value) ? $value : $this->quoteAttributeString($value);
    }

    protected function quoteAttributeString(string $value): string
    {
        // A blank line would end the paragraph that holds the attributes. Brackets
        // are escaped so a value inside a link or image label cannot unbalance it.
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/\n[ \t]*(?:\n[ \t]*)+/', "\n", $value) ?? $value;

        return '"' . str_replace(['\\', '"', '[', ']', '`'], ['\\\\', '\\"', '\\[', '\\]', '\\`'], $value) . '"';
    }

    protected function attributeLineBreakMarker(): string
    {
        return "\x02" . $this->codeBlockNonce . "\x02";
    }

    /**
     * A block attribute continues only on lines indented past its `{`: each line break
     * in $attrs gets $indent and a marker that cleanup() keeps and the end turns into one space.
     */
    protected function blockAttributeLines(string $attrs, string $indent = ''): string
    {
        return str_replace("\n", "\n" . $indent . $this->attributeLineBreakMarker(), $attrs);
    }

    /**
     * A marker after a line's indentation and quote markers becomes the one space that
     * indents the continuation line; anywhere else (a table cell joins lines) it goes.
     */
    protected function restoreAttributeLineBreaks(string $djot): string
    {
        $marker = $this->attributeLineBreakMarker();
        if (!str_contains($djot, $marker)) {
            return $djot;
        }
        $quoted = preg_quote($marker, '/');
        $djot = preg_replace('/^([ \t>]*)' . $quoted . '/m', '$1 ', $djot) ?? $djot;

        return preg_replace('/' . $quoted . '[ \t]?/', '', $djot) ?? $djot;
    }

    /**
     * Whether a value fits the `#id`, `.class` and bare `key=value` attribute syntax.
     */
    protected function isShorthandName(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_:-]+\z/', $value) === 1;
    }

    /**
     * Djot attribute parts for an id and classes: shorthand where the value
     * parses back, quoted keys otherwise. One unsafe class puts them all in a
     * single `class="..."`, since a later `class=` replaces earlier classes.
     *
     * @param string $id
     * @param list<string> $classes
     *
     * @return list<string>
     */
    protected function identityAttributeParts(string $id, array $classes): array
    {
        $parts = [];
        if ($id !== '') {
            $parts[] = $this->isShorthandName($id) ? '#' . $id : 'id=' . $this->quoteAttributeValue($id);
        }
        if (array_filter($classes, fn (string $class): bool => !$this->isShorthandName($class)) !== []) {
            $parts[] = 'class=' . $this->quoteAttributeValue(implode(' ', $classes));

            return $parts;
        }
        foreach ($classes as $class) {
            $parts[] = '.' . $class;
        }

        return $parts;
    }

    protected function processParagraph(DOMElement $node): string
    {
        $content = trim($this->processChildren($node));
        if ($content === '') {
            return '';
        }

        $first = $this->firstContent($node);
        $startsWithBlock = $first instanceof DOMElement && $this->isBlockTag(strtolower($first->tagName));
        // A table cell is one line, and escapes its pipes itself.
        if (!$startsWithBlock && ($content[0] !== '|' || !$this->isInsideTableCell($node))) {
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

        if (strlen($open) === 1 && (preg_match('/^\s|\s$/u', $content) === 1 || $this->isInsideSameMarkup($node))) {
            return BracedMarkup::escape('{' . $open . $content . $close . '}') . $attrs;
        }

        return BracedMarkup::escape($open . $content . $close) . $attrs;
    }

    /**
     * Whether the same markup is open further out, as in `*a [*b*](u)*`, where Djot would end it early.
     */
    protected function isInsideSameMarkup(DOMElement $node): bool
    {
        $same = static fn (DOMNode $other): bool => $other instanceof DOMElement && match (strtolower($node->tagName)) {
            'b', 'strong' => in_array(strtolower($other->tagName), ['b', 'strong'], true),
            'i', 'em' => in_array(strtolower($other->tagName), ['i', 'em'], true),
            default => strcasecmp($other->tagName, $node->tagName) === 0,
        };
        $parent = $node->parentNode;
        if ($parent === null || $same($parent)) {
            return false;
        }
        while ($parent instanceof DOMElement && !$this->isBlockTag(strtolower($parent->tagName))) {
            if ($same($parent)) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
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

        // A code span cannot hold a blank line, and HTML shows a newline in it as a space.
        $text = $node->textContent;
        $content = str_replace(["\r\n", "\n", "\r"], ' ', $text);
        $attrs = $this->formatInlineAttributes($node);
        if ($content === '') {
            // Two backticks would open a code span; an empty span keeps an id or class.
            return $attrs === '' ? '' : '[]' . $attrs;
        }

        // A space directly before an initial backtick or after a final
        // backtick is always padding in Djot. Such significant spaces cannot
        // be represented by one verbatim span. Generate a safe code element
        // with escaped text rather than copying raw input HTML. A space that was
        // a newline goes back to one; that loses only the whitespace, as on master.
        $restorable = (!str_starts_with($content, ' `') || in_array($text[0], ["\n", "\r"], true))
            && (!str_ends_with($content, '` ') || in_array($text[-1], ["\n", "\r"], true));
        if ($restorable) {
            $content = (string)preg_replace(['/^ (?=`)/', '/(?<=`) $/'], ["\n", "\n"], $content);
        } else {
            // Raw HTML skips the renderer's attribute hardening, so only inert
            // attributes are kept: identity, language and plain data attributes.
            $safeAttrs = '';
            /** @var \DOMAttr $attr */
            foreach ($node->attributes as $attr) {
                $name = strtolower($attr->name);
                $inert = in_array($name, ['id', 'class', 'title', 'lang', 'dir'], true)
                    || (preg_match('/^data-[a-z0-9_.-]+$/', $name) === 1 && !str_starts_with($name, 'data-djot-'));
                if ($inert && preg_match('/^\s*(?:javascript|vbscript|data):/i', $attr->value) !== 1) {
                    // A newline would end the raw span's line, and a blank line the paragraph.
                    $value = strtr(htmlspecialchars($attr->value, ENT_QUOTES | ENT_HTML5), ["\r" => '&#13;', "\n" => '&#10;']);
                    $safeAttrs .= ' ' . $name . '="' . $value . '"';
                }
            }
            $html = '<code' . $safeAttrs . '>' . htmlspecialchars($content, ENT_QUOTES | ENT_HTML5) . '</code>';
            $fence = StringUtil::findSafeCodeFence($html, 1);

            return $fence . $html . $fence . '{=html}';
        }
        $backticks = StringUtil::findSafeCodeFence($content, 1);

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

        // Such a word would make the fence a raw block, or no fence at all.
        if (str_starts_with($language, '=') || str_contains($language, '`')) {
            $language = '';
        }

        $backticks = StringUtil::findSafeCodeFence($content, 3);
        $this->inPre = false;

        // Get attributes from pre element (skip class on code since used for language)
        $attrs = $this->formatBlockAttributes($node);

        $content = str_replace(["\r\n", "\r"], "\n", $content);
        // The closing fence ends the last line; further newlines are content.
        if (str_ends_with($content, "\n")) {
            $content = substr($content, 0, -1);
        }

        $content = $this->holdCodeBlock($content);

        return "\n\n" . $attrs . $backticks . $language . "\n" . $content . "\n" . $backticks . "\n\n";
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

        $source = rtrim($node->getAttribute('data-djot-src'), "\n");

        $held = $this->holdCodeBlock($source);
        if ($tagName !== 'pre' && preg_match_all('/^[ \t]*(:{3,})/m', $source, $fences) > 0) {
            $this->storedDivFences[count($this->codeBlocks) - 1] = max([0, ...array_map('strlen', $fences[1])]);
        }

        return $held . "\n\n";
    }

    protected function processLink(DOMElement $node): string
    {
        if ($this->linkRequiresRawHtmlFallback($node)) {
            return $this->processRawHtmlInlineElement($node);
        }

        if (
            $node->hasAttribute('data-djot-heading-ref')
            && $this->isPlainRoundTripValue($node->getAttribute('data-djot-heading-ref'))
            && $this->isPlainRoundTripValue($node->getAttribute('data-djot-heading-ref-display'))
        ) {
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
            $label = $this->footnoteLabel($node->getAttribute('data-djot-footnote-label'));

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
                return '[^' . $this->footnoteLabel(substr($ref, 2)) . ']';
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

            return '[' . $this->guardLabelStart($content) . ']' . AttributeParser::wrap(implode(' ', $this->identityAttributeParts('', [$cssClass])));
        }

        $href = $node->getAttribute('href');
        $text = $this->significantInlineContent($node);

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
            if ($node->textContent === '#' . $tag && $this->isPlainRoundTripValue($tag)) {
                return '#' . $tag;
            }
        }

        // Check for autolink (round-trip support)
        if ($node->hasAttribute('data-djot-autolink') && $this->isAutolinkUrl($href)) {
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
            // Skip href and data-djot-ref since they're in the reference syntax; Djot has
            // no title syntax, so the title stays an attribute.
            $attrs = $this->formatInlineAttributes($node, ['href', 'data-djot-ref']);

            if (!$this->isSafeReferenceLabel($refLabel === '' ? $text : $refLabel) || !$this->isReferencePair($refLabel, $href)) {
                return '[' . $this->guardLabelStart($text) . ']' . $this->formatLinkDestination($href) . $attrs;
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

        // Skip href since it is in the link syntax; the title stays an attribute.
        $attrs = $this->formatInlineAttributes($node, ['href']);

        return '[' . $this->guardLabelStart($text) . ']' . $this->formatLinkDestination($href) . $attrs;
    }

    protected function processImage(DOMElement $node): string
    {
        $src = $node->getAttribute('src');
        $rawAlt = $node->getAttribute('alt');

        if ($this->requiresRawImageFallback($rawAlt)) {
            return $this->processRawHtmlInlineElement($node);
        }

        $alt = $this->escapeLinkOrImageLabel($rawAlt);

        // Check for reference image (round-trip support)
        if ($node->hasAttribute('data-djot-ref')) {
            $refLabel = $node->getAttribute('data-djot-ref');
            // Skip src, alt and data-djot-ref since they're in the reference syntax
            $attrs = $this->formatInlineAttributes($node, ['src', 'alt', 'data-djot-ref']);

            // Without a usable label the image is written inline, with a plain text alt.
            // A collapsed label is also the alt, so it must read back as plain text.
            $label = $refLabel === '' ? $alt : $refLabel;
            if (
                !$this->isSafeReferenceLabel($label)
                || !$this->isReferencePair($refLabel, $src)
                || ($refLabel === '' && preg_match('/[`*_~^{}<>$:"\'\n]|--|\.\.\./', $label) === 1)
                || ($this->referenceDefinitions[$label] ?? $src) !== $src
            ) {
                return '![' . $this->escapeImageAlt($rawAlt) . ']' . $this->formatLinkDestination($src) . $attrs;
            }

            // An explicit label is separate from the alt, which is plain text as for
            // inline images; a collapsed label is the alt itself and stays as it was.
            if ($refLabel !== '') {
                $alt = $this->escapeImageAlt($rawAlt);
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

        // Inline alt text is plain text, escaped so no inline syntax forms in it.
        $alt = $this->escapeImageAlt($rawAlt);
        // Skip src and alt since they're in the image syntax; the title stays an attribute.
        $attrs = $this->formatInlineAttributes($node, ['src', 'alt']);

        return '![' . $alt . ']' . $this->formatLinkDestination($src) . $attrs;
    }

    /**
     * `(destination)` that reads back as the given URL.
     */
    protected function formatLinkDestination(string $url): string
    {
        return LinkDestination::format($url);
    }

    protected function processHr(DOMNode $node): string
    {
        $char = '-';
        $attrs = '';
        if ($node instanceof DOMElement) {
            $char = $node->getAttribute('data-char') === '*' ? '*' : $char;
            $attrs = $this->formatBlockAttributes($node, ['data-char']);
        }

        return "\n\n" . $attrs . str_repeat($char, 3) . "\n\n";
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

            $this->appendInline($inline, $this->processNode($child));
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

        return "\n\n" . $attrs . implode("\n", $quoted) . "\n\n";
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
        // A blank line, or a line that opens a block, would end the paragraph with the math.
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $content = preg_replace('/\n[ \t]*(?:\n[ \t]*)+/', "\n", $content) ?? $content;
        $content = preg_replace('/\n[ \t]*(?=[`~:>#|^*+{%\[-]|\d+[.)]|$)/', ' ', $content) ?? $content;
        $backticks = StringUtil::findSafeCodeFence($content, 1);
        // TeX ignores the space.
        $left = str_starts_with($content, '`') ? ' ' : '';
        $right = str_ends_with($content, '`') ? ' ' : '';

        return $delimiter . $backticks . $left . $content . $right . $backticks;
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
        $this->adoptStrayContent($node);
        $this->listDepth++;
        $isOrdered = strtolower($node->tagName) === 'ol';
        $isTaskList = $node->getAttribute('class') === 'task-list';
        $output = '';
        $counter = 1;

        // Get start attribute for ordered lists
        if ($isOrdered && $node->hasAttribute('start')) {
            $counter = (int)$node->getAttribute('start');
        }

        $marker = $this->listMarker($node);
        $type = $isOrdered && $this->listDepth > 1 ? $node->getAttribute('type') : '';

        // Add leading newline for top-level lists to ensure blank line before
        if ($this->listDepth === 1) {
            // Add list-level attributes (skip 'start', 'data-marker', 'class' for task-list)
            $skipAttrs = $isOrdered ? ['start', 'data-marker'] : ['data-marker'];
            if ($isTaskList) {
                $skipAttrs[] = 'class';
            }
            $listAttrs = $this->formatBlockAttributes($node, $skipAttrs);
            // No marker was left to tell it from the list before: attributes split them.
            $previous = $this->previousElementSibling($node);
            if ($listAttrs === '' && $previous?->tagName === $node->tagName && $previous->getAttribute('data-djot-marker') === $marker) {
                $listAttrs = "{}\n";
            }
            // A blank line first: after inline content the attributes would join it.
            $output .= "\n\n" . $listAttrs;
        }

        // A loose list wraps each item's content in a <p>; preserve that by
        // separating items with a blank line so the next parse stays loose
        // rather than collapsing into a tight list.
        $isLoose = $this->isLooseList($node);
        $renderedItems = 0;
        $itemCount = 0;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'li' && !$child->hasAttribute('data-djot-inline-footnote')) {
                $itemCount++;
            }
        }
        $counter = min($counter, PHP_INT_MAX - max(0, $itemCount - 1));
        // Attributes above a nested list make the outer one loose, so its numbers show the style if they can.
        $type = ListNumber::supports($type, $counter, $itemCount) ? $type : '';
        if ($this->listDepth > 1) {
            $nestedAttrs = $this->getElementAttributes($node, ['start', 'data-marker', $type === '' ? '' : 'type', $isTaskList ? 'class' : '']);
            if ($nestedAttrs !== '') {
                $indent = str_repeat('  ', $this->listDepth - 1);
                $output .= $indent . AttributeParser::wrap($this->blockAttributeLines($nestedAttrs, $indent)) . "\n";
            }
        }
        // Whether a blank line so far makes the list loose; one after a nested list does not.
        $looseShown = false;
        // Djot counts a blank line toward looseness only between two blocks that are
        // not lists; a definition or nested list on either side does not count.
        $lastUnit = 'list';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'li') {
                if ($child->hasAttribute('data-djot-inline-footnote')) {
                    continue;
                }

                if ($isLoose && $renderedItems > 0) {
                    $output .= "\n";
                    $looseShown = $looseShown || $lastUnit === 'block';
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

                $number = ListNumber::format($type, $counter);
                $number = $marker === '()' ? '(' . $number . ')' : $number . $marker;
                $prefix = $isOrdered ? $number . ' ' : $marker . ' ' . $checkbox;

                // Process list item content; from the first nested list on, parts are written after the rest
                $contentParts = [];
                $inlineBuffer = '';
                $firstIsInline = null;
                $definitionLists = 0;
                $listParts = [];
                $nestedLists = [];

                foreach ($child->childNodes as $liChild) {
                    if ($liChild instanceof DOMElement) {
                        $childTag = strtolower($liChild->tagName);
                        if ($childTag === 'ul' || $childTag === 'ol') {
                            $this->flushListItemInlineBuffer($contentParts, $inlineBuffer, $firstIsInline);
                            $content = $this->processNode($liChild);
                            if ($content !== '') {
                                $contentParts[] = $content;
                                $nestedLists[count($contentParts) - 1] = true;
                            }
                        } elseif ($childTag === 'input' && $liChild->getAttribute('type') === 'checkbox') {
                            // Skip checkbox inputs (handled via $checkbox prefix)
                            continue;
                        } elseif (in_array($childTag, $this->blockElements, true)) {
                            $this->flushListItemInlineBuffer($contentParts, $inlineBuffer, $firstIsInline);
                            $content = trim($this->processNode($liChild));
                            if ($content !== '') {
                                // A plain paragraph can start on the marker line like inline content.
                                $firstIsInline ??= $childTag === 'p' && $this->formatBlockAttributes($liChild) === '';
                                $contentParts[] = $content;
                                if ($childTag === 'dl') {
                                    $definitionLists += $nestedLists === [] ? 1 : 0;
                                    $listParts[count($contentParts) - 1] = true;
                                }
                            }
                        } else {
                            $this->appendInline($inlineBuffer, $this->processNode($liChild));
                        }
                    } else {
                        $this->appendInline($inlineBuffer, $this->processNode($liChild));
                    }
                }

                $this->flushListItemInlineBuffer($contentParts, $inlineBuffer, $firstIsInline);
                if ($isOrdered && $checkboxInput !== null) {
                    // Djot has no ordered task list, so the box is text.
                    $box = $checkboxInput->hasAttribute('checked') ? '\\[x\\]' : '\\[ \\]';
                    if ($firstIsInline && $contentParts !== [] && !isset($nestedLists[0])) {
                        $contentParts[0] = $box . ' ' . $contentParts[0];
                    } else {
                        $firstIsInline = true;
                        array_unshift($contentParts, $box);
                        $shift = static fn (int $index): int => $index + 1;
                        $nestedLists = array_combine(array_map($shift, array_keys($nestedLists)), $nestedLists);
                        $listParts = array_combine(array_map($shift, array_keys($listParts)), $listParts);
                    }
                }
                // A blank line before a definition list does not make the item loose, so a
                // paragraph stays off the marker line there, as on master.
                $offMarker = $isLoose && $definitionLists > 0;

                // Add list item attributes on next line (indented)
                $liAttrs = $this->getElementAttributes($child);
                $continuation = $indent . str_repeat(' ', strlen($prefix));

                $units = [];
                $trailingUnits = [];
                $trailing = '';
                $firstNested = array_key_first($nestedLists) ?? count($contentParts);
                foreach ($contentParts as $index => $part) {
                    $unit = isset($listParts[$index]) || isset($nestedLists[$index]) ? 'list' : 'block';
                    if ($index < $firstNested) {
                        $units[] = $unit;

                        continue;
                    }
                    $trailingUnits[] = $unit;
                    if (isset($nestedLists[$index])) {
                        $trailing .= (isset($nestedLists[$index - 1]) ? '' : "\n") . $part;
                    } else {
                        // Not past the nested marker's column, or the nested item would take it.
                        $trailing .= "\n" . $this->indentListItemPart($part, $indent . '  ') . "\n";
                    }
                }
                $contentParts = array_slice($contentParts, 0, $firstNested);

                if ($contentParts === []) {
                    $units = ['block'];
                    $output .= $indent . $prefix . "\n";
                    if ($liAttrs !== '') {
                        $output .= $continuation . AttributeParser::wrap($this->blockAttributeLines($liAttrs, $continuation)) . "\n";
                    }
                } else {
                    $firstPart = array_shift($contentParts);
                    $firstPartLines = preg_split(self::LINE_END, $firstPart) ?: [''];
                    $firstLine = array_shift($firstPartLines);
                    // A continuation line that is one brace span would read as item
                    // attributes after a paragraph on the marker line, as on master.
                    $offMarker = $offMarker
                        || preg_grep('/^\s*\{[^{}]+\}\s*$/', str_replace($this->attributeLineBreakMarker(), '', $firstPartLines)) !== [];

                    // A second space keeps content that ListParser would read as a task box (`[x]`, a
                    // one-character span) a plain item.
                    if (!$isOrdered && $checkbox === '' && preg_match('/^\[.\](?:\{[^{}]+\})?(?:[ \t]|$)/', $firstLine) === 1) {
                        $prefix = $marker . '  ';
                        $continuation = $indent . str_repeat(' ', strlen($prefix));
                    }
                    // `* ---` would be a thematic break instead of an item with one.
                    $offMarker = $offMarker || preg_match('/^(?:[-*][ \t]*){3,}$/', $prefix . $firstLine) === 1;

                    // Inline content with hard breaks stays a paragraph on the marker line.
                    if ($offMarker || (!$firstIsInline && $this->isListItemBlockPart($firstPart))) {
                        // The bare marker line is a block of its own.
                        array_unshift($units, 'block');
                    }
                    if ($offMarker && $liAttrs !== '') {
                        // Right under the bare marker the attributes still belong to the item.
                        $output .= $indent . $prefix . "\n" . $continuation . AttributeParser::wrap($this->blockAttributeLines($liAttrs, $continuation)) . "\n\n";
                        $output .= $this->indentListItemPart($firstPart, $continuation) . "\n";
                    } elseif ($offMarker || (!$firstIsInline && $this->isListItemBlockPart($firstPart))) {
                        // Without the blank line a tight list stays tight.
                        $needsBlank = $isLoose || $liAttrs !== '' || preg_match('/^(?:[>|#\x01]|`{3}|:{3}|\{[^-_=+*~^"\'][^\n]*\n[^{])/', $firstPart) !== 1;
                        $output .= $indent . $prefix . ($needsBlank ? "\n\n" : "\n");
                        if ($liAttrs !== '') {
                            $output .= $continuation . AttributeParser::wrap($this->blockAttributeLines($liAttrs, $continuation)) . "\n";
                        }
                        $output .= $this->indentListItemPart($firstPart, $continuation) . "\n";
                    } else {
                        $output .= $indent . $prefix . $firstLine . "\n";
                        foreach ($firstPartLines as $line) {
                            if (trim($line) !== '') {
                                $output .= $continuation . $line . "\n";
                            }
                        }
                        // After the whole paragraph: a line inside it would split it.
                        if ($liAttrs !== '') {
                            $output .= $continuation . AttributeParser::wrap($this->blockAttributeLines($liAttrs, $continuation)) . "\n";
                        }
                    }

                    foreach ($contentParts as $part) {
                        $output .= "\n" . $this->indentListItemPart($part, $continuation) . "\n";
                    }
                }

                foreach ([$units, $trailingUnits] as $run) {
                    for ($i = 1, $count = count($run); $i < $count; $i++) {
                        $looseShown = $looseShown || ($run[$i - 1] === 'block' && $run[$i] === 'block');
                    }
                }
                // Nothing else shows the list is loose: an empty attribute block after a
                // block supplies the second block.
                $isLast = $renderedItems === $itemCount;
                if ($isLoose && !$looseShown && end($units) === 'block' && ($isLast || $trailing !== '')) {
                    $output .= "\n" . $continuation . "{}\n";
                    $looseShown = true;
                }
                $lastUnit = (string)($trailingUnits === [] ? end($units) : end($trailingUnits));
                $output .= $trailing;
                if ($isLoose && !$looseShown && $isLast && $lastUnit === 'block') {
                    $output .= "\n" . $indent . "  {}\n";
                }

                $counter += $isLast ? 0 : 1;
            }
        }

        $this->listDepth--;

        // Add trailing newline for top-level lists
        return $output . ($this->listDepth === 0 ? "\n" : '');
    }

    private function explicitListMarker(DOMElement $node): string
    {
        $marker = $node->getAttribute('data-marker');
        $markers = $node->tagName === 'ol' ? ['.', ')', '()'] : ['-', '*', '+'];

        return in_array($marker, $markers, true) ? $marker : '';
    }

    /**
     * Move what sits in the list outside its items into items: a nested list into the item before it,
     * as old editors mean it, anything else into its own.
     */
    protected function adoptStrayContent(DOMElement $list): void
    {
        $item = null;
        foreach (iterator_to_array($list->childNodes) as $child) {
            $tag = $child instanceof DOMElement ? strtolower($child->tagName) : '';
            if ($tag === 'li') {
                $item = $child;

                continue;
            }
            if (in_array($tag, ['script', 'style', 'noscript', 'template'], true) || ($tag === '' && !$child instanceof DOMText)) {
                continue;
            }
            if ($tag === '' && trim($child->textContent) === '') {
                // It may stand between two words.
                if ($item?->hasAttribute('data-djot-stray') === true) {
                    $item->appendChild($child);
                }

                continue;
            }
            if ($item === null || ($tag !== 'ul' && $tag !== 'ol')) {
                $stray = $item !== null && $item->hasAttribute('data-djot-stray') ? $item : null;
                $isInline = !in_array($tag, $this->blockElements, true);
                if ($stray === null || !$isInline) {
                    $item = $list->ownerDocument?->createElement('li') ?: null;
                    if ($item === null) {
                        return;
                    }
                    $list->insertBefore($item, $child);
                    if ($isInline) {
                        $item->setAttribute('data-djot-stray', '1');
                    }
                }
            }
            $item->appendChild($child);
        }
        foreach ($list->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $child->removeAttribute('data-djot-stray');
            }
        }
    }

    /**
     * The marker from `data-marker` (round-trip fidelity), else `-` or `.`. A list
     * right after one of the same kind takes a marker that differs from that list's
     * and from an explicit marker on the next one, so neither pair merges.
     */
    protected function listMarker(DOMElement $node): string
    {
        $marker = $this->explicitListMarker($node);
        if ($marker === '') {
            $marker = $node->tagName === 'ol' ? '.' : '-';
            $previous = $this->previousElementSibling($node);
            if ($previous !== null && $previous->tagName === $node->tagName) {
                // Lists are processed in document order, so the previous one has its marker.
                $taken = [$previous->getAttribute('data-djot-marker') ?: $this->listMarker($previous)];
                $next = $node->nextSibling;
                while ($next instanceof DOMText && trim($next->textContent) === '') {
                    $next = $next->nextSibling;
                }
                if ($next instanceof DOMElement && $next->tagName === $node->tagName) {
                    $taken[] = $this->explicitListMarker($next) ?: ($node->tagName === 'ol' ? '.' : '-');
                }
                $free = array_diff($node->tagName === 'ol' ? ['.', ')', '()'] : ['-', '*', '+'], $taken);
                $marker = $free === [] ? $marker : reset($free);
            }
        }
        $node->setAttribute('data-djot-marker', $marker);

        return $marker;
    }

    /**
     * The element right before this one, when only whitespace separates them.
     */
    protected function previousElementSibling(DOMElement $node): ?DOMElement
    {
        $previous = $node->previousSibling;
        while ($previous !== null && !$previous instanceof DOMElement) {
            if ($previous instanceof DOMText && trim($previous->textContent) !== '') {
                return null;
            }
            $previous = $previous->previousSibling;
        }

        return $previous;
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
                // A tight item renders an attributed paragraph as `<p>` too.
                if ($liChild instanceof DOMElement && strtolower($liChild->tagName) === 'p' && $this->formatBlockAttributes($liChild) === '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $contentParts
     * @param string $inlineBuffer
     * @param bool|null $firstIsInline
     */
    protected function flushListItemInlineBuffer(array &$contentParts, string &$inlineBuffer, ?bool &$firstIsInline = null): void
    {
        $inlineContent = trim($inlineBuffer);
        if ($inlineContent !== '') {
            if ($contentParts === []) {
                $firstIsInline = true;
            }
            // It starts a line, where it can open a block.
            $contentParts[] = $this->escapeBlockStart($inlineContent);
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
        $lines = preg_split(self::LINE_END, $content) ?: [];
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

        // A loose item holds it at the start of its paragraph.
        $first = $this->firstContent($li);
        $input = $first instanceof DOMElement && in_array(strtolower($first->tagName), ['p', 'label'], true) ? $this->firstContent($first) : null;
        if ($input instanceof DOMElement && strtolower($input->tagName) === 'label') {
            $input = $this->firstContent($input);
        }

        return $input instanceof DOMElement && strtolower($input->tagName) === 'input' && $input->getAttribute('type') === 'checkbox' ? $input : null;
    }

    /**
     * The first child that is no blank text or comment.
     */
    protected function firstContent(DOMElement $node): ?DOMNode
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement || ($child instanceof DOMText && trim($child->textContent) !== '')) {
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
                        // Cell attributes go right after the opening pipe: |{.class} content |
                        $cells[] = str_replace('|', '\\|', $this->tableAttributes($cell)) . ' ' . $cellContent . ' ';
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
                $row = '|' . implode('|', $cells) . '|' . $this->tableAttributes($tr);

                if ($rowIndex === 0 && $allCellsAreHeaders) {
                    $headerRow = $row;
                } else {
                    $rows[] = $row;
                }
            }
        }

        // Table-level attributes (excluding data-djot-col-widths which is for round-trip)
        $tableAttrs = $this->formatBlockAttributes($node, ['data-djot-col-widths']);
        $output = "\n\n" . $tableAttrs;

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
            $output .= $this->formatCaptionText($captionText, $captionElement);
        }

        return $output . "\n";
    }

    /**
     * Attributes of a row or cell, which share its line and cannot hold a brace.
     */
    private function tableAttributes(DOMElement $node): string
    {
        $copy = $node->cloneNode();
        if (!$copy instanceof DOMElement) {
            return '';
        }
        /** @var \DOMAttr $attr */
        foreach ($node->attributes as $attr) {
            if (strpbrk($attr->name . $attr->value, '{}') !== false) {
                $copy->removeAttribute($attr->name);
            }
        }

        return str_replace("\n", ' ', $this->formatInlineAttributes($copy));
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

        return $this->formatTableCellLine(trim($content));
    }

    /**
     * Put cell content on one line: whitespace collapses and `|` is escaped, but
     * not inside code spans, which keep both.
     */
    protected function formatTableCellLine(string $content): string
    {
        $content = $this->restoreCodeBlocks($content);
        $out = '';
        $length = strlen($content);
        $i = 0;
        while ($i < $length) {
            $char = $content[$i];
            if ($char === '\\' && $i + 1 < $length) {
                if ($content[$i + 1] === "\n") {
                    // A hard break cannot end a cell line; as on master it becomes an
                    // escaped (non-breaking) space.
                    $out .= '\\ ';
                    $i += 2 + strspn($content, " \t\n", $i + 2);

                    continue;
                }
                $out .= $char . $content[$i + 1];
                $i += 2;

                continue;
            }
            if ($char === '`') {
                $run = strspn($content, '`', $i);
                // A code span, or a fenced code block that flattens into one.
                // The closing run has the same length; compared by length, since a
                // regex quantifier cannot take a run of 65,536 or more.
                $close = $i + $run;
                while (($close = strpos($content, '`', $close)) !== false) {
                    $closeRun = strspn($content, '`', $close);
                    if ($closeRun === $run) {
                        break;
                    }
                    $close += $closeRun;
                }
                if ($close !== false) {
                    $span = substr($content, $i, $close + $run - $i);
                    $i += strlen($span);
                    if (str_contains($span, "\n")) {
                        $span = preg_replace('/\s+/', ' ', $span) ?? $span;
                    }
                    // The table parser drops a backslash before `|` even in code.
                    $out .= str_replace('\\|', '\\\\|', $span);

                    continue;
                }
                $out .= str_repeat('`', $run);
                $i += $run;

                continue;
            }
            if (ctype_space($char)) {
                $out .= ' ';
                $i += strspn($content, " \t\n\r\f\v", $i);

                continue;
            }
            $out .= $char === '|' ? '\\|' : $char;
            $i++;
        }

        return $out;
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
        // Attributes, even empty ones, keep it from joining a list right before it.
        if ($dlAttrs === '' && $this->previousElementSibling($node)?->tagName === $node->tagName) {
            $dlAttrs = "{}\n";
        }
        $output = "\n\n" . $dlAttrs;
        $lastWasTerm = false;
        $ddCount = 0;

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'dt') {
                    // Term: `: term` format
                    $term = $this->escapeBlockStart(trim($this->processChildren($child)));
                    // djot-php reads a term opening with a code span of three or more
                    // backticks as a code fence; `{}` in front adds nothing.
                    if (str_starts_with($term, '```')) {
                        $term = '{}' . $term;
                    }
                    // Indent continuation lines so the term (and the dd after it) stays in the list.
                    $output .= ': ' . str_replace("\n", "\n  ", $term) . "\n";
                    // dt attributes on next line
                    $dtAttrs = $this->getElementAttributes($child);
                    if ($dtAttrs !== '') {
                        $output .= AttributeParser::wrap($this->blockAttributeLines($dtAttrs)) . "\n";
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
                    $content = trim($this->processBlock($child));
                    // Indent definition content
                    $lines = explode("\n", $content);
                    foreach ($lines as $line) {
                        $output .= '  ' . $line . "\n";
                    }
                    // Output dd attributes as last indented line (after content)
                    $ddAttrs = $this->getElementAttributes($child);
                    if ($ddAttrs !== '') {
                        $output .= '  ' . AttributeParser::wrap($this->blockAttributeLines($ddAttrs, '  ')) . "\n";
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
        if (
            $node->hasAttribute('data-djot-escaped')
            && ($this->trustedRoundTrip || preg_match('/^.\z/us', $node->textContent) === 1)
        ) {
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

        $math = $this->processMathSpan($node);
        if ($math !== null) {
            return $math;
        }

        $content = $this->processChildren($node);

        if ($node->hasAttribute('data-tag')) {
            $tag = $node->getAttribute('data-tag');
            if ($node->textContent === '#' . $tag && $this->isPlainRoundTripValue($tag)) {
                return '#' . $tag;
            }
        }

        // Use getElementAttributes to get all attributes including data-*
        $attrs = $this->getElementAttributes($node);

        // If span has any attributes, convert to Djot span syntax
        if ($attrs !== '') {
            return '[' . $this->guardLabelStart($content) . ']' . AttributeParser::wrap($attrs);
        }

        return $content;
    }

    /**
     * The math that HtmlRenderer writes as `<span class="math inline">\(x\)</span>`, null for any other span.
     */
    protected function processMathSpan(DOMElement $node): ?string
    {
        $classes = $this->getElementClassList($node);
        $delimiters = ['inline' => '\\\\\((.+)\\\\\)', 'display' => '\\\\\[(.+)\\\\\]'][$classes[1] ?? ''] ?? null;
        if ($delimiters === null || $classes[0] !== 'math') {
            return null;
        }
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMText) {
                return null;
            }
        }
        $isMath = preg_match('/^' . $delimiters . '$/Ds', $node->textContent, $match) === 1 && trim($match[1]) !== '';
        $attributes = $node->cloneNode(false);
        if (!$isMath || !$attributes instanceof DOMElement) {
            return null;
        }
        $attributes->setAttribute('class', implode(' ', array_slice($classes, 2)));

        return $this->renderMath((string)preg_replace(self::LINE_END, ' ', $match[1]), $classes[1] === 'display') . $this->formatInlineAttributes($attributes);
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
     * Whether text from an attribute stays text when it is written into Djot as it is.
     */
    private function isPlainRoundTripValue(string $value): bool
    {
        return $this->trustedRoundTrip || strpbrk($value, "`<>{}[]|\\\r\n") === false;
    }

    private function footnoteLabel(string $label): string
    {
        if ($this->isPlainRoundTripValue($label)) {
            return $label;
        }

        if (!isset($this->footnoteLabels[$label])) {
            $base = preg_replace('/[`<>{}\[\]|\\\\\s]+/', '-', $label) ?? '-';
            $unique = $base;
            while (isset($this->usedFootnoteLabels[$unique])) {
                $this->usedFootnoteLabels[$base] = max(1, $this->usedFootnoteLabels[$base]) + 1;
                $unique = $base . '-' . $this->usedFootnoteLabels[$base];
            }
            $this->usedFootnoteLabels[$unique] = 1;
            $this->footnoteLabels[$label] = $unique;
        }

        return $this->footnoteLabels[$label];
    }

    /**
     * Labels that stay as they are may come after one that takes a new name.
     */
    private function reserveFootnoteLabels(DOMDocument $doc): void
    {
        $this->footnoteLabels = [];
        $this->usedFootnoteLabels = [];
        $xpath = new DOMXPath($doc);
        // One query for all three would take quadratic time.
        foreach (['//@data-djot-footnote-label' => 0, '//a/@href[starts-with(., "#fn")]' => 3, '//li/@id[starts-with(., "fn")]' => 2] as $query => $prefix) {
            foreach ($xpath->query($query) ?: [] as $attribute) {
                $this->usedFootnoteLabels[StringUtil::normalizeLabel(substr((string)$attribute->nodeValue, $prefix))] = 1;
            }
        }
    }

    private function isAutolinkUrl(string $href): bool
    {
        if (str_starts_with($href, 'mailto:') && filter_var(substr($href, 7), FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }

        return !str_starts_with($href, 'mailto:') && preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:[^\s<>]*\z/', $href) === 1;
    }

    /**
     * Whether a label from an attribute and its URL read back as a definition.
     */
    private function isReferencePair(string $label, string $url): bool
    {
        return $this->trustedRoundTrip || (
            $this->isPlainRoundTripValue($label)
            && ($label === '' || trim($label) !== '')
            && !str_starts_with($label, '^')
            && preg_match('/[\s`<]/', $url) !== 1
        );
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
            $attrParts[] = $type . '=' . $this->quoteAttributeString($title);
        } else {
            // For kbd or title-less dfn/abbr, use the attribute name as a flag.
            $attrParts[] = $type;
        }

        // Add any other attributes (id, class, data-*)
        $otherAttrs = $this->getElementAttributes($node, ['title']);
        if ($otherAttrs !== '') {
            $attrParts[] = $otherAttrs;
        }

        return '[' . $this->guardLabelStart($content) . ']' . AttributeParser::wrap(implode(' ', $attrParts));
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
        $quoted = $depth % 2 === 0
            ? "\u{201C}" . $content . "\u{201D}"
            : "\u{2018}" . $content . "\u{2019}";

        // If there's a cite attribute, wrap in span with the attribute
        $cite = $node->getAttribute('cite');
        if ($cite !== '') {
            return '[' . $quoted . ']{cite=' . $this->quoteAttributeString($cite) . '}';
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
            $attrs = $this->figureAttributes($node, $img);
            $output .= $this->processImage($img) . ($attrs === '' ? '' : AttributeParser::wrap($attrs)) . "\n";
        } elseif ($this->hasOnlySupportedFigureContent($node) && $blockquote instanceof DOMElement) {
            $attrs = $this->figureAttributes($node, $blockquote);
            if ($attrs !== '') {
                $output .= "\n" . AttributeParser::wrap($this->blockAttributeLines($attrs)) . "\n";
            }
            // Remove the trailing blank line since caption follows immediately
            $output .= trim($this->processBlockquote($blockquote)) . "\n";
        } else {
            return $this->processGenericFigureContent($node);
        }

        if ($caption instanceof DOMElement) {
            $output .= $this->formatCaptionText(trim($this->processChildren($caption)), $caption);
        }

        return $output . "\n\n";
    }

    /**
     * The attributes of a figure without those its image or quote sets too: Djot reads them from there.
     */
    protected function figureAttributes(DOMElement $figure, DOMElement $content): string
    {
        $own = [];
        foreach ($content->attributes as $attribute) {
            if ($attribute->name !== 'class') {
                $own[] = $attribute->name;
            }
        }

        return $this->getElementAttributes($figure, $own);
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

        return AttributeParser::wrap($this->blockAttributeLines($attrs)) . "\n";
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

        return AttributeParser::wrap($attrs);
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
        $allSkip = array_merge($this->skipAttributes, $skipAttrs);

        // Process id first, then class (if not skipped)
        $classes = in_array('class', $allSkip, true) ? [] : $this->getElementClassList($node);
        $parts = $this->identityAttributeParts($node->getAttribute('id'), $classes);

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
            // Another character, like the dot in `x-on:click.prevent`, would make the whole block text.
            if (preg_match('/^[\w:-]+$/D', $name) !== 1) {
                continue;
            }

            $value = $attr->value;
            if ($value === '') {
                // Boolean attribute, which has no bare form for every name
                $parts[] = preg_match('/^[a-zA-Z][\w-]*$/D', $name) === 1 ? $name : $name . '=""';
            } else {
                $parts[] = $name . '=' . $this->quoteAttributeValue($value);
            }
        }

        return implode(' ', $parts);
    }

    protected function formatCaptionText(string $captionText, ?DOMElement $caption = null): string
    {
        $lines = preg_split(self::LINE_END, $captionText) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            return '';
        }

        $firstLine = array_shift($lines);
        $attributes = $caption instanceof DOMElement ? $this->formatBlockAttributes($caption) : '';
        // Right below an image or a quote the attribute line would be text of that paragraph.
        $output = ($attributes !== '' ? "\n" . $attributes : '') . '^ ' . $firstLine . "\n";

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
        // Held code blocks go into this converter's store, restored with the rest.
        $converter->codeBlocks = &$this->codeBlocks;
        $converter->storedDivFences = &$this->storedDivFences;
        $converter->codeBlockNonce = $this->codeBlockNonce;
        $converter->footnoteLabels = &$this->footnoteLabels;
        $converter->usedFootnoteLabels = &$this->usedFootnoteLabels;

        $doc = $this->loadHtml('<?xml encoding="UTF-8"><span>', $this->escapeTextareaMarkup($html), '</span>');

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
                $this->footnoteDefinitions[$this->footnoteLabel($label)] = $content;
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
        // A list or code block after the marker would need its continuation lines indented past
        // the `[^label]: ` prefix; starting it on its own line keeps it inside.
        // So would a multi-line block attribute: its lines must be indented past its `{`.
        // Block quote markers in front of the `{` count too.
        if (
            count($lines) > 1 && (preg_match('/^(?:[-*+]|\(?[0-9A-Za-z]+[.)]) |^(?:`{3}|\x01)/', $lines[0]) === 1
            || (preg_match('/^((?:> ?)*)\{/', $lines[0], $quote) === 1
                && str_starts_with(
                    (string)preg_replace('/^(?:> ?){' . substr_count($quote[1], '>') . '}/', '', $lines[1]),
                    $this->attributeLineBreakMarker(),
                )))
        ) {
            array_unshift($lines, '');
        }
        $firstLine = $lines[0];
        $lines = array_slice($lines, 1);
        $formatted = rtrim('[^' . $label . ']: ' . $firstLine);

        foreach ($lines as $line) {
            $formatted .= "\n  " . $line;
        }

        return $formatted;
    }

    /**
     * `[^` opens a footnote reference, so a label starting with generated `^x^`
     * gets an empty attribute set in front.
     */
    protected function guardLabelStart(string $label): string
    {
        return str_starts_with($label, '^') ? '{}' . $label : $label;
    }

    protected function escapeLinkOrImageLabel(string $text): string
    {
        // A backtick would open a code span that runs past the label.
        return str_replace(
            ['\\', '[', ']', '`'],
            ['\\\\', '\[', '\]', '\`'],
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
        // Straight quotes are escaped so they do not turn into curly ones.
        $escaped = preg_replace('/[\\\\`*\[\]{}~^<"\']/', '\\\\$0', $text) ?? $text;
        $firstPunctuation = true;
        $escaped = preg_replace_callback(
            '/\x{2014}|\x{2013}|\x{2026}|---|--|\.\.\./u',
            static function (array $match) use ($atLineStart, &$firstPunctuation, $escaped): string {
                $isLeading = $atLineStart && $firstPunctuation && str_starts_with(ltrim($escaped), $match[0]);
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
        $indent = strspn($text, " \t\n");
        if ($indent > 0) {
            return substr($text, 0, $indent) . $this->escapeLeadingBlockMarker(substr($text, $indent));
        }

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
                // Text after a hard break starts a line too.
                return $current->previousSibling instanceof DOMElement
                    && strtolower($current->previousSibling->tagName) === 'br';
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

    /**
     * The first line and the rest are held apart, so the rest sits on its own line
     * and takes the continuation indent, not a list marker or footnote label.
     */
    protected function holdCodeBlock(string $content): string
    {
        $parts = explode("\n", str_replace(["\r\n", "\r"], "\n", $content), 2);
        $held = [];
        foreach ($parts as $part) {
            $this->codeBlocks[] = $part;
            $held[] = "\x01" . $this->codeBlockNonce . (count($this->codeBlocks) - 1) . "\x01";
        }

        return implode("\n", $held);
    }

    /**
     * Put held code blocks back; each line gets what preceded the placeholder on
     * its line (list indentation, quote markers).
     */
    protected function restoreCodeBlocks(string $djot): string
    {
        $open = "\x01" . $this->codeBlockNonce;
        if ($this->codeBlocks === [] || !str_contains($djot, $open)) {
            return $djot;
        }

        $lines = explode("\n", $djot);
        foreach ($lines as $index => $line) {
            $start = strpos($line, $open);
            $end = $start === false ? false : strpos($line, "\x01", $start + strlen($open));
            if ($start === false || $end === false) {
                continue;
            }
            $prefix = substr($line, 0, $start);
            $block = $this->codeBlocks[(int)substr($line, $start + strlen($open), $end - $start - strlen($open))] ?? '';
            $restored = [];
            foreach (explode("\n", $block) as $blockLine) {
                $restored[] = $blockLine === '' ? rtrim($prefix) : $prefix . $blockLine;
            }
            $lines[$index] = implode("\n", $restored) . substr($line, $end + 1);
        }

        return implode("\n", $lines);
    }

    protected function cleanup(string $djot): string
    {
        // Remove leading whitespace from lines (except in code blocks and indented content)
        $lines = explode("\n", $djot);
        $inDefinitionList = false;
        $inList = false;
        $inFootnote = false;
        $result = [];

        foreach ($lines as $line) {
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
            if (preg_match('/^\s*(?:[-*+]|\(?(?:\d+|[A-Za-z]|[ivxlcdmIVXLCDM]+)[.)])(?:\s|$)/', $line) === 1) {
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

            // Blank line (or whitespace-only line) ends definition list context but not list context;
            // runs of them collapse to one.
            if (trim($line) === '') {
                if ($result !== [] && trim($result[count($result) - 1]) === '') {
                    continue;
                }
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

        // Remove leading/trailing whitespace
        $djot = trim($djot);

        return $djot . "\n";
    }
}
