<?php
/**
 * GrowGanic for XenForo
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 * https://github.com/growganicio/webhook-receivers
 */

namespace GrowGanic\Publisher;

/**
 * Receives the articles GrowGanic writes for this forum and saves each one as a new discussion in
 * the forum chosen in the options, written by the member chosen there, the way XenForo's own RSS
 * importer saves a feed entry (XF:Thread\Creator, automated). GrowGanic sends a signed JSON request
 * to this forum's address with its key; nothing else on the forum is changed, and GrowGanic
 * holds no password or account of this forum.
 *
 *   test             answers what an article would become here, and saves nothing
 *   article.publish  a new discussion (or the one this add-on made before for the same article)
 *   article.update   the discussion's title and first post
 *   article.delete   moves a discussion this add-on made to the deleted items (never for good)
 *
 * The key and the signing secret are the options growganicKey and growganicSecret (Setup, Options,
 * GrowGanic). Until both are filled in, every request is refused.
 */
class Receiver
{
    const VERSION = '1.1.0';

    /** The shortest key or signing secret accepted. */
    const MIN_TOKEN = 16;

    /** The largest request accepted: an article with its HTML is far below this. */
    const MAX_BODY_BYTES = 4194304;

    /** The largest cover copied into the forum's data folder. */
    const MAX_IMAGE_BYTES = 8388608;

    /** How old a signed request may be, in seconds. */
    const MAX_AGE_SECONDS = 300;

    /** XenForo's longest thread title. */
    const TITLE_MAX = 150;

    /** @var \XF\App */
    protected $app;

    public function __construct($app)
    {
        $this->app = $app;
    }

    /** Answers GrowGanic's request and ends it; no other request ever reaches this class. */
    public static function handle($app)
    {
        try {
            $receiver = new self($app);
            $receiver->run();
        } catch (\Throwable $e) {
            self::respond(500, ['error' => 'GrowGanic add-on: ' . $e->getMessage()]);
        }
    }

    protected function run()
    {
        $method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : '');
        if ($method !== 'POST') {
            self::respond(405, ['error' => 'This address accepts POST requests from GrowGanic only.']);
        }

        $ownKey = trim((string) $this->option('growganicKey', ''));
        $ownSecret = trim((string) $this->option('growganicSecret', ''));
        if (strlen($ownKey) < self::MIN_TOKEN || strlen($ownSecret) < self::MIN_TOKEN) {
            self::respond(503, ['error' => 'GrowGanic is not set up on this forum yet: fill in the key and the signing secret under Setup, Options, GrowGanic.']);
        }

        $key = isset($_GET['key']) ? (string) $_GET['key'] : '';
        if (!hash_equals($ownKey, $key)) {
            self::respond(401, ['error' => 'The key in the address is not this forum\'s key.']);
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            self::respond(413, ['error' => 'The request is larger than this forum accepts.']);
        }

        if (!self::signed($raw, $ownSecret)) {
            self::respond(401, ['error' => 'The signature does not match this forum\'s signing secret, or the request is older than 5 minutes.']);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            self::respond(400, ['error' => 'The request body is not JSON.']);
        }

