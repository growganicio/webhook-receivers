<?php

/**
 * GrowGanic receiver for a PHP site (no CMS needed).
 * https://github.com/growganicio/webhook-receivers
 *
 * One file. Fill in the two settings below (or put them in growganic-config.php beside this
 * file), upload it to the folder your home page is served from and open it once in your browser:
 * it sets itself up. From then on each article GrowGanic writes for this site is saved on this
 * site and shown at /<section>/ inside your own header, menu and footer.
 *
 * What it does:
 *   - It answers GrowGanic's signed requests (a new article, an update, a removal) at this file's
 *     own address. A request without this site's key and a valid signature is refused.
 *   - It keeps each article as a small file in gg-data/ (closed to visitors) and its cover image in
 *     /<section>/img/. It uses no database and reads none of yours.
 *   - It shows the articles at /<section>/ and /<section>/<article>/ in your site's own look, taken
 *     from one of your own pages as visitors see it.
 *
 * What it never does: it changes no file of yours, reads no password and sends none of your data
 * anywhere.
 * To remove it, delete this file and the folders gg-data and <section>.
 *
 * Copyright (C) 2026 CERION SRLS (growganic.io)
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation; either version 2 of
 * the License, or (at your option) any later version. This program is distributed in the hope
 * that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

// ---- Settings ------------------------------------------------------------------------------------
// Fill in key and secret: two long random values of your own (40 letters and digits each is good).
// Open this file in a browser before you fill them in and it suggests two fresh ones.
$gg_settings = array(
    // Goes at the end of the address you paste into GrowGanic's Endpoint URL field:
    // https://www.example.com/growganic.php?key=YOUR_KEY
    'key' => '',
    // Paste the same value into GrowGanic's Signing secret field.
    'secret' => '',
    // The folder the articles are shown in (lower-case letters, digits and dashes) and its title.
    'section' => 'guides',
    'section_title' => 'Guides',
    // Shown as the author of the articles. Empty: your site's own name.
    'byline' => '',
    // The class names your own article pages use, so an article here looks like one of yours.
    // Any of: wrap, column, article, category, meta, image, content, breadcrumbs.
    'classes' => array(),
);
// --------------------------------------------------------------------------------------------------

// growganic-config.php, when it is there, overrides the settings above, so this file can be
// replaced by a newer version without touching them. It returns an array with the same keys.
if (is_file(__DIR__ . '/growganic-config.php')) {
    $gg_more = include __DIR__ . '/growganic-config.php';
    if (is_array($gg_more)) {
        $gg_settings = array_merge($gg_settings, $gg_more);
    }
}
define('GG_KEY', trim((string) $gg_settings['key']));
define('GG_SECRET', trim((string) $gg_settings['secret']));
define('GG_SECTION', preg_match('/^[a-z][a-z0-9-]{1,30}$/', (string) $gg_settings['section']) ? (string) $gg_settings['section'] : 'guides');
define('GG_SECTION_TITLE', trim((string) $gg_settings['section_title']) !== '' ? trim((string) $gg_settings['section_title']) : 'Guides');
define('GG_BYLINE', trim((string) $gg_settings['byline']));
define('GG_CLASSES', (string) json_encode(is_array($gg_settings['classes']) ? $gg_settings['classes'] : array()));
const GG_VERSION = '1.1.0';
// The shortest key and secret accepted: anything shorter is easy to guess.
const GG_MIN_TOKEN = 16;

const GG_MAX_BODY = 2097152;      // the largest request accepted (an article is far below this)
const GG_MAX_IMAGE = 8388608;     // the largest cover image copied to this site
const GG_MAX_AGE = 300;           // how old a signed request may be, in seconds
const GG_SHELL_TTL = 21600;       // how long this site's own look is kept before it is read again

gg_main();

function gg_main()
{
    if (defined('GG_SECTION_VIEW')) {
        gg_view();
        return;
    }
    $method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET');
    if ($method === 'POST') {
        gg_receive();
        return;
    }
    if (isset($_GET['img'])) {
        gg_image();
        return;
    }
    if (isset($_GET['a']) || isset($_GET['list']) || isset($_GET['sitemap'])) {
        gg_view();
        return;
    }
    gg_install_page();
}

// =================================================================================================
// Paths, addresses and small helpers
// =================================================================================================

function gg_root()
{
    return __DIR__;
}

function gg_data_dir()
{
    return gg_root() . '/gg-data';
}

function gg_section_dir()
{
    return gg_root() . '/' . GG_SECTION;
}

/** The site's address as this request reached it: https://example.com */
function gg_base()
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');
    $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : 'localhost';
    $host = preg_replace('/[^A-Za-z0-9.:\-]/', '', $host);
    return ($https ? 'https' : 'http') . '://' . $host;
}

/**
 * Where this site is asked for its own pages: the address it was set up at, never the host a
 * visitor's request names (anyone can write that one), or '' before it is set up. A test names
 * another.
 */
function gg_loopback()
{
    $test = getenv('GG_LOOPBACK');
    return $test ? rtrim((string) $test, '/') : gg_stored_base();
}

function gg_e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function gg_classes()
{
    $c = json_decode(GG_CLASSES, true);
    $d = array('wrap' => '', 'column' => '', 'article' => '', 'category' => '', 'meta' => '', 'image' => '', 'content' => '', 'breadcrumbs' => '');
    return is_array($c) ? array_merge($d, $c) : $d;
}

function gg_json_out($status, $body)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** A private file: PHP ends at once if a visitor asks for it, whatever the server's own rules are. */
function gg_write_private($path, $data)
{
    $body = "<?php http_response_code(404); exit; ?>\n" . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0644);
    return true;
}

