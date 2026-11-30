<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Test\Unit\Model;

use Magento\Catalog\Helper\Data;
use Magento\Catalog\Model\Product;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\CatalogRule\Observer\RulePricesStorage;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Customer\Model\AddressFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Money;
use Qoliber\Ucp\Model\FixedProductTax;
use Qoliber\Ucp\Model\ProductPricing;

class ProductPricingTest extends TestCase
{
    public function testRulePricesRefreshBetweenRequestsButRemainBatchedWithinEachRequest(): void
    {
        $date = new \DateTime('2026-10-06 00:00:00');
        $key = '2026-10-06 00:00:00|2|0|10';
        $storage = new RulePricesStorage();
        $storage->setRulePrice($key, 1.0);
        $rules = $this->createMock(Rule::class);
        $rules->expects(self::exactly(2))->method('getRulePrices')->with($date, 2, 0, ['10'])
            ->willReturnOnConsecutiveCalls([10 => 7.0], [10 => 5.0]);
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('scopeDate')->with(1)->willReturn($date);
        $store = $this->createMock(Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(1)->willReturn($store);
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(10);
        $pricing = new ProductPricing(
            $this->createMock(Data::class),
            $this->createMock(PriceCurrencyInterface::class),
            $this->createMock(ScopeConfigInterface::class),
            $stores,
            $this->createMock(AddressFactory::class),
            $rules,
            $storage,
            $timezone,
            $this->createMock(GroupManagementInterface::class),
            new Money(),
            $this->createMock(FixedProductTax::class),
        );
        $pricing->reset();
        $pricing->prime([$product], 1);
        self::assertSame(7.0, $storage->getRulePrice($key));
        $pricing->prime([$product], 1);
        $pricing->reset();
        $pricing->prime([$product], 1);
        self::assertSame(5.0, $storage->getRulePrice($key));
    }
}
