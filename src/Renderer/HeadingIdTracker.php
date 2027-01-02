<?php

declare(strict_types=1);

namespace Djot\Renderer;

use Closure;
use Djot\Node\Block\BlockNode;
use Djot\Node\Block\Heading;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Math;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Symbol;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Util\StringUtil;

/**
 * Shared service for generating and deduplicating heading IDs
 *
 * Used by HtmlRenderer, TableOfContentsExtension, and HeadingPermalinksExtension
 * to ensure consistent heading IDs across all consumers.
 *
 * Uses spl_object_id caching so the same heading node always returns the same ID
 * regardless of how many times it's queried.
 */
class HeadingIdTracker
{
    /**
     * Tracks used IDs for deduplication
     *
     * @var array<string, int>
     */
    protected array $usedIds = [];

    /**
     * Counter for auto-generated section IDs (when heading has no text)
     */
    protected int $sectionCounter = 0;

    /**
     * Cache of resolved IDs per heading node (keyed by spl_object_id)
     *
     * @var array<int, string>
     */
    protected array $resolvedIds = [];

    /**
     * Cache of plain text per node (keyed by spl_object_id)
     *
     * Caching ensures the first caller captures the original text before
     * any extensions modify the node tree (e.g., HeadingPermalinksExtension
     * appending a permalink symbol).
     *
     * @var array<int, string>
     */
    protected array $resolvedTexts = [];

    /**
     * @param \Closure(string): string|null $idTransformer Optional transform applied
     *     to the spec-normalized id (e.g. ASCII transliteration for URL/CSS
     *     portability). Null (default) leaves the jgm/djot#393 unicode-preserving id
     *     unchanged. Set via an extension such as AsciiHeadingIdsExtension.
     */
    public function __construct(protected ?Closure $idTransformer = null)
    {
    }

    /**
     * Set the optional id transform (see the constructor). Used by extensions to
     * adjust generated ids without forking the core spec slugger.
     *
     * @param \Closure(string): string|null $idTransformer
     */
    public function setIdTransformer(?Closure $idTransformer): void
    {
        $this->idTransformer = $idTransformer;
    }

    /**
     * Get the unique ID for a heading node
     *
     * Returns a cached result if this heading has already been resolved.
     * Otherwise generates, deduplicates, and caches the ID.
     */
    public function getIdForHeading(Heading $node): string
    {
        $objectId = spl_object_id($node);
        if (isset($this->resolvedIds[$objectId])) {
            return $this->resolvedIds[$objectId];
        }

        $id = $this->generateId($node);
        $this->resolvedIds[$objectId] = $id;

        return $id;
    }

    /**
     * Track an explicit ID from a non-heading element
     *
     * This prevents auto-generated heading IDs from conflicting
     * with explicitly set IDs on other elements.
     */
    public function trackId(string $id): void
    {
        // Reserve what the renderer writes.
        $id = StringUtil::scrubInvalidUtf8($id);
        if ($id !== '' && !isset($this->usedIds[$id])) {
            $this->usedIds[$id] = 0;
        }
    }

    /**
     * Reserve every explicit `id` attribute in the document subtree
     *
     * Walks the AST and `trackId`s any node with an explicit `id`, so
     * later heading auto-id generation dedupes against the entire
     * document's explicit ids regardless of their position. Run once
     * up-front by both the renderer and the implicit-reference pass so
     * the two compute the same heading ids (parser/render parity).
     */
    public function reserveExplicitIds(Node $node): void
    {
        $id = $node->getFoldedAttribute('id');
        if ($id !== null) {
            $this->trackId($id);
        }

        foreach ($node->getNestedNodes() as $child) {
            $this->reserveExplicitIds($child);
        }
    }

    /**
     * Settle all heading ids before footnote ids are taken, if a heading could want one of those
     *
     * A heading keeps its id, and the footnote takes the next free one.
     */
    public function reserveFootnoteLikeHeadingIds(Node $document): void
    {
        $headings = [];
        $collides = false;
        $this->collectHeadings($document, $headings);
        foreach ($headings as $heading) {
            $text = $this->extractPlainText($heading, forId: true);
            if (preg_match('/\p{N}/u', $text) !== 0 && preg_match('/^fn(?:ref)?[0-9]/', $this->normalizeId($text)) === 1) {
                $collides = true;

                break;
            }
        }
        if (!$collides) {
            return;
        }
        foreach ($headings as $heading) {
            $this->getIdForHeading($heading);
        }
    }

