<?php

declare(strict_types=1);

namespace Djot\Node\Inline;

use Djot\Renderer\HeadingIdTracker;

/**
 * A `[[Heading]]` link that HeadingReferenceExtension resolves when the document is rendered.
 *
 * It holds nothing of a render: its URL is `#`, and its label is whatever its children are now.
 *
 * @internal
 */
final class HeadingReference extends Link
{
    public function __construct(private readonly string $target, string $label)
    {
        parent::__construct('#');
        $this->appendChild(new Text($label));
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    /**
     * The label as text that can stand in `[[target|label]]`. It is the target if only line breaks and spaces differ.
     */
    public function getLabel(): string
    {
        $label = trim(str_replace(']', '', (new HeadingIdTracker())->getPlainText($this)));
        $label = preg_replace('/\s*\n\s*/', "\n", $label) ?? $label;
        $words = static fn (string $text): string => preg_replace('/\s+/', ' ', $text) ?? $text;

        return $words($label) === $words($this->target) ? $this->target : $label;
    }

    /**
     * Empty without a label: a filter may have removed it, and the target can be the same text.
     */
    public function toDjot(): string
    {
        $label = $this->getLabel();

        return match ($label) {
            '' => '',
            $this->target => "[[$label]]",
            default => "[[$this->target|$label]]",
        };
    }

    /**
     * A copy at the same place in the document, for one render.
     */
    public function withDestination(string $destination): self
    {
        $copy = clone $this;
        $copy->parent = $this->parent;
        $copy->setDestination($destination);

        return $copy;
    }
}