function gg_read_private($path)
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $at = strpos($raw, "\n");
    $data = json_decode($at === false ? $raw : substr($raw, $at + 1), true);
    return is_array($data) ? $data : null;
}

/** One web request, with cURL where the server has it. Returns array(status, body, content type) or null. */
function gg_http_get($url, $timeout, $max)
{
    $ua = 'GrowGanic-Addon/' . GG_VERSION;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_SSL_VERIFYPEER => true,
        ));
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($body === false || strlen($body) > $max) {
            return null;
        }
        return array($status, $body, $type);
    }
    if (!ini_get('allow_url_fopen')) {
        return null;
    }
    $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'user_agent' => $ua, 'follow_location' => 1, 'max_redirects' => 3, 'ignore_errors' => true)));
    $body = @file_get_contents($url, false, $ctx, 0, $max + 1);
    if ($body === false || strlen($body) > $max) {
        return null;
    }
    $status = 0;
    $type = '';
    $headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : array();
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($h, 'content-type:') === 0) {
            $type = trim(substr($h, 13));
        }
    }
    return array($status, $body, $type);
}

function gg_slug($s)
{
    $s = strtolower(trim((string) $s));
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false && $t !== '') {
            $s = strtolower($t);
        }
    }
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim((string) $s, '-');
    return substr($s, 0, 120);
}

// =================================================================================================
// Setting itself up (the first visit, and again whenever something is missing)
// =================================================================================================

