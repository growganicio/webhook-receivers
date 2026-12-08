<?php
// GrowGanic for XenForo: tests
// Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
//
// The forum's index.php for the test server: the stand-in XenForo, the built add-on, a sample forum
// and the event XenForo fires at the start of every public page.
//   XF_ADDON_DIR=<built upload dir> XF_STORE=<state.json> XF_OPTIONS=<json> php -S 127.0.0.1:8099 router.php

require __DIR__ . '/xf-stub.php';

$addonDir = getenv('XF_ADDON_DIR');
spl_autoload_register(function ($class) use ($addonDir) {
    if (strpos($class, 'GrowGanic\\Publisher\\') === 0) {
        $file = $addonDir . '/src/addons/' . str_replace('\\', '/', $class) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

\XF\Store\Store::$path = getenv('XF_STORE');
\XF\Store\Store::load();
\XF\Util\File::$root = dirname(getenv('XF_STORE'));
if (empty(\XF\Store\Store::$data['node'])) {
    \XF\Store\Store::$data = [
        'node' => ['12' => ['node_id' => 12, 'title' => 'Garden Guides']],
        'forum' => ['12' => ['node_id' => 12]],
        'user' => [
            '1' => ['user_id' => 1, 'username' => 'Admin'],
            '7' => ['user_id' => 7, 'username' => 'gardener'],
        ],
        'admin' => ['1' => ['user_id' => 1, 'is_super_admin' => 1]],
    ];
    \XF\Store\Store::save();
}

$options = json_decode((string) getenv('XF_OPTIONS'), true);
\XF::$app = new \XF\Pub\App(is_array($options) ? $options : []);

\GrowGanic\Publisher\Listener::appPubStartEnd(\XF::$app);

// Not GrowGanic's request: the forum page as usual.
header('Content-Type: text/html; charset=utf-8');
echo '<html><body>forum page</body></html>';
