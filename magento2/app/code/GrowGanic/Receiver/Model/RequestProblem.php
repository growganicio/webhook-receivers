<?php
/**
 * GrowGanic for Magento 2
 * Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
 */
declare(strict_types=1);

namespace GrowGanic\Receiver\Model;

/** A request this module refuses, with the HTTP status GrowGanic is answered with. */
final class RequestProblem extends \RuntimeException
{
    /** @var int */
    private $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }

    public function status(): int
    {
        return $this->status;
    }
}