/** Makes the folders and the small files it needs. Returns a list of what could not be made. */
function gg_install()
{
    $problems = array();
    $data = gg_data_dir();
    $section = gg_section_dir();
    foreach (array($data, $data . '/articles', $section, $section . '/img') as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            $problems[] = 'the folder ' . basename(dirname($dir)) . '/' . basename($dir) . ' could not be created';
        }
    }
    if ($problems) {
        return $problems;
    }
    // The data folder is closed to visitors twice over: by the server's own rule, and by each file itself.
    if (!is_file($data . '/.htaccess')) {
        @file_put_contents($data . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    if (!is_file($data . '/index.html')) {
        @file_put_contents($data . '/index.html', '');
    }
    // A folder of that name that is not ours is never touched.
    $marker = $section . '/.growganic';
    $stub = $section . '/index.php';
    if (is_file($stub) && !is_file($marker)) {
        $problems[] = 'a folder named ' . GG_SECTION . ' already holds a page of yours';
        return $problems;
    }
    @file_put_contents($marker, GG_VERSION);
    $want = "<?php\n// Shows the articles GrowGanic wrote for this site (growganic.php, one folder up).\ndefine('GG_SECTION_VIEW', true);\nrequire dirname(__DIR__) . '/growganic.php';\n";
    if (!is_file($stub) || @file_get_contents($stub) !== $want) {
        if (@file_put_contents($stub, $want, LOCK_EX) === false) {
            $problems[] = 'the page ' . GG_SECTION . '/index.php could not be written';
        }
    }
    $rules = "# Short addresses for the articles in this folder (GrowGanic add-on).\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^sitemap\\.xml$ index.php?sitemap=1 [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule ^([a-z0-9-]+)/?$ index.php?a=$1 [L,QSA]\n</IfModule>\n";
    if (!is_file($section . '/.htaccess') || @file_get_contents($section . '/.htaccess') !== $rules) {
        @file_put_contents($section . '/.htaccess', $rules, LOCK_EX);
    }
    if (!is_file($section . '/img/index.html')) {
        @file_put_contents($section . '/img/index.html', '');
    }
    return $problems;
}

function gg_settings()
{
    $s = gg_read_private(gg_data_dir() . '/settings.php');
    return is_array($s) ? $s : array();
}

function gg_save_settings($s)
{
    gg_write_private(gg_data_dir() . '/settings.php', $s);
}

/**
 * Which form of address this server serves, asked of the site itself:
 *   pretty  /section/my-article/          the folder's own short addresses work
 *   folder  /section/?a=my-article        the folder is served, its short addresses are not
 *   file    /growganic.php?a=my-article   the site's own rules take the folder: this file serves them
 * "file" needs nothing but this file, so it is where every site starts, and a better form is taken
 * only once the site has shown it serves it. A check that got no answer at all changes nothing.
 */
function gg_mode()
{
    $s = gg_settings();
    $m = isset($s['mode']) ? (string) $s['mode'] : 'file';
    return $m === 'pretty' || $m === 'folder' ? $m : 'file';
}

function gg_check_mode($force)
{
    $s = gg_settings();
    $now = isset($s['mode']) ? (string) $s['mode'] : 'file';
    if (!$force && $now === 'pretty') {
        return $now;
    }
    if (!$force && isset($s['modeCheckedAt']) && time() - (int) $s['modeCheckedAt'] < 3600) {
        return gg_mode();
    }
    if (gg_loopback() === '') {
        // Not set up yet: there is no address of its own to ask.
        return gg_mode();
    }
    $loop = gg_loopback() . '/' . GG_SECTION . '/';
    $pretty = gg_http_get($loop . 'gg-selftest/', 8, 4096);
    $folder = gg_http_get($loop . '?a=gg-selftest', 8, 4096);
    $ok = function ($got) {
        return is_array($got) && $got[0] === 200 && trim($got[1]) === 'gg-ok';
    };
    $found = $ok($pretty) ? 'pretty' : ($ok($folder) ? 'folder' : 'file');
    $rank = array('file' => 0, 'folder' => 1, 'pretty' => 2);
    $answered = is_array($pretty) || is_array($folder);
    if ($rank[$found] > $rank[gg_mode()] || ($force && $answered)) {
        $s['mode'] = $found;
    } elseif (!isset($s['mode'])) {
        $s['mode'] = 'file';
    }
    $s['modeCheckedAt'] = time();
    gg_save_settings($s);
    return gg_mode();
}

/** The address this site was set up at, or '' before it is. */
function gg_stored_base()
{
    $s = gg_settings();
    return !empty($s['base']) ? (string) $s['base'] : '';
}

/**
 * Keeps this site's address: the first time the set-up page is opened, and again from every signed
 * connection test (the address GrowGanic itself reached this file at, so a site that moved to a new
 * address follows it). Nothing a visitor sends ever changes it.
 */
function gg_remember_base($replace)
{
    $s = gg_settings();
    if (!empty($s['base']) && (!$replace || $s['base'] === gg_base())) {
        return;
    }
    $s['base'] = gg_base();
    gg_save_settings($s);
}

function gg_site_base()
{
    $stored = gg_stored_base();
    return $stored !== '' ? $stored : gg_base();
}

function gg_article_url($slug)
{
    $mode = gg_mode();
    if ($mode === 'pretty') {
        return gg_site_base() . '/' . GG_SECTION . '/' . $slug . '/';
    }
    if ($mode === 'folder') {
        return gg_site_base() . '/' . GG_SECTION . '/?a=' . $slug;
    }
    return gg_site_base() . '/' . basename(__FILE__) . '?a=' . $slug;
}

function gg_section_url()
{
    return gg_mode() === 'file' ? gg_site_base() . '/' . basename(__FILE__) . '?list=1' : gg_site_base() . '/' . GG_SECTION . '/';
}

/**
 * The Public article URL pattern for GrowGanic (Advanced settings), or '' when the articles are
 * served through this file itself: their address is then the receiving address, which GrowGanic
 * never records as an article's page.
 */
function gg_url_pattern()
{
    $mode = gg_mode();
    if ($mode === 'pretty') {
        return gg_site_base() . '/' . GG_SECTION . '/{slug}/';
    }
    if ($mode === 'folder') {
        return gg_site_base() . '/' . GG_SECTION . '/?a={slug}';
    }
    return '';
}

function gg_install_page()
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $host = gg_e(preg_replace('#^https?://#', '', gg_site_base()));
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>GrowGanic on ' . $host . '</title>';
    echo '<style>body{font:17px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#17231c;background:#f7f5ef;margin:0}main{max-width:660px;margin:9vh auto;padding:0 22px}h1{font-size:28px;line-height:1.2;margin:0 0 14px}p,ol{margin:0 0 14px}li{margin:0 0 8px}.ok{color:#11734b;font-weight:600}.bad{color:#a12727;font-weight:600}code{background:#ebe7dc;padding:2px 6px;border-radius:5px;word-break:break-all}a{color:#11734b}</style></head><body><main>';
    if (!gg_ready()) {
        // Fresh values made for this page view only: nothing is saved, and the next view shows others.
        echo '<h1>Two settings are missing</h1>';
        echo '<p class="bad">Fill in <code>key</code> and <code>secret</code> at the top of <code>' . gg_e(basename(__FILE__)) . '</code> (or in <code>growganic-config.php</code> beside it), upload it again and reload this page.</p>';
        echo '<p>Any two long random values work. Here are two made just now for you to use:</p>';
        echo '<p>key: <code>' . bin2hex(random_bytes(20)) . '</code><br>secret: <code>' . bin2hex(random_bytes(20)) . '</code></p>';
        echo '<p style="color:#5b6a61;font-size:15px">Version ' . gg_e(GG_VERSION) . '.</p></main></body></html>';
        return;
    }
    $problems = gg_install();
    if (!$problems) {
        // Kept from the set-up page; GrowGanic's signed test then replaces it (gg_handle), so a
        // forged Host on a first visit never outlives the connection test.
        gg_remember_base(false);
    }
    $mode = $problems ? 'file' : gg_check_mode(true);
    $count = $problems ? 0 : count(gg_all(true));
    if ($problems) {
        echo '<h1>One thing to fix first</h1><p class="bad">' . gg_e(ucfirst(implode('; ', $problems))) . '.</p>';
        echo '<p>This file needs to create two folders beside itself, <code>gg-data</code> and <code>' . gg_e(GG_SECTION) . '</code>. In your hosting file manager, give the folder this file sits in write permission (755), then open this page again.</p>';
    } else {
        $pattern = gg_url_pattern();
        echo '<h1>Installed on ' . $host . '</h1>';
        echo '<p class="ok">Everything this site needs is in place.</p>';
        echo '<p>Last step, in GrowGanic: open <b>Site</b>, then <b>Publishing</b>, then <b>All platforms and connections</b>, and choose <b>Custom Integration</b>.</p><ol>';
        echo '<li><b>Endpoint URL</b>: <code>' . gg_e(gg_site_base() . '/' . basename(__FILE__)) . '?key=</code> followed by your key.</li>';
        echo '<li><b>Signing secret</b>: your secret.</li>';
        if ($pattern !== '') {
            echo '<li>Under <b>Advanced settings</b>, <b>Public article URL pattern</b>: <code>' . gg_e($pattern) . '</code></li>';
        }
        echo '<li>Click <b>Connect and test</b>.</li></ol>';
        echo '<p>Your articles then arrive at <a href="' . gg_e(gg_section_url()) . '">' . gg_e(preg_replace('#^https?://#', '', gg_section_url())) . '</a>, inside your own header, menu and footer.</p>';
        echo '<p style="color:#5b6a61;font-size:15px">' . ($count ? gg_e($count . ($count === 1 ? ' article is' : ' articles are') . ' on this site so far. ') : '') . 'Addresses: ' . ($mode === 'pretty' ? 'short' : ($mode === 'folder' ? 'standard' : 'through this file')) . '. Version ' . gg_e(GG_VERSION) . '. This page never shows your key or secret.</p>';
    }
    echo '</main></body></html>';
}

