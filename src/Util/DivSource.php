<?php

declare(strict_types=1);

namespace Djot\Util;

use Djot\Node\Block\Div;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\Abbreviation;
use Djot\Node\Inline\HeadingReference;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Renderer\HtmlRenderer;
use Djot\SafeMode;

/**
 * The Djot source of a div for the round trip, taken without touching the running render.
 *
 * @internal
 */
final class DivSource
{
    /**
     * The lines the div was parsed from, or null if the source has to be rebuilt.
     *
     * The parser and ProfileFilter drop the lines that depend on other lines or hold filtered content.
     */
    public static function exact(Div $div, HtmlRenderer $active): ?string
    {
        // The lines may hold what safe mode removes.
        return $active->isSafeModeEnabled() ? null : $div->getSource();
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
     * A copy to rebuild the source from: links carry their own allowed target, and headings only an authored id.
     */
    public static function detach(Div $div, HtmlRenderer $active): Div
    {
        $root = $div;
        while ($root->getParent() !== null) {
            $root = $root->getParent();
        }
        $copy = clone $div;
        self::detachNode($copy, $active->getSafeMode(), $root instanceof Document ? $root->getAbbreviations() : []);

        return $copy;
    }

    /**
     * A renderer without listeners and with its own ids and footnote numbers.
     */
    public static function renderer(HtmlRenderer $active): HtmlRenderer
    {
        return (new HtmlRenderer())->setRoundTripMode(true)->setSafeMode($active->getSafeMode());
    }

    /**
     * @param \Djot\Node\Node $node
     * @param \Djot\SafeMode|null $safeMode
     * @param array<string, string> $abbreviations The definitions the round trip keeps for the whole document.
     */
    private static function detachNode(Node $node, ?SafeMode $safeMode, array $abbreviations): void
    {
        foreach (array_keys($node->getAttributes()) as $name) {
            if ($safeMode?->isAttributeSafe((string)$name) === false) {
                $node->removeAttribute((string)$name);
            }
        }
        if ($node instanceof HeadingReference) {
            $node->setPlaceholder(null);
        } elseif ($node instanceof Link) {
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
