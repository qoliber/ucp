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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\ScopeInterface;

/**
 * Keeps UCP off stores whose guest catalog is narrowed by a permission system UCP cannot evaluate.
 *
 * UCP projects products by status, visibility, website and type. Adobe Commerce category permissions and B2B
 * shared catalogs can hide more products from guests; UCP has no adapter for them, so it fails closed on a
 * store where one is active instead of publishing what the storefront hides.
 *
 * `restrictions` maps a module name to the store-scoped flag that activates its guest restrictions (see
 * etc/di.xml). Add your own private-catalog module the same way. An integration that enforces its policy in
 * CatalogProjection::eligible() can set that module's item to `xsi:type="null"` to allow the store again.
 */
class GuestCatalogPolicy
{
    /**
     * @param ModuleManager $modules
     * @param ScopeConfigInterface $config
     * @param array<string,string|null> $restrictions Module name => store-scoped flag that activates it, or null.
     */
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly array $restrictions = []
    ) {
    }

    /**
     * True when an enabled guest-permission module is active for the store.
     *
     * @param int $storeId
     * @return bool
     */
    public function isRestricted(int $storeId): bool
    {
        foreach ($this->restrictions as $module => $flag) {
            $active = is_string($flag) && $flag !== '' && $this->modules->isEnabled($module);
            if ($active && $this->config->isSetFlag($flag, ScopeInterface::SCOPE_STORE, $storeId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fail closed with a transport error on a restricted store.
     *
     * @param int $storeId
     * @return void
     * @throws ProtocolException
     */
    public function assertPublic(int $storeId): void
    {
        if ($this->isRestricted($storeId)) {
            throw new ProtocolException(
                'catalog_restricted',
                'UCP catalog is unavailable on stores with restricted guest catalog permissions.',
                404
            );
        }
    }
}
