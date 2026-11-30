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
use Magento\Catalog\Model\Product;
use Magento\TestFramework\Helper\Bootstrap;

$om = Bootstrap::getObjectManager();
for ($index = 0; $index < 220; $index++) {
    $product = $om
        ->create(Product::class)
        ->setTypeId('simple')
        ->setAttributeSetId(4)
        ->setWebsiteIds([1])
        ->setName('UCP Load Product ' . $index)
        ->setSku('ucp-load-' . $index)
        ->setPrice(9.99)
        ->setWeight(1)
        ->setVisibility(4)
        ->setStatus(1)
        ->setTaxClassId(0)
        ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
    $om->get(ProductRepositoryInterface::class)->save($product);
}
