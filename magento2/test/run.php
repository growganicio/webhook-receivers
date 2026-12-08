<?php
/**
 * GrowGanic for Magento 2: tests
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * The module against the stand-in Magento (stubs.php), sent GrowGanic's own requests: test,
 * article.publish, article.update and article.delete, signed X-GrowGanic-Signature: t=<unix>,v1=<hex
 * HMAC-SHA256 of "<t>.<raw body>">.
 *
 *   php magento2/test/run.php [article.html]          (default: fixtures/article.html)
 *
 * Needs the mbstring extension (php -d extension=mbstring when your php.ini does not load it).
 */
declare(strict_types=1);

$here = __DIR__;
$module = dirname($here) . '/app/code/GrowGanic/Receiver';
$work = sys_get_temp_dir() . '/gg-magento-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($work, 0777, true);

require "$here/stubs.php";
foreach (['Article', 'RequestProblem', 'Config', 'Receiver'] as $c) {
    require "$module/Model/$c.php";
}
require "$module/Controller/Receive/Index.php";

use GrowGanic\Receiver\Model\Config;

$html = (string) file_get_contents($argv[1] ?? dirname($here, 2) . '/fixtures/article.html');
$failed = 0;
$passed = 0;
$check = function (bool $ok, string $what) use (&$failed, &$passed) {
    if ($ok) {
        $passed++;
        echo "ok   $what\n";
    } else {
        $failed++;
        echo "FAIL $what\n";
    }
};

