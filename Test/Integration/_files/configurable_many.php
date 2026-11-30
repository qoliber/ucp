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
use Magento\ConfigurableProduct\Helper\Product\Options\Factory;
use Magento\TestFramework\Helper\Bootstrap;

// Thirty configurables, each with its own S/M/L children, for page-level and variant-lookup query budgets.
require __DIR__ . '/product_configurable_with_children.php';
$om = Bootstrap::getObjectManager();
$repository = $om->get(ProductRepositoryInterface::class);
$template = $repository->get('configurable-product', true, 0, true);
$attribute = $om->get(\Magento\Eav\Model\Config::class)
    ->getAttribute('catalog_product', 'test_configurable_size');
$options = [];
foreach ($attribute->getSource()->getAllOptions(false) as $option) {
    $options[(string) $option['label']] = $option['value'];
}
for ($index = 0; $index < 30; $index++) {
    $links = [];
    $values = [];
    foreach ($options as $label => $value) {
        $child = $om->create(Product::class)
            ->setTypeId('simple')
            ->setAttributeSetId($template->getAttributeSetId())
            ->setWebsiteIds([1])
            ->setName('UCP Many Child ' . $index . ' ' . $label)
            ->setSku('ucp-many-' . $index . '-' . strtolower($label))
            ->setUrlKey('ucp-many-' . $index . '-' . strtolower($label))
            ->setPrice(20 + $index)
            ->setVisibility(1)
            ->setStatus(1)
            ->setTestConfigurableSize($value)
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
        $links[] = (int) $repository->save($child)->getId();
        $values[] = ['value_index' => $value];
    }
    $product = $om->create(Product::class)
        ->setTypeId('configurable')
        ->setAttributeSetId($template->getAttributeSetId())
        ->setWebsiteIds([1])
        ->setName('UCP Many Product ' . $index)
        ->setSku('ucp-many-' . $index)
        ->setUrlKey('ucp-many-' . $index)
        ->setVisibility(4)
        ->setStatus(1)
        ->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
    $extension = $product->getExtensionAttributes();
    $extension->setConfigurableProductLinks($links);
    $extension->setConfigurableProductOptions($om->get(Factory::class)->create([
        [
            'attribute_id' => $attribute->getId(),
            'code' => $attribute->getAttributeCode(),
            'label' => 'Size',
            'position' => 0,
            'values' => $values,
        ],
    ]));
    $product->setExtensionAttributes($extension);
    $repository->save($product);
}
