<?php

declare(strict_types=1);

namespace Djot\Test;

use DOMDocument;
use DOMElement;

/**
 * Reads rendered HTML the way a parser sees it, so a test does not depend on spelling.
 */
trait HtmlDomTrait
{
    /**
     * @return list<\DOMElement>
     */
    protected function elements(string $html, string $tag = '*'): array
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);

        $elements = [];
        foreach ($document->getElementsByTagName($tag) as $element) {
            if ($element instanceof DOMElement && !in_array($element->nodeName, ['html', 'body'], true)) {
                $elements[] = $element;
            }
        }

        return $elements;
    }

    /**
     * Names and values of every attribute that can run or load something.
     *
     * @return list<string>
     */
    protected function activeAttributes(string $html): array
    {
        $found = [];
        foreach ($this->elements($html) as $element) {
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->nodeName);
                $value = (string)preg_replace('/[\x00-\x20]+/', '', (string)$attribute->nodeValue);
                if (
                    str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'formaction'], true)
                    || preg_match('/^(?:javascript|vbscript|data|file):/i', $value) === 1
                    || ($name === 'style' && str_contains(strtolower($value), 'url('))
                ) {
                    $found[] = $element->nodeName . ' ' . $name . '=' . $attribute->nodeValue;
                }
            }
        }

        return $found;
    }
}
