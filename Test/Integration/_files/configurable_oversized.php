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
use Magento\Eav\Model\Config;
use Magento\TestFramework\Helper\Bootstrap;

// One variant over the supported limit, next to the 200-variant configurable it extends.
require __DIR__ . '/configurable_large.php';
$om = Bootstrap::getObjectManager();
$repository = $om->get(ProductRepositoryInterface::class);
$attribute = $om->get(Config::class)->getAttribute('catalog_product', 'test_configurable_size');
$extra = $repository->save(
    $om->create(Product::class)
        ->setTypeId('simple')
        ->setAttributeSetId(4)
        ->setWebsiteIds([1])
        ->setName('UCP Extra Variant')
        ->setSku('ucp-scale-child-197')
        ->setPrice(19.99)
        ->setVisibility(1)
        ->setStatus(1)
        ->setTestConfigurableSize($attribute->getSource()->getOptionId('Scale 197')),
);
$parent = $repository->get('configurable-product', true, 0, true);
$extension = $parent->getExtensionAttributes();
$extension->setConfigurableProductLinks([...$extension->getConfigurableProductLinks(), (int) $extra->getId()]);
$parent->setExtensionAttributes($extension);
$repository->save($parent);
