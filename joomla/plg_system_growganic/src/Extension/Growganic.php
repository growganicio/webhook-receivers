<?php

/**
 * @package     GrowGanic for Joomla
 * @copyright   (C) 2026 CERION SRLS
 * @license     GNU General Public License version 2 or later; see LICENSE
 * @link        https://github.com/growganicio/webhook-receivers
 *
 * Receives the articles GrowGanic writes for this site and saves each one as a Joomla article in the
 * category chosen in the plugin's settings. GrowGanic sends a signed JSON request to the address the
 * plugin shows after installation; nothing else on the site is changed, and GrowGanic holds
 * no password or account of this site.
 */

namespace GrowGanic\Plugin\System\Growganic\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;

final class Growganic extends CMSPlugin implements SubscriberInterface
{
    /** The largest request accepted: an article with its HTML is far below this. */
    private const MAX_BODY_BYTES = 2097152;

    /** The largest cover image copied into the site's images folder. */
    private const MAX_IMAGE_BYTES = 8388608;

    /** How old a signed request may be, in seconds. */
    private const MAX_AGE_SECONDS = 300;

    public static function getSubscribedEvents(): array
    {
        return ['onAfterInitialise' => 'receive'];
    }

    /**
     * Answers GrowGanic's request and ends the page; every other request passes through untouched.
     */
    public function receive(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        $query = $app->getInput()->get;

        if ($query->getCmd('growganic', '') === '') {
            return;
        }

        if (strtoupper((string) $app->getInput()->getMethod()) !== 'POST') {
            $this->respond(405, ['error' => 'This address accepts POST requests from GrowGanic only.']);
        }

        $key = (string) $this->params->get('key', '');

        if ($key === '' || !hash_equals($key, (string) $query->getString('key', ''))) {
            $this->respond(401, ['error' => 'The key in the address is not this site\'s key.']);
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);

        if (\strlen($raw) > self::MAX_BODY_BYTES) {
            $this->respond(413, ['error' => 'The request is larger than this site accepts.']);
        }

        $secret = trim((string) $this->params->get('secret', ''));

        if ($secret !== '' && !$this->signed($raw, $secret)) {
            $this->respond(401, ['error' => 'The signature does not match the signing secret saved in the plugin, or the request is older than 5 minutes.']);
        }

        $payload = json_decode($raw, true);

        if (!\is_array($payload)) {
            $this->respond(400, ['error' => 'The request body is not JSON.']);
        }

        $event = (string) ($payload['event'] ?? '');

        try {
            switch ($event) {
                case 'test':
                    $this->respond(200, ['ok' => true, 'site' => Uri::root(), 'category' => $this->categoryId()]);
                    // no break: respond() ends the request

                case 'article.publish':
                case 'article.update':
                    $this->respond(200, $this->save($payload));
                    // no break

                case 'article.delete':
                    $this->respond(200, $this->trash($payload));
                    // no break

                default:
                    $this->respond(400, ['error' => 'Unknown event.']);
            }
        } catch (\Throwable $e) {
            $this->respond(500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * Saves the article GrowGanic sent: a new Joomla article, or the one it created before.
     *
     * @return  array  What GrowGanic records: this site's id for the article and its public address.
     */
    private function save(array $payload): array
    {
        $article   = \is_array($payload['article'] ?? null) ? $payload['article'] : [];
        $articleId = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($payload['articleId'] ?? ''));
        $title     = trim((string) ($article['title'] ?? ''));
        $html      = trim((string) ($article['contentHtml'] ?? ''));

        if ($articleId === '' || $title === '' || $html === '') {
            $this->respond(400, ['error' => 'The article has no id, no title or no content.']);
        }

        $catid = $this->categoryId();

        if ($catid < 1) {
            $this->respond(409, ['error' => 'No category is chosen in the GrowGanic plugin, and this site has none to use.']);
        }

        $this->actAsSuperUser();

        $existing = $this->findArticle($articleId, (int) ($payload['externalId'] ?? 0));
        [$intro, $full] = $this->split($html);
        $alias = $this->alias((string) ($article['slug'] ?? ''), $title);
        $image = $this->coverImage((string) ($article['featuredImageUrl'] ?? ''), $alias);

        $data = [
            'id'        => $existing,
            'title'     => $title,
            'alias'     => $alias,
            'introtext' => $intro,
            'fulltext'  => $full,
            'catid'     => $catid,
            'language'  => '*',
            'access'    => 1,
            'featured'  => 0,
            'metadesc'  => trim((string) ($article['metaDescription'] ?? '')),
            'metakey'   => '',
            'note'      => 'growganic:' . $articleId,
            'attribs'   => ['article_page_title' => trim((string) ($article['metaTitle'] ?? ''))],
            'metadata'  => ['robots' => '', 'author' => '', 'rights' => ''],
            'urls'      => [],
            'tags'      => [],
        ];

        if ($image !== '') {
            $data['images'] = [
                'image_intro'        => $image,
                'image_intro_alt'    => $title,
                'image_fulltext'     => $image,
                'image_fulltext_alt' => $title,
            ];
        }

        // A new article takes the state chosen in the settings; an article already on the site keeps
        // the state its owner gave it (published, unpublished or archived).
        if ($existing === 0) {
            $draft              = (string) ($article['status'] ?? 'publish') === 'draft';
            $data['state']      = ($draft || (int) $this->params->get('state', 1) === 0) ? 0 : 1;
            $data['created_by'] = $this->authorId();
        }

        $model = $this->articleModel();

        if (!$model->save($data)) {
            // The same alias in the same category belongs to another article: keep both, tell them apart.
            $data['alias'] = $alias . '-' . substr($articleId, 0, 8);

            if (!$model->save($data)) {
                throw new \RuntimeException('Joomla did not save the article: ' . (string) $model->getError());
            }
        }

        $id = $existing ?: (int) $model->getState('article.id');

        if ($id < 1) {
            $id = $this->findArticle($articleId, 0);
        }

        // Published and archived articles have a public page; an unpublished one is answered as a
        // draft, with no address, until its owner publishes it.
        $live   = \in_array($this->articleState($id), [1, 2], true);
        $answer = [
            'externalId' => (string) $id,
            'id'         => (string) $id,
            'url'        => $live ? $this->publicUrl($id, (string) $data['alias'], $catid) : '',
            'status'     => $live ? 'published' : 'draft',
        ];

        if ($image !== '' && !empty($article['featuredImageUrl'])) {
            $answer['featuredImageUpdated'] = true;
            $answer['featuredImageUrl']     = (string) $article['featuredImageUrl'];
        }

        return $answer;
    }

    /**
     * Moves the article GrowGanic names to the trash (never deletes it for good).
     */
    private function trash(array $payload): array
    {
        $articleId = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($payload['articleId'] ?? ''));
        $id        = $this->findArticle($articleId, (int) ($payload['externalId'] ?? 0));

        if ($id < 1) {
            return ['ok' => true, 'externalId' => ''];
        }

        $this->actAsSuperUser();
        $ids   = [$id];
        $model = $this->articleModel();

        if (!$model->publish($ids, -2)) {
            throw new \RuntimeException('Joomla did not move the article to the trash: ' . (string) $model->getError());
        }

        return ['ok' => true, 'externalId' => (string) $id];
    }

    /**
     * The Joomla article GrowGanic created before, or 0. Only an article this plugin created is ever
     * found: its note carries GrowGanic's own id for it.
     */
    private function findArticle(string $articleId, int $externalId): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        if ($articleId !== '') {
            $note  = 'growganic:' . $articleId;
            $query = $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('note') . ' = :note')
                ->bind(':note', $note);
            $db->setQuery($query, 0, 1);
            $id = (int) $db->loadResult();

            if ($id > 0) {
                return $id;
            }
        }

