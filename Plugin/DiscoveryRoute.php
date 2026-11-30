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

use Magento\Framework\App\Router\Base;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\Http;

class DiscoveryRoute
{
    /**
     * Map the domain-root discovery URI to the Magento controller route.
     *
     * @param Base $subject
     * @param RequestInterface $request
     * @return array{RequestInterface}
     */
    public function beforeMatch(Base $subject, RequestInterface $request): array
    {
        if ($request instanceof Http && trim($request->getPathInfo(), '/') === '.well-known/ucp') {
            $request->setPathInfo('/ucp/discovery/index');
        }
        return [$request];
    }
}
