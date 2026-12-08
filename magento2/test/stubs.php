<?php
/**
 * GrowGanic for Magento 2: tests
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * A stand-in for the parts of Magento 2.4 the module uses, so it can be tested without a shop, with
 * Magento's own rules where they can refuse a save: the URL key pattern and its numbers-only rule
 * (Magento\Cms\Model\ResourceModel\Page::_beforeSave), one URL key per store (the URL rewrite
 * CmsUrlRewrite writes on save) and the route check (PageRepository::validateRoutesDuplication),
 * read from magento/magento2 2.4-develop. It is a stand-in: test on a real shop before you rely on it.
 */
declare(strict_types=1);

namespace Magento\Framework\Exception {
    class LocalizedException extends \Exception {}
    class NoSuchEntityException extends LocalizedException {}
    class CouldNotSaveException extends LocalizedException {}
}

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function getValue($path, $scopeType = 'default', $scopeCode = null);
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null);
    }

    /** Stores, Configuration: the values the test sets, as Magento returns them (strings). */
    class StandInScopeConfig implements ScopeConfigInterface
    {
        public $values = [];
        public function getValue($path, $scopeType = 'default', $scopeCode = null) { return $this->values[$path] ?? null; }
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null) { return (bool) ($this->values[$path] ?? false); }
    }
}

namespace Magento\Framework\Encryption {
    interface EncryptorInterface
    {
        public function encrypt($data);
        public function decrypt($data);
    }

    /** Magento writes an encrypted value as <key version>:<cipher version>:<data>; this one only looks like it. */
    class StandInEncryptor implements EncryptorInterface
    {
        public function encrypt($data) { return '0:3:' . base64_encode(strrev((string) $data)); }
        public function decrypt($data)
        {
            if (!preg_match('/^\d+:\d+:(.*)$/', (string) $data, $m)) { return ''; }
            $plain = base64_decode($m[1], true);
            return $plain === false ? '' : strrev($plain);
        }
    }
}

namespace Magento\Framework\App\Filesystem {
    class DirectoryList { public const MEDIA = 'media'; public const VAR_DIR = 'var'; }
}

namespace Magento\Framework {
    interface UrlInterface { public const URL_TYPE_LINK = 'link'; public const URL_TYPE_MEDIA = 'media'; }

    class Dir
    {
        private $root;
        public function __construct(string $root) { $this->root = $root; }
        public function writeFile($path, $content) { $f = $this->root . '/' . $path; if (!is_dir(dirname($f))) { mkdir(dirname($f), 0777, true); } return file_put_contents($f, $content); }
        public function readFile($path) { return file_get_contents($this->root . '/' . $path); }
        public function isExist($path = null) { return file_exists($this->root . '/' . $path); }
    }

    class Filesystem
    {
        public $root;
        public function __construct(string $root) { $this->root = $root; }
        public function getDirectoryWrite($code) { return new Dir($this->root . '/' . ($code === 'media' ? 'pub/media' : 'var')); }
        public function getDirectoryRead($code) { return $this->getDirectoryWrite($code); }
    }
}

namespace Magento\Framework\HTTP\Client {
    class Curl
    {
        private $status = 0; private $body = ''; private $timeout = 30;
        public static $fixtures = [];
        public function setTimeout($value) { $this->timeout = (int) $value; }
        public function get($uri)
        {
            if (isset(self::$fixtures[$uri])) { [$this->status, $this->body] = self::$fixtures[$uri]; return; }
            $ch = curl_init($uri);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_FOLLOWLOCATION => false]);
            if (getenv("GG_CAINFO")) { curl_setopt($ch, CURLOPT_CAINFO, getenv("GG_CAINFO")); }
            $this->body = (string) curl_exec($ch);
            $this->status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
        public function getStatus() { return $this->status; }
        public function getBody() { return $this->body; }
    }
}

namespace Magento\Store\Model {
    class Store
    {
        /** The shop's address; the HTTP stand-in (server.php) sets its own. */
        public static $baseUrl = 'https://www.example.com/';
        public function getId() { return 1; }
        public function getBaseUrl($type = 'link') { return $type === 'media' ? self::$baseUrl . 'media/' : self::$baseUrl; }
    }
    interface StoreManagerInterface { public function getStore($storeId = null); }
    class StoreManager implements StoreManagerInterface { public function getStore($storeId = null) { return new Store(); } }
}

namespace Magento\Cms\Api\Data {
    interface PageInterface {}
}

