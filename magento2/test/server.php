<?php
/**
 * GrowGanic for Magento 2: tests
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * The module behind PHP's own web server, on the stand-in Magento (stubs.php), so GrowGanic's real
 * requests can be sent to it over HTTP without a shop:
 *
 *   GG_KEY=<key> GG_SECRET=<secret> php -S 127.0.0.1:8090 magento2/test/server.php
 *
 *   POST /growganic/receive?key=<key>   the module's address, as on a real shop
 *   GET  /<section>/<article>.html      the page, while it is enabled (else 404), as Magento serves it
 *   GET  /media/growganic/<file>        a copied cover
 *
 * Optional: GG_REVIEW=1, GG_SECTION=<section>, GG_STATE=<folder for the pages> (default: a folder in
 * the system's temporary folder, kept between requests). Not for a real shop.
 */
declare(strict_types=1);

$here = __DIR__;
$module = dirname($here) . '/app/code/GrowGanic/Receiver';
require "$here/stubs.php";
foreach (['Article', 'RequestProblem', 'Config', 'Receiver'] as $c) {
    require "$module/Model/$c.php";
}
require "$module/Controller/Receive/Index.php";

use GrowGanic\Receiver\Model\Config;

$state = getenv('GG_STATE') ?: sys_get_temp_dir() . '/gg-magento-http-' . preg_replace('/\D/', '', (string) ($_SERVER['SERVER_PORT'] ?? '0'));
@mkdir($state, 0777, true);
Magento\Store\Model\Store::$baseUrl = 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1') . '/';

$repo = new Magento\Cms\Api\StandInPageRepository();
$saved = is_file("$state/pages.json") ? json_decode((string) file_get_contents("$state/pages.json"), true) : null;
if (is_array($saved)) {
    foreach ($saved['rows'] as $id => $row) {
        $repo->rows[(int) $id] = $row;
    }
    $repo->next = (int) $saved['next'];
}

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/growganic/receive') {
    $settings = new Magento\Framework\App\Config\StandInScopeConfig();
    $settings->values = [
        Config::PATH_KEY => (string) getenv('GG_KEY'),
        Config::PATH_SECRET => (string) getenv('GG_SECRET'),
        Config::PATH_SECTION => getenv('GG_SECTION') ?: 'guides',
        Config::PATH_REVIEW => getenv('GG_REVIEW') ?: '0',
    ];
    $config = new Config($settings, new Magento\Framework\Encryption\StandInEncryptor());
    $resource = new Magento\Cms\Model\ResourceModel\Page();
    $resource->repo = $repo;
    $receiver = new GrowGanic\Receiver\Model\Receiver($repo, new Magento\Cms\Model\PageFactory(), $resource, new Magento\Store\Model\StoreManager(), new Magento\Framework\Filesystem($state), new Magento\Framework\HTTP\Client\Curl(), $config);

    $request = new Magento\Framework\App\StandInRequest();
    $request->method = (string) $_SERVER['REQUEST_METHOD'];
    $request->params = $_GET;
    $request->content = (string) file_get_contents('php://input');
    $request->headers['X-GrowGanic-Signature'] = (string) ($_SERVER['HTTP_X_GROWGANIC_SIGNATURE'] ?? '');

    $result = (new GrowGanic\Receiver\Controller\Receive\Index($request, new Magento\Framework\Controller\Result\JsonFactory(), $receiver, $config))->execute();
    file_put_contents("$state/pages.json", json_encode(['rows' => $repo->rows, 'next' => $repo->next]));

    http_response_code($result->code);
    header('Content-Type: application/json');
    foreach ($result->headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($result->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return true;
}

if (preg_match('#^/media/(growganic/[A-Za-z0-9._-]+)$#', $path, $m) && is_file("$state/pub/media/{$m[1]}")) {
    header('Content-Type: ' . (mime_content_type("$state/pub/media/{$m[1]}") ?: 'application/octet-stream'));
    readfile("$state/pub/media/{$m[1]}");

    return true;
}

foreach ($repo->rows as $row) {
    if ('/' . $row['identifier'] === $path && !empty($row['is_active'])) {
        $title = htmlspecialchars((string) $row['meta_title'], ENT_QUOTES, 'UTF-8');
        $description = htmlspecialchars((string) $row['meta_description'], ENT_QUOTES, 'UTF-8');
        $heading = htmlspecialchars((string) $row['content_heading'], ENT_QUOTES, 'UTF-8');
        echo "<!doctype html><html><head><meta charset=\"utf-8\"><title>$title</title><meta name=\"description\" content=\"$description\"></head>"
            . "<body><h1>$heading</h1>\n" . $row['content'] . "\n</body></html>";

        return true;
    }
}

http_response_code(404);
echo 'not found';

return true;
