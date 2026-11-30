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

$om = Bootstrap::getObjectManager();
$registry = $om->get(Registry::class);
$registry->unregister('isSecureArea');
$registry->register('isSecureArea', true);
for ($index = 0; $index < 30; $index++) {
    foreach (['', '-s', '-m', '-l'] as $suffix) {
        try {
            $om->get(ProductRepositoryInterface::class)->deleteById('ucp-many-' . $index . $suffix);
        } catch (NoSuchEntityException) {
            // A partially created fixture may have fewer products to remove.
        }
    }
}
$registry->unregister('isSecureArea');
require __DIR__ . '/product_configurable_with_children_rollback.php';
