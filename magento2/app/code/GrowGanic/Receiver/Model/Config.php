<?php
/**
 * GrowGanic for Magento 2
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 *
 * The settings under Stores, Configuration, GrowGanic, Articles (paths growganic/connection/*).
 */
declare(strict_types=1);

namespace GrowGanic\Receiver\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Config
{
    public const PATH_KEY = 'growganic/connection/key';
    public const PATH_SECRET = 'growganic/connection/secret';
    public const PATH_SECTION = 'growganic/connection/section';
    public const PATH_REVIEW = 'growganic/connection/review';

    /** The shortest key or signing secret accepted. */
    public const MIN_LENGTH = 16;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var EncryptorInterface */
    private $encryptor;

    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
    }

    /** The key in the address GrowGanic calls (<shop>/growganic/receive?key=<key>). */
    public function key(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::PATH_KEY));
    }

    /**
     * The signing secret. Saved from the settings screen (or config:set) it is stored encrypted and
     * decrypted here; a value written in a config file arrives as it is.
     */
    public function secret(): string
    {
        $value = trim((string) $this->scopeConfig->getValue(self::PATH_SECRET));
        if (preg_match('/^\d+:\d+:/', $value)) {
            $plain = trim((string) $this->encryptor->decrypt($value));
            if ($plain !== '') {
                return $plain;
            }
        }

        return $value;
    }

    /** The address section the articles live under: <shop>/<section>/<article>.html */
    public function section(): string
    {
        $section = Article::urlKey((string) $this->scopeConfig->getValue(self::PATH_SECTION));

        return $section !== '' ? substr($section, 0, 60) : 'guides';
    }

    /** Does a new article arrive as a disabled page, for its owner to enable? */
    public function review(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PATH_REVIEW);
    }

    /** Are the key and the signing secret both filled in? Until they are, every request is refused. */
    public function ready(): bool
    {
        return strlen($this->key()) >= self::MIN_LENGTH && strlen($this->secret()) >= self::MIN_LENGTH;
    }
}
