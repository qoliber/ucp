<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

use Magento\Tax\Api\Data\TaxRateInterfaceFactory;
use Magento\Tax\Api\Data\TaxRuleInterfaceFactory;
use Magento\Tax\Api\TaxRateRepositoryInterface;
use Magento\Tax\Api\TaxRuleRepositoryInterface;
use Magento\Tax\Model\ClassModel;
use Magento\Tax\Model\ResourceModel\TaxClass\CollectionFactory as TaxClassCollectionFactory;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

// Resolve the default tax classes by name — ids are installer-dependent.
/** @var \Magento\Tax\Model\ResourceModel\TaxClass\CollectionFactory $taxClassCollectionFactory */
$taxClassCollectionFactory = $objectManager->get(TaxClassCollectionFactory::class);
$classes = $taxClassCollectionFactory->create();
$productTaxClassId = null;
$customerTaxClassId = null;
foreach ($classes as $class) {
    if ($class->getClassType() === ClassModel::TAX_CLASS_TYPE_PRODUCT && $productTaxClassId === null) {
        $productTaxClassId = (int) $class->getId();
    }
    if ($class->getClassType() === ClassModel::TAX_CLASS_TYPE_CUSTOMER && $customerTaxClassId === null) {
        $customerTaxClassId = (int) $class->getId();
    }
}

if ($productTaxClassId === null || $customerTaxClassId === null) {
    throw new \RuntimeException('Default tax classes are missing from the test installation');
}

/** @var \Magento\Tax\Api\Data\TaxRateInterfaceFactory $rateFactory */
$rateFactory = $objectManager->get(TaxRateInterfaceFactory::class);
/** @var \Magento\Tax\Api\TaxRateRepositoryInterface $rateRepository */
$rateRepository = $objectManager->get(TaxRateRepositoryInterface::class);

$rate = $rateFactory->create();
$rate->setTaxCountryId('PL')->setTaxPostcode('*')->setCode('qoliber-ucp-test-pl-vat-23')->setRate(23.0);
$rate = $rateRepository->save($rate);

/** @var \Magento\Tax\Api\Data\TaxRuleInterfaceFactory $ruleFactory */
$ruleFactory = $objectManager->get(TaxRuleInterfaceFactory::class);
/** @var \Magento\Tax\Api\TaxRuleRepositoryInterface $ruleRepository */
$ruleRepository = $objectManager->get(TaxRuleRepositoryInterface::class);

$rule = $ruleFactory->create();
$rule
    ->setCode('qoliber-ucp-test-pl-vat-23-rule')
    ->setTaxRateIds([(int) $rate->getId()])
    ->setCustomerTaxClassIds([$customerTaxClassId])
    ->setProductTaxClassIds([$productTaxClassId])
    ->setPriority(0)
    ->setPosition(0);
$ruleRepository->save($rule);
