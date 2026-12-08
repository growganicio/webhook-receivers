<?php
/**
 * GrowGanic for Magento 2: tests
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * Reads every article of a JSON file you supply through the module's page content and URL key:
 *
 *   php magento2/test/corpus.php <articles.json: [{"id": "...", "html": "..."}]>
 *
 * Each must keep every word, leave no Magento directive and get a URL key Magento accepts.
 * Needs the mbstring extension.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/app/code/GrowGanic/Receiver/Model/Article.php';

use GrowGanic\Receiver\Model\Article;

$rows = json_decode((string) @file_get_contents($argv[1] ?? ''), true);
if (!is_array($rows)) {
    fwrite(STDERR, "usage: php magento2/test/corpus.php <articles.json>\n");
    exit(2);
}
$plain = function (string $h): string {
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['&#123;', '&#125;'], ['{', '}'], $h)), ENT_QUOTES, 'UTF-8')));
};
$bad = 0;
foreach ($rows as $r) {
    $html = (string) ($r['html'] ?? '');
    $out = Article::content($html, 'https://www.example.com/media/growganic/x.webp', 'T', '{"@context":"https://schema.org","@type":"Article"}');
    $why = [];
    if (strpos($out, '{{') !== false) {
        $why[] = 'a directive is left';
    }
    if (strpos($plain($out), $plain($html)) === false) {
        $why[] = 'words lost';
    }
    $title = trim(strip_tags((string) (preg_match('/<h2[^>]*>(.*?)<\/h2>/is', $html, $m) ? $m[1] : 'x')));
    $key = Article::identifier('', $title, 'guides');
    if (!preg_match('/^[a-z0-9][a-z0-9_\/-]+(\.[a-z0-9_-]+)?$/', $key) || preg_match('/^[0-9]+$/', $key)) {
        $why[] = "bad URL key $key";
    }
    if ($why) {
        $bad++;
        echo ($r['id'] ?? '?') . ': ' . implode('; ', $why) . "\n";
    }
}
echo ($bad ? "$bad FAILED" : 'all kept') . ' of ' . count($rows) . " articles\n";
exit($bad ? 1 : 0);
