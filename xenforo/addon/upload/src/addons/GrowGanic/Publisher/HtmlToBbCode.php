<?php
/**
 * GrowGanic for XenForo
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 * https://github.com/growganicio/webhook-receivers
 */

namespace GrowGanic\Publisher;

/**
 * Turns the HTML of a GrowGanic article into the BB code of a XenForo post: headings, paragraphs,
 * bold and italic, links, lists, tables, quotes, code and images, each into the BB code XenForo
 * itself writes for it. Anything else keeps its text.
 *
 * Standalone (PHP's DOM only), so it runs the same in XenForo and in a test.
 */
class HtmlToBbCode
{
    /** BB code tags a forum may recognise inside plain text; a "[" opening one of them is escaped. */
    const TAG_PATTERN = '/\[(?=\/?(?:b|i|u|s|url|email|img|imgr|media|list|\*|quote|code|icode|php|html|plain|spoiler|ispoiler|heading|table|tr|td|th|user|attach|color|font|size|left|center|right|indent|gallery|mod|ot|linkdo|linkno|hr|sub|sup)(?:[=\]\s]))/i';

    /**
     * The whole first post: the opening paragraph, the cover, the list of sections, then the rest.
     *
     * @param string $html     the article's HTML
     * @param string $coverUrl the cover's address, or ""
     * @param string $tocLabel the line above the list of sections ("" for none)
     */
    public static function article($html, $coverUrl = '', $tocLabel = '')
    {
        $body = self::body($html);
        if ($body === null) {
            return '';
        }

        $converter = new self();
        $lead = '';
        $first = self::firstElement($body);
        if ($first !== null && strtolower($first->nodeName) === 'p' && trim($first->textContent) !== '') {
            $lead = $converter->render($first);
            $body->removeChild($first);
        }

        $sections = [];
        foreach ($body->childNodes as $node) {
            if ($node instanceof \DOMElement && strtolower($node->nodeName) === 'h2') {
                $text = self::plain($node->textContent);
                if ($text !== '') {
                    $sections[] = $text;
                }
            }
        }

        $parts = [];
        if (trim($lead) !== '') {
            $parts[] = trim($lead);
        }
        if ($coverUrl !== '') {
            $parts[] = '[IMG]' . self::url($coverUrl) . '[/IMG]';
        }
        if ($tocLabel !== '' && count($sections) >= 3) {
            $list = self::escape($tocLabel) . "\n[LIST=1]\n";
            foreach ($sections as $section) {
                $list .= '[*]' . self::escape($section) . "\n";
            }
            $parts[] = $list . '[/LIST]';
        }
        $parts[] = $converter->render($body);

        return self::tidy(implode("\n\n", $parts));
    }

    /** The BB code of any HTML fragment, nothing added. */
    public static function convert($html)
    {
        $body = self::body($html);
        if ($body === null) {
            return '';
        }
        $converter = new self();

        return self::tidy($converter->render($body));
    }

