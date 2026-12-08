<?php
/**
 * GrowGanic for Magento 2
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * The parts of a request that need nothing from Magento: the signature, what the request carries and
 * how an article becomes the content of a CMS page. Kept apart so they are tested on their own.
 */
declare(strict_types=1);

namespace GrowGanic\Receiver\Model;

final class Article
{
    /** How old a signed request may be, in seconds. */
    public const MAX_AGE_SECONDS = 300;

    /** The largest request accepted: an article with its HTML is far below this. */
    public const MAX_BODY_BYTES = 2097152;

    /** Is the request signed with this shop's secret, and recent? (t=<unix>,v1=<hex> over "<t>.<body>") */
    public static function signed(string $raw, string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || !preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', trim($header), $m)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $m[1]) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, $secret), $m[2]);
    }

    /** GrowGanic's own id for the article: letters, digits and dashes only, or "". */
    public static function articleId(array $payload): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) ($payload['articleId'] ?? '')), 0, 64);
    }

    /**
     * The page's URL key: the section, then the slug (or the title) in the letters Magento allows,
     * accented letters spelled out, ending in .html like the shop's own pages.
     */
    public static function identifier(string $slug, string $title, string $section, string $suffix = ''): string
    {
        $base = self::urlKey($slug !== '' ? $slug : $title);
        if ($base === '') {
            $base = 'article-' . gmdate('Ymd-His');
        }
        $base = substr($base, 0, 120);
        $section = self::urlKey($section);

        return ($section !== '' ? $section . '/' : '') . $base . ($suffix !== '' ? '-' . self::urlKey($suffix) : '') . '.html';
    }

    /** Lower case a-z, 0-9 and dashes; ä ö ü ß and other accents spelled out in plain letters. */
    public static function urlKey(string $text): string
    {
        $text = strtr(mb_strtolower(trim($text), 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'œ' => 'oe']);
        // An apostrophe inside a word is dropped, never turned into a dash ("don't" becomes "dont").
        $text = str_replace(["'", "\u{2019}"], '', $text);
        if (function_exists('iconv')) {
            $plain = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if (is_string($plain) && $plain !== '') {
                // Some iconv builds write an accent as a mark beside its letter (è as `e): drop the mark.
                $text = strtolower(str_replace(['`', "'", '^', '~', '"'], '', $plain));
            }
        }
        $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);

        return trim($text, '-');
    }

    /**
     * The page content: the cover first, then the article, then its structured data. Magento reads
     * {{ … }} in page content as its own directives, so any in the article is written so it shows as
     * text and runs nothing.
     */
    public static function content(string $html, string $coverUrl, string $title, string $schema): string
    {
        $out = '';
        if ($coverUrl !== '') {
            $out .= '<p class="growganic-cover"><img src="' . self::attr($coverUrl) . '" alt="' . self::attr($title) . '" width="1200" style="width:100%;height:auto;border-radius:6px" loading="eager"></p>' . "\n";
        }
        $out .= self::safe(trim($html));
        $schema = trim($schema);
        if ($schema !== '') {
            $json = self::schemaJson($schema);
            if ($json !== '') {
                $out .= "\n" . '<script type="application/ld+json">' . $json . '</script>';
            }
        }

        return $out;
    }

    /** Structured data as one JSON text a script tag cannot be closed from, or "" when it is not JSON. */
    public static function schemaJson(string $schema): string
    {
        $raw = preg_replace('/^\s*<script[^>]*>|<\/script>\s*$/i', '', trim($schema));
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return '';
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

        return is_string($json) ? self::safe($json) : '';
    }

    /** Text Magento's page filter leaves alone: "{{" and "}}" become their HTML entities. */
    public static function safe(string $text): string
    {
        return str_replace(['{{', '}}'], ['&#123;&#123;', '&#125;&#125;'], $text);
    }

    /** A meta value: plain text, one line, at most $max characters. */
    public static function meta(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return mb_substr($text, 0, $max, 'UTF-8');
    }

    private static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
