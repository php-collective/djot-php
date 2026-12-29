<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Reduces HTML from djot-php and from a GFM reader to the content both formats can
 * carry, so the two outputs of the same document compare equal.
 *
 * Dropped by design: attributes other than href, src, alt, title, start and table
 * alignment (an empty alt and start="1" count as absent); span, div and section wrappers; list tightness. A footnote reference
 * is replaced by the canonical content of the note it points to, so a reference
 * that resolves to the wrong note shows up as a difference.
 */
class HtmlCanonicalizer
{
    /**
     * @var array
     */
    private const BLOCKS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li',
        'blockquote', 'pre',
        'table', 'tr', 'th', 'td', 'hr', 'dl', 'dt', 'dd',
    ];

    /**
     * @var array
     */
    private const UNWRAP = ['html', 'body', 'span', 'div', 'section', 'thead', 'tbody', 'figure'];

    /**
     * @var array
     */
    private const ATTRIBUTES = [
        'a' => ['href', 'title'],
        'img' => ['alt', 'src', 'title'],
        'ol' => ['start'],
    ];

    /**
     * @var array<string, \DOMElement>
     */
    private array $notes = [];

    /**
     * @var array<string, true>
     */
    private array $expanding = [];

    public function canonicalize(string $html): string
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $this->notes = [];
        $this->expanding = [];
        $sections = [];
        foreach ($xpath->query('//*[@role="doc-endnotes"] | //section[contains(@class, "footnotes")]') ?: [] as $section) {
            $sections[] = $section;
            if (!$section instanceof DOMElement) {
                continue;
            }
            foreach ($section->getElementsByTagName('li') as $item) {
                if ($item->hasAttribute('id')) {
                    $this->notes[$item->getAttribute('id')] = $item;
                }
            }
        }
        foreach ($sections as $section) {
            $section->parentNode?->removeChild($section);
        }

        $body = $document->getElementsByTagName('body')->item(0);

        return $body === null ? '' : $this->tidy($this->children($body));
    }

    private function children(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->node($child);
        }

        return $out;
    }

    private function node(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars((string)preg_replace('/\s+/u', ' ', $node->data), ENT_NOQUOTES);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);

        if ($this->isNoteReference($node)) {
            return $this->noteReference($node);
        }
        if ($node->getAttribute('role') === 'doc-backlink' || str_contains($node->getAttribute('class'), 'footnote-back')) {
            return '';
        }
        if (in_array($tag, self::UNWRAP, true)) {
            return $this->children($node);
        }
        if ($tag === 'pre') {
            return '<pre>' . htmlspecialchars($node->textContent, ENT_NOQUOTES) . '</pre>';
        }
        if ($tag === 'br') {
            return '<br>';
        }
        if ($tag === 'hr' || $tag === 'img') {
            return '<' . $tag . $this->attributes($node, $tag) . '>';
        }
        if ($tag === 'p' && $node->parentNode instanceof DOMElement && strtolower($node->parentNode->tagName) === 'li') {
            return ' ' . $this->children($node) . ' ';
        }

        $open = '<' . $tag . $this->attributes($node, $tag) . '>';
        $inner = $this->children($node);

        return $open . $inner . '</' . $tag . '>';
    }

    private function attributes(DOMElement $node, string $tag): string
    {
        $attributes = [];
        foreach (self::ATTRIBUTES[$tag] ?? [] as $name) {
            if ($node->hasAttribute($name)) {
                $value = $node->getAttribute($name);
                if (($name === 'start' && $value === '1') || ($name === 'alt' && $value === '')) {
                    continue;
                }
                $attributes[$name] = $value;
            }
        }
        if (($tag === 'th' || $tag === 'td') && preg_match('/text-align:\s*(\w+)/', $node->getAttribute('style') . ' ' . $node->getAttribute('align'), $m) === 1) {
            $attributes['align'] = $m[1];
        } elseif (($tag === 'th' || $tag === 'td') && $node->hasAttribute('align')) {
            $attributes['align'] = $node->getAttribute('align');
        }
        $out = '';
        foreach ($attributes as $name => $value) {
            $out .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        }

        return $out;
    }

    private function isNoteReference(DOMElement $node): bool
    {
        if (strtolower($node->tagName) !== 'a') {
            return false;
        }

        return $node->getAttribute('role') === 'doc-noteref'
            || $node->hasAttribute('data-footnote-ref')
            || str_contains($node->getAttribute('class'), 'footnote-ref');
    }

    private function noteReference(DOMElement $node): string
    {
        $id = ltrim($node->getAttribute('href'), '#');
        $note = $this->notes[$id] ?? null;
        if ($note === null || isset($this->expanding[$id])) {
            return '[^?]';
        }
        $this->expanding[$id] = true;
        $content = $this->tidy($this->children($note));
        unset($this->expanding[$id]);

        return '[^' . $content . ']';
    }

    /**
     * Drops whitespace next to block tags and collapses the rest.
     */
    private function tidy(string $html): string
    {
        $html = (string)preg_replace('/ {2,}/', ' ', $html);
        $blocks = implode('|', self::BLOCKS);
        $html = (string)preg_replace('#\s*(</?(?:' . $blocks . ')\b[^>]*>)\s*#', '$1', $html);
        $html = (string)preg_replace('#\s*(<br>)\s*#', '$1', $html);

        return trim($html);
    }
}