// =================================================================================================
// The articles on this site
// =================================================================================================

function gg_article_path($id)
{
    return gg_data_dir() . '/articles/' . $id . '.php';
}

function gg_clean_id($id)
{
    return substr(preg_replace('/[^A-Za-z0-9-]/', '', (string) $id), 0, 80);
}

/** Every article kept here, newest first. $all false: only the published ones. */
function gg_all($all)
{
    $out = array();
    $dir = gg_data_dir() . '/articles';
    $files = is_dir($dir) ? @scandir($dir) : array();
    foreach (is_array($files) ? $files : array() as $f) {
        if (substr($f, -4) !== '.php') {
            continue;
        }
        $a = gg_read_private($dir . '/' . $f);
        if (!$a || empty($a['id']) || empty($a['slug'])) {
            continue;
        }
        if (!$all && (isset($a['status']) ? $a['status'] : '') !== 'published') {
            continue;
        }
        $out[] = $a;
    }
    usort($out, function ($x, $y) {
        return strcmp(isset($y['publishedAt']) ? (string) $y['publishedAt'] : '', isset($x['publishedAt']) ? (string) $x['publishedAt'] : '');
    });
    return $out;
}

function gg_find_by_slug($slug)
{
    foreach (gg_all(true) as $a) {
        if ($a['slug'] === $slug) {
            return $a;
        }
    }
    return null;
}

/** A slug no other article here uses. */
function gg_free_slug($slug, $id)
{
    $taken = array();
    foreach (gg_all(true) as $a) {
        if ($a['id'] !== $id) {
            $taken[$a['slug']] = true;
        }
    }
    $try = $slug;
    $n = 2;
    while (isset($taken[$try]) || $try === 'img' || $try === 'gg-selftest' || $try === 'sitemap') {
        $try = $slug . '-' . $n;
        $n++;
    }
    return $try;
}

/** Copies the cover image to this site. Returns its address here, or '' when it could not be copied. */
function gg_copy_image($url, $id)
{
    if (!preg_match('#^https://#i', (string) $url)) {
        return '';
    }
    $got = gg_http_get($url, 20, GG_MAX_IMAGE);
    if (!is_array($got) || $got[0] !== 200 || strlen($got[1]) < 200) {
        return '';
    }
    $ext = '';
    if (strncmp($got[1], "\xFF\xD8\xFF", 3) === 0) {
        $ext = 'jpg';
    } elseif (strncmp($got[1], "\x89PNG", 4) === 0) {
        $ext = 'png';
    } elseif (strncmp($got[1], 'RIFF', 4) === 0 && substr($got[1], 8, 4) === 'WEBP') {
        $ext = 'webp';
    } elseif (strncmp($got[1], 'GIF8', 4) === 0) {
        $ext = 'gif';
    } elseif (substr($got[1], 4, 8) === 'ftypavif') {
        $ext = 'avif';
    }
    if ($ext === '') {
        return '';
    }
    $name = $id . '-' . substr(sha1($url), 0, 8) . '.' . $ext;
    $dir = gg_section_dir() . '/img';
    // An older cover of the same article goes; the new one takes its place.
    $old = @glob($dir . '/' . $id . '-*');
    foreach (is_array($old) ? $old : array() as $f) {
        if (basename($f) !== $name) {
            @unlink($f);
        }
    }
    if (@file_put_contents($dir . '/' . $name, $got[1], LOCK_EX) === false) {
        return '';
    }
    return '/' . GG_SECTION . '/img/' . $name;
}

// =================================================================================================
// GrowGanic's requests
// =================================================================================================

/**
 * Is the request signed with this site's secret, and recent? X-GrowGanic-Signature: t=<unix>,v1=<hex>,
 * where hex is the HMAC-SHA256 of "<t>.<raw body>" with the signing secret.
 */
function gg_signed($raw)
{
    $header = isset($_SERVER['HTTP_X_GROWGANIC_SIGNATURE']) ? (string) $_SERVER['HTTP_X_GROWGANIC_SIGNATURE'] : '';
    if (!preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', trim($header), $m)) {
        return false;
    }
    if (abs(time() - (int) $m[1]) > GG_MAX_AGE) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, GG_SECRET), $m[2]);
}

/** Are the key and the secret filled in, and long enough? */
function gg_ready()
{
    return strlen(GG_KEY) >= GG_MIN_TOKEN && strlen(GG_SECRET) >= GG_MIN_TOKEN;
}