        $event = isset($payload['event']) ? (string) $payload['event'] : '';
        switch ($event) {
            case 'test':
                $result = $this->diagnose($payload);
                self::respond($result[0], $result[1]);
                break;

            case 'article.publish':
            case 'article.update':
                self::respond(200, $this->save($payload));
                break;

            case 'article.delete':
                self::respond(200, $this->remove($payload));
                break;

            default:
                self::respond(400, ['error' => 'Unknown event.']);
        }
    }

    /**
     * Saves the article GrowGanic sent: a new discussion, or the one this add-on made before.
     *
     * @return array what GrowGanic records: this forum's id for the discussion and its address
     */
    protected function save(array $payload)
    {
        $article = (isset($payload['article']) && is_array($payload['article'])) ? $payload['article'] : [];
        $articleId = self::articleId($payload);
        $title = self::title(isset($article['title']) ? $article['title'] : '');
        $html = trim(isset($article['contentHtml']) ? (string) $article['contentHtml'] : '');

        if ($articleId === '' || $title === '' || $html === '') {
            self::respond(400, ['error' => 'The article has no id, no title or no content.']);
        }

        $forum = $this->forum();
        if (!$forum) {
            self::respond(409, ['error' => 'The forum chosen in the GrowGanic options does not exist on this site.']);
        }
        $author = $this->author();
        if (!$author) {
            self::respond(409, ['error' => 'The GrowGanic options name no member who can write the articles.']);
        }

        $coverSource = isset($article['featuredImageUrl']) ? trim((string) $article['featuredImageUrl']) : '';
        $slug = isset($article['slug']) ? (string) $article['slug'] : '';
        $cover = $this->cover($coverSource, $slug !== '' ? $slug : $title);
        $message = $this->message($html, $cover['url']);
        if ($message === '') {
            throw new \RuntimeException('The article\'s text could not be read.');
        }

        $existing = $this->findThread($articleId, isset($payload['externalId']) ? $payload['externalId'] : '');
        if ($existing) {
            // A discussion already on the forum keeps the place and the state its owner gave it.
            $thread = $this->update($existing, $author, $title, $message);
        } else {
            $draft = isset($article['status']) && (string) $article['status'] === 'draft';
            $state = (!$draft && $this->option('growganicPublishNow', 1)) ? 'visible' : 'moderated';
            $thread = $this->create($forum, $author, $title, $message, $state);
            $this->remember($articleId, (int) $thread->thread_id);
        }

        // A discussion waiting in the approval queue is answered as a draft with no address, so
        // GrowGanic never links to a page members cannot open yet.
        $live = (string) $thread->discussion_state === 'visible';
        $answer = [
            'externalId' => (string) $thread->thread_id,
            'id' => (string) $thread->thread_id,
            'url' => $live ? $this->threadUrl($thread) : '',
            'status' => $live ? 'published' : 'draft',
        ];
        if ($cover['copied']) {
            $answer['featuredImageUpdated'] = true;
            $answer['featuredImageUrl'] = $coverSource;
        }

        return $answer;
    }

    /** A new discussion, as XenForo's RSS importer makes one. */
    protected function create($forum, $author, $title, $message, $state)
    {
        $app = $this->app;

        return \XF::asVisitor($author, function () use ($app, $forum, $title, $message, $state) {
            $creator = $app->service(Receiver::serviceName('Thread\Creator'), $forum);
            // Automated first: the message is then saved whole, whatever the forum's length limit.
            $creator->setIsAutomated();
            $creator->setContent($title, $message, false);
            $creator->setDiscussionState($state);

            $errors = [];
            if (!$creator->validate($errors)) {
                throw new \RuntimeException('XenForo did not accept the discussion: ' . self::errorText($errors));
            }
            $thread = $creator->save();

            try {
                // Members who watch the forum hear about it, as for any new discussion.
                $creator->sendNotifications();
            } catch (\Throwable $e) {
                // the discussion is saved either way
            }

            return $thread;
        });
    }

    /** The discussion's title and first post, as the article now reads. */
    protected function update($thread, $author, $title, $message)
    {
        $app = $this->app;
        $post = $thread->FirstPost;
        $user = ($post && $post->User) ? $post->User : $author;

        return \XF::asVisitor($user, function () use ($app, $thread, $post, $title, $message) {
            if ($post && (string) $post->message !== $message) {
                $editor = $app->service(Receiver::serviceName('Post\Editor'), $post);
                $editor->setIsAutomated();
                $editor->setMessage($message, false);

                $errors = [];
                if (!$editor->validate($errors)) {
                    throw new \RuntimeException('XenForo did not accept the new text: ' . self::errorText($errors));
                }
                $editor->save();
            }

            if ((string) $thread->title !== $title) {
                $thread->set('title', $title, ['forceConstraint' => true]);
                $thread->save();
            }

            return $thread;
        });
    }

    /** Moves a discussion this add-on made to the deleted items; it can be restored from there. */
    protected function remove(array $payload)
    {
        $thread = $this->findThread(self::articleId($payload), isset($payload['externalId']) ? $payload['externalId'] : '');
        if (!$thread) {
            return ['ok' => true, 'externalId' => ''];
        }
        if ((string) $thread->discussion_state !== 'deleted') {
            $app = $this->app;
            $user = $this->author();
            if (!$user) {
                $user = $thread->User;
            }
            if (!$user) {
                throw new \RuntimeException('No member can move the discussion to the deleted items.');
            }
            \XF::asVisitor($user, function () use ($app, $thread) {
                $deleter = $app->service(Receiver::serviceName('Thread\Deleter'), $thread);
                $deleter->delete('soft', 'GrowGanic');
            });
        }

        return ['ok' => true, 'externalId' => (string) $thread->thread_id];
    }

    /**
     * What an article would become here, saved nowhere: the forum, the author, the BB code, and
     * XenForo's own check of the discussion. 200 when an article can be saved, 409 with the reason
     * when it cannot.
     */
    protected function diagnose(array $payload)
    {
        $report = [
            'ok' => true,
            'addon' => self::VERSION,
            'xenforo' => class_exists('XF') ? (string) \XF::$version : '',
            'php' => PHP_VERSION,
        ];
        $problems = [];

        $forum = $this->forum();
        $report['forum'] = $forum ? ['id' => (int) $forum->node_id, 'title' => self::nodeTitle($forum)] : null;
        if (!$forum) {
            $problems[] = 'The forum chosen in the GrowGanic options does not exist on this site.';
        }

        $author = $this->author();
        $report['author'] = $author ? ['id' => (int) $author->user_id, 'username' => (string) $author->username] : null;
        if (!$author) {
            $problems[] = 'The GrowGanic options name no member who can write the articles.';
        }

        $report['publishNow'] = (bool) $this->option('growganicPublishNow', 1);
        $report['coverCopy'] = function_exists('curl_init') || (bool) ini_get('allow_url_fopen');

        $article = (isset($payload['article']) && is_array($payload['article'])) ? $payload['article'] : [];
        if (!empty($article['featuredImageUrl']) && preg_match('#^https://#i', (string) $article['featuredImageUrl'])) {
            // Read only: how many bytes of the cover this server can fetch (0 when it cannot).
            $report['coverBytes'] = strlen(self::download((string) $article['featuredImageUrl']));
        }
        $title = self::title(isset($article['title']) ? $article['title'] : 'GrowGanic');
        $html = trim(isset($article['contentHtml']) ? (string) $article['contentHtml'] : '');
        if ($html === '') {
            $html = '<p><strong>GrowGanic</strong> check.</p><h2>One</h2><p>Text with <a href="https://growganic.io">a link</a>.</p>'
                . '<h2>Two</h2><ul><li><p>A point</p></li></ul><h2>Three</h2>'
                . '<table><tbody><tr><th><p>A</p></th><th><p>B</p></th></tr><tr><td><p>1</p></td><td><p>2</p></td></tr></tbody></table>';
        }
        $message = $this->message($html, isset($article['featuredImageUrl']) ? (string) $article['featuredImageUrl'] : '');
        $report['messageChars'] = strlen($message);
        if (!empty($payload['showMessage'])) {
            $report['message'] = $message;
        }
        if ($message === '') {
            $problems[] = 'The article\'s text could not be read on this server.';
        }

        if ($forum && $author && $message !== '') {
            $app = $this->app;
            $errors = \XF::asVisitor($author, function () use ($app, $forum, $title, $message) {
                $creator = $app->service(Receiver::serviceName('Thread\Creator'), $forum);
                $creator->setIsAutomated();
                $creator->setContent($title, $message, false);
                $creator->setDiscussionState('moderated');
                $errors = [];
                $creator->validate($errors);

                return $errors;
            });
            $report['xenforoCheck'] = $errors ? self::errorText($errors) : 'accepted';
            if ($errors) {
                $problems[] = 'XenForo would not accept the discussion: ' . self::errorText($errors);
            }
        }

        if ($problems) {
            $report['ok'] = false;
            $report['error'] = implode(' ', $problems);

            return [409, $report];
        }

        return [200, $report];
    }

    /** The first post: the article in BB code, with the cover and the list of sections. */
    protected function message($html, $coverUrl)
    {
        $bb = HtmlToBbCode::article($html, $coverUrl, trim((string) $this->option('growganicTocLabel', '')));
        if ($bb === '' && class_exists('XF\Html\Renderer\BbCode')) {
            // No DOM on this server: XenForo's own converter.
            $bb = trim((string) \XF\Html\Renderer\BbCode::renderFromHtml($html));
            if ($bb !== '' && $coverUrl !== '') {
                $bb = '[IMG]' . $coverUrl . "[/IMG]\n\n" . $bb;
            }
        }

        return $bb;
    }

    /** The forum chosen in the options. */
    protected function forum()
    {
        $id = (int) $this->option('growganicForumId', 0);

        return $id > 0 ? $this->app->em()->find('XF:Forum', $id) : null;
    }

    /** The member chosen in the options, else the forum's first administrator with full rights. */
    protected function author()
    {
        $em = $this->app->em();
        $name = trim((string) $this->option('growganicAuthor', ''));
        if ($name !== '') {
            $user = $em->findOne('XF:User', ['username' => $name]);
            if ($user) {
                return $user;
            }
        }
        $admin = $em->findOne('XF:Admin', ['is_super_admin' => 1]);

        return ($admin && $admin->User) ? $admin->User : null;
    }

    /**
     * The discussion this add-on made for the article, or null. Only a discussion this add-on made
     * is ever found: it records each one by GrowGanic's own id for the article.
     */
    protected function findThread($articleId, $externalId)
    {
        $em = $this->app->em();
        if ($articleId !== '') {
            $threadId = (int) $this->registryGet(self::articleKey($articleId));
            if ($threadId > 0) {
                $thread = $em->find('XF:Thread', $threadId);
                if ($thread) {
                    return $thread;
                }
            }
        }
        $externalId = (int) $externalId;
        if ($externalId > 0) {
            $owner = (string) $this->registryGet(self::threadKey($externalId));
            if ($owner !== '' && ($articleId === '' || $owner === $articleId)) {
                return $em->find('XF:Thread', $externalId);
            }
        }

        return null;
    }

    protected function remember($articleId, $threadId)
    {
        try {
            $this->app->registry()->set(self::articleKey($articleId), $threadId);
            $this->app->registry()->set(self::threadKey($threadId), $articleId);
        } catch (\Throwable $e) {
            // the discussion is saved; only a later update would make a second one
        }
    }

    protected function registryGet($key)
    {
        try {
            return $this->app->registry()->get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * A XenForo service by the name the installed version gives it: XenForo 2.3 names its classes
     * with a Service suffix (XF\Service\Thread\CreatorService), 2.2 and earlier by the short name.
     */
    public static function serviceName($name)
    {
        $modern = 'XF\\Service\\' . $name . 'Service';

        return class_exists($modern) ? $modern : 'XF:' . $name;
    }

    protected static function articleKey($articleId)
    {
        return 'ggA' . substr(sha1($articleId), 0, 20);
    }

    protected static function threadKey($threadId)
    {
        return 'ggT' . (int) $threadId;
    }

    /**
     * Copies the cover into the forum's own data folder (data/growganic/) and answers its address
     * there. When it cannot be copied the article shows the cover from GrowGanic's address instead.
     *
     * @return array{url: string, copied: bool}
     */
    protected function cover($url, $name)
    {
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            return ['url' => '', 'copied' => false];
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['webp', 'jpg', 'jpeg', 'png', 'gif', 'avif'], true)) {
            return ['url' => $url, 'copied' => false];
        }

        try {
            $bytes = self::download($url);
            if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                return ['url' => $url, 'copied' => false];
            }
            // Only a real picture is ever written into the data folder.
            if ($ext !== 'avif' && @getimagesizefromstring($bytes) === false) {
                return ['url' => $url, 'copied' => false];
            }
            $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $name)), '-');
            $file = substr($base !== '' ? $base : 'article', 0, 60) . '-' . substr(sha1($url), 0, 8) . '.' . $ext;

            $temp = \XF\Util\File::getTempFile();
            if (@file_put_contents($temp, $bytes) === false) {
                return ['url' => $url, 'copied' => false];
            }
            \XF\Util\File::copyFileToAbstractedPath($temp, 'data://growganic/' . $file);

            return ['url' => (string) $this->app->applyExternalDataUrl('growganic/' . $file, true), 'copied' => true];
        } catch (\Throwable $e) {
            return ['url' => $url, 'copied' => false];
        }
    }

    protected static function download($url)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_USERAGENT, 'GrowGanic-XenForo/' . self::VERSION);
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return ($body !== false && $status === 200) ? (string) $body : '';
        }
        if (ini_get('allow_url_fopen')) {
            $context = stream_context_create(['http' => ['timeout' => 20, 'follow_location' => 0, 'user_agent' => 'GrowGanic-XenForo/' . self::VERSION]]);
            $body = @file_get_contents($url, false, $context, 0, self::MAX_IMAGE_BYTES + 1);

            return $body === false ? '' : (string) $body;
        }

        return '';
    }

    protected function threadUrl($thread)
    {
        try {
            return (string) $this->app->router('public')->buildLink('canonical:threads', $thread);
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected function option($name, $default)
    {
        $options = $this->app->options();

        return isset($options[$name]) ? $options[$name] : $default;
    }

    protected static function nodeTitle($forum)
    {
        try {
            return $forum->Node ? (string) $forum->Node->title : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected static function articleId(array $payload)
    {
        return (string) preg_replace('/[^A-Za-z0-9-]/', '', isset($payload['articleId']) ? (string) $payload['articleId'] : '');
    }

    /** A thread title: one line, at most XenForo's 150 characters, cut on a word. */
    protected static function title($title)
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title));
        if (preg_match_all('/./us', $title, $chars) > self::TITLE_MAX) {
            $cut = implode('', array_slice($chars[0], 0, self::TITLE_MAX));
            $space = strrpos($cut, ' ');
            $title = rtrim($space !== false && $space > 60 ? substr($cut, 0, $space) : $cut, " ,;:");
        }

        return $title;
    }

    protected static function errorText($errors)
    {
        $out = [];
        foreach ((array) $errors as $field => $error) {
            $out[] = (is_string($field) ? $field . ': ' : '') . (string) $error;
        }

        return implode('; ', $out);
    }

    /** Is the request signed with this forum's secret, and recent? (t=<unix>,v1=<hex> over "<t>.<body>") */
    protected static function signed($raw, $secret)
    {
        $header = isset($_SERVER['HTTP_X_GROWGANIC_SIGNATURE']) ? (string) $_SERVER['HTTP_X_GROWGANIC_SIGNATURE'] : '';
        if ($secret === '' || !preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', trim($header), $m)) {
            return false;
        }
        if (abs(time() - (int) $m[1]) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, $secret), $m[2]);
    }

    /** Sends the JSON answer and ends the request. */
    protected static function respond($status, array $body)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code((int) $status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
