<?php

namespace App\Services\ALP;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allow-list sanitizer for the formatted text typed into ALP controlled forms.
 *
 * The web editor emits HTML; mPDF renders whatever is stored, and it can fetch
 * local files and URLs from <img>/<link>/CSS, so nothing outside this tiny
 * vocabulary may ever reach the PDF. Values saved before the rich editor
 * existed are plain text: they are converted to paragraphs (one per line) at
 * read time, so old drafts need no backfill.
 */
class AlpRichText
{
    /** Tags kept as-is; every attribute is dropped. */
    private const KEEP = ['p', 'br', 'strong', 'em', 'u', 'ul', 'ol', 'li'];

    /** Tags renamed to their canonical equivalent. */
    private const RENAME = ['b' => 'strong', 'i' => 'em', 'ins' => 'u'];

    /** Tags removed together with everything inside them. */
    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'svg', 'math', 'head', 'title', 'template', 'noscript'];

    private const ALIGNMENTS = ['left', 'center', 'right', 'justify'];

    public static function looksLikeHtml(string $value): bool
    {
        return (bool) preg_match('/<\s*\/?\s*[a-z][a-z0-9]*[^>]*>/i', $value);
    }

    /** Safe HTML (allow-listed tags only) for storage and for printing. Empty input gives ''. */
    public static function clean(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        if (! self::looksLikeHtml($value)) {
            return self::paragraphs($value);
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$value.'</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $doc->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }

        $out = self::children($body);
        // Loose inline text at the root becomes a paragraph.
        if ($out !== '' && ! preg_match('/^\s*<(p|ul|ol)\b/i', $out)) {
            $out = '<p>'.$out.'</p>';
        }
        // Drop empty paragraphs at the edges so stored values stay tidy.
        $out = preg_replace('/^(?:<p>(?:\s|<br>)*<\/p>\s*)+|(?:\s*<p>(?:\s|<br>)*<\/p>)+$/', '', $out) ?? $out;

        return trim($out);
    }

    /** Text used for character limits: tags stripped, paragraphs/list items separated by a single newline. */
    public static function plain(mixed $value): string
    {
        $html = self::clean($value);
        if ($html === '') {
            return '';
        }
        $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $html = preg_replace('/<\/(p|li)>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($text);
    }

    private static function paragraphs(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $paragraphs = [];
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $paragraphs[] = '<p>'.e(trim($line)).'</p>';
            }
        }

        return implode('', $paragraphs);
    }

    private static function children(DOMNode $parent): string
    {
        $html = '';
        foreach ($parent->childNodes as $child) {
            $html .= self::node($child);
        }

        return $html;
    }

    private static function node(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return '';
        }
        $tag = self::RENAME[$tag] ?? $tag;
        $inner = self::children($node);

        if (! in_array($tag, self::KEEP, true)) {
            // Unknown wrapper (div, span, h1...): keep the text, lose the element. Blocks stay separated.
            return in_array($tag, ['div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'tr', 'section'], true) && trim(strip_tags($inner)) !== ''
                ? (preg_match('/^\s*<(p|ul|ol)\b/i', $inner) ? $inner : '<p>'.$inner.'</p>')
                : $inner;
        }
        if ($tag === 'br') {
            return '<br>';
        }

        $attr = '';
        if ($tag === 'p') {
            $attr = self::alignAttr($node);
        }
        if ($tag === 'li') {
            [$inner, $attr] = self::listItem($node, $inner);
        }

        return "<{$tag}{$attr}>{$inner}</{$tag}>";
    }

    private static function alignAttr(DOMElement $node): string
    {
        if (preg_match('/text-align\s*:\s*([a-z]+)/i', $node->getAttribute('style'), $m)
            && in_array(strtolower($m[1]), self::ALIGNMENTS, true)) {
            return ' style="text-align:'.strtolower($m[1]).'"';
        }

        return '';
    }

    /**
     * The editor wraps every list item's text in <p>. mPDF prints a block <p> inside <li> on its own line,
     * apart from the bullet, so the paragraphs are unwrapped (joined by <br>) and the first one's alignment
     * moves onto the <li>.
     *
     * @return array{0: string, 1: string} inner HTML and attribute string
     */
    private static function listItem(DOMElement $li, string $inner): array
    {
        $attr = '';
        $parts = [];
        $unwrapped = false;
        foreach ($li->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                if (! $unwrapped) {
                    $attr = self::alignAttr($child);
                }
                $unwrapped = true;
                $parts[] = ['text', self::children($child)];
            } else {
                $parts[] = ['other', self::node($child)];
            }
        }
        if (! $unwrapped) {
            return [$inner, ''];
        }

        $html = '';
        $previousWasText = false;
        foreach ($parts as [$kind, $chunk]) {
            if ($kind === 'text') {
                $html .= ($previousWasText ? '<br>' : '').$chunk;
                $previousWasText = true;
            } else {
                $html .= $chunk;
                $previousWasText = false;
            }
        }

        return [$html, $attr];
    }
}