    /**
     * @param \Djot\Node\Node $node
     * @param list<\Djot\Node\Block\Heading> $headings
     */
    private function collectHeadings(Node $node, array &$headings): void
    {
        foreach ($node->getNestedNodes() as $child) {
            if ($child instanceof Heading) {
                $headings[] = $child;
            } elseif ($child instanceof BlockNode) {
                $this->collectHeadings($child, $headings);
            }
        }
    }

    /**
     * Normalize heading text into an identifier (jgm/djot#393)
     *
     * 1. Reverse the parser's smart-punctuation back to its ASCII source
     *    (`'`, `"`, `--`, `...`), so the id is derived from the source text
     *    rather than the presentational glyphs. The djot.js reference builds
     *    ids from the source (its smart_punctuation nodes carry the ASCII
     *    text), so `# Bob's Guide` yields an id from `Bob's Guide`, not from
     *    the rendered `Bob<U+2019>s Guide`.
     * 2. Slug the text: replace each maximal run of non-alphanumeric ASCII with a
     *    single '-' and trim; non-ASCII characters and letter case are preserved.
     * 3. If an id transform is set (e.g. ASCII transliteration via
     *    AsciiHeadingIdsExtension), apply it to the slug and re-slug the result
     *    (the transform may reintroduce spaces/punctuation, e.g. romanization).
     * 4. Prefix with 's-' if the result starts with a digit, so the id is a valid
     *    bare CSS selector (querySelector('#9-x') would otherwise throw). This is
     *    orthogonal to #393, which governs punctuation only.
     *
     * Returns '' when nothing usable remains (all-punctuation text, or a transform
     * that reduces the text to nothing); the caller then falls back to a generated
     * `s-N` id.
     */
    public function normalizeId(string $text): string
    {
        $id = $this->slug($this->deTypography($text));

        if ($this->idTransformer !== null) {
            $id = $this->slug(($this->idTransformer)($id));
        }

        if ($id !== '' && preg_match('/^\p{N}/u', $id)) {
            $id = 's-' . $id;
        }

        return $id;
    }

    /**
     * jgm/djot#393 slug step: replace each maximal run of non-alphanumeric ASCII
     * with a single '-' and trim. Non-ASCII characters and letter case are kept.
     */
    protected function slug(string $text): string
    {
        // An escaped space (NBSP_PLACEHOLDER) separates words like a space.
        $text = str_replace(StringUtil::NBSP_PLACEHOLDER, ' ', $text);

        return trim(preg_replace('/[^0-9A-Za-z\x{0080}-\x{10FFFF}]+/u', '-', StringUtil::scrubInvalidUtf8($text)) ?? $text, '-');
    }

    /**
     * Reverse the parser's default smart-punctuation substitutions to their ASCII
     * source before an id is slugged, so an id never depends on presentational
     * typography. The InlineParser always renders apostrophes as U+2019 and
     * converts `"`, `--`, `---` and `...` to their typographic forms; without this
     * step those non-ASCII glyphs survive slug() (>= U+0080 is preserved) and leak
     * into the id (e.g. `Bob<U+2019>s-Guide` instead of `Bob-s-Guide`).
     *
     * Only the core, locale-independent glyphs are mapped here. Locale quote glyphs
     * from the opt-in SmartQuotesExtension (guillemets, low-9 quotes) are not
     * reversed, since those code points can also be legitimate heading content.
     *
     * Limitation: the parser bakes smart punctuation into plain text nodes, so a
     * literal author-typed glyph (e.g. a real U+2013 in the source) is
     * indistinguishable from a parser-generated one and is reversed the same way.
     * The djot.js reference avoids this by carrying the source on dedicated
     * smart-punctuation nodes; matching that would need node-level source tracking.
     * In practice the collapse only affects rare literal-typographic headings and is
     * consistent with the sibling carve-php implementation.
     */
    protected function deTypography(string $text): string
    {
        return strtr($text, [
            "\u{2018}" => "'", // left single quotation mark
            "\u{2019}" => "'", // right single quotation mark / apostrophe
            "\u{201C}" => '"', // left double quotation mark
            "\u{201D}" => '"', // right double quotation mark
            "\u{2013}" => '--', // en dash (source: --)
            "\u{2014}" => '---', // em dash (source: ---)
            "\u{2026}" => '...', // horizontal ellipsis (source: ...)
        ]);
    }

    /**
     * Get plain text content of a node
     *
     * For Heading nodes, the result is cached by spl_object_id so that
     * the original text is preserved even if extensions later modify
     * the heading's children (e.g., appending a permalink symbol).
     */
    public function getPlainText(Node $node): string
    {
        if ($node instanceof Heading) {
            $objectId = spl_object_id($node);
            if (isset($this->resolvedTexts[$objectId])) {
                return $this->resolvedTexts[$objectId];
            }

            $text = $this->extractPlainText($node);
            $this->resolvedTexts[$objectId] = $text;

            return $text;
        }

        return $this->extractPlainText($node);
    }