        if ($externalId > 0) {
            $like  = 'growganic:%';
            $query = $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = :id')
                ->where($db->quoteName('note') . ' LIKE :like')
                ->bind(':id', $externalId, ParameterType::INTEGER)
                ->bind(':like', $like);
            $db->setQuery($query, 0, 1);

            return (int) $db->loadResult();
        }

        return 0;
    }

    /** The article's state: 1 published, 0 unpublished, 2 archived, -2 trashed. */
    private function articleState(int $id): int
    {
        if ($id < 1) {
            return 0;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('state'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $db->setQuery($query, 0, 1);

        return (int) $db->loadResult();
    }

    /** The category articles are saved in: the one chosen, else the site's fullest article category. */
    private function categoryId(): int
    {
        $chosen = (int) $this->params->get('catid', 0);
        $db     = Factory::getContainer()->get(DatabaseInterface::class);

        if ($chosen > 0) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__categories'))
                ->where($db->quoteName('id') . ' = :id')
                ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
                ->bind(':id', $chosen, ParameterType::INTEGER);
            $db->setQuery($query, 0, 1);

            if ((int) $db->loadResult() > 0) {
                return $chosen;
            }
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName('c.id'))
            ->from($db->quoteName('#__categories', 'c'))
            ->join('LEFT', $db->quoteName('#__content', 'a') . ' ON ' . $db->quoteName('a.catid') . ' = ' . $db->quoteName('c.id') . ' AND ' . $db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('c.published') . ' = 1')
            ->group($db->quoteName('c.id'))
            ->order('COUNT(' . $db->quoteName('a.id') . ') DESC, ' . $db->quoteName('c.id') . ' ASC');
        $db->setQuery($query, 0, 1);

        return (int) $db->loadResult();
    }

    /** The author shown on new articles: the user chosen in the settings, else the site's first Super User. */
    private function authorId(): int
    {
        $chosen = (int) $this->params->get('author', 0);

        return $chosen > 0 ? $chosen : $this->superUserId();
    }

    /** The site's first active Super User. */
    private function superUserId(): int
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('m.user_id'))
            ->from($db->quoteName('#__user_usergroup_map', 'm'))
            ->join('INNER', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('m.user_id'))
            ->where($db->quoteName('m.group_id') . ' = 8')
            ->where($db->quoteName('u.block') . ' = 0')
            ->order($db->quoteName('m.user_id') . ' ASC');
        $db->setQuery($query, 0, 1);

        return (int) $db->loadResult();
    }

    /**
     * Joomla saves an article with the rights of the user of the request. This request carries this
     * site's key, so it saves as the site's Super User, for this one request only: no session is
     * opened and nothing is kept once the answer is sent.
     */
    private function actAsSuperUser(): void
    {
        $id = $this->superUserId();

        if ($id < 1) {
            throw new \RuntimeException('This site has no Super User who can save the articles.');
        }

        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id);
        $this->getApplication()->loadIdentity($user);
    }

    private function articleModel()
    {
        $app = $this->getApplication();

        // The article model expects the paths Joomla sets when its own article screen runs. This
        // request ends with its answer, so nothing else on the site ever sees them.
        foreach (['JPATH_COMPONENT', 'JPATH_COMPONENT_ADMINISTRATOR'] as $name) {
            if (!\defined($name)) {
                \define($name, JPATH_ADMINISTRATOR . '/components/com_content');
            }
        }

        if (!\defined('JPATH_COMPONENT_SITE')) {
            \define('JPATH_COMPONENT_SITE', JPATH_SITE . '/components/com_content');
        }

        $app->getLanguage()->load('com_content', JPATH_ADMINISTRATOR);
        Form::addFormPath(JPATH_ADMINISTRATOR . '/components/com_content/forms');

        return $app->bootComponent('com_content')
            ->getMVCFactory()
            ->createModel('Article', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * The opening of the article for the blog's listing, and the rest for its own page.
     *
     * @return  array{0: string, 1: string}
     */
    private function split(string $html): array
    {
        if (preg_match('/^\s*(<p\b[^>]*>.*?<\/p>)(.*)$/is', $html, $m) && trim(strip_tags($m[2])) !== '') {
            return [trim($m[1]), trim($m[2])];
        }

        return [$html, ''];
    }

    /** A Joomla alias from GrowGanic's slug (or the title when none was sent). */
    private function alias(string $slug, string $title): string
    {
        $alias = ApplicationHelper::stringURLSafe($slug !== '' ? $slug : $title);

        return $alias !== '' ? $alias : 'article-' . gmdate('Ymd-His');
    }

    /**
     * Copies the cover into the site's own images folder and answers its path there, or "" when the
     * copy is switched off or could not be made (the article is saved either way).
     */
    private function coverImage(string $url, string $alias): string
    {
        if ($url === '' || (int) $this->params->get('copy_image', 1) !== 1) {
            return '';
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !\in_array($ext, ['webp', 'jpg', 'jpeg', 'png', 'avif'], true)) {
            return '';
        }

        try {
            $response = HttpFactory::getHttp()->get($url, [], 20);
            $body     = (string) $response->body;

            if ((int) $response->code !== 200 || $body === '' || \strlen($body) > self::MAX_IMAGE_BYTES) {
                return '';
            }

            // Only a real picture is ever written into the images folder.
            if (@getimagesizefromstring($body) === false && $ext !== 'avif') {
                return '';
            }

            $folder = JPATH_ROOT . '/images/growganic';

            if (!is_dir($folder) && !Folder::create($folder)) {
                return '';
            }

            // One file per picture: two articles never share a cover, and a new cover never hides behind
            // a cached old one.
            $name = $alias . '-' . substr(sha1($url), 0, 8) . '.' . $ext;

            if (!File::write($folder . '/' . $name, $body)) {
                return '';
            }

            return 'images/growganic/' . $name;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The article's public address on this site. */
    private function publicUrl(int $id, string $alias, int $catid): string
    {
        try {
            $route = RouteHelper::getArticleRoute($id . ':' . $alias, $catid, '*');

            return Route::link('site', $route, false, Route::TLS_IGNORE, true);
        } catch (\Throwable $e) {
            return rtrim(Uri::root(), '/') . '/index.php?option=com_content&view=article&id=' . $id . '&catid=' . $catid;
        }
    }

    /** Is the request signed with this site's signing secret, and recent? (t=<unix>,v1=<hex> over "<t>.<body>") */
    private function signed(string $raw, string $secret): bool
    {
        $header = (string) ($_SERVER['HTTP_X_GROWGANIC_SIGNATURE'] ?? '');

        if (!preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', trim($header), $m)) {
            return false;
        }

        if (abs(time() - (int) $m[1]) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, $secret), $m[2]);
    }

    /** Sends the JSON answer and ends the request. */
    private function respond(int $status, array $body): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->getApplication()->close();
    }
}
