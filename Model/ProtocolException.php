<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Model;

class ProtocolException extends \RuntimeException
{
    /**
     * Carry a public protocol code and its HTTP response status.
     *
     * @param string $protocolCode
     * @param string $message
     * @param int $httpStatus
     */
    public function __construct(
        public readonly string $protocolCode,
        string $message,
        public readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }
}