    /**
     * Recursively extract plain text from a node tree
     *
     * When $forId is true, non-textual elements that the djot spec excludes
     * from auto-generated heading identifiers are skipped: symbols (`:name:`)
     * and footnote references (`[^label]`). See jgm/djot#393. Otherwise the
     * full human-readable text is returned (e.g. for TOC labels), with
     * symbols rendered as `:name:`. Image alt text counts for the id only.
     */
    protected function extractPlainText(Node $node, bool $forId = false): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            if ($child instanceof FootnoteRef) {
                continue;
            }

            if ($child instanceof Text || $child instanceof EscapedText) {
                $text .= $child->getContent();
            } elseif ($child instanceof SoftBreak || $child instanceof HardBreak) {
                $text .= ' ';
            } elseif ($child instanceof Code || $child instanceof Math) {
                $text .= $child->getContent();
            } elseif ($child instanceof Symbol) {
                if (!$forId) {
                    $text .= ':' . $child->getName() . ':';
                }
            } elseif ($child instanceof Image) {
                // djot.js takes an image's alt text into the id.
                if ($forId) {
                    $text .= $child->getAlt();
                }
            } elseif ($child instanceof Node) {
                $text .= $this->extractPlainText($child, $forId);
            }
        }

        return $text;
    }

    /**
     * Reset all state (called per render)
     */
    public function reset(): void
    {
        $this->usedIds = [];
        $this->sectionCounter = 0;
        $this->resolvedIds = [];
        $this->resolvedTexts = [];
    }

    /**
     * Generate and deduplicate an ID for a heading
     */
    protected function generateId(Heading $node): string
    {
        // If heading has explicit id attribute, use it
        $idAttr = $node->getFoldedAttribute('id');
        if ($idAttr !== null) {
            $id = StringUtil::scrubInvalidUtf8($idAttr);
            // Track explicit IDs so auto-generated IDs don't conflict
            if (!isset($this->usedIds[$id])) {
                $this->usedIds[$id] = 0;
            }

            return $id;
        }

        // Warm the plain-text cache so display consumers (TOC, permalinks)
        // still see the pre-mutation text including symbols.
        $this->getPlainText($node);

        // The identifier itself is formed from the plain text content
        // excluding non-textual elements such as symbols and footnote
        // references (jgm/djot#393).
        $idText = $this->extractPlainText($node, forId: true);
        $baseId = $this->normalizeId($idText);

        if ($baseId === '') {
            // No usable content: empty heading, all-punctuation text, or a
            // script the transliterator could not reduce to ASCII. Fall
            // back to a generated `s-N` id, skipping any `s-N` already
            // reserved (by `reserveExplicitIds`, an explicit `{#s-N}`, or
            // a prior heading) so the fallback never produces a duplicate.
            // Parser/render parity is preserved by `BlockParser`'s
            // post-parse rewrite (#184) which re-targets implicit refs to
            // the renderer-visible deduped id.
            do {
                $this->sectionCounter++;
                $fallback = 's-' . $this->sectionCounter;
            } while (isset($this->usedIds[$fallback]));

            $this->usedIds[$fallback] = 0;

            return $fallback;
        }

        // Track and deduplicate
        return $this->dedupe($baseId);
    }

    /**
     * Reserve a unique id in the document id namespace.
     *
     * Returns $baseId when free, otherwise the next free numeric suffix
     * ($baseId-1, -2, ...), skipping candidates already reserved by explicit
     * attributes or previously generated ids. Used by extensions (tabs,
     * code groups) so their generated DOM ids never duplicate an explicit
     * `{#id}` attribute or a generated heading id.
     */
    public function uniqueId(string $baseId): string
    {
        return $this->dedupe($baseId);
    }

    /**
     * Reserve $baseId when free, otherwise take the next free suffix.
     */
    protected function dedupe(string $baseId): string
    {
        if (!isset($this->usedIds[$baseId])) {
            $this->usedIds[$baseId] = 0;

            return $baseId;
        }

        // Already used. Find the next suffix that isn't itself reserved —
        // an explicit `{#Foo-1}` must not be silently overridden by an
        // auto-id collision on `# Foo`.
        do {
            $this->usedIds[$baseId]++;
            $candidate = $baseId . '-' . $this->usedIds[$baseId];
        } while (isset($this->usedIds[$candidate]));

        $this->usedIds[$candidate] = 0;

        return $candidate;
    }
}