// A 1x1 PNG, served by the stand-in HTTP client for the cover address below: no network needed.
$coverUrl = 'https://images.example.com/covers/vegetable-garden.png';
Magento\Framework\HTTP\Client\Curl::$fixtures[$coverUrl] = [200, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')];
Magento\Framework\HTTP\Client\Curl::$fixtures['https://images.example.com/not-a-picture.png'] = [200, '<html>not a picture</html>'];

$key = bin2hex(random_bytes(20));
$secret = bin2hex(random_bytes(20));
$settings = new Magento\Framework\App\Config\StandInScopeConfig();
$encryptor = new Magento\Framework\Encryption\StandInEncryptor();
$config = new Config($settings, $encryptor);

$repo = new Magento\Cms\Api\StandInPageRepository();
$resource = new Magento\Cms\Model\ResourceModel\Page();
$resource->repo = $repo;
$receiver = new GrowGanic\Receiver\Model\Receiver($repo, new Magento\Cms\Model\PageFactory(), $resource, new Magento\Store\Model\StoreManager(), new Magento\Framework\Filesystem($work), new Magento\Framework\HTTP\Client\Curl(), $config);

$call = function (array $payload, array $opt = []) use ($receiver, $config, &$key, &$secret) {
    $req = new Magento\Framework\App\StandInRequest();
    $req->method = $opt['method'] ?? 'POST';
    $req->params = ['key' => $opt['key'] ?? $key];
    $req->content = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $t = $opt['t'] ?? time();
    $req->headers['X-GrowGanic-Signature'] = $opt['sig'] ?? ('t=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $req->content, $opt['secret'] ?? $secret));
    $controller = new GrowGanic\Receiver\Controller\Receive\Index($req, new Magento\Framework\Controller\Result\JsonFactory(), $receiver, $config);
    $csrf = $controller->validateForCsrf($req);
    $res = $controller->execute();

    return [$res->code, $res->data, $csrf];
};
$article = function (array $over = []) use ($html) {
    return array_merge([
        'title' => 'How to Plan a Small Vegetable Garden',
        'contentHtml' => $html,
        'excerpt' => 'Light, soil, spacing and what to plant first.',
        'metaTitle' => 'Plan a Small Vegetable Garden',
        'metaDescription' => 'How to plan a small vegetable garden: light, soil, spacing and the first crops to plant.',
        'schemaMarkup' => json_encode(['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => 'Garden </script><b>x</b>']),
        'slug' => 'how-to-plan-a-small-vegetable-garden',
        'tags' => ['garden'],
        'featuredImageUrl' => '',
        'status' => 'publish',
    ], $over);
};
$first = '0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10';

// 1. Not set up: every request is refused until the key and the signing secret are filled in.
[$code, $body] = $call(['event' => 'test']);
$check($code === 503 && strpos((string) ($body['error'] ?? ''), 'Stores, Configuration') !== false, 'a shop with no key and secret refuses every request (503) and says where to fill them in');
$settings->values = [Config::PATH_KEY => $key, Config::PATH_SECRET => 'short', Config::PATH_SECTION => 'guides', Config::PATH_REVIEW => '0'];
$check($call(['event' => 'test'], ['secret' => 'short'])[0] === 503, 'a signing secret shorter than 16 characters counts as not set up');
// Saved from the settings screen, the secret is stored encrypted.
$settings->values[Config::PATH_SECRET] = $encryptor->encrypt($secret);

// 2. The test event GrowGanic sends on Connect and test.
[$code, $body, $csrf] = $call(['event' => 'test', 'timestamp' => gmdate('c')]);
$check($code === 200 && ($body['ok'] ?? false) === true && ($body['section'] ?? '') === 'guides' && ($body['review'] ?? null) === false, 'the test event answers ok, with its section and review setting');
$check(($body['urlPattern'] ?? '') === 'https://www.example.com/guides/{slug}.html', 'the test event names the Public article URL pattern: ' . ($body['urlPattern'] ?? ''));
$check($csrf === true, 'the request needs no form key');

// 3. Refusals.
$check($call(['event' => 'test'], ['key' => 'nope'])[0] === 401, 'a wrong key is refused');
$check($call(['event' => 'test'], ['secret' => 'nope'])[0] === 401, 'a wrong signature is refused');
$check($call(['event' => 'test'], ['secret' => $settings->values[Config::PATH_SECRET]])[0] === 401, 'a signature made with the stored (encrypted) form of the secret is refused');
$check($call(['event' => 'test'], ['t' => time() - 900])[0] === 401, 'a signature older than 5 minutes is refused');
$check($call(['event' => 'test'], ['sig' => ''])[0] === 401, 'no signature is refused');
$check($call(['event' => 'test'], ['method' => 'GET'])[0] === 405, 'GET is refused');
$check($call(['event' => 'nope'])[0] === 400, 'an unknown event is refused');
$check($call(['event' => 'article.publish', 'articleId' => 'a1', 'article' => ['title' => '', 'contentHtml' => '']])[0] === 400, 'an empty article is refused');
$check($repo->saves === 0, 'nothing was saved by a refused request');

// 4. Publish: a live CMS page under guides/, with cover, article and structured data.
[$code, $body] = $call(['event' => 'article.publish', 'articleId' => $first, 'timestamp' => gmdate('c'), 'article' => $article(['featuredImageUrl' => $coverUrl])]);
$check($code === 200, "publish answers 200 ($code " . json_encode($body) . ')');
$id = (int) ($body['externalId'] ?? 0);
$page = $id ? $repo->rows[$id] : [];
$check(($page['identifier'] ?? '') === 'guides/how-to-plan-a-small-vegetable-garden.html', 'the URL key is section/slug.html: ' . ($page['identifier'] ?? ''));
$check(($body['url'] ?? '') === 'https://www.example.com/guides/how-to-plan-a-small-vegetable-garden.html' && ($body['status'] ?? '') === 'published', 'the answer names the page address, published');
$check(($page['is_active'] ?? null) === true, 'a new page is live while review is off');
$check(($page['store_id'] ?? null) === [0], 'the page is in every store view');
$check(($page['title'] ?? '') === 'How to Plan a Small Vegetable Garden' && ($page['content_heading'] ?? '') === $page['title'], 'title and heading are the article title');
$check(($page['meta_title'] ?? '') === 'Plan a Small Vegetable Garden' && strpos((string) ($page['meta_description'] ?? ''), 'spacing') !== false, 'meta title and description are kept');
$content = (string) ($page['content'] ?? '');
$check(strpos($content, '{{') === false, 'no Magento directive can run from the article');
$check(substr_count($content, '<script type="application/ld+json">') === 1 && strpos($content, '</script><b>') === false, 'structured data is one script that cannot be closed early');
$plain = function (string $h): string {
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['&#123;', '&#125;'], ['{', '}'], $h)), ENT_QUOTES, 'UTF-8')));
};
$check(strpos($plain($content), $plain($html)) !== false, 'every word of the article is on the page');
$check(($body['featuredImageUpdated'] ?? false) === true && ($body['featuredImageUrl'] ?? '') === $coverUrl, 'the cover is confirmed with the address GrowGanic sent');
$files = glob("$work/pub/media/growganic/*") ?: [];
$check(count($files) === 1 && @getimagesize($files[0]) !== false, 'the cover is a real picture in pub/media/growganic');
$check(strpos($content, 'https://www.example.com/media/growganic/') !== false, 'the page shows the shop\'s own copy of the cover');

