<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

class HtmlSanitizer
{
    private const ALLOWED_TAGS = ['b', 'i', 'u', 'br', 'p', 'a', 'strong', 'em', 's', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'pre', 'code'];

    public static function sanitize(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        $html = str_ireplace('</br>', '<br>', $html);
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div>'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementsByTagName('div')->item(0);
        if (! $root) {
            return '';
        }

        self::sanitizeChildren($root);

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    private static function sanitizeChildren(DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                if ($child->nodeType === XML_COMMENT_NODE) {
                    $parent->removeChild($child);
                }

                continue;
            }

            /** @var DOMElement $child */
            $tag = strtolower($child->tagName);
            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math'], true)) {
                    $parent->removeChild($child);

                    continue;
                }

                self::sanitizeChildren($child);
                self::unwrap($parent, $child);

                continue;
            }

            $href = $tag === 'a' ? html_entity_decode($child->getAttribute('href'), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
            while ($child->attributes->length > 0) {
                $child->removeAttributeNode($child->attributes->item(0));
            }

            if ($tag === 'a' && $href !== null && preg_match('/^(?:https?|mailto):/i', preg_replace('/[\x00-\x20]+/', '', $href))) {
                $child->setAttribute('href', trim($href));
            }

            self::sanitizeChildren($child);
        }
    }

    private static function unwrap(DOMNode $parent, DOMElement $child): void
    {
        while ($child->firstChild) {
            $parent->insertBefore($child->firstChild, $child);
        }

        $parent->removeChild($child);
    }
}
