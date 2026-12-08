<?php
// GrowGanic for XenForo: tests
// Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
//
// Runs the HTML to BB code converter over articles you supply (a JSON list of {id, title, html, hero})
// and counts what it would corrupt: unbalanced BB code, HTML left in the text, text lost or added.
//   php xenforo/test/corpus.php <articles.json> [<out dir for samples>]
require __DIR__ . '/../addon/upload/src/addons/GrowGanic/Publisher/HtmlToBbCode.php';

use GrowGanic\Publisher\HtmlToBbCode;

const TOC_LABEL = 'In this article:';

$corpus = json_decode((string) @file_get_contents(isset($argv[1]) ? $argv[1] : ''), true);
if (!is_array($corpus)) {
    fwrite(STDERR, "usage: php xenforo/test/corpus.php <articles.json> [<out dir for samples>]\n");
    exit(2);
}
$outDir = isset($argv[2]) ? $argv[2] : null;
$problems = 0;
$worstRatio = [INF, ''];
$tags = ['HEADING', 'LIST', 'TABLE', 'TR', 'TD', 'TH', 'URL', 'EMAIL', 'B', 'I', 'U', 'S', 'QUOTE', 'CODE', 'ICODE', 'IMG', 'PLAIN'];

function visibleText($bb)
{
    $bb = preg_replace('/\[IMG\].*?\[\/IMG\]/s', '', $bb);
    $bb = preg_replace('/\[\/?[A-Z*]+(=[^\]]*)?\]/', '', $bb);

    return preg_replace('/\s+/u', '', $bb);
}

function htmlText($html)
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html);
    libxml_clear_errors();
    foreach (['script', 'style', 'colgroup'] as $t) {
        foreach (iterator_to_array($doc->getElementsByTagName($t)) as $n) {
            $n->parentNode->removeChild($n);
        }
    }

    return preg_replace('/[\s\x{00A0}\x{200B}]+/u', '', $doc->textContent);
}

set_error_handler(function ($no, $str, $file, $line) {
    echo "PHP WARNING $str at $file:$line\n";
    $GLOBALS['problems']++;

    return true;
});

foreach ($corpus as $i => $a) {
    $bb = HtmlToBbCode::article($a['html'], !empty($a['hero']) ? $a['hero'] : '', TOC_LABEL);
    $why = [];
    if (trim($bb) === '') {
        $why[] = 'empty';
    }
    foreach ($tags as $t) {
        $open = preg_match_all('/\[' . $t . '(=[^\]]*)?\]/', $bb);
        $close = preg_match_all('/\[\/' . $t . '\]/', $bb);
        if ($open !== $close) {
            $why[] = "$t $open/$close";
        }
    }
    if (preg_match('/<\/?(p|a|li|ul|ol|table|tr|td|th|h[1-6]|strong|em|div|span|blockquote|code|pre|sup|br)\b[^>]*>/i', $bb, $m)) {
        // HTML written as text inside the article (code samples) is fine; HTML elements are not.
        if (strpos($a['html'], htmlspecialchars($m[0])) === false) {
            $why[] = 'html left: ' . $m[0];
        }
    }
    $in = htmlText($a['html']);
    $out = visibleText($bb);
    // The list of sections repeats the h2 headings: take them out before comparing.
    $toc = '';
    if (preg_match('/' . preg_quote(TOC_LABEL, '/') . '\n\[LIST=1\]\n(.*?)\[\/LIST\]/s', $bb, $tm)) {
        $toc = visibleText(TOC_LABEL . $tm[1]);
    }
    $outLen = strlen($out) - strlen($toc);
    $ratio = strlen($in) ? $outLen / strlen($in) : 1;
    if ($ratio < 0.985 || $ratio > 1.02) {
        $why[] = sprintf('text %d -> %d (%.3f)', strlen($in), $outLen, $ratio);
    }
    if ($ratio < $worstRatio[0]) {
        $worstRatio = [$ratio, $a['id']];
    }
    if ($why) {
        $problems++;
        echo $a['id'], ' ', substr(isset($a['title']) ? $a['title'] : '', 0, 60), ': ', implode('; ', $why), "\n";
    }
    if ($outDir && $i < 400) {
        file_put_contents($outDir . '/' . $a['id'] . '.bb.txt', $bb);
    }
}
printf("%d articles, %d with problems, lowest text ratio %.3f (%s)\n", count($corpus), $problems, $worstRatio[0], $worstRatio[1]);
exit($problems ? 1 : 0);
