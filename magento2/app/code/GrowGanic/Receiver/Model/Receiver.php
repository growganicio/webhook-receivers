<?php
/**
 * GrowGanic for Magento 2
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * Saves each article GrowGanic writes for this shop as one of its own CMS pages, under
 * <shop>/<section>/<article>.html. With review on (Stores, Configuration, GrowGanic), a new page
 * arrives disabled and goes live when it is enabled under Content, Pages; a page already there keeps
 * the state its owner gave it. Nothing else in the shop is changed, and GrowGanic holds no
 * password or account of it.
 */
declare(strict_types=1);

namespace GrowGanic\Receiver\Model;

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Receiver
{
    /** The largest cover image copied into the shop's media folder. */
    private const MAX_IMAGE_BYTES = 8388608;

    /** Which page belongs to which article: var/growganic/pages.json, {articleId: pageId}. */
    private const MAP_FILE = 'growganic/pages.json';

    /** @var PageRepositoryInterface */
    private $pages;

    /** @var PageFactory */
    private $pageFactory;

    /** @var PageResource */
    private $pageResource;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var Filesystem */
    private $filesystem;

    /** @var Curl */
    private $curl;

    /** @var Config */
    private $config;

    public function __construct(
        PageRepositoryInterface $pages,
        PageFactory $pageFactory,
        PageResource $pageResource,
        StoreManagerInterface $storeManager,
        Filesystem $filesystem,
        Curl $curl,
        Config $config
    ) {
        $this->pages = $pages;
        $this->pageFactory = $pageFactory;
        $this->pageResource = $pageResource;
        $this->storeManager = $storeManager;
        $this->filesystem = $filesystem;
        $this->curl = $curl;
        $this->config = $config;
    }

    /** What the test event answers: the shop, where articles go and whether they wait for review. */
    public function describe(): array
    {
        return [
            'ok' => true,
            'site' => $this->baseUrl(),
            'section' => $this->config->section(),
            'review' => $this->config->review(),
            'urlPattern' => $this->baseUrl() . $this->config->section() . '/{slug}.html',
            'saves' => 'cms pages',
        ];
    }

    /**
     * Saves the article: a new CMS page, or the one this add-on made for it before.
     *
     * @return array what GrowGanic records: this shop's id for the article and its public address
     */
    public function save(array $payload): array
    {
        $article = is_array($payload['article'] ?? null) ? $payload['article'] : [];
        $articleId = Article::articleId($payload);
        $title = trim((string) ($article['title'] ?? ''));
        $html = trim((string) ($article['contentHtml'] ?? ''));
        if ($articleId === '' || $title === '' || $html === '') {
            throw new RequestProblem(400, 'The article has no id, no title or no content.');
        }

        $page = $this->findPage($articleId, (string) ($payload['externalId'] ?? ''));
        $isNew = $page === null;
        if ($isNew) {
            $page = $this->pageFactory->create();
            $page->setIdentifier($this->freeIdentifier((string) ($article['slug'] ?? ''), $title, $articleId));
            $page->setData('store_id', [0]);
            $page->setPageLayout('1column');
        }

        $draft = (string) ($article['status'] ?? 'publish') === 'draft';
        $cover = $this->coverImage((string) ($article['featuredImageUrl'] ?? ''), (string) $page->getIdentifier());

        $page->setTitle(Article::meta($title, 255));
        $page->setContentHeading(Article::meta($title, 255));
        $page->setMetaTitle(Article::meta((string) ($article['metaTitle'] ?? $title), 255));
        $page->setMetaDescription(Article::meta((string) ($article['metaDescription'] ?? ($article['excerpt'] ?? '')), 255));
        $page->setMetaKeywords('');
        $page->setContent(Article::content($html, $cover, $title, $this->schemaText($article['schemaMarkup'] ?? '')));
        if ($isNew) {
            // A new page waits switched off when review is on, or when GrowGanic sent it as a draft.
            $page->setIsActive(($draft || $this->config->review()) ? false : true);
        } elseif ($draft) {
            $page->setIsActive(false);
        }

        $saved = $this->pages->save($page);
        $id = (int) $saved->getId();
        $this->remember($articleId, $id);

        // A disabled page (a draft, or a page waiting for its owner) is answered as a draft with no
        // address, so GrowGanic never links to a page visitors cannot open yet.
        $live = (bool) $saved->isActive();
        $answer = [
            'ok' => true,
            'externalId' => (string) $id,
            'id' => (string) $id,
            'url' => $live ? $this->baseUrl() . $saved->getIdentifier() : '',
            'status' => $live ? 'published' : 'draft',
        ];
        if ($cover !== '') {
            $answer['featuredImageUpdated'] = true;
            $answer['featuredImageUrl'] = (string) $article['featuredImageUrl'];
        }

        return $answer;
    }

    /** Switches off the page GrowGanic names (never deletes it: its owner decides that). */
    public function remove(array $payload): array
    {
        $page = $this->findPage(Article::articleId($payload), (string) ($payload['externalId'] ?? ''));
        if ($page === null) {
            return ['ok' => true, 'externalId' => ''];
        }
        $page->setIsActive(false);
        $this->pages->save($page);

        return ['ok' => true, 'externalId' => (string) $page->getId()];
    }

    /**
     * The page this module made for the article, or null. Only its own pages are ever found: a page
     * its map records, or (when that map is lost) the id GrowGanic recorded when that page sits under
     * the section.
     */
    private function findPage(string $articleId, string $externalId): ?\Magento\Cms\Api\Data\PageInterface
    {
        $ids = [];
        $map = $this->map();
        $mine = array_map('intval', array_values($map));
        if ($articleId !== '' && isset($map[$articleId])) {
            $ids[] = (int) $map[$articleId];
        }
        if (ctype_digit($externalId)) {
            $ids[] = (int) $externalId;
        }
        foreach (array_unique(array_filter($ids)) as $id) {
            try {
                $page = $this->pages->getById($id);
            } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
                continue;
            }
            if (in_array($id, $mine, true) || strpos((string) $page->getIdentifier(), $this->config->section() . '/') === 0) {
                return $page;
            }
        }

        return null;
    }

    /** A URL key no other page or address of the shop uses: the slug, else the slug with a short mark. */
    private function freeIdentifier(string $slug, string $title, string $articleId): string
    {
        $first = Article::identifier($slug, $title, $this->config->section());
        $storeId = (int) $this->storeManager->getStore()->getId();
        if (!$this->pageResource->checkIdentifier($first, $storeId)) {
            return $first;
        }

        return Article::identifier($slug, $title, $this->config->section(), substr($articleId, 0, 8));
    }

    /** Copies the cover into pub/media/growganic and answers its address, or "" (the page is saved either way). */
    private function coverImage(string $url, string $identifier): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($url === '' || parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($ext, ['webp', 'jpg', 'jpeg', 'png', 'avif'], true)) {
            return '';
        }
        try {
            $this->curl->setTimeout(20);
            $this->curl->get($url);
            $body = (string) $this->curl->getBody();
            if ((int) $this->curl->getStatus() !== 200 || $body === '' || strlen($body) > self::MAX_IMAGE_BYTES) {
                return '';
            }
            // Only a real picture is ever written into the media folder.
            if ($ext !== 'avif' && @getimagesizefromstring($body) === false) {
                return '';
            }
            $name = 'growganic/' . Article::urlKey(basename($identifier, '.html')) . '-' . substr(sha1($url), 0, 8) . '.' . $ext;
            $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->writeFile($name, $body);

            return rtrim($this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/') . '/' . $name;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The structured data GrowGanic sent, as text (it may arrive as an object or as JSON text). */
    private function schemaText($schema): string
    {
        if (is_array($schema)) {
            return (string) json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return is_string($schema) ? $schema : '';
    }

    private function baseUrl(): string
    {
        return rtrim((string) $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/') . '/';
    }

    /** @return array<string,int> */
    private function map(): array
    {
        try {
            $dir = $this->filesystem->getDirectoryRead(DirectoryList::VAR_DIR);
            if (!$dir->isExist(self::MAP_FILE)) {
                return [];
            }
            $data = json_decode((string) $dir->readFile(self::MAP_FILE), true);

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function remember(string $articleId, int $pageId): void
    {
        $map = $this->map();
        $map[$articleId] = $pageId;
        $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->writeFile(self::MAP_FILE, (string) json_encode($map, JSON_PRETTY_PRINT));
    }
}
