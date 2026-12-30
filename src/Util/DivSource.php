<?php

declare(strict_types=1);

namespace Djot\Util;

use Closure;
use Djot\Converter\HtmlToDjot;
use Djot\Event\RenderEvent;
use Djot\Node\Block\Div;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\Abbreviation;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Renderer\HtmlRenderer;
use Djot\SafeMode;
use WeakMap;
use WeakReference;

/**
 * The Djot source of a div for the round trip, taken without touching the running render.
 *
 * @internal
 */
final class DivSource
{
    /**
     * The classes that make a div a group or a part of one.
     *
     * @var list<string>
     */
    private const STRUCTURE = ['tabs', 'tab', 'code-group'];

    /**
     * Copies of the groups that still have to be written, by the node in the document.
     *
     * @var \WeakMap<\Djot\Node\Block\Div, \Djot\Node\Block\Div>
     */
    private WeakMap $copies;

    /**
     * What the groups inside another group look like there, by copy. Every group around them needs it again.
     *
     * @var \WeakMap<\Djot\Node\Block\Div, string>
     */
    private WeakMap $written;

    /**
     * The same for groups that go through the HTML importer.
     *
     * @var \WeakMap<\Djot\Node\Block\Div, string>
     */
    private WeakMap $imported;

    private ?Div $current = null;

    public function __construct()
    {
        $this->copies = new WeakMap();
        $this->written = new WeakMap();
        $this->imported = new WeakMap();
    }

    /**
     * The lines a code group was parsed from, or null if the source has to be rebuilt.
     *
     * The parser and ProfileFilter drop the lines that depend on other lines or hold filtered content.
     */
    public static function exact(Div $codeGroup, HtmlRenderer $active): ?string
    {
        // The lines may hold what safe mode removes.
        return $active->isSafeModeEnabled() ? null : $codeGroup->getSource();
    }

    /**
     * Have the source of every div below the node rebuilt.
     */
    public static function forget(Node $node): void
    {
        if ($node instanceof Div) {
            $node->setSource(null);
        }
        foreach ($node->getNestedNodes() as $child) {
            self::forget($child);
        }
    }

    /**
     * Keep the div and all groups in it as they are now. A group inside another one is already known.
     */
    public function snapshot(Div $div, HtmlRenderer $active): void
    {
        if (isset($this->copies[$div])) {
            return;
        }
        $root = $div;
        while ($root->getParent() !== null) {
            $root = $root->getParent();
        }
        $copy = clone $div;
        $this->addCopies($div, $copy);
        $this->copies[$div] = $copy;
        self::detachNode($copy, $active->getSafeMode(), $root instanceof Document ? $root->getAbbreviations() : []);
    }

    /**
     * The copy to rebuild the source from: links carry their own allowed target, and headings only an authored id.
     */
    public function detach(Div $div, HtmlRenderer $active): Div
    {
        $this->snapshot($div, $active);
        $copy = $this->copies[$div];
        unset($this->copies[$div]);

        return $copy;
    }

    /**
     * A renderer without listeners of others and with its own ids and footnote numbers.
     */
    public function renderer(HtmlRenderer $active): HtmlRenderer
    {
        $renderer = (new HtmlRenderer())->setRoundTripMode(true)->setSafeMode($active->getSafeMode())->setDivSource($this);
        // Weak, so that the renderer is freed without the cycle collector, which pauses during a render.
        $reference = WeakReference::create($renderer);
        $renderer->on('render.div', function (RenderEvent $event) use ($reference): void {
            $div = $event->getNode();
            $renderer = $reference->get();
            if ($renderer === null || !$div instanceof Div || $div === $this->current || !self::isGroup($div)) {
                return;
            }
            $this->imported[$div] ??= ($div->hasClass('code-group') ? self::exact($div, $renderer) : null) ?? $this->import($div, $renderer);
            $event->setHtml('<div data-djot-src="' . StringUtil::escapeHtml($this->imported[$div]) . "\"></div>\n");
        });

        return $renderer;
    }

    /**
     * @param \Djot\Node\Block\Div $div
     * @param \Closure(): string $write
     */
    public function once(Div $div, Closure $write): string
    {
        return self::isGroup($div) ? $this->written[$div] ??= $write() : $write();
    }

    private function import(Div $div, HtmlRenderer $renderer): string
    {
        $outer = $this->current;
        $this->current = $div;
        try {
            return trim((new HtmlToDjot(trustedRoundTrip: true))->convert($renderer->renderNodeFragment($div)), "\n");
        } finally {
            $this->current = $outer;
        }
    }

    private static function isGroup(Div $div): bool
    {
        return $div->hasClass('tabs') || $div->hasClass('code-group');
    }

    private function addCopies(Node $node, Node $copy): void
    {
        $copies = $copy->getNestedNodes();
        foreach ($node->getNestedNodes() as $index => $child) {
            if ($child instanceof Div && $copies[$index] instanceof Div && self::isGroup($child)) {
                $this->copies[$child] = $copies[$index];
            }
            $this->addCopies($child, $copies[$index]);
        }
    }

    /**
     * @param \Djot\Node\Node $node
     * @param \Djot\SafeMode|null $safeMode
     * @param array<string, string> $abbreviations The definitions the round trip keeps for the whole document.
     */
    private static function detachNode(Node $node, ?SafeMode $safeMode, array $abbreviations): void
    {
        $structure = $node instanceof Div ? array_intersect($node->getClassList(), self::STRUCTURE) : [];
        foreach (array_keys($node->getAttributes()) as $name) {
            if ($safeMode?->isAttributeSafe((string)$name) === false) {
                $node->removeAttribute((string)$name);
            }
        }
        if ($structure !== [] && !$node->hasAttribute('class')) {
            $node->setAttribute('class', implode(' ', $structure));
        }
        if ($node instanceof Link) {
            $node->setReferenceLabel(null);
            if ($node->getDestination() !== null) {
                $node->setDestination(self::allowedUrl($node->getDestination(), $safeMode));
            }
        } elseif ($node instanceof Image) {
            $node->setReferenceLabel(null);
            $node->setSource(self::allowedUrl($node->getSource(), $safeMode));
        } elseif ($node instanceof Heading && $node->getFoldedAttribute('id') === null) {
            // The importer keeps the generated id of a heading in a block, but writes no empty one.
            $node->setAttribute('id', '');
        }
        foreach ($node->getChildren() as $index => $child) {
            $text = $child instanceof Abbreviation ? $child->getChildren()[0] ?? null : null;
            if ($child instanceof Abbreviation && $text instanceof Text && ($abbreviations[$text->getContent()] ?? null) === $child->getTitle()) {
                $node->replaceChild($index, $text);
            }
        }
        foreach ($node->getNestedNodes() as $child) {
            self::detachNode($child, $safeMode, $abbreviations);
        }
    }

    private static function allowedUrl(string $url, ?SafeMode $safeMode): string
    {
        $url = UrlSafety::sanitize($url);

        return $safeMode === null ? $url : $safeMode->sanitizeUrl($url);
    }
}
