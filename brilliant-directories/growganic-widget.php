<?php
/*
 * GrowGanic receiver for Brilliant Directories
 * Copyright (C) 2026 CERION SRLS (growganic.io). GNU General Public License version 2 or later.
 * https://github.com/growganicio/webhook-receivers
 *
 * Paste this whole text into the HTML tab of a new widget (Toolbox, Widget Manager, New Widget),
 * fill in the settings below, and serve the widget on a web page of the type Custom Widget as Web
 * Page. GrowGanic sends each article it writes for this site to that page, signed with a secret
 * only this site and GrowGanic know, and the widget saves it as a post of this site (a Website Blog
 * Article unless you choose another post type) through this site's own API.
 *
 *   test             checks the API key, the post type and the author, and saves nothing
 *   article.publish  a new post (or the post this widget made before for the same article)
 *   article.update   the same post: title, body, search title and description, tags, cover
 *   article.delete   removes a post this widget made, and never one it did not make
 *
 * Written for the way the widget editor runs code: there is no backslash anywhere in it (the
 * editor drops them), it declares nothing of its own (the editor refuses that), and every name in
 * it starts with gg_, so nothing of the page around it is changed.
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation; either version 2 of
 * the License, or (at your option) any later version. This program is distributed in the hope
 * that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

// ---- Settings ------------------------------------------------------------------------------------
$gg_settings = array(
    // A long random value of your own (40 letters and digits is good). It goes at the end of this
    // page's address in GrowGanic's Endpoint URL field: https://www.example.com/growganic-webhook?key=YOUR_KEY
    'key' => '',
    // A second, different random value. Paste the same value into GrowGanic's Signing secret field.
    'secret' => '',
    // An API key of this site: Developer Hub, Manage API Keys, Generate API Key.
    'api_key' => '',
    // This site's address, for example https://www.example.com. Empty: the address this page is
    // served at.
    'site' => '',
    // The post type the articles become, by its number (data_id). Empty: Website Blog Article.
    'post_type' => '',
    // The member the articles are posted by, by member ID. Empty: the author of the newest post of
    // that post type (on most sites, the Admin - Blog Author member).
    'author' => '',
);
// --------------------------------------------------------------------------------------------------

$gg_version = '1.0.0';
$gg_status = 500;
$gg_answer = array('error' => 'The GrowGanic widget stopped before it could answer.');
$gg_retry_after = 0;
$gg_meta_key = 'growganic_article_id';

do {
    // ---- Who is asking ---------------------------------------------------------------------------
    $gg_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
    if ($gg_method !== 'POST') {
        $gg_status = 405;
        $gg_answer = array('error' => 'This page receives the articles GrowGanic writes for this site. It answers only GrowGanic signed POST requests.');
        break;
    }
    $gg_key = trim((string) $gg_settings['key']);
    $gg_secret = trim((string) $gg_settings['secret']);
    $gg_api_key = trim((string) $gg_settings['api_key']);
    if (strlen($gg_key) < 16 || strlen($gg_secret) < 16 || $gg_api_key === '') {
        $gg_status = 503;
        $gg_answer = array('error' => 'This receiver is not set up yet: fill in key and secret (at least 16 letters and digits each) and api_key at the top of the GrowGanic widget, in Toolbox, Widget Manager.');
        break;
    }
    if (!hash_equals($gg_key, isset($_GET['key']) ? (string) $_GET['key'] : '')) {
        $gg_status = 401;
        $gg_answer = array('error' => "The key in the address is not this site's key.");
        break;
    }
    $gg_raw = (string) file_get_contents('php://input', false, null, 0, 4194305);
    if (strlen($gg_raw) > 4194304) {
        $gg_status = 413;
        $gg_answer = array('error' => 'The request is larger than this site accepts.');
        break;
    }
    $gg_header = isset($_SERVER['HTTP_X_GROWGANIC_SIGNATURE']) ? trim((string) $_SERVER['HTTP_X_GROWGANIC_SIGNATURE']) : '';
    if (!preg_match('/^t=([0-9]{1,12}),v1=([0-9a-f]{64})$/', $gg_header, $gg_m)
        || abs(time() - (int) $gg_m[1]) > 300
        || !hash_equals(hash_hmac('sha256', $gg_m[1] . '.' . $gg_raw, $gg_secret), $gg_m[2])) {
        $gg_status = 401;
        $gg_answer = array('error' => "The signature does not match this site's signing secret, or the request is older than 5 minutes.");
        break;
    }

    // ---- What is asked -----------------------------------------------------------------------------
    $gg_payload = json_decode($gg_raw, true);
    if (!is_array($gg_payload)) {
        $gg_status = 400;
        $gg_answer = array('error' => 'The request body is not JSON.');
        break;
    }
    $gg_event = isset($gg_payload['event']) && is_string($gg_payload['event']) ? $gg_payload['event'] : '';
    if ($gg_event !== 'test' && $gg_event !== 'article.publish' && $gg_event !== 'article.update' && $gg_event !== 'article.delete') {
        $gg_status = 400;
        $gg_answer = array('error' => 'Unknown event.');
        break;
    }
    $gg_article = isset($gg_payload['article']) && is_array($gg_payload['article']) ? $gg_payload['article'] : array();
    $gg_article_id = isset($gg_payload['articleId']) && is_string($gg_payload['articleId']) && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $gg_payload['articleId']) ? $gg_payload['articleId'] : '';
    $gg_external_id = isset($gg_payload['externalId']) && is_scalar($gg_payload['externalId']) ? trim((string) $gg_payload['externalId']) : '';
    if (!preg_match('/^[0-9]{1,12}$/', $gg_external_id)) {
        $gg_external_id = '';
    }
    $gg_title = trim(isset($gg_article['title']) && is_string($gg_article['title']) ? $gg_article['title'] : '');
    $gg_html = trim(isset($gg_article['contentHtml']) && is_string($gg_article['contentHtml']) ? $gg_article['contentHtml'] : '');
    $gg_saving = $gg_event === 'article.publish' || $gg_event === 'article.update';
    if ($gg_saving && (($gg_article_id === '' && ($gg_event === 'article.publish' || $gg_external_id === '')) || $gg_title === '' || $gg_html === '')) {
        $gg_status = 400;
        $gg_answer = array('error' => 'The article has no id, no title or no content.');
        break;
    }

    // ---- This site ---------------------------------------------------------------------------------
    if (!extension_loaded('curl')) {
        $gg_status = 500;
        $gg_answer = array('error' => "This site's PHP has no curl, which the GrowGanic widget needs to reach the site's own API.");
        break;
    }
    $gg_site = rtrim(trim((string) $gg_settings['site']), '/');
    if ($gg_site === '') {
        $gg_site = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '');
    }
    if (!preg_match('~^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$~', $gg_site)) {
        $gg_status = 503;
        $gg_answer = array('error' => 'The site setting at the top of the GrowGanic widget is not an address like https://www.example.com.');
        break;
    }
    $gg_type_id = trim((string) $gg_settings['post_type']);
    $gg_author = trim((string) $gg_settings['author']);
    if (($gg_type_id !== '' && !preg_match('/^[0-9]{1,9}$/', $gg_type_id)) || ($gg_author !== '' && !preg_match('/^[0-9]{1,12}$/', $gg_author))) {
        $gg_status = 503;
        $gg_answer = array('error' => 'post_type and author at the top of the GrowGanic widget are numbers (a post type ID and a member ID), or empty.');
        break;
    }

    // ---- The post's fields, as BD's API takes them -------------------------------------------------------
    // Text that BD would read as its own codes (a widget shortcode, a template token between three
    // percent signs) stays text.
    $gg_body = str_ireplace(array('[' . 'widget=', str_repeat('%', 3)), array('&#91;widget=', '&#37;&#37;&#37;'), $gg_html);
    $gg_fields = array(
        'post_title' => $gg_title,
        'post_content' => $gg_body,
        'post_status' => isset($gg_article['status']) && $gg_article['status'] === 'draft' ? '0' : '1',
    );
    $gg_text = isset($gg_article['metaTitle']) && is_string($gg_article['metaTitle']) ? trim($gg_article['metaTitle']) : '';
    $gg_fields['post_meta_title'] = $gg_text !== '' ? $gg_text : $gg_title;
    $gg_text = isset($gg_article['metaDescription']) && is_string($gg_article['metaDescription']) ? trim($gg_article['metaDescription']) : '';
    if ($gg_text === '' && isset($gg_article['excerpt']) && is_string($gg_article['excerpt'])) {
        $gg_text = trim($gg_article['excerpt']);
    }
    if ($gg_text !== '') {
        $gg_fields['post_meta_description'] = $gg_text;
    }
    // Tags as BD keeps them: lower case, letters, digits and spaces, joined by commas, 100 characters at most.
    $gg_tags = array();
    $gg_tag_text = '';
    foreach (isset($gg_article['tags']) && is_array($gg_article['tags']) ? $gg_article['tags'] : array() as $gg_t) {
        if (!is_string($gg_t)) {
            continue;
        }
        $gg_t = extension_loaded('mbstring') ? mb_strtolower($gg_t, 'UTF-8') : strtolower($gg_t);
        $gg_t = trim((string) preg_replace('/ +/', ' ', (string) preg_replace('/(*UCP)[^[:alnum:] ]+/u', ' ', $gg_t)));
        if ($gg_t === '' || in_array($gg_t, $gg_tags, true)) {
            continue;
        }
        $gg_next = $gg_tag_text === '' ? $gg_t : $gg_tag_text . ',' . $gg_t;
        if (strlen($gg_next) > 100) {
            break;
        }
        $gg_tags[] = $gg_t;
        $gg_tag_text = $gg_next;
    }
    if ($gg_tag_text !== '') {
        $gg_fields['post_tags'] = $gg_tag_text;
        $gg_fields['post_meta_keywords'] = $gg_tag_text;
    }
    $gg_cover = isset($gg_article['featuredImageUrl']) && is_string($gg_article['featuredImageUrl']) ? trim($gg_article['featuredImageUrl']) : '';
    if (!preg_match('|^https://[A-Za-z0-9._~:/?#@!$&()*+,;=%-]+$|i', $gg_cover)) {
        $gg_cover = '';
    }

    // ---- The work: one call to this site's API per turn ---------------------------------------------------
    // Each step either asks for one call (gg_call) and reads its answer on the next turn (gg_got), or
    // moves on to the next step. A call that fails ends the work with an answer that says why, unless
    // the step asked to read an empty answer itself (gg_soft).
    $gg_deadline = microtime(true) + 25;
    $gg_step = $gg_event === 'article.delete' ? 'del-find' : 'type';
    $gg_then = '';
    $gg_type = null;
    $gg_type_try = 0;
    $gg_rows = array();
    $gg_row = null;
    $gg_drop = array();
    $gg_found = null;
    $gg_send = array();
    $gg_post = array();
    $gg_pid = '';
    $gg_made = '';
    $gg_removed = '';
    $gg_cover_done = false;
    $gg_failed = false;
    $gg_got = null;
    $gg_call = null;
    $gg_soft = false;
    $gg_turns = 0;

    while ($gg_step !== '' && $gg_turns < 80) {
        $gg_turns++;

        // A failed call: say why, and take back a post this request made but could not record.
        if ($gg_got !== null && !$gg_got['ok'] && !($gg_soft && $gg_got['none'])) {
            if ($gg_failed) {
                $gg_step = '';
                break;
            }
            $gg_failed = true;
            $gg_code = $gg_got['code'];
            $gg_said = $gg_got['said'] !== '' ? ': ' . $gg_got['said'] : '';
            $gg_label = strpos($gg_got['path'], 'users_meta') === 0 ? 'User Metadata (under Advanced Endpoints)'
                : (strpos($gg_got['path'], 'data_categories') === 0 ? 'Post Types (under Standard Endpoints)' : 'Single Image Posts (under Standard Endpoints)');
            if ($gg_code === -1) {
                $gg_status = 503;
                $gg_answer = array('error' => "This site's API is slow: the article could not be saved within 25 seconds. GrowGanic tries again.");
            } elseif ($gg_code === 0) {
                $gg_status = 502;
                $gg_answer = array('error' => "This site's API could not be reached at " . $gg_site . ' (' . $gg_got['net'] . '). Check site at the top of the GrowGanic widget.');
            } elseif ($gg_code >= 300 && $gg_code < 400) {
                $gg_status = 409;
                $gg_answer = array('error' => "This site's API at " . $gg_site . ' moves to ' . ($gg_got['moved'] !== '' ? $gg_got['moved'] : 'another address') . ': write that address in site at the top of the GrowGanic widget.');
            } elseif ($gg_code === 401) {
                $gg_status = 409;
                $gg_answer = array('error' => 'This site does not accept the API key in the GrowGanic widget. Make a new one in Developer Hub, Manage API Keys, Generate API Key, and paste it into api_key.');
            } elseif ($gg_code === 403) {
                $gg_status = 409;
                $gg_answer = array('error' => 'The API key in the GrowGanic widget may not use ' . $gg_got['what'] . '. In Developer Hub, Manage API Keys, open Permissions for the key, turn on ' . $gg_label . ' with ' . $gg_got['verb'] . ', and click Save.');
            } elseif ($gg_code === 429) {
                $gg_status = 429;
                $gg_retry_after = 60;
                $gg_answer = array('error' => "This site's API answers 100 requests a minute and is busy now. GrowGanic tries again.");
            } elseif ($gg_code >= 500) {
                $gg_status = 502;
                $gg_answer = array('error' => "This site's API answered " . $gg_code . ' to ' . $gg_got['what'] . $gg_said . '.');
            } else {
                $gg_status = 422;
                $gg_answer = array('error' => 'This site refused ' . $gg_got['what'] . ' (' . $gg_code . ')' . $gg_said . '.');
            }
            $gg_got = null;
            $gg_step = $gg_made !== '' ? 'undo' : '';
            if ($gg_step === '') {
                break;
            }
        }

        $gg_soft = false;
        $gg_call = null;
        switch ($gg_step) {

            // The post type: the one named in the settings, else Website Blog Article.
            case 'type':
                if ($gg_got === null) {
                    $gg_soft = true;
                    if ($gg_type_id !== '') {
                        $gg_call = array('GET', 'data_categories/get/' . $gg_type_id, array());
                    } elseif ($gg_type_try === 0) {
                        $gg_call = array('GET', 'data_categories/get', array('property' => 'system_name', 'property_value' => 'website_blog_article', 'limit' => '5'));
                    } else {
                        $gg_call = array('GET', 'data_categories/get', array('property' => 'form_name', 'property_value' => 'blog_article_fields', 'limit' => '5'));
                    }
                    break;
                }
                foreach ($gg_got['rows'] as $gg_r) {
                    $gg_match = $gg_type_id !== '' ? (isset($gg_r['data_id']) && (string) $gg_r['data_id'] === $gg_type_id)
                        : ($gg_type_try === 0 ? (isset($gg_r['system_name']) && (string) $gg_r['system_name'] === 'website_blog_article')
                        : (isset($gg_r['form_name']) && (string) $gg_r['form_name'] === 'blog_article_fields'));
                    if ($gg_match && isset($gg_r['data_id'], $gg_r['data_type'])
                        && preg_match('/^[0-9]{1,9}$/', (string) $gg_r['data_id']) && preg_match('/^[0-9]{1,3}$/', (string) $gg_r['data_type'])) {
                        $gg_type = $gg_r;
                        break;
                    }
                }
                if ($gg_type === null && $gg_type_id === '' && $gg_type_try === 0) {
                    $gg_type_try = 1;
                    break;
                }
                if ($gg_type === null) {
                    $gg_status = 409;
                    $gg_answer = array('error' => $gg_type_id !== ''
                        ? 'This site has no post type ' . $gg_type_id . ': check post_type at the top of the GrowGanic widget.'
                        : 'This site has no Website Blog Article post type: write the ID of the post type the articles should become in post_type at the top of the GrowGanic widget.');
                    $gg_step = '';
                    break;
                }
                $gg_type_name = isset($gg_type['data_name']) ? trim(preg_replace('/[[:cntrl:]]+/', ' ', str_replace(array('"', chr(92)), "'", (string) $gg_type['data_name']))) : '';
                if ((string) $gg_type['data_type'] !== '20' && (string) $gg_type['data_type'] !== '9') {
                    $gg_status = 409;
                    $gg_answer = array('error' => 'The post type ' . $gg_type_name . ' (' . $gg_type['data_id'] . ') keeps several pictures per post; choose a post type with one picture per post, like Website Blog Article, in post_type at the top of the GrowGanic widget.');
                    $gg_step = '';
                    break;
                }
                $gg_step = $gg_event === 'test' ? 'author' : 'find';
                break;

            // The author: the member in the settings, else the author of the newest post of the type.
            case 'author':
                if ($gg_author !== '') {
                    $gg_step = $gg_event === 'test' ? 'check' : 'write';
                    break;
                }
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = array('GET', 'data_posts/get', array('property' => 'data_id', 'property_value' => (string) $gg_type['data_id'], 'order_column' => 'post_id', 'order_type' => 'desc', 'limit' => '1'));
                    break;
                }
                foreach ($gg_got['rows'] as $gg_r) {
                    if (isset($gg_r['user_id']) && preg_match('/^[1-9][0-9]{0,11}$/', (string) $gg_r['user_id'])) {
                        $gg_author = (string) $gg_r['user_id'];
                        break;
                    }
                }
                if ($gg_author === '') {
                    $gg_status = 409;
                    $gg_answer = array('error' => 'This site has no ' . $gg_type_name . ' yet to take its author from: write the member ID of the author (on most sites, the Admin - Blog Author member) in author at the top of the GrowGanic widget.');
                    $gg_step = '';
                    break;
                }
                $gg_step = $gg_event === 'test' ? 'check' : 'write';
                break;

            // The connection test: can the key read what the widget records? It saves nothing.
            case 'check':
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = array('GET', 'users_meta/get', array('property' => array('database', 'key'), 'property_value' => array('data_posts', $gg_meta_key), 'limit' => '1'));
                    break;
                }
                $gg_status = 200;
                $gg_answer = array(
                    'ok' => true,
                    'site' => $gg_site,
                    'postType' => array('id' => (string) $gg_type['data_id'], 'name' => $gg_type_name),
                    'author' => $gg_author,
                    'apiKey' => 'accepted',
                    'version' => $gg_version,
                );
                $gg_step = '';
                break;

            // The post this widget made before for this article, if any.
            case 'find':
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = $gg_article_id !== ''
                        ? array('GET', 'users_meta/get', array('property' => array('database', 'key', 'value'), 'property_value' => array('data_posts', $gg_meta_key, $gg_article_id), 'limit' => '25'))
                        : array('GET', 'users_meta/get', array('property' => array('database', 'database_id', 'key'), 'property_value' => array('data_posts', $gg_external_id, $gg_meta_key), 'limit' => '25'));
                    break;
                }
                $gg_rows = array();
                foreach ($gg_got['rows'] as $gg_r) {
                    if (isset($gg_r['meta_id'], $gg_r['database'], $gg_r['database_id'], $gg_r['key'], $gg_r['value'])
                        && (string) $gg_r['database'] === 'data_posts' && (string) $gg_r['key'] === $gg_meta_key
                        && preg_match('/^[0-9]{1,12}$/', (string) $gg_r['database_id'])
                        && ($gg_article_id !== '' ? (string) $gg_r['value'] === $gg_article_id : (string) $gg_r['database_id'] === $gg_external_id)) {
                        $gg_rows[] = $gg_r;
                    }
                }
                if ($gg_article_id === '') {
                    if (!$gg_rows) {
                        $gg_status = 400;
                        $gg_answer = array('error' => 'The update names a post this widget did not make, and no article id.');
                        $gg_step = '';
                        break;
                    }
                    $gg_article_id = (string) $gg_rows[0]['value'];
                }
                $gg_step = 'find-post';
                break;

            case 'find-post':
                if ($gg_got === null) {
                    if (!$gg_rows) {
                        $gg_then = $gg_found !== null || $gg_author !== '' ? 'write' : 'author';
                        $gg_step = $gg_drop ? 'drop' : $gg_then;
                        break;
                    }
                    $gg_row = array_shift($gg_rows);
                    $gg_soft = true;
                    $gg_call = array('GET', 'data_posts/get/' . $gg_row['database_id'], array());
                    break;
                }
                $gg_r = null;
                foreach ($gg_got['rows'] as $gg_x) {
                    if (isset($gg_x['post_id']) && (string) $gg_x['post_id'] === (string) $gg_row['database_id']) {
                        $gg_r = $gg_x;
                    }
                }
                if ($gg_r === null) {
                    // The post is gone (removed in the admin): its record goes too, and the article is saved anew.
                    $gg_drop[] = $gg_row;
                } elseif ($gg_found === null) {
                    $gg_found = $gg_r;
                }
                break;

            // Records of posts that are gone.
            case 'drop':
                if ($gg_got === null) {
                    if (!$gg_drop) {
                        $gg_step = $gg_then;
                        break;
                    }
                    $gg_row = array_shift($gg_drop);
                    $gg_soft = true;
                    $gg_call = array('DELETE', 'users_meta/delete', array('meta_id' => (string) $gg_row['meta_id'], 'database' => 'data_posts', 'database_id' => (string) $gg_row['database_id']));
                    break;
                }
                break;

            // Save the article: the post made before is changed, else a new post is made.
            case 'write':
                if ($gg_got === null) {
                    $gg_send = $gg_fields;
                    $gg_had = $gg_found !== null && isset($gg_found['original_image_url']) ? trim((string) $gg_found['original_image_url']) : '';
                    $gg_pic = $gg_found !== null && isset($gg_found['post_image']) ? trim((string) $gg_found['post_image']) : '';
                    if ($gg_cover !== '' && $gg_had === $gg_cover && $gg_pic !== '' && $gg_pic !== $gg_cover) {
                        // BD copied this cover into the site's own storage on an earlier request.
                        $gg_cover_done = true;
                    } elseif ($gg_cover !== '' && ($gg_had !== $gg_cover || $gg_pic === '')) {
                        // BD copies the cover into the site's own storage itself, a few minutes later.
                        $gg_send['post_image'] = $gg_cover;
                        $gg_send['auto_image_import'] = '1';
                    }
                    if ($gg_found !== null) {
                        $gg_send['post_id'] = (string) $gg_found['post_id'];
                        $gg_send['data_id'] = isset($gg_found['data_id']) && (string) $gg_found['data_id'] !== '' ? (string) $gg_found['data_id'] : (string) $gg_type['data_id'];
                        $gg_send['data_type'] = isset($gg_found['data_type']) && (string) $gg_found['data_type'] !== '' ? (string) $gg_found['data_type'] : (string) $gg_type['data_type'];
                        $gg_call = array('PUT', 'data_posts/update', $gg_send);
                    } else {
                        $gg_send['user_id'] = $gg_author;
                        $gg_send['data_id'] = (string) $gg_type['data_id'];
                        $gg_send['data_type'] = (string) $gg_type['data_type'];
                        $gg_call = array('POST', 'data_posts/create', $gg_send);
                    }
                    break;
                }
                $gg_post = array_merge($gg_found !== null ? $gg_found : array(), $gg_send, $gg_got['rows'] ? $gg_got['rows'][0] : array());
                $gg_pid = isset($gg_post['post_id']) ? (string) $gg_post['post_id'] : '';
                if (!preg_match('/^[1-9][0-9]{0,11}$/', $gg_pid)) {
                    $gg_status = 502;
                    $gg_answer = array('error' => 'This site saved the article but did not say which post it is. Look for it among your posts before GrowGanic sends it again.');
                    $gg_step = '';
                    break;
                }
                if ($gg_found === null) {
                    $gg_made = $gg_pid;
                    $gg_step = 'link';
                } else {
                    $gg_step = 'read';
                }
                break;

            // Record which article the new post is, on the post itself, so it is found again.
            case 'link':
                if ($gg_got === null) {
                    $gg_call = array('POST', 'users_meta/create', array('database' => 'data_posts', 'database_id' => $gg_made, 'key' => $gg_meta_key, 'value' => $gg_article_id));
                    break;
                }
                $gg_made = '';
                $gg_step = 'read';
                break;

            // The post's address and state, read back when the write did not say them.
            case 'read':
                if ($gg_got === null) {
                    if (isset($gg_post['post_filename'], $gg_post['post_status']) && trim((string) $gg_post['post_filename']) !== '') {
                        $gg_step = 'done';
                        break;
                    }
                    $gg_soft = true;
                    $gg_call = array('GET', 'data_posts/get/' . $gg_pid, array());
                    break;
                }
                foreach ($gg_got['rows'] as $gg_x) {
                    if (isset($gg_x['post_id']) && (string) $gg_x['post_id'] === $gg_pid) {
                        $gg_post = array_merge($gg_post, $gg_x);
                    }
                }
                $gg_step = 'done';
                break;

            case 'done':
                $gg_live = isset($gg_post['post_status']) && (string) $gg_post['post_status'] === '1';
                $gg_path = isset($gg_post['post_filename']) ? trim((string) $gg_post['post_filename'], '/ ') : '';
                // Each part of the address as a browser sends it, whatever characters the site put in it.
                $gg_url = $gg_live && $gg_path !== '' ? $gg_site . '/' . implode('/', array_map('rawurlencode', array_map('rawurldecode', explode('/', $gg_path)))) : '';
                $gg_status = 200;
                $gg_answer = array('ok' => true, 'externalId' => $gg_pid, 'url' => $gg_url, 'status' => $gg_live ? 'published' : 'draft');
                if ($gg_cover_done) {
                    $gg_answer['featuredImageUpdated'] = true;
                    $gg_answer['featuredImageUrl'] = $gg_cover;
                }
                $gg_step = '';
                break;

            // A post this request made but could not record goes again, so a new try makes no second one.
            case 'undo':
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = array('DELETE', 'data_posts/delete', array('post_id' => $gg_made, 'data_id' => (string) $gg_type['data_id'], 'data_type' => (string) $gg_type['data_type']));
                    $gg_made = '';
                    break;
                }
                $gg_step = '';
                break;

            // A removal: only a post this widget made, found by its record.
            case 'del-find':
                if ($gg_external_id === '') {
                    $gg_status = 200;
                    $gg_answer = array('ok' => true, 'externalId' => '');
                    $gg_step = '';
                    break;
                }
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = array('GET', 'users_meta/get', array('property' => array('database', 'database_id', 'key'), 'property_value' => array('data_posts', $gg_external_id, $gg_meta_key), 'limit' => '25'));
                    break;
                }
                foreach ($gg_got['rows'] as $gg_r) {
                    if (isset($gg_r['meta_id'], $gg_r['database'], $gg_r['database_id'], $gg_r['key'])
                        && (string) $gg_r['database'] === 'data_posts' && (string) $gg_r['database_id'] === $gg_external_id && (string) $gg_r['key'] === $gg_meta_key) {
                        $gg_drop[] = $gg_r;
                    }
                }
                if (!$gg_drop) {
                    $gg_status = 200;
                    $gg_answer = array('ok' => true, 'externalId' => '');
                    $gg_step = '';
                    break;
                }
                $gg_step = 'del-get';
                break;

            case 'del-get':
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_call = array('GET', 'data_posts/get/' . $gg_external_id, array());
                    break;
                }
                foreach ($gg_got['rows'] as $gg_x) {
                    if (isset($gg_x['post_id']) && (string) $gg_x['post_id'] === $gg_external_id) {
                        $gg_found = $gg_x;
                    }
                }
                $gg_then = 'del-done';
                $gg_step = $gg_found !== null ? 'del-post' : 'drop';
                break;

            case 'del-post':
                if ($gg_got === null) {
                    $gg_soft = true;
                    $gg_send = array('post_id' => $gg_external_id);
                    if (isset($gg_found['data_id'], $gg_found['data_type'])) {
                        $gg_send['data_id'] = (string) $gg_found['data_id'];
                        $gg_send['data_type'] = (string) $gg_found['data_type'];
                    }
                    $gg_call = array('DELETE', 'data_posts/delete', $gg_send);
                    break;
                }
                $gg_removed = $gg_external_id;
                $gg_step = 'drop';
                break;

            case 'del-done':
                $gg_status = 200;
                $gg_answer = array('ok' => true, 'externalId' => $gg_removed);
                $gg_step = '';
                break;

            default:
                $gg_status = 500;
                $gg_answer = array('error' => 'The GrowGanic widget lost its place.');
                $gg_step = '';
        }

        if ($gg_call === null) {
            $gg_got = null;
            continue;
        }

        // One call to this site's own API (v2): form fields in, JSON out, the API key in X-Api-Key.
        $gg_left = $gg_deadline - microtime(true);
        $gg_query = http_build_query($gg_call[2], '', '&');
        $gg_got = array('ok' => false, 'none' => false, 'rows' => array(), 'code' => -1, 'said' => '', 'net' => '', 'moved' => '',
            'path' => $gg_call[1], 'what' => $gg_call[0] . ' /api/v2/' . preg_replace('~/[0-9]+$~', '', $gg_call[1]), 'verb' => $gg_call[0] === 'DELETE' ? 'DEL' : $gg_call[0]);
        if ($gg_left < 1.5) {
            continue;
        }
        $gg_ch = curl_init($gg_site . '/api/v2/' . $gg_call[1] . ($gg_call[0] === 'GET' && $gg_query !== '' ? '?' . $gg_query : ''));
        curl_setopt($gg_ch, CURLOPT_CUSTOMREQUEST, $gg_call[0]);
        curl_setopt($gg_ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($gg_ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($gg_ch, CURLOPT_CONNECTTIMEOUT, (int) max(1, min(8, floor($gg_left))));
        curl_setopt($gg_ch, CURLOPT_TIMEOUT, (int) max(1, min(20, floor($gg_left))));
        curl_setopt($gg_ch, CURLOPT_HTTPHEADER, array('X-Api-Key: ' . $gg_api_key, 'Accept: application/json', 'User-Agent: GrowGanic-BD-Widget/' . $gg_version));
        if ($gg_call[0] !== 'GET') {
            curl_setopt($gg_ch, CURLOPT_POSTFIELDS, $gg_query);
        }
        $gg_res = curl_exec($gg_ch);
        $gg_got['code'] = $gg_res === false ? 0 : (int) curl_getinfo($gg_ch, CURLINFO_HTTP_CODE);
        $gg_got['net'] = $gg_res === false ? trim(preg_replace('/[[:cntrl:]]+/', ' ', str_replace(array('"', chr(92)), "'", (string) curl_error($gg_ch)))) : '';
        if ($gg_got['code'] >= 300 && $gg_got['code'] < 400 && preg_match('~^(https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?)~', (string) curl_getinfo($gg_ch, CURLINFO_REDIRECT_URL), $gg_m)) {
            $gg_got['moved'] = $gg_m[1];
        }
        unset($gg_ch);
        $gg_json = is_string($gg_res) ? json_decode($gg_res, true) : null;
        if (is_array($gg_json)) {
            $gg_msg = isset($gg_json['message']) ? $gg_json['message'] : null;
            if (is_string($gg_msg)) {
                $gg_got['said'] = substr(trim(preg_replace('/[[:cntrl:]]+/', ' ', str_replace(array('"', chr(92)), "'", $gg_msg))), 0, 300);
            } elseif (is_array($gg_msg) && $gg_msg) {
                $gg_got['rows'] = isset($gg_msg[0]) ? array_values(array_filter($gg_msg, 'is_array')) : array($gg_msg);
            }
            $gg_got['ok'] = $gg_got['code'] >= 200 && $gg_got['code'] < 300 && isset($gg_json['status']) && $gg_json['status'] === 'success';
            // Nothing found comes back either as an empty success or as an error with total 0.
            $gg_got['none'] = (!$gg_got['ok'] && ($gg_got['code'] === 200 || $gg_got['code'] === 400 || $gg_got['code'] === 404)
                && ((isset($gg_json['total']) && (string) $gg_json['total'] === '0') || preg_match('/not found|no record|no result|does not exist/i', $gg_got['said'])));
            if ($gg_got['none']) {
                $gg_got['rows'] = array();
            }
        } elseif ($gg_got['code'] > 0) {
            $gg_got['said'] = 'the answer was not the JSON of the API, so the address may not be this site';
        }
    }
    if ($gg_step !== '' && !$gg_failed) {
        $gg_status = 500;
        $gg_answer = array('error' => 'The GrowGanic widget took more steps than an article needs.');
    }
} while (false);

if (!headers_sent()) {
    http_response_code($gg_status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if ($gg_retry_after > 0) {
        header('Retry-After: ' . $gg_retry_after);
    }
}
echo json_encode($gg_answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
unset($gg_settings, $gg_key, $gg_secret, $gg_api_key, $gg_raw, $gg_payload, $gg_article, $gg_fields, $gg_send, $gg_body, $gg_html);