function gg_receive()
{
    if (!gg_ready()) {
        gg_json_out(503, array('error' => 'This receiver is not set up yet: fill in its key and secret (at least ' . GG_MIN_TOKEN . ' characters each) at the top of growganic.php or in growganic-config.php.'));
    }
    $key = isset($_GET['key']) ? (string) $_GET['key'] : '';
    if (!hash_equals(GG_KEY, $key)) {
        gg_json_out(401, array('error' => 'The key in the address is not this site\'s key.'));
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, GG_MAX_BODY + 1);
    if (strlen($raw) > GG_MAX_BODY) {
        gg_json_out(413, array('error' => 'The request is larger than this site accepts.'));
    }
    if (!gg_signed($raw)) {
        gg_json_out(401, array('error' => 'The signature does not match this site\'s signing secret, or the request is older than 5 minutes.'));
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        gg_json_out(400, array('error' => 'The request body is not JSON.'));
    }
    $problems = gg_install();
    if ($problems) {
        gg_json_out(500, array('error' => 'This site is not ready: ' . implode('; ', $problems) . '.'));
    }
    $event = isset($payload['event']) ? (string) $payload['event'] : '';
    // A signed request reached this file: the address it came to is this site's own.
    gg_remember_base($event === 'test');
    try {
        if ($event === 'test') {
            gg_check_mode(false);
            gg_json_out(200, array('ok' => true, 'site' => gg_base(), 'section' => gg_section_url(), 'urlPattern' => gg_url_pattern(), 'version' => GG_VERSION));
        }
        if ($event === 'article.publish' || $event === 'article.update') {
            gg_json_out(200, gg_save($payload));
        }
        if ($event === 'article.delete') {
            gg_json_out(200, gg_remove($payload));
        }
        gg_json_out(400, array('error' => 'Unknown event.'));
    } catch (Throwable $e) {
        gg_json_out(500, array('error' => $e->getMessage()));
    }
}

function gg_save($payload)
{
    $article = isset($payload['article']) && is_array($payload['article']) ? $payload['article'] : array();
    $id = gg_clean_id(isset($payload['articleId']) ? $payload['articleId'] : '');
    if ($id === '') {
        $id = gg_clean_id(isset($payload['externalId']) ? $payload['externalId'] : '');
    }
    $title = trim(isset($article['title']) ? (string) $article['title'] : '');
    $html = trim(isset($article['contentHtml']) ? (string) $article['contentHtml'] : '');
    if ($id === '' || $title === '' || $html === '') {
        gg_json_out(400, array('error' => 'The article has no id, no title or no content.'));
    }
    gg_check_mode(false);
    $old = gg_read_private(gg_article_path($id));
    $now = gmdate('c');
    // An article already here keeps its address: a link to it never breaks.
    $slug = $old && !empty($old['slug']) ? (string) $old['slug'] : gg_free_slug(gg_slug(!empty($article['slug']) ? $article['slug'] : $title) ?: 'article-' . substr($id, 0, 8), $id);
    $status = isset($article['status']) && (string) $article['status'] === 'draft' ? 'draft' : 'published';
    $sent = isset($article['featuredImageUrl']) ? trim((string) $article['featuredImageUrl']) : '';
    $image = $old && isset($old['image']) ? (string) $old['image'] : '';
    $imageFrom = $old && isset($old['imageFrom']) ? (string) $old['imageFrom'] : '';
    if ($sent !== '' && $sent !== $imageFrom) {
        $copied = gg_copy_image($sent, $id);
        // A cover this server could not copy is shown from where GrowGanic keeps it.
        $image = $copied !== '' ? $copied : (preg_match('#^https://#i', $sent) ? $sent : '');
        $imageFrom = $image !== '' ? $sent : '';
    } elseif ($sent === '') {
        $image = '';
        $imageFrom = '';
    }
    $tags = array();
    foreach (isset($article['tags']) && is_array($article['tags']) ? $article['tags'] : array() as $t) {
        if (is_string($t) && trim($t) !== '') {
            $tags[] = trim($t);
        }
    }
    $record = array(
        'id' => $id,
        'slug' => $slug,
        'title' => $title,
        'html' => $html,
        'excerpt' => trim(isset($article['excerpt']) ? (string) $article['excerpt'] : ''),
        'metaTitle' => trim(isset($article['metaTitle']) ? (string) $article['metaTitle'] : ''),
        'metaDescription' => trim(isset($article['metaDescription']) ? (string) $article['metaDescription'] : ''),
        'tags' => $tags,
        'image' => $image,
        'imageFrom' => $imageFrom,
        'status' => $status,
        'createdAt' => $old && !empty($old['createdAt']) ? $old['createdAt'] : $now,
        'publishedAt' => $old && !empty($old['publishedAt']) ? $old['publishedAt'] : ($status === 'published' ? $now : ''),
        'updatedAt' => $now,
    );
    if (!gg_write_private(gg_article_path($id), $record)) {
        gg_json_out(500, array('error' => 'The article could not be saved: the folder gg-data is not writable.'));
    }
    // A draft has no public address yet: it is answered as one, and gets its address when it is published.
    $answer = array('ok' => true, 'externalId' => $id, 'url' => $status === 'published' ? gg_article_url($slug) : '', 'status' => $status === 'published' ? 'published' : 'draft');
    if ($sent !== '' && $imageFrom === $sent) {
        $answer['featuredImageUpdated'] = true;
        $answer['featuredImageUrl'] = $sent;
    }
    return $answer;
}

function gg_remove($payload)
{
    $id = gg_clean_id(isset($payload['externalId']) ? $payload['externalId'] : '');
    if ($id === '') {
        $id = gg_clean_id(isset($payload['articleId']) ? $payload['articleId'] : '');
    }
    $path = $id !== '' ? gg_article_path($id) : '';
    if ($path === '' || !is_file($path)) {
        return array('ok' => true, 'externalId' => '');
    }
    @unlink($path);
    $old = @glob(gg_section_dir() . '/img/' . $id . '-*');
    foreach (is_array($old) ? $old : array() as $f) {
        @unlink($f);
    }
    return array('ok' => true, 'externalId' => $id);
}