    /** The <body> of the fragment, parsed as UTF-8, or null when PHP has no DOM. */
    protected static function body($html)
    {
        if (!class_exists('DOMDocument')) {
            return null;
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . (string) $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $bodies = $doc->getElementsByTagName('body');

        return $bodies->length ? $bodies->item(0) : null;
    }

    protected static function firstElement(\DOMNode $parent)
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                return $node;
            }
            if ($node instanceof \DOMText && trim($node->textContent) !== '') {
                return null;
            }
        }

        return null;
    }

    /** The children of a node, rendered one after the other. */
    protected function children(\DOMNode $node, $pre = false)
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->render($child, $pre);
        }

        return $out;
    }

    protected function render(\DOMNode $node, $pre = false)
    {
        if ($node instanceof \DOMText) {
            if ($pre) {
                return $node->textContent;
            }

            return self::escape(preg_replace('/[\s\x{00A0}]+/u', ' ', $node->textContent));
        }
        if (!$node instanceof \DOMElement) {
            return $node->hasChildNodes() ? $this->children($node, $pre) : '';
        }

        $tag = strtolower($node->nodeName);
        switch ($tag) {
            case 'body':
                return $this->children($node);

            case 'p':
            case 'div':
            case 'section':
            case 'article':
            case 'header':
            case 'footer':
            case 'main':
            case 'aside':
            case 'figure':
            case 'details':
            case 'summary':
            case 'dl':
                return "\n\n" . trim($this->children($node)) . "\n\n";

            case 'dt':
                return "\n" . self::wrap('B', $this->children($node)) . "\n";

            case 'dd':
                return "\n" . trim($this->children($node)) . "\n";

            case 'h1':
            case 'h2':
                return self::heading(1, $node);

            case 'h3':
                return self::heading(2, $node);

            case 'h4':
            case 'h5':
            case 'h6':
                return self::heading(3, $node);

            case 'br':
                return "\n";

            case 'hr':
                return "\n\n";

            case 'strong':
            case 'b':
                return self::wrap('B', $this->children($node));

            case 'em':
            case 'i':
                return self::wrap('I', $this->children($node));

            case 'u':
            case 'ins':
                return self::wrap('U', $this->children($node));

            case 's':
            case 'del':
            case 'strike':
                return self::wrap('S', $this->children($node));

            case 'a':
                return $this->link($node);

            case 'ul':
            case 'ol':
                return $this->listOf($node, $tag === 'ol');

            case 'li':
                // Only reached for an <li> outside a list.
                return "\n" . trim($this->children($node)) . "\n";

            case 'table':
                return $this->table($node);

            case 'blockquote':
                $inner = trim($this->children($node));

                return $inner === '' ? '' : "\n\n[QUOTE]" . $inner . "[/QUOTE]\n\n";

            case 'pre':
                $code = rtrim($node->textContent);

                return $code === '' ? '' : "\n\n[CODE]" . str_replace('[/CODE]', '[/CODE ]', $code) . "[/CODE]\n\n";

            case 'code':
            case 'kbd':
            case 'samp':
                if ($pre) {
                    return $node->textContent;
                }
                $text = preg_replace('/\s+/u', ' ', $node->textContent);

                return trim($text) === '' ? $text : '[ICODE]' . str_replace('[/ICODE]', '[/ICODE ]', $text) . '[/ICODE]';

            case 'img':
                $src = trim((string) $node->getAttribute('src'));

                return preg_match('#^https?://#i', $src) ? "\n[IMG]" . self::url($src) . "[/IMG]\n" : '';

            case 'figcaption':
                $caption = trim($this->children($node));

                return $caption === '' ? '' : "\n" . self::wrap('I', $caption) . "\n";

            case 'script':
            case 'style':
            case 'noscript':
            case 'template':
            case 'svg':
            case 'iframe':
            case 'object':
            case 'button':
            case 'form':
            case 'input':
            case 'select':
            case 'textarea':
            case 'colgroup':
            case 'col':
            case 'head':
            case 'meta':
            case 'link':
                return '';

            default:
                return $this->children($node, $pre);
        }
    }

    protected static function heading($level, \DOMElement $node)
    {
        $text = self::plain($node->textContent);

        return $text === '' ? '' : "\n\n[HEADING=" . $level . ']' . self::escape($text) . "[/HEADING]\n";
    }

    protected function link(\DOMElement $node)
    {
        $inner = $this->children($node);
        $href = trim((string) $node->getAttribute('href'));
        if ($href === '' || $href[0] === '#' || preg_match('/^(javascript|data|vbscript):/i', $href)) {
            return $inner;
        }
        if (preg_match('/^mailto:([^?]+)/i', $href, $m)) {
            $address = rawurldecode($m[1]);
            if (trim($inner) === '' || trim($inner) === $address) {
                return '[EMAIL]' . $address . '[/EMAIL]';
            }

            return self::wrap('EMAIL=' . $address, $inner, 'EMAIL');
        }
        if (!preg_match('#^https?://#i', $href)) {
            return $inner;
        }
        $url = self::url($href);
        if (trim($inner) === '') {
            return '[URL]' . $url . '[/URL]';
        }

        return self::wrap('URL=' . $url, $inner, 'URL');
    }

    protected function listOf(\DOMElement $node, $ordered)
    {
        $items = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->nodeName) === 'li') {
                $item = trim(preg_replace("/\n{2,}/", "\n", $this->children($child)));
                if ($item !== '') {
                    $items[] = '[*]' . $item;
                }
            } elseif ($child instanceof \DOMElement && in_array(strtolower($child->nodeName), ['ul', 'ol'], true)) {
                $items[] = trim($this->listOf($child, strtolower($child->nodeName) === 'ol'));
            }
        }
        if (!$items) {
            return '';
        }

        return "\n" . ($ordered ? '[LIST=1]' : '[LIST]') . "\n" . implode("\n", $items) . "\n[/LIST]\n";
    }

    protected function table(\DOMElement $table)
    {
        $rows = [];
        $this->collectRows($table, $rows);
        $out = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if (!$cell instanceof \DOMElement) {
                    continue;
                }
                $tag = strtolower($cell->nodeName);
                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }
                $text = trim(preg_replace("/\n{2,}/", "\n", $this->children($cell)));
                $code = $tag === 'th' ? 'TH' : 'TD';
                $cells[] = '[' . $code . ']' . $text . '[/' . $code . ']';
            }
            if ($cells) {
                $out[] = "[TR]\n" . implode("\n", $cells) . "\n[/TR]";
            }
        }
        if (!$out) {
            return '';
        }

        return "\n\n[TABLE]\n" . implode("\n", $out) . "\n[/TABLE]\n\n";
    }

    /** The table's own rows, through thead, tbody and tfoot, never a nested table's. */
    protected function collectRows(\DOMElement $node, array &$rows)
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif ($tag === 'thead' || $tag === 'tbody' || $tag === 'tfoot') {
                $this->collectRows($child, $rows);
            }
        }
    }

    /** [CODE]inner[/CODE], keeping the spaces around it outside the tags. */
    protected static function wrap($open, $inner, $close = null)
    {
        if ($close === null) {
            $close = $open;
        }
        if (trim($inner) === '') {
            return $inner;
        }
        preg_match('/^(\s*)(.*?)(\s*)$/su', $inner, $m);

        return $m[1] . '[' . $open . ']' . $m[2] . '[/' . $close . ']' . $m[3];
    }

    /** One line of plain text. */
    protected static function plain($text)
    {
        return trim(preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', (string) $text));
    }

    /** Plain text that cannot open a BB code tag by accident. */
    protected static function escape($text)
    {
        return preg_replace(self::TAG_PATTERN, '[PLAIN][[/PLAIN]', (string) $text);
    }

    /** An address safe inside [URL=...] and [IMG]: no spaces, brackets or quotes. */
    protected static function url($url)
    {
        return strtr(trim((string) $url), [
            ' ' => '%20',
            '[' => '%5B',
            ']' => '%5D',
            '"' => '%22',
            "'" => '%27',
            "\n" => '',
            "\r" => '',
            "\t" => '',
        ]);
    }

    /** Line breaks as XenForo reads them: one blank line between blocks, none at the line ends. */
    protected static function tidy($bb)
    {
        $pieces = preg_split('/(\[CODE\].*?\[\/CODE\])/s', (string) $bb, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($pieces as $i => $piece) {
            if ($i % 2 === 1) {
                $out .= $piece;
                continue;
            }
            $piece = preg_replace('/[ \t]+\n/', "\n", $piece);
            $piece = preg_replace('/\n[ \t]+/', "\n", $piece);
            $piece = preg_replace('/[ \t]{2,}/', ' ', $piece);
            $out .= $piece;
        }
        $out = preg_replace("/\n{3,}/", "\n\n", $out);
        // XenForo already ends the line after a heading, a list, a table, a quote and code.
        $out = preg_replace('/(\[\/(?:HEADING|LIST|TABLE|QUOTE|CODE)\])\n{2,}/', "$1\n", $out);

        return trim($out);
    }
}
