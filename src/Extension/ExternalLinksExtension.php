<?php

declare(strict_types=1);

namespace Djot\Extension;

use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Node\Inline\Link;
use Djot\Util\UrlSafety;

/**
 * Adds target and rel attributes to external links
 *
 * External links (URLs starting with http:// or https://) will have:
 * - target="_blank" (opens in new tab)
 * - rel="noopener noreferrer" (security best practice)
 *
 * Example:
 * ```php
 * $converter = new DjotConverter();
 * $converter->addExtension(new ExternalLinksExtension());
 *
 * // Or with custom settings:
 * $converter->addExtension(new ExternalLinksExtension(
 *     internalHosts: ['example.com', 'www.example.com'],
 *     target: '_blank',
 *     rel: 'noopener',
 * ));
 * ```
 */
class ExternalLinksExtension implements ExtensionInterface
{
    /**
     * @param array<string> $internalHosts Hosts to treat as internal (won't get external link attributes)
     * @param string $target Target attribute value (e.g., '_blank')
     * @param string $rel Rel attribute value (e.g., 'noopener noreferrer')
     * @param bool $nofollow Whether to add 'nofollow' to the rel attribute
     */
    public function __construct(
        protected array $internalHosts = [],
        protected string $target = '_blank',
        protected string $rel = 'noopener noreferrer',
        protected bool $nofollow = false,
    ) {
    }

    public function register(DjotConverter $converter): void
    {
        $converter->on('render.link', function (RenderEvent $event): void {
            $node = $event->getNode();
            if (!$node instanceof Link) {
                return;
            }

            $destination = $node->getDestination();
            if ($destination === null) {
                return;
            }

            if (!$this->isExternalUrl($destination)) {
                return;
            }

            $node->setFoldedAttribute('target', $this->target);

            $rel = $this->rel;
            if ($this->nofollow && !str_contains($rel, 'nofollow')) {
                $rel .= ' nofollow';
            }
            // Values from the document or a profile stay, but `opener` would undo `noopener`.
            $values = preg_split('/\s+/', $rel . ' ' . $node->getFoldedAttribute('rel'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $values = array_filter($values, static fn (string $value): bool => strtolower($value) !== 'opener');
            $node->setFoldedAttribute('rel', implode(' ', array_unique($values)));
        });
    }

    protected function isExternalUrl(string $url): bool
    {
        // Only http: and https: URLs are considered for external handling
        if (preg_match('/^https?:/', UrlSafety::normalize($url)) !== 1) {
            return false;
        }

        $host = UrlSafety::host($url);
        if ($host === null || $host === '') {
            return false;
        }

        foreach ($this->internalHosts as $internalHost) {
            if (UrlSafety::normalizeHost($internalHost) === $host) {
                return false;
            }
        }

        return true;
    }
}
