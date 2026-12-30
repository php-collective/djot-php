<?php

declare(strict_types=1);

namespace Djot\Extension;

use Closure;
use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\HeadingReference;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Parser\InlineParser;
use Djot\Renderer\HtmlRenderer;
use Djot\Util\ExpansionBudget;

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

    /**
     * @var array<string, string>
     */
    protected array $headingTargets = [];

    /**
     * @var array<string, int>
     */
    protected array $headingTargetCounts = [];

    private ?ExpansionBudget $idBudget = null;

    public function __construct(protected string $cssClass = 'heading-ref')
    {
    }

    public function register(DjotConverter $converter): void
    {
        // Only works with HTML output - requires heading ID tracking
        $renderer = $converter->getRenderer();
        if (!$renderer instanceof HtmlRenderer) {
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

        $renderer->setHeadingReferenceResolver(function (Document $document): Closure {
            $this->clear();
            $this->idBudget = new ExpansionBudget($document->getSourceLength());

            return $this->resolveId(...);
        });
    }

    public function clear(): void
    {
        $this->headingTargets = [];
        $this->headingTargetCounts = [];
    }

    /**
     * The interface gives every converter its own copy of the extension.
     */
    public function beforeRender(Document $document): Document
    {
        return $document;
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

    private function resolveId(HeadingReference $reference): ?string
    {
        $target = $this->normalizeQuotes($reference->getTarget());
        $id = $this->headingTargets[$target] ?? null;

        return $id === null || $this->headingTargetCounts[$target] !== 1 || $this->idBudget?->charge(strlen($id)) === false
            ? null
            : $id;
    }
}
