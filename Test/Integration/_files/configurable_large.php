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

require __DIR__ . '/product_configurable_with_children.php';
$om = Bootstrap::getObjectManager();
$repository = $om->get(ProductRepositoryInterface::class);
$template = $repository->get('configurable-child-s', false, 0, true);
$attribute = $om
    ->get(\Magento\Catalog\Api\ProductAttributeRepositoryInterface::class)
    ->get('test_configurable_size');
\PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class, $attribute);
$values = [];
for ($index = 0; $index < 198; $index++) {
    $values['ucp_scale_' . $index] = ['Scale ' . $index];
}
$attribute->setOption(['value' => $values])->save();
$om->get(\Magento\Eav\Model\Config::class)->clear();
$attribute = $om
    ->get(\Magento\Eav\Model\Config::class)
    ->getAttribute('catalog_product', 'test_configurable_size');
$optionIds = [];
foreach ($attribute->getSource()->getAllOptions(false) as $option) {
    $optionIds[$option['label']] = $option['value'];
}
$ids = [];
foreach (['s', 'm', 'l'] as $size) {
    $ids[] = (int) $repository->get('configurable-child-' . $size)->getId();
}
for ($index = 0; $index < 197; $index++) {
    $child = $om
        ->create(Product::class)
        ->setTypeId('simple')
        ->setAttributeSetId($template->getAttributeSetId())
        ->setWebsiteIds([1])
        ->setName('UCP Scale Child ' . $index)
        ->setSku('ucp-scale-child-' . $index)
        ->setUrlKey('ucp-scale-child-' . $index)
        ->setPrice(19.99)
        ->setWeight(1)
        ->setVisibility(1)
        ->setStatus(1)
        ->setTestConfigurableSize($optionIds['Scale ' . $index])
        ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
    $ids[] = (int) $repository->save($child)->getId();
}
$parent = $repository->get('configurable-product', true, 0, true);
$extension = $parent->getExtensionAttributes();
$extension->setConfigurableProductLinks($ids);
$parent->setExtensionAttributes($extension);
$repository->save($parent);
