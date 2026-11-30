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

require __DIR__ . '/configurable_large.php';
$om = Bootstrap::getObjectManager();
$repository = $om->get(ProductRepositoryInterface::class);
$template = $repository->get('configurable-product', true, 0, true);
$repository->save($template->setName('UCP Aggregate Product 0'));
$links = $template->getExtensionAttributes()->getConfigurableProductLinks();
$attribute = $om->get(\Magento\Eav\Model\Config::class)
    ->getAttribute('catalog_product', 'test_configurable_size');
$values = [];
foreach ($attribute->getSource()->getAllOptions(false) as $option) {
    $values[] = ['value_index' => $option['value']];
}
for ($index = 1; $index <= 5; $index++) {
    // Sharing children still requires a separate price/option projection for every parent.
    $product = $om->create(Product::class)
        ->setTypeId('configurable')
        ->setAttributeSetId($template->getAttributeSetId())
        ->setWebsiteIds([1])
        ->setName('UCP Aggregate Product ' . $index)
        ->setSku('ucp-aggregate-' . $index)
        ->setUrlKey('ucp-aggregate-' . $index)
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