namespace Magento\Cms\Model {
    class Page implements \Magento\Cms\Api\Data\PageInterface
    {
        public $data = [];
        public function __call($name, $args)
        {
            $key = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', substr($name, 3)));
            if (strpos($name, 'set') === 0) { $this->data[$key] = $args[0] ?? null; return $this; }
            if (strpos($name, 'get') === 0) { return $this->data[$key] ?? null; }
            throw new \BadMethodCallException($name);
        }
        public function setData($key, $value = null) { $this->data[$key] = $value; return $this; }
        public function getData($key = '') { return $key === '' ? $this->data : ($this->data[$key] ?? null); }
        public function getId() { return $this->data['page_id'] ?? null; }
        public function isActive() { return (bool) ($this->data['is_active'] ?? false); }
    }
    class PageFactory { public function create(array $data = []) { return new Page(); } }
}

namespace Magento\Cms\Model\ResourceModel {
    class Page
    {
        public $repo;
        public function checkIdentifier($identifier, $storeId)
        {
            foreach ($this->repo->rows as $id => $row) { if ($row['identifier'] === $identifier) { return (string) $id; } }
            foreach ($this->repo->taken as $path) { if ($path === $identifier) { return '999'; } }
            return false;
        }
    }
}

namespace Magento\Cms\Api {
    use Magento\Cms\Api\Data\PageInterface;
    use Magento\Framework\Exception\CouldNotSaveException;
    use Magento\Framework\Exception\NoSuchEntityException;

    interface PageRepositoryInterface { public function save(PageInterface $page); public function getById($pageId); }

    class StandInPageRepository implements PageRepositoryInterface
    {
        public $rows = []; public $taken = []; public $saves = 0; public $next = 41;
        public $routes = ['growganic', 'checkout', 'customer', 'catalog', 'cms'];
        public function save(PageInterface $page)
        {
            $identifier = (string) $page->getIdentifier();
            if (!preg_match('/^[a-z0-9][a-z0-9_\/-]+(\.[a-z0-9_-]+)?$/', $identifier)) {
                throw new CouldNotSaveException("Could not save the page: The page URL key can't use capital letters or disallowed symbols.");
            }
            if (preg_match('/^[0-9]+$/', $identifier)) { throw new CouldNotSaveException("Could not save the page: The page URL key can't use only numbers."); }
            if (in_array($identifier, $this->routes, true)) { throw new CouldNotSaveException('The value specified in the URL Key field would generate a URL that already exists.'); }
            $id = $page->getId();
            foreach ($this->rows as $other => $row) {
                if ($row['identifier'] === $identifier && (int) $other !== (int) $id) { throw new CouldNotSaveException('Could not save the page: URL key for specified store already exists.'); }
            }
            if (in_array($identifier, $this->taken, true)) { throw new CouldNotSaveException('Could not save the page: URL key for specified store already exists.'); }
            foreach (['title', 'content'] as $required) { if ((string) $page->getData($required) === '') { throw new CouldNotSaveException("missing $required"); } }
            if ($page->getData('store_id') === null) { $page->setData('store_id', 1); }
            if (!$id) { $id = $this->next++; $page->setData('page_id', $id); }
            $this->rows[$id] = $page->data;
            $this->saves++;
            return $this->getById($id);
        }
        public function getById($pageId)
        {
            if (!isset($this->rows[(int) $pageId])) { throw new NoSuchEntityException("The CMS page with the \"$pageId\" ID doesn't exist."); }
            $p = new \Magento\Cms\Model\Page(); $p->data = $this->rows[(int) $pageId]; return $p;
        }
    }
}

namespace Magento\Framework\App {
    interface RequestInterface { public function getParam($key, $defaultValue = null); public function getMethod(); }
    interface CsrfAwareActionInterface
    {
        public function createCsrfValidationException(RequestInterface $request): ?\Magento\Framework\App\Request\InvalidRequestException;
        public function validateForCsrf(RequestInterface $request): ?bool;
    }
    class StandInRequest implements RequestInterface
    {
        public $method = 'POST'; public $params = []; public $content = ''; public $headers = [];
        public function getParam($key, $defaultValue = null) { return $this->params[$key] ?? $defaultValue; }
        public function getMethod() { return $this->method; }
        public function getContent() { return $this->content; }
        public function getHeader($name, $default = false) { return $this->headers[$name] ?? $default; }
    }
}

namespace Magento\Framework\App\Request { class InvalidRequestException extends \Exception {} }

namespace Magento\Framework\App\Action {
    interface ActionInterface { public function execute(); }
    interface HttpPostActionInterface extends ActionInterface {}
    interface HttpGetActionInterface extends ActionInterface {}
}

namespace Magento\Framework\Controller {
    interface ResultInterface {}
}

namespace Magento\Framework\Controller\Result {
    class Json implements \Magento\Framework\Controller\ResultInterface
    {
        public $code = 200; public $headers = []; public $data = null;
        public function setHttpResponseCode($code) { $this->code = $code; return $this; }
        public function setHeader($name, $value, $replace = false) { $this->headers[$name] = $value; return $this; }
        public function setData($data, $cycleCheck = false, $cycleCheckDepth = 0) { $this->data = $data; return $this; }
    }
    class JsonFactory { public function create(array $data = []) { return new Json(); } }
}
