<?php

declare(strict_types=1);

namespace Djot\Util;

use Closure;
use Djot\Node\Inline\HeadingReference;

/**
 * Finds the heading references of one render again in its HTML, whatever listeners made of them.
 *
 * @internal
 */
final class HeadingReferenceMarkers
{
    private readonly string $prefix;

    /**
     * @var array<string, \Djot\Node\Inline\HeadingReference>
     */
    private array $references = [];

    /**
     * @param \Closure(\Djot\Node\Inline\HeadingReference): ?string $resolve Returns the id of the heading.
     */
    public function __construct(private readonly Closure $resolve)
    {
        $this->prefix = '__djot_heading_ref_' . bin2hex(random_bytes(8)) . '_';
    }

    /**
     * The URL that stands for the heading until its id is known. It also names the marker of the link.
     */
    public function add(HeadingReference $reference): string
    {
        $url = $this->prefix . count($this->references) . '__';
        $this->references[$url] = $reference;

        return $url;
    }

    public function replace(string $html): string
    {
        if ($this->references === []) {
            return $html;
        }

        // Text, bracket, slash, URL, text, and so on. A listener may have escaped the HTML into an attribute.
        $parts = preg_split('/(<|&lt;)(\/?)(' . $this->prefix . '\d+__)(?:>|&gt;)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $html = $parts[0];
        for ($i = 1, $count = count($parts); $i < $count; $i += 4) {
            [$bracket, $slash, $url, $text] = array_slice($parts, $i, 4);
            if ($slash !== '') {
                $html .= $text;
            } elseif (($parts[$i + 6] ?? null) !== $url) {
                // The end of the link was cut off.
                $html .= str_replace($url, '#', $text);
            } elseif ($bracket === '<') {
                $html .= $this->replaceLink($url, $text);
            } else {
                $html .= StringUtil::escapeHtml($this->replaceLink($url, htmlspecialchars_decode($text, ENT_QUOTES | ENT_HTML5)));
            }
        }

        return $html;
    }

    private function replaceLink(string $url, string $html): string
    {
        if (!str_contains($html, $url)) {
            // A listener has set its own link.
            return $html;
        }
        $id = ($this->resolve)($this->references[$url]);
        if ($id === null) {
            return str_replace(
                StringUtil::NBSP_PLACEHOLDER,
                '&nbsp;',
                htmlspecialchars($this->references[$url]->toDjot(), ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            );
        }

        return str_replace(
            ['"' . $url . '"', $url],
            // The HTML of a listener may have single quotes around the URL.
            ['"#' . $this->escapeId($id, ENT_COMPAT) . '"', '#' . $this->escapeId($id, ENT_QUOTES)],
            $html,
        );
    }

    private function escapeId(string $id, int $quotes): string
    {
        return str_replace(StringUtil::NBSP_PLACEHOLDER, '&nbsp;', htmlspecialchars($id, $quotes | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }
}
