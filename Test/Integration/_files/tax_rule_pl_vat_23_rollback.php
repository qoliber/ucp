<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

use Magento\Tax\Model\Calculation\Rate;
use Magento\Tax\Model\Calculation\Rule;
use Magento\Tax\Model\ResourceModel\Calculation\Rate\CollectionFactory as RateCollectionFactory;
use Magento\Tax\Model\ResourceModel\Calculation\Rule\CollectionFactory as RuleCollectionFactory;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var \Magento\Tax\Model\ResourceModel\Calculation\Rule\CollectionFactory $ruleCollectionFactory */
$ruleCollectionFactory = $objectManager->get(RuleCollectionFactory::class);
foreach ($ruleCollectionFactory->create()->addFieldToFilter('code', 'qoliber-ucp-test-pl-vat-23-rule')
 as $rule) {
    /** @var \Magento\Tax\Model\Calculation\Rule $rule */
    $rule->delete();
}

/** @var \Magento\Tax\Model\ResourceModel\Calculation\Rate\CollectionFactory $rateCollectionFactory */
$rateCollectionFactory = $objectManager->get(RateCollectionFactory::class);
foreach ($rateCollectionFactory->create()->addFieldToFilter('code', 'qoliber-ucp-test-pl-vat-23') as $rate) {
    /** @var \Magento\Tax\Model\Calculation\Rate $rate */
    $rate->delete();
}
