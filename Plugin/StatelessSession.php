<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;

/**
 * Keep the stateless UCP endpoints from creating a PHP session on every agent request.
 */
class StatelessSession
{
    /**
     * Initialize the request reader.
     *
     * @param Http $request
     */
    public function __construct(private readonly Http $request)
    {
    }

    /**
     * Refuse to start a session for discovery and catalog requests.
     *
     * @param SessionStartChecker $subject
     * @param bool $result
     * @return bool
     */
    public function afterCheck(SessionStartChecker $subject, bool $result): bool
    {
        if (!$result) {
            return false;
        }
        // Only the module's own routes: a CMS page or category under "ucp/" keeps its session.
        return preg_match(
            '#^/?(?:\.well-known/ucp|ucp/(?:catalog/(?:search|lookup|product)|discovery(?:/index)?))(?:/|$)#',
            (string) $this->request->getPathInfo(),
        ) !== 1;
    }
}
