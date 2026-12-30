<?php

declare(strict_types=1);

namespace Djot\Util;

use Djot\Node\Block\Div;
use Djot\Node\Block\Heading;
use Djot\Node\Inline\HeadingReference;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Node;
use Djot\Renderer\HtmlRenderer;

/**
 * The Djot source of a div for the round trip, taken without touching the running render.
 *
 * @internal
 */
final class DivSource
{
    /**
     * The lines the div was parsed from, or null if it has none or needs a definition from outside.
     */
    public static function exact(Div $div): ?string
    {
        $source = $div->getSource();
        if ($source === null) {
            return null;
        }
        preg_match_all('/^[ \t>]*\[([^\]\n]+)\]:[ \t]*(\S*)/m', $source, $matches);
        $definitions = array_combine(array_map(StringUtil::normalizeLabel(...), $matches[1]), $matches[2]);

        return self::hasForeignReference($div, $definitions) ? null : $source;
    }

    /**
     * A copy to rebuild the source from: links carry their own target, and headings only an authored id.
     */
    public static function detach(Div $div): Div
    {
        $copy = clone $div;
        self::detachNode($copy);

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
     * @param array<string, string> $definitions
     */
    private static function hasForeignReference(Node $node, array $definitions): bool
    {
        if ($node instanceof Link || $node instanceof Image) {
            $label = $node->getReferenceLabel();
            $target = $node instanceof Link ? $node->getDestination() : $node->getSource();
            if ($label !== null && $target !== null && ($definitions[StringUtil::normalizeLabel($label)] ?? null) !== $target) {
                return true;
            }
        }
        foreach ($node->getNestedNodes() as $child) {
            if (self::hasForeignReference($child, $definitions)) {
                return true;
            }
        }

        return false;
    }

    private static function detachNode(Node $node): void
    {
        if ($node instanceof HeadingReference) {
            $node->setPlaceholder(null);
        } elseif ($node instanceof Link || $node instanceof Image) {
            $node->setReferenceLabel(null);
        } elseif ($node instanceof Heading && $node->getFoldedAttribute('id') === null) {
            // The importer keeps the generated id of a heading in a block, but writes no empty one.
            $node->setAttribute('id', '');
        }
        foreach ($node->getNestedNodes() as $child) {
            self::detachNode($child);
        }
    }
}
