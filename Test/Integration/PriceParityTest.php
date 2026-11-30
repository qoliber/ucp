<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Directory\Model\Currency;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class PriceParityTest extends TestCase
{
    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/tax_rule_pl_vat_23.php
     * @magentoConfigFixture current_store tax/defaults/country PL
     * @magentoConfigFixture current_store shipping/origin/country_id PL
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/display/type 2
     */
    public function testInclusiveDisplayPublishesExactGrossMinorUnits(): void
    {
        $this->assignTaxClass();
        self::assertSame(['amount' => 1230, 'currency' => 'USD'], $this->price());
    }

    /**
     * 29.50 net + 23% VAT is 36.284999... as a float; PriceCurrency::round() makes it 36.29.
     *
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/tax_rule_pl_vat_23.php
     * @magentoConfigFixture current_store tax/defaults/country PL
     * @magentoConfigFixture current_store shipping/origin/country_id PL
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/display/type 2
     */
    public function testHalfCentGrossRoundsLikeMagentoCheckout(): void
    {
        $this->assignTaxClass();
        $repository = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $repository->save($repository->get('simple', true, 0, true)->setPrice(29.50));
        $magento = (int) round(
            Bootstrap::getObjectManager()
                ->get(\Magento\Framework\Pricing\PriceCurrencyInterface::class)
                ->round(29.50 + 29.50 * (23 / 100)) * 100,
        );
        self::assertSame(3629, $magento);
        self::assertSame(['amount' => $magento, 'currency' => 'USD'], $this->price());
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/tax_rule_pl_vat_23.php
     * @magentoConfigFixture current_store tax/defaults/country PL
     * @magentoConfigFixture current_store shipping/origin/country_id PL
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 1
     * @magentoConfigFixture current_store tax/display/type 1
     */
    public function testExclusiveDisplayRemovesIncludedTaxExactly(): void
    {
        $this->assignTaxClass();
        self::assertSame(['amount' => 813, 'currency' => 'USD'], $this->price());
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/tax_rule_pl_vat_23.php
     * @magentoConfigFixture current_store tax/defaults/country PL
     * @magentoConfigFixture current_store shipping/origin/country_id PL
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/display/type 2
     */
    public function testTaxExemptGuestGroupDoesNotReceiveTheDefaultCustomerTax(): void
    {
        $this->assignTaxClass();
        $om = Bootstrap::getObjectManager();
        $taxClass = $om->create(\Magento\Tax\Model\ClassModel::class)
            ->setClassName('UCP QA Exempt Guest')->setClassType('CUSTOMER')->save();
        $repository = $om->get(\Magento\Customer\Api\GroupRepositoryInterface::class);
        $guest = $repository->getById(0);
        $guest->setTaxClassId((int) $taxClass->getId());
        $repository->save($guest);
        self::assertSame(['amount' => 1000, 'currency' => 'USD'], $this->price());
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testCatalogRuleIndexChangesAreVisibleInSubsequentExecutions(): void
    {
        $om = Bootstrap::getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName('catalogrule_product_price');
        $store = $om->get(StoreManagerInterface::class)->getStore();
        $product = $om->get(ProductRepositoryInterface::class)->get('simple');
        foreach ([7.0, 5.0] as $price) {
            $db->insertOnDuplicate($table, [
                'rule_date' => $om->get(TimezoneInterface::class)->scopeDate($store->getId())->format('Y-m-d'),
                'website_id' => $store->getWebsiteId(),
                'customer_group_id' => 0,
                'product_id' => $product->getId(),
                'rule_price' => $price,
            ], ['rule_price']);
            self::assertSame((int) ($price * 100), $this->price()['amount']);
        }
        $db->delete($table, ['product_id = ?' => $product->getId()]);
        self::assertSame(1000, $this->price()['amount']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoConfigFixture current_store currency/options/base USD
     * @magentoConfigFixture current_store currency/options/default EUR
     * @magentoConfigFixture current_store currency/options/allow USD,EUR
     */
    public function testStoreCurrencyConvertsAmountAndIgnoresVisitorCurrencySession(): void
    {
        $om = Bootstrap::getObjectManager();
        $om->create(Currency::class)->saveRates(['USD' => ['EUR' => 1.5]]);
        $store = $om->get(StoreManagerInterface::class)->getStore();
        $store->setCurrentCurrencyCode('USD');
        self::assertSame(['amount' => 1500, 'currency' => 'EUR'], $this->price());
        $this->expectException(\InvalidArgumentException::class);
        $om->get(Catalog::class)->execute(
            'product',
            ['id' => 'simple', 'context' => ['currency' => 'USD']],
            (int) $store->getId(),
        );
    }

    /**

     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php

     */
    public function testSpecialPriceDatesAndSubsequentPriceChangesDoNotUseStaleProjection(): void
    {
        $om = Bootstrap::getObjectManager();
        $repository = $om->get(ProductRepositoryInterface::class);
        $clock = $om->get(TimezoneInterface::class);
        // Repeat if the store date changes mid-run, so a run across midnight cannot fail spuriously.
        do {
            $today = $clock->date()->format('Y-m-d');
            $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
            $tomorrow = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
            $amounts = [];
            foreach ([[$tomorrow, null], [$yesterday, $yesterday], [$today, $today]] as [$from, $until]) {
                $product = $repository
                    ->get('simple', false, 0, true)
                    ->setSpecialPrice(7)
                    ->setSpecialFromDate($from)
                    ->setSpecialToDate($until);
                $repository->save($product);
                $amounts[] = $this->price()['amount'];
            }
        } while ($clock->date()->format('Y-m-d') !== $today);
        self::assertSame([1000, 1000, 700], $amounts);
        $product = $repository->get('simple', false, 0, true)->setSpecialPrice(null)->setPrice(11.49);
        $repository->save($product);
        self::assertSame(1149, $this->price()['amount']);
    }

    private function assignTaxClass(): void
    {
        $om = Bootstrap::getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $id = $resource
            ->getConnection()
            ->fetchOne(
                $resource
                    ->getConnection()
                    ->select()
                    ->from($resource->getTableName('tax_class'), 'class_id')
                    ->where('class_type = ?', 'PRODUCT')
                    ->limit(1),
            );
        $repository = $om->get(ProductRepositoryInterface::class);
        $repository->save($repository->get('simple')->setTaxClassId((int) $id));
    }

    /** @return array{amount: int, currency: string} */
    private function price(): array
    {
        $om = Bootstrap::getObjectManager();
        return $om
            ->get(Catalog::class)
            ->execute(
                'product',
                ['id' => 'simple'],
                (int) $om->get(StoreManagerInterface::class)->getStore()->getId(),
            )['product']['variants'][0]['price'];
    }
}
