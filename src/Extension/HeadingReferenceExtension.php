<?php

declare(strict_types=1);

namespace Djot\Extension;

use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\HeadingReference;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\InlineParser;
use Djot\Renderer\HtmlRenderer;
use Djot\Util\ExpansionBudget;
use Djot\Util\StringUtil;
use Random\RandomException;

/**
 * Resolves [[Heading Text]] references to headings in the current document.
 *
 * Supports custom display text: [[Heading Text|click here]]
 *
 * This extension is intentionally limited to intra-document heading references.
 * It resolves links by heading text, not by author-guessed generated IDs, so
 * authors do not need to depend on the renderer's slug generation rules.
 *
 * Because it uses the same [[...]] syntax as WikilinksExtension, the two
 * extensions cannot be used together on the same converter instance.
 *
 * Note: This extension only works with HtmlRenderer. For non-HTML renderers,
 * [[Heading Text]] syntax will be rendered as literal text.
 */
class HeadingReferenceExtension implements ResettableExtensionInterface, BeforeRenderExtensionInterface
{
    private ?InlineParser $inlineParser = null;

    protected string $placeholderPrefix = '';

    /**
     * @var array<string, string>
     */
    protected array $headingTargets = [];

    /**
     * @var array<string, int>
     */
    protected array $headingTargetCounts = [];

    /**
     * @var array<string, \Djot\Node\Inline\HeadingReference>
     */
    private array $placeholders = [];

    protected int $placeholderCounter = 0;

    private ?ExpansionBudget $idBudget = null;

    public function __construct(protected string $cssClass = 'heading-ref')
    {
    }

    public function register(DjotConverter $converter): void
    {
        // Only works with HTML output - requires heading ID tracking
        if (!$converter->getRenderer() instanceof HtmlRenderer) {
            return;
        }

        $inlineParser = $converter->getParser()->getInlineParser();
        $this->inlineParser = $inlineParser;
        $tracker = $converter->getHeadingIdTracker();

        $converter->on('render.heading', function (RenderEvent $event) use ($tracker): void {
            $node = $event->getNode();
            if (!$node instanceof Heading) {
                return;
            }

            $text = trim($tracker->getPlainText($node));
            if ($text === '') {
                return;
            }

            // Normalize quotes so headings with smart quotes can be matched
            // by references using straight quotes
            $normalizedText = $this->normalizeQuotes($text);

            $id = $tracker->getIdForHeading($node);
            $this->headingTargetCounts[$normalizedText] = ($this->headingTargetCounts[$normalizedText] ?? 0) + 1;

            if (!isset($this->headingTargets[$normalizedText])) {
                $this->headingTargets[$normalizedText] = $id;
            }
        });

        // Pattern: [[Heading Text]] or [[Heading Text|Display Text]]
        $inlineParser->addInlinePattern(
            '/\[\[([^\]|#][^\]|]*)(?:\|([^\]]+))?\]\]/',
            function (string $match, array $groups, InlineParser $parser): Link|Text {
                $target = trim($groups[1]);
                $displayText = isset($groups[2]) ? trim($groups[2]) : $target;
                if ($parser->isInsideLink()) {
                    return new Text($displayText);
                }

                $link = new HeadingReference($target, $displayText);
                foreach (explode(' ', $this->cssClass) as $class) {
                    if ($class !== '') {
                        $link->addClass($class);
                    }
                }

                return $link;
            },
        );

        $converter->addOutputTransformer(function (string $html): string {
            return $this->resolveRenderedReferences($html);
        });
    }

    public function clear(): void
    {
        $this->headingTargets = [];
        $this->headingTargetCounts = [];
    }

    public function beforeRender(Document $document): Document
    {
        $this->idBudget = new ExpansionBudget($document->getSourceLength());
        // A render that failed has not released its links.
        $this->releasePlaceholders();
        $this->assignPlaceholders($document);

        return $document;
    }

