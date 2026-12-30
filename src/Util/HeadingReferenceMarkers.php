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

        // Text, bracket, slash, URL, text, and so on. A listener may have escaped the HTML, even more than once.
        $parts = preg_split('/(<|&(?:amp;)*+lt;)(\\\\?\/|)(' . $this->prefix . '\d+__)(?:>|&(?:amp;)*+gt;)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $html = $parts[0];
        for ($i = 1, $count = count($parts); $i < $count; $i += 4) {
            [$bracket, $slash, $url, $text] = array_slice($parts, $i, 4);
            if ($slash !== '') {
                $html .= $text;
            } elseif (array_slice($parts, $i + 4, 3) !== [$bracket, '/', $url]) {
                // The end of the link was cut off or changed.
                $html .= str_replace($url, '#', $text);
            } else {
                $html .= $this->replaceLink($url, $text, $bracket === '<' ? 0 : 1 + substr_count($bracket, 'amp;'));
            }
        }

        return $html;
    }

    /**
     * @param string $url
     * @param string $html
     * @param int $escaped How often a listener has escaped the HTML. It stays as it is, only the new text is escaped as often.
     */
    private function replaceLink(string $url, string $html, int $escaped): string
    {
        if (!str_contains($html, $url)) {
            // A listener has set its own link.
            return $html;
        }
        $id = ($this->resolve)($this->references[$url]);
        if ($id === null) {
            return $this->escape($this->references[$url]->toDjot(), ENT_NOQUOTES, $escaped);
        }

        return str_replace(
            ['"' . $url . '"', $url],
            // The HTML of a listener may have single quotes around the URL.
            ['"#' . $this->escape($id, ENT_COMPAT, $escaped) . '"', '#' . $this->escape($id, ENT_QUOTES, $escaped)],
            $html,
        );
    }

    private function escape(string $text, int $quotes, int $again): string
    {
        $text = str_replace(StringUtil::NBSP_PLACEHOLDER, '&nbsp;', htmlspecialchars($text, $quotes | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
        while ($again-- > 0) {
            $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }

        return $text;
    }
}
