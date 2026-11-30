<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Eav\Model\Config;
use Magento\Eav\Setup\EavSetup;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var \Magento\Catalog\Api\ProductAttributeRepositoryInterface $attributeRepository */
$attributeRepository = $objectManager->get(ProductAttributeRepositoryInterface::class);

/** @var \Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory $attributeFactory */
$attributeFactory = $objectManager->get(ProductAttributeInterfaceFactory::class);

// Clean up existing attribute if present
try {
    $existingAttr = $attributeRepository->get('test_configurable_size');
    \PHPUnit\Framework\Assert::assertInstanceOf(
        \Magento\Catalog\Model\ResourceModel\Eav\Attribute::class,
        $existingAttr
    );
    $existingAttr->delete();
} catch (NoSuchEntityException) {
    // attribute doesn't exist yet
}

/** @var \Magento\Eav\Model\Config $eavConfig */
$eavConfig = $objectManager->get(Config::class);

/** @var \Magento\Eav\Setup\EavSetup $installer */
$installer = $objectManager->get(EavSetup::class);
$attributeSetId = $installer->getAttributeSetId(Product::ENTITY, 'Default');
$groupId = $installer->getDefaultAttributeGroupId(Product::ENTITY, $attributeSetId);

$attributeModel = $attributeFactory->create();
\PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class, $attributeModel);
$attributeModel->setData([
    'attribute_code' => 'test_configurable_size',
    'entity_type_id' => $installer->getEntityTypeId(Product::ENTITY),
    'is_global' => 1,
    'is_user_defined' => 1,
    'frontend_input' => 'select',
    'is_unique' => 0,
    'is_required' => 0,
    'is_searchable' => 0,
    'is_visible_in_advanced_search' => 0,
    'is_comparable' => 0,
    'is_filterable' => 0,
    'is_filterable_in_search' => 0,
    'is_used_for_promo_rules' => 0,
    'is_html_allowed_on_front' => 1,
    'is_visible_on_front' => 0,
    'used_in_product_listing' => 0,
    'used_for_sort_by' => 0,
    'frontend_label' => ['Size'],
    'backend_type' => 'int',
    'option' => [
        'value' => ['option_s' => ['S'], 'option_m' => ['M'], 'option_l' => ['L']],
        'order' => ['option_s' => 1, 'option_m' => 2, 'option_l' => 3],
    ],
]);

$attribute = $attributeRepository->save($attributeModel);
\PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class, $attribute);
$installer->addAttributeToGroup(Product::ENTITY, $attributeSetId, $groupId, $attribute->getId());
$eavConfig->clear();

// Reload attribute to get options
$attribute = $attributeRepository->get('test_configurable_size');
\PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class, $attribute);
$options = $attribute->getOptions() ?? [];
array_shift($options); // remove empty first option

/** @var \Magento\Catalog\Api\ProductRepositoryInterface $productRepository */
$productRepository = $objectManager->get(ProductRepositoryInterface::class);

/** @var \Magento\Catalog\Api\Data\ProductInterfaceFactory $productInterfaceFactory */
$productInterfaceFactory = $objectManager->get(ProductInterfaceFactory::class);

$childPrices = [19.99, 24.99, 29.99];
$childSkus = ['configurable-child-s', 'configurable-child-m', 'configurable-child-l'];
$attributeValues = [];
$associatedProductIds = [];

foreach ($options as $i => $option) {
    $product = $productInterfaceFactory->create();
    \PHPUnit\Framework\Assert::assertInstanceOf(Product::class, $product);
    $product
        ->setTypeId(Type::TYPE_SIMPLE)
        ->setAttributeSetId($attributeSetId)
        ->setWebsiteIds([1])
        ->setName('Configurable Child ' . $option->getLabel())
        ->setSku($childSkus[$i])
        ->setPrice($childPrices[$i])
        ->setTestConfigurableSize($option->getValue())
        ->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE)
        ->setStatus(Status::STATUS_ENABLED)
        ->setStockData([
            'use_config_manage_stock' => 1,
            'qty' => 100,
            'is_qty_decimal' => 0,
            'is_in_stock' => 1,
        ]);
    $saved = $productRepository->save($product);

    $attributeValues[] = [
        'label' => 'test',
        'attribute_id' => $attribute->getId(),
        'value_index' => $option->getValue(),
    ];
    $associatedProductIds[] = (int) $saved->getId();
}

// Create configurable parent
/** @var \Magento\ConfigurableProduct\Helper\Product\Options\Factory $optionsFactory */
$optionsFactory = $objectManager->get(Factory::class);

$configurableAttributesData = [
    [
        'attribute_id' => $attribute->getId(),
        'code' => $attribute->getAttributeCode(),
        'label' => $attribute->getStoreLabel(),
        'position' => '0',
        'values' => $attributeValues,
    ],
];

$configurableOptions = $optionsFactory->create($configurableAttributesData);

$product = $productInterfaceFactory->create();
\PHPUnit\Framework\Assert::assertInstanceOf(Product::class, $product);
$extensionAttributes = $product->getExtensionAttributes();
\PHPUnit\Framework\Assert::assertInstanceOf(
    \Magento\Catalog\Api\Data\ProductExtensionInterface::class,
    $extensionAttributes
);
$extensionAttributes->setConfigurableProductOptions($configurableOptions);
$extensionAttributes->setConfigurableProductLinks($associatedProductIds);
$product->setExtensionAttributes($extensionAttributes);

$product
    ->setTypeId(Configurable::TYPE_CODE)
    ->setAttributeSetId($attributeSetId)
    ->setWebsiteIds([1])
    ->setName('Configurable Product')
    ->setSku('configurable-product')
    ->setUrlKey('configurable-product')
    ->setDescription('Configurable product description')
    ->setShortDescription('Configurable short description')
    ->setVisibility(Visibility::VISIBILITY_BOTH)
    ->setStatus(Status::STATUS_ENABLED)
    ->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);

if (method_exists($productRepository, 'cleanCache')) {
    $productRepository->cleanCache();
}
$productRepository->save($product);
