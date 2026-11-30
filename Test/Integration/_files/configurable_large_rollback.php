<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\TestFramework\Helper\Bootstrap;

require __DIR__ . '/product_configurable_with_children_rollback.php';
$om = Bootstrap::getObjectManager();
$registry = $om->get(Registry::class);
$registry->unregister('isSecureArea');
$registry->register('isSecureArea', true);
for ($index = 0; $index < 198; $index++) {
    try {
        $om->get(ProductRepositoryInterface::class)->deleteById('ucp-scale-child-' . $index);
    } catch (NoSuchEntityException) {
        // The 201st variant is created by the limit regression case.
    }
}
$registry->unregister('isSecureArea');