    protected function generatePlaceholder(): string
    {
        if ($this->placeholderPrefix === '') {
            $this->placeholderPrefix = $this->generatePlaceholderPrefix();
        }

        return $this->placeholderPrefix . $this->placeholderCounter++ . '__';
    }

    protected function generatePlaceholderPrefix(): string
    {
        try {
            return '__djot_heading_ref_' . bin2hex(random_bytes(8)) . '_';
        } catch (RandomException) {
            return '__djot_heading_ref_' . uniqid('', true) . '_';
        }
    }

    /**
     * Normalize quotes for comparison.
     *
     * The parser converts straight quotes to smart quotes in heading text,
     * but reference targets keep the original straight quotes. This method
     * normalizes both to straight quotes for reliable matching.
     */
    protected function normalizeQuotes(string $text): string
    {
        $configured = $this->inlineParser?->getQuoteCharacters() ?? [];

        return strtr($text, array_filter([
            $configured['openDouble'] ?? '' => '"',
            $configured['closeDouble'] ?? '' => '"',
            $configured['openSingle'] ?? '' => "'",
            $configured['closeSingle'] ?? '' => "'",
        ], static fn (string $quote): bool => $quote !== '', ARRAY_FILTER_USE_KEY) + [
            "\u{201C}" => '"',
            "\u{201D}" => '"',
            "\u{2018}" => "'",
            "\u{2019}" => "'",
        ]);
    }

    /**
     * Mirror HtmlRenderer::escape().
     */
    protected function escape(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return str_replace(StringUtil::NBSP_PLACEHOLDER, '&nbsp;', $escaped);
    }

    /**
     * Mirror HtmlRenderer::escapeAttribute().
     */
    protected function escapeAttribute(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_COMPAT | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return str_replace(StringUtil::NBSP_PLACEHOLDER, '&nbsp;', $escaped);
    }

    protected function resolveRenderedReferences(string $html): string
    {
        if ($this->placeholders !== []) {
            // Text, slash, placeholder, text, slash, placeholder, and so on.
            $parts = preg_split('/<(\/?)(' . preg_quote($this->placeholderPrefix, '/') . '\d+__)>/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
            $html = $parts[0];
            for ($i = 1, $count = count($parts); $i < $count; $i += 3) {
                $html .= $parts[$i] === '' && isset($parts[$i + 3])
                    ? $this->resolveRenderedReference($parts[$i + 1], $parts[$i + 2])
                    : $parts[$i + 2];
            }
        }
        $this->releasePlaceholders();

        return $html;
    }

    private function resolveRenderedReference(string $placeholder, string $html): string
    {
        if (!isset($this->placeholders[$placeholder]) || !str_contains($html, $placeholder)) {
            // A listener has set its own link.
            return $html;
        }
        $id = $this->resolveId($placeholder);

        return $id === null
            ? $this->escape($this->placeholders[$placeholder]->toDjot())
            : str_replace(
                ['"' . $placeholder . '"', $placeholder],
                // The HTML of a listener may have single quotes around the URL.
                ['"#' . $this->escapeAttribute($id) . '"', '#' . htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')],
                $html,
            );
    }

    private function resolveId(string $placeholder): ?string
    {
        $target = $this->normalizeQuotes($this->placeholders[$placeholder]->getTarget());
        $id = $this->headingTargets[$target] ?? null;

        return $id === null || $this->headingTargetCounts[$target] !== 1 || $this->idBudget?->charge(strlen($id)) === false
            ? null
            : $id;
    }

    private function releasePlaceholders(): void
    {
        foreach ($this->placeholders as $reference) {
            $reference->setPlaceholder(null);
        }
        $this->placeholders = [];
    }

    private function assignPlaceholders(Node $node): void
    {
        if ($node instanceof HeadingReference) {
            $placeholder = $this->generatePlaceholder();
            $node->setPlaceholder($placeholder);
            $this->placeholders[$placeholder] = $node;
        }

        foreach ($node->getNestedNodes() as $child) {
            $this->assignPlaceholders($child);
        }
    }
}