// 5. An update keeps the URL key and the page's state, and replaces the text; a directive shows as text.
[$code, $body] = $call(['event' => 'article.update', 'articleId' => $first, 'externalId' => (string) $id, 'article' => $article(['title' => 'Planning a Small Vegetable Garden', 'contentHtml' => '<p>New {{store url=""}} text.</p>', 'featuredImageUrl' => 'https://images.example.com/not-a-picture.png'])]);
$check($code === 200 && (int) $body['externalId'] === $id && ($body['url'] ?? '') === 'https://www.example.com/guides/how-to-plan-a-small-vegetable-garden.html', 'update answers the same page and address');
$check(!isset($body['featuredImageUpdated']), 'a cover that is not a picture is not confirmed (and not saved)');
$check($repo->rows[$id]['identifier'] === 'guides/how-to-plan-a-small-vegetable-garden.html', 'an update keeps the URL key');
$check(strpos($repo->rows[$id]['content'], 'New &#123;&#123;store url=""&#125;&#125; text.') !== false, 'a directive in an update shows as text');
$check(count($repo->rows) === 1, 'an update makes no second page');
$repo->rows[$id]['is_active'] = false;
[$code, $body] = $call(['event' => 'article.update', 'articleId' => $first, 'externalId' => (string) $id, 'article' => $article()]);
$check($repo->rows[$id]['is_active'] === false && ($body['status'] ?? '') === 'draft' && ($body['url'] ?? 'x') === '', 'a page its owner disabled stays disabled, answered as a draft with no address');
$repo->rows[$id]['is_active'] = true;

// 6. An update found by its id alone (the map lost), and one naming a page that is not ours.
@unlink("$work/var/growganic/pages.json");
[$code, $body] = $call(['event' => 'article.update', 'articleId' => $first, 'externalId' => (string) $id, 'article' => $article()]);
$check($code === 200 && (int) $body['externalId'] === $id && count($repo->rows) === 1, 'an update finds its page by the id GrowGanic recorded');
$repo->rows[7] = ['page_id' => 7, 'identifier' => 'about-us.html', 'title' => 'About us', 'content' => 'theirs', 'is_active' => true, 'store_id' => [0]];
[$code, $body] = $call(['event' => 'article.update', 'articleId' => 'other-article', 'externalId' => '7', 'article' => $article(['slug' => 'other-article'])]);
$check($repo->rows[7]['content'] === 'theirs', 'a page of the shop\'s own is never written over');
$check($code === 200 && (int) $body['externalId'] !== 7, 'an id that is not ours makes a page of its own');

// 7. A URL key already taken gets a short mark; a draft is saved disabled with no address.
[$code, $body] = $call(['event' => 'article.publish', 'articleId' => 'b0bf4031-976b-45f3-a2ab-237c99ed4ed4', 'article' => $article(['status' => 'draft'])]);
$p = $repo->rows[(int) ($body['externalId'] ?? 0)] ?? [];
$check($code === 200 && ($p['identifier'] ?? '') === 'guides/how-to-plan-a-small-vegetable-garden-b0bf4031.html', 'a taken URL key gets the article\'s mark: ' . ($p['identifier'] ?? json_encode($body)));
$check(($body['url'] ?? 'x') === '' && ($body['status'] ?? '') === 'draft' && ($p['is_active'] ?? true) === false, 'a draft is saved disabled, answered as a draft with no address');

