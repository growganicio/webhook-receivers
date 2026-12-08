<?php
/**
 * GrowGanic for Magento 2
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * The one address GrowGanic calls: POST <shop>/growganic/receive?key=<key>, signed. Every other
 * request is answered with an error and changes nothing.
 */
declare(strict_types=1);

namespace GrowGanic\Receiver\Controller\Receive;

use GrowGanic\Receiver\Model\Article;
use GrowGanic\Receiver\Model\Config;
use GrowGanic\Receiver\Model\Receiver;
use GrowGanic\Receiver\Model\RequestProblem;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

class Index implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    /** @var RequestInterface */
    private $request;

    /** @var JsonFactory */
    private $jsonFactory;

    /** @var Receiver */
    private $receiver;

    /** @var Config */
    private $config;

    public function __construct(RequestInterface $request, JsonFactory $jsonFactory, Receiver $receiver, Config $config)
    {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->receiver = $receiver;
        $this->config = $config;
    }

    public function execute(): ResultInterface
    {
        try {
            return $this->answer(200, $this->handle());
        } catch (RequestProblem $e) {
            return $this->answer($e->status(), ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->answer(500, ['error' => $e->getMessage()]);
        }
    }

    private function handle(): array
    {
        if (strtoupper((string) $this->request->getMethod()) !== 'POST') {
            throw new RequestProblem(405, 'This address accepts POST requests from GrowGanic only.');
        }
        if (!$this->config->ready()) {
            throw new RequestProblem(503, 'GrowGanic is not set up on this shop yet: fill in the key and the signing secret under Stores, Configuration, GrowGanic, Articles.');
        }
        if (!hash_equals($this->config->key(), (string) $this->request->getParam('key', ''))) {
            throw new RequestProblem(401, 'The key in the address is not this shop\'s key.');
        }
        $raw = method_exists($this->request, 'getContent') ? (string) $this->request->getContent() : '';
        if (strlen($raw) > Article::MAX_BODY_BYTES) {
            throw new RequestProblem(413, 'The request is larger than this shop accepts.');
        }
        $header = method_exists($this->request, 'getHeader') ? (string) $this->request->getHeader('X-GrowGanic-Signature') : '';
        if (!Article::signed($raw, $header, $this->config->secret())) {
            throw new RequestProblem(401, 'The signature does not match this shop\'s signing secret, or the request is older than 5 minutes.');
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw new RequestProblem(400, 'The request body is not JSON.');
        }
        switch ((string) ($payload['event'] ?? '')) {
            case 'test':
                return $this->receiver->describe();
            case 'article.publish':
            case 'article.update':
                return $this->receiver->save($payload);
            case 'article.delete':
                return $this->receiver->remove($payload);
            default:
                throw new RequestProblem(400, 'Unknown event.');
        }
    }

    private function answer(int $status, array $body): ResultInterface
    {
        $result = $this->jsonFactory->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('X-Robots-Tag', 'noindex', true);
        $result->setData($body);

        return $result;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /** GrowGanic's requests carry no form key: the key in the address and the signature stand in for it. */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