// =================================================================================================
// This site's own look
// =================================================================================================

/**
 * The site's page around its content, taken from one of its own article pages as a visitor gets it: everything up
 * to where the content starts, and everything after it ends. Kept for six hours. null when the home
 * page could not be read or has no place for content: the articles are then shown on a plain page.
 */
function gg_shell()
{
    $path = gg_data_dir() . '/shell.php';
    $kept = gg_read_private($path);
    if ($kept && isset($kept['at']) && time() - (int) $kept['at'] < GG_SHELL_TTL && array_key_exists('top', $kept)) {
        return $kept['top'] !== null ? $kept : null;
    }
    if (gg_loopback() === '') {
        // Not set up yet: nothing is read and nothing is kept until the site has an address of its own.
        return $kept && isset($kept['top']) && $kept['top'] !== null ? $kept : null;
    }
    $home = gg_http_get(gg_loopback() . '/', 10, 3145728);
    $built = null;
    if (is_array($home) && $home[0] === 200) {
        // One of the site's own article pages is the better model: a home page often carries things
        // its articles do not (a banner, a countdown). The home page itself when no article is found.
        $post = gg_post_link($home[1]);
        if ($post !== '') {
            $page = gg_http_get(gg_loopback() . $post, 10, 3145728);
            if (is_array($page) && $page[0] === 200) {
                $built = gg_split_shell($page[1]);
            }
        }
        if ($built === null) {
            $built = gg_split_shell($home[1]);
        }
        if ($built !== null) {
            $built[2] = gg_site_from($home[1]);
        }
    }
    if ($built === null && $kept && $kept['top'] !== null) {
        // The home page could not be read just now: the look kept before still stands.
        $kept['at'] = time() - GG_SHELL_TTL + 900;
        gg_write_private($path, $kept);
        return $kept;
    }
    $save = $built !== null ? array('top' => $built[0], 'bottom' => $built[1], 'site' => $built[2], 'at' => time()) : array('top' => null, 'bottom' => null, 'site' => '', 'at' => time() - GG_SHELL_TTL + 900);
    gg_write_private($path, $save);
    return $built !== null ? $save : null;
}

/**
 * The address of one of the site's own articles, read from the links on its home page: the link
 * inside this site whose last part has the most hyphens (an article's address is its title). '' when
 * no link looks like one.
 */
function gg_post_link($html)
{
    $host = preg_quote(preg_replace('#^https?://(www\.)?#', '', gg_site_base()), '#');
    $best = '';
    $most = 1;
    if (!preg_match_all('/\bhref=["\']([^"\'#?]+)["\']/i', $html, $m)) {
        return '';
    }
    foreach ($m[1] as $href) {
        $path = preg_replace('#^https?://(www\.)?' . $host . '#i', '', $href);
        if ($path === '' || $path[0] !== '/' || strpos($path, '//') === 0 || strpos($path, '/' . GG_SECTION . '/') === 0) {
            continue;
        }
        $last = basename(rtrim($path, '/'));
        if ($last === '' || strpos($last, '.') !== false || !preg_match('#^[A-Za-z0-9/_%-]+$#', $path)) {
            continue;
        }
        $hyphens = substr_count($last, '-');
        if ($hyphens > $most) {
            $most = $hyphens;
            $best = $path;
        }
    }
    return $best;
}

/** The site's name, from its home page: what it calls itself, else the first part of its title. */
function gg_site_from($html)
{
    if (preg_match('/<meta[^>]+property=["\']og:site_name["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        $parts = preg_split('/\s+[|\x{2013}\x{2014}\-]\s+/u', trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')));
        return is_array($parts) && isset($parts[0]) ? trim($parts[0]) : '';
    }
    return '';
}