// 8. Review on: a new page waits disabled, answered as a draft; enabled by its owner, it is published.
$settings->values[Config::PATH_REVIEW] = '1';
[$code, $body] = $call(['event' => 'article.publish', 'articleId' => 'd4', 'article' => $article(['slug' => 'pruning-tomatoes', 'title' => 'Pruning Tomatoes'])]);
$rid = (int) ($body['externalId'] ?? 0);
$check($code === 200 && ($repo->rows[$rid]['is_active'] ?? true) === false && ($body['status'] ?? '') === 'draft' && ($body['url'] ?? 'x') === '', 'with review on, a new page waits disabled, answered as a draft');
$repo->rows[$rid]['is_active'] = true;
[$code, $body] = $call(['event' => 'article.update', 'articleId' => 'd4', 'externalId' => (string) $rid, 'article' => $article(['slug' => 'pruning-tomatoes', 'title' => 'Pruning Tomatoes'])]);
$check(($body['status'] ?? '') === 'published' && ($body['url'] ?? '') === 'https://www.example.com/guides/pruning-tomatoes.html', 'once enabled, an update answers it published with its address');
$settings->values[Config::PATH_REVIEW] = '0';

// 9. Accented letters, a title with no slug, and delete (disabled, never removed).
[$code, $body] = $call(['event' => 'article.publish', 'articleId' => 'c3', 'article' => $article(['slug' => '', 'title' => 'Größe, Süße & Crème brûlée'])]);
$check($code === 200 && strpos((string) $body['url'], 'guides/groesse-suesse-creme-brulee.html') !== false, 'accented letters are spelled out: ' . ($body['url'] ?? json_encode($body)));
[$code, $body] = $call(['event' => 'article.delete', 'timestamp' => gmdate('c'), 'externalId' => (string) $id]);
$check($code === 200 && $repo->rows[$id]['is_active'] === false && isset($repo->rows[$id]) && ($body['externalId'] ?? '') === (string) $id, 'delete disables the page and keeps it');
[$code, $body] = $call(['event' => 'article.delete', 'externalId' => '7']);
$check($repo->rows[7]['is_active'] === true && ($body['externalId'] ?? 'x') === '', 'delete never touches a page of the shop\'s own');
[$code, $body] = $call(['event' => 'article.delete', 'externalId' => '12345']);
$check($code === 200 && ($body['ok'] ?? false) === true, 'delete of an unknown page answers ok');

// 10. A new section moves only new articles; the pages already made are still found by their record.
$settings->values[Config::PATH_SECTION] = 'Blog Posts';
[$code, $body] = $call(['event' => 'article.update', 'articleId' => 'd4', 'externalId' => (string) $rid, 'article' => $article(['slug' => 'pruning-tomatoes'])]);
$check((int) ($body['externalId'] ?? 0) === $rid && $repo->rows[$rid]['identifier'] === 'guides/pruning-tomatoes.html', 'after a section change, an older article is still updated in place');
[$code, $body] = $call(['event' => 'article.publish', 'articleId' => 'e5', 'article' => $article(['slug' => 'watering-in-summer'])]);
$check(($body['url'] ?? '') === 'https://www.example.com/blog-posts/watering-in-summer.html', 'a new article goes under the new section, written as a URL key: ' . ($body['url'] ?? ''));

// 11. A secret written in plain text (a config file, or config:set without encryption) works too.
$settings->values[Config::PATH_SECRET] = $secret;
$check($call(['event' => 'test'])[0] === 200, 'a signing secret stored as plain text works');

@array_map('unlink', glob("$work/pub/media/growganic/*") ?: []);
echo "\n" . ($failed ? "$failed FAILED ($passed passed)" : "all passed ($passed checks)") . "\n";
exit($failed ? 1 : 0);
