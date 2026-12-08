<?php
// GrowGanic for Brilliant Directories: tests
// Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
//
// The router for PHP's own web server: a stand-in for a Brilliant Directories site whose web page
// BD_PAGE_PATH is of the type Custom Widget as Web Page, showing the widget in BD_WIDGET. It does
// what BD documents for that page type and for widget code:
//   - the page serves the widget's own output and nothing of the site around it, as text/html
//     unless the widget sets another content type with header();
//   - the widget editor drops every backslash from the code before it runs;
//   - the widget editor refuses code that declares a PHP function;
//   - the code runs inside the page's own scope, beside the page's own variables.
// Every other address is a page of the directory.
//   BD_WIDGET=<widget file> BD_PAGE_PATH=/growganic-webhook php -S 127.0.0.1:8099 bd-page.php

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== (getenv('BD_PAGE_PATH') ?: '/growganic-webhook')) {
    header('Content-Type: text/html; charset=utf-8');
    http_response_code(404);
    echo '<!doctype html><html><body>directory page</body></html>';
    return true;
}

$code = stripslashes((string) file_get_contents((string) getenv('BD_WIDGET')));
if (preg_match('/(^|[^A-Za-z0-9_$>:])function\b\s*&?\s*([A-Za-z_]\w*)?\s*\(/i', $code)) {
    http_response_code(500);
    echo 'PHP functions cannot be created in the widget editor.';
    return true;
}

$render = function ($code) {
    // The page's own variables, as BD's templates have them.
    $w = array('website_name' => 'Example Directory', 'website_url' => 'https://www.example-directory.test');
    $page = array('seo_id' => 12, 'filename' => 'growganic-webhook');
    header('Content-Type: text/html; charset=utf-8');
    ob_start();
    eval('?>' . $code);
    $out = ob_get_clean();
    if ($w['website_name'] !== 'Example Directory' || $page['seo_id'] !== 12) {
        error_log('PHP Warning: the widget changed the page variables of the site');
    }
    return $out;
};
echo $render($code);
return true;