/** array(top, bottom, '') from a page's HTML, or null when it has no clear place for content. */
function gg_split_shell($html)
{
    if (stripos($html, '</head>') === false || stripos($html, '<body') === false) {
        return null;
    }
    $top = null;
    $bottom = null;
    if (preg_match('/<main\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $open = $m[0][1] + strlen($m[0][0]);
        $close = strripos($html, '</main>');
        if ($close !== false && $close > $open) {
            $top = substr($html, 0, $open);
            $bottom = substr($html, $close);
        }
    }
    if ($top === null) {
        // No <main>: the content sits between the site's header (or menu) and its footer.
        $foot = stripos($html, '<footer');
        $head = false;
        foreach (array('</nav>', '</header>') as $tag) {
            $at = $foot !== false ? strripos(substr($html, 0, $foot), $tag) : false;
            if ($at !== false && ($head === false || $at + strlen($tag) > $head)) {
                $head = $at + strlen($tag);
            }
        }
        if ($foot === false || $head === false) {
            return null;
        }
        $top = substr($html, 0, $head) . "\n<main>";
        $bottom = "</main>\n" . substr($html, $foot);
    }
    $site = '';
    // What described that page itself comes out of the head: the article says its own.
    $drop = array(
        '/<title\b[^>]*>.*?<\/title>/is',
        '/<meta\b[^>]*\bname=["\'](?:description|keywords|robots|twitter:[^"\']*)["\'][^>]*>/i',
        '/<meta\b[^>]*\bproperty=["\'](?:og|article):[^"\']*["\'][^>]*>/i',
        '/<link\b[^>]*\brel=["\'](?:canonical|alternate|prev|next)["\'][^>]*>/i',
        '/<script\b[^>]*type=["\']application\/ld\+json["\'][^>]*>.*?<\/script>/is',
    );
    $headEnd = stripos($top, '</head>');
    $head = substr($top, 0, $headEnd);
    $head = preg_replace($drop, '', $head);
    // A site whose own files are linked without a leading slash finds them from this folder too.
    if (preg_match('/\b(?:href|src)=["\'](?!https?:|\/|#|mailto:|tel:|data:|javascript:)[^"\']+\.(?:css|js|png|jpe?g|svg|webp|ico)\b/i', $top) && stripos($head, '<base ') === false) {
        $head = preg_replace('/(<head\b[^>]*>)/i', '$1' . "\n" . '<base href="/">', $head, 1);
    }
    return array($head . '<!--gg-head-->' . substr($top, $headEnd), $bottom, $site);
}

function gg_css()
{
    return '<style>.gg-content img{max-width:100%;height:auto}.gg-content table{border-collapse:collapse;width:100%;margin:1.2em 0}.gg-content th,.gg-content td{border:1px solid rgba(0,0,0,.16);padding:.5em .7em;text-align:left;vertical-align:top}.gg-content blockquote{margin:1.2em 0;padding-left:1em;border-left:3px solid rgba(0,0,0,.2)}.gg-list{list-style:none;padding:0;margin:1.2em 0}.gg-list li{padding:1em 0;border-bottom:1px solid rgba(0,0,0,.1)}.gg-list a{font-weight:700;font-size:1.15em;text-decoration:none}.gg-list p{margin:.35em 0 0}.gg-list time{font-size:.85em;opacity:.7}.gg-plain{max-width:760px;margin:0 auto;padding:24px 18px;font:17px/1.65 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1c1c1c}.gg-plain h1{font-size:2em;line-height:1.2}</style>';
}

/** Sends one whole page: the site's own look around $inner, with $head in its head. */
function gg_page($status, $head, $inner)
{
    $shell = gg_shell();
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    if (gg_stored_base() === '') {
        // Before the site has an address its links carry the Host this request named: never kept by a cache.
        header('Cache-Control: no-store');
    }
    if ($shell) {
        echo str_replace('<!--gg-head-->', $head . "\n" . gg_css() . "\n", $shell['top']);
        echo "\n" . $inner . "\n";
        echo $shell['bottom'];
        return;
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . $head . gg_css() . '</head><body><main class="gg-plain">';
    echo '<p><a href="/">Home</a> &raquo; <a href="' . gg_e(gg_section_url()) . '">' . gg_e(GG_SECTION_TITLE) . '</a></p>';
    echo $inner . '</main></body></html>';
}

/** A cover's address for a visitor: its own file where the folder is served, else through this file. */
function gg_image_src($image)
{
    $prefix = '/' . GG_SECTION . '/img/';
    if ($image !== '' && strpos($image, $prefix) === 0 && gg_mode() === 'file') {
        return '/' . basename(__FILE__) . '?img=' . rawurlencode(substr($image, strlen($prefix)));
    }
    return $image;
}

/** Sends one cover image kept in the section's img folder (used only where that folder is not served). */
function gg_image()
{
    $name = preg_replace('/[^A-Za-z0-9.-]/', '', (string) $_GET['img']);
    $types = array('jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $path = gg_section_dir() . '/img/' . $name;
    if ($name === '' || strpos($name, '..') !== false || !isset($types[$ext]) || !is_file($path)) {
        http_response_code(404);
        return;
    }
    header('Content-Type: ' . $types[$ext]);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=2592000');
    readfile($path);
}

function gg_site_name()
{
    $kept = gg_read_private(gg_data_dir() . '/shell.php');
    $name = $kept && !empty($kept['site']) ? (string) $kept['site'] : '';
    return $name !== '' ? $name : (GG_BYLINE !== '' ? GG_BYLINE : preg_replace('#^https?://(www\.)?#', '', gg_site_base()));
}

function gg_date($iso)
{
    $t = strtotime((string) $iso);
    return $t ? date('F j, Y', $t) : '';
}

// =================================================================================================
// What visitors see
// =================================================================================================

function gg_view()
{
    $slug = isset($_GET['a']) ? strtolower(preg_replace('/[^A-Za-z0-9-]/', '', (string) $_GET['a'])) : '';
    if ($slug === 'gg-selftest') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'gg-ok';
        return;
    }
    if (!is_dir(gg_data_dir() . '/articles')) {
        gg_install();
    }
    if (isset($_GET['sitemap'])) {
        gg_sitemap();
        return;
    }
    if ($slug === '') {
        gg_view_list();
        return;
    }
    $a = gg_find_by_slug($slug);
    if (!$a || (isset($a['status']) ? $a['status'] : '') !== 'published') {
        gg_page(404, '<title>Not found | ' . gg_e(gg_site_name()) . '</title><meta name="robots" content="noindex">', '<h1>This page is not here</h1><p><a href="' . gg_e(gg_section_url()) . '">' . gg_e(GG_SECTION_TITLE) . '</a></p>');
        return;
    }
    // One address per article: any other form of it moves to the one this site was shown to serve.
    $url = gg_article_url($a['slug']);
    $here = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    $query = (string) parse_url($url, PHP_URL_QUERY);
    $want = (string) parse_url($url, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '');
    if ($here !== $want && gg_mode() !== 'file') {
        header('Location: ' . $url, true, 301);
        return;
    }
    gg_view_article($a, $url);
}

function gg_view_article($a, $url)
{
    $c = gg_classes();
    $site = gg_site_name();
    $title = $a['metaTitle'] !== '' ? $a['metaTitle'] : $a['title'];
    $desc = $a['metaDescription'] !== '' ? $a['metaDescription'] : $a['excerpt'];
    $base = gg_site_base();
    $src = gg_image_src($a['image']);
    $image = $src !== '' ? (strpos($src, '/') === 0 ? $base . $src : $src) : '';
    $ld = array(
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $a['title'],
        'description' => $desc,
        'datePublished' => $a['publishedAt'],
        'dateModified' => $a['updatedAt'],
        'mainEntityOfPage' => $url,
        'publisher' => array('@type' => 'Organization', 'name' => $site),
    );
    if (GG_BYLINE !== '') {
        $ld['author'] = array('@type' => 'Organization', 'name' => GG_BYLINE);
    }
    if ($image !== '') {
        $ld['image'] = array($image);
    }
    $head = '<title>' . gg_e($title) . '</title>'
        . "\n" . '<meta name="description" content="' . gg_e($desc) . '">'
        . "\n" . '<link rel="canonical" href="' . gg_e($url) . '">'
        . "\n" . '<meta property="og:type" content="article"><meta property="og:title" content="' . gg_e($a['title']) . '"><meta property="og:description" content="' . gg_e($desc) . '"><meta property="og:url" content="' . gg_e($url) . '"><meta property="og:site_name" content="' . gg_e($site) . '">'
        . ($image !== '' ? '<meta property="og:image" content="' . gg_e($image) . '"><meta name="twitter:card" content="summary_large_image">' : '<meta name="twitter:card" content="summary">')
        . "\n" . '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';

    $cls = function ($name, $own) use ($c) {
        return trim(($c[$name] !== '' ? $c[$name] . ' ' : '') . $own);
    };
    $inner = '<div class="' . gg_e($cls('wrap', 'gg-wrap')) . '"><div class="' . gg_e($cls('column', 'gg-column')) . '">'
        . '<article class="' . gg_e($cls('article', 'gg-article')) . '">'
        . '<nav class="' . gg_e($cls('breadcrumbs', 'gg-breadcrumbs')) . '" aria-label="Breadcrumb"><a href="/">Home</a><span> &raquo; </span><a href="' . gg_e(gg_section_url()) . '">' . gg_e(GG_SECTION_TITLE) . '</a><span> &raquo; </span><span>' . gg_e($a['title']) . '</span></nav>'
        . ($c['category'] !== '' ? '<span class="' . gg_e($c['category']) . '">' . gg_e(GG_SECTION_TITLE) . '</span>' : '')
        . '<h1>' . gg_e($a['title']) . '</h1>'
        . '<div class="' . gg_e($cls('meta', 'gg-meta')) . '"><span>Published: ' . gg_e(gg_date($a['publishedAt'])) . '</span>'
        . (gg_date($a['updatedAt']) !== gg_date($a['publishedAt']) ? '<span> | Updated: ' . gg_e(gg_date($a['updatedAt'])) . '</span>' : '')
        . (GG_BYLINE !== '' ? '<span> | By: ' . gg_e(GG_BYLINE) . '</span>' : '') . '</div>'
        . ($a['image'] !== '' ? '<div class="' . gg_e($cls('image', 'gg-image')) . '"><img src="' . gg_e($src) . '" alt="' . gg_e($a['title']) . '"></div>' : '')
        . '<div class="' . gg_e($cls('content', 'gg-content')) . '">' . "\n" . $a['html'] . "\n" . '</div>'
        . '</article></div></div>';
    gg_page(200, $head, $inner);
}

function gg_view_list()
{
    $c = gg_classes();
    $site = gg_site_name();
    $url = gg_section_url();
    $list = gg_all(false);
    $head = '<title>' . gg_e(GG_SECTION_TITLE . ' | ' . $site) . '</title>'
        . "\n" . '<meta name="description" content="' . gg_e(GG_SECTION_TITLE . ' from ' . $site . '.') . '">'
        . "\n" . '<link rel="canonical" href="' . gg_e($url) . '">'
        . ($list ? '' : '<meta name="robots" content="noindex">');
    $inner = '<div class="' . gg_e(trim(($c['wrap'] !== '' ? $c['wrap'] . ' ' : '') . 'gg-wrap')) . '"><div class="' . gg_e(trim(($c['column'] !== '' ? $c['column'] . ' ' : '') . 'gg-column')) . '">'
        . '<h1>' . gg_e(GG_SECTION_TITLE) . '</h1>';
    if (!$list) {
        $inner .= '<p>The first one is on its way.</p>';
    } else {
        $inner .= '<ul class="gg-list">';
        foreach ($list as $a) {
            $inner .= '<li><a href="' . gg_e(gg_article_url($a['slug'])) . '">' . gg_e($a['title']) . '</a>'
                . ($a['excerpt'] !== '' ? '<p>' . gg_e($a['excerpt']) . '</p>' : '')
                . '<time datetime="' . gg_e($a['publishedAt']) . '">' . gg_e(gg_date($a['publishedAt'])) . '</time></li>';
        }
        $inner .= '</ul>';
    }
    $inner .= '</div></div>';
    gg_page(200, $head, $inner);
}

function gg_sitemap()
{
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $list = gg_all(false);
    if ($list) {
        echo '<url><loc>' . gg_e(gg_section_url()) . '</loc></url>' . "\n";
    }
    foreach ($list as $a) {
        echo '<url><loc>' . gg_e(gg_article_url($a['slug'])) . '</loc><lastmod>' . gg_e(substr((string) $a['updatedAt'], 0, 10)) . '</lastmod></url>' . "\n";
    }
    echo '</urlset>';
}
