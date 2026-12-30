<?php

declare(strict_types=1);

namespace Djot\Node\Inline;

/**
 * A `[[Heading]]` link that HeadingReferenceExtension resolves when the document is rendered.
 *
 * @internal
 */
final class HeadingReference extends Link
{
    /**
     * A link policy has to see a link inside the document.
     *
     * @var string
     */
    private const UNRESOLVED = '#';

    private ?string $placeholder = null;

    public function __construct(private readonly string $target, private readonly string $displayText)
    {
        parent::__construct(self::UNRESOLVED);
        $this->appendChild(new Text($displayText));
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getDisplayText(): string
    {
        return $this->displayText;
    }

    public function toDjot(): string
    {
        return $this->target === $this->displayText ? "[[$this->target]]" : "[[$this->target|$this->displayText]]";
    }

    /**
     * Set the URL that stands for the heading during one render, or null after it.
     */
    public function setPlaceholder(?string $placeholder): void
    {
        $this->placeholder = $placeholder;
        $this->setDestination($placeholder ?? self::UNRESOLVED);
    }

    /**
     * Mark where the rendered link starts and ends, whatever its HTML looks like.
     */
    public function mark(string $html): string
    {
        return $this->placeholder === null ? $html : "<$this->placeholder>$html</$this->placeholder>";
    }
}
