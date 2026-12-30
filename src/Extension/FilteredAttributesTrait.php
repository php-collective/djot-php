<?php

declare(strict_types=1);

namespace Djot\Extension;

use Djot\Node\Node;
use Djot\Renderer\HtmlRenderer;

/**
 * Writes the attributes of a node with the filter the HTML renderer uses for its own elements.
 */
trait FilteredAttributesTrait
{
    private ?HtmlRenderer $attributeRenderer = null;

    /**
     * @param \Djot\Node\Node $node
     * @param array<string> $exclude
     */
    private function filteredAttributes(Node $node, array $exclude): string
    {
        return $this->attributeRenderer()->renderAttributesExcluding($node, $exclude);
    }

    /**
     * @return list<string>
     */
    private function filteredClassList(Node $node): array
    {
        return $this->attributeRenderer()->isAttributeAllowed('class') ? $node->getClassList() : [];
    }

    private function attributeRenderer(): HtmlRenderer
    {
        return $this->attributeRenderer ??= new HtmlRenderer();
    }
}
