<?php

declare(strict_types=1);

namespace Djot\Renderer;

use Djot\Node\Document;
use Djot\Util\DivSource;
use Djot\Util\HeadingReferenceMarkers;

/**
 * Per-render mutable state for HtmlRenderer.
 */
class RenderContext
{
    /**
     * Tracks footnote reference counts for generating unique IDs.
     *
     * @var array<string, int>
     */
    public array $footnoteRefCounts = [];

    public HeadingIdTracker $headingIdTracker;

    /**
     * Maps footnote labels to their assigned numbers (order of first reference).
     *
     * @var array<string, int>
     */
    public array $footnoteNumbers = [];

    /**
     * @var list<string|int>
     */
    public array $pendingFootnoteLabels = [];

    /**
     * Counter for footnote numbering.
     */
    public int $footnoteCounter = 0;

    /**
     * Collected footnote nodes for rendering at end.
     *
     * @var array<string, \Djot\Node\Block\Footnote>
     */
    public array $collectedFootnotes = [];

    /**
     * Deferred content renderers for inline footnotes (number => callback).
     *
     * @var array<int, \Closure(): string>
     */
    public array $inlineFootnoteRenderers = [];

    /**
     * Set once the source of a tab set or code group has to be rebuilt.
     */
    public ?DivSource $divSource = null;

    /**
     * Set only while a whole document is rendered with HeadingReferenceExtension.
     */
    public ?HeadingReferenceMarkers $headingReferences = null;

    /**
     * Set only while a whole document is rendered, until the first footnote id is taken.
     */
    public ?Document $document = null;

    /**
     * Ids of the footnotes by number.
     *
     * @var array<int, string>
     */
    public array $footnoteIds = [];

    /**
     * Ids of the references to each footnote, in render order.
     *
     * @var array<int, list<string>>
     */
    public array $footnoteRefIds = [];

    public function __construct(?HeadingIdTracker $headingIdTracker = null)
    {
        $this->headingIdTracker = $headingIdTracker ?? new HeadingIdTracker();
    }

    public function reset(): void
    {
        $this->footnoteRefCounts = [];
        $this->headingIdTracker->reset();
        $this->footnoteNumbers = [];
        $this->pendingFootnoteLabels = [];
        $this->footnoteCounter = 0;
        $this->footnoteIds = [];
        $this->footnoteRefIds = [];
        $this->releaseNodes();
    }

    /**
     * Every node keeps its whole document in memory.
     */
    public function releaseNodes(): void
    {
        $this->document = null;
        $this->collectedFootnotes = [];
        $this->inlineFootnoteRenderers = [];
        $this->headingReferences = null;
        $this->divSource = null;
    }
}
