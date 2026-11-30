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
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\ClassModel;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class FixedProductTaxTest extends TestCase
{
    /**
     * A 100.00 product with 12.70 FPT at a 23% VAT destination.
     *
     * @magentoDataFixture Magento/Weee/_files/product_with_fpt.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/tax_rule_pl_vat_23.php
     * @param bool $enabled
     * @param int $fptDisplay
     * @param bool $taxable
     * @param bool $pricesIncludeTax
     * @param int $taxDisplay
     * @param bool $exempt
     * @param string $currency
     * @param int $expected
     * @dataProvider displayPrices
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('displayPrices')]
    public function testFixedTaxesRespectGuestDestinationDisplayAndCurrency(
        bool $enabled,
        int $fptDisplay,
        bool $taxable,
        bool $pricesIncludeTax,
        int $taxDisplay,
        bool $exempt,
        string $currency,
        int $expected,
    ): void {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(StoreManagerInterface::class)->getStore();
        $config = $om->get(MutableScopeConfigInterface::class);
        $settings = [
            'tax/weee/enable' => (int) $enabled,
            'tax/weee/display_list' => $fptDisplay,
            'tax/weee/apply_vat' => (int) $taxable,
            'tax/calculation/price_includes_tax' => (int) $pricesIncludeTax,
            'tax/display/type' => $taxDisplay,
            'tax/defaults/country' => 'PL',
            'shipping/origin/country_id' => 'PL',
            'currency/options/default' => $currency,
            'currency/options/allow' => 'USD,EUR',
        ];
        foreach ($settings as $path => $value) {
            $config->setValue($path, $value, 'store', $store->getCode());
        }
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $classId = $db->fetchOne($db->select()->from($resource->getTableName('tax_class'), 'class_id')
            ->where('class_type = ?', 'PRODUCT')->limit(1));
        $repository = $om->get(ProductRepositoryInterface::class);
        $product = $repository->get('simple-with-ftp', true, 0, true)->setTaxClassId((int) $classId);
        $repository->save($product);
        $db->update($resource->getTableName('weee_tax'), ['country' => 'PL'], ['entity_id = ?' => $product->getId()]);
        if ($exempt) {
            $class = $om->create(ClassModel::class)
                ->setClassName('UCP FPT Exempt Guest')->setClassType('CUSTOMER')->save();
            $groups = $om->get(GroupRepositoryInterface::class);
            $guest = $groups->getById(0);
            $guest->setTaxClassId((int) $class->getId());
            $groups->save($guest);
        }
        if ($currency === 'EUR') {
            $om->create(Currency::class)->saveRates(['USD' => ['EUR' => 1.5]]);
        }
        foreach ([
            'product' => ['id' => 'simple-with-ftp'],
            'lookup' => ['ids' => ['simple-with-ftp']],
            'search' => ['query' => 'simple-with-ftp'],
        ] as $operation => $input) {
            $result = $om->get(Catalog::class)->execute($operation, $input, (int) $store->getId());
            $data = $operation === 'product' ? $result['product'] : $result['products'][0];
            $price = ['amount' => $expected, 'currency' => $currency];
            self::assertSame($price, $data['variants'][0]['price'], $operation);
            self::assertSame(['min' => $price, 'max' => $price], $data['price_range'], $operation);
        }
    }

    /**
     * Products without FPT values cost one batched query instead of a WEEE calculation each.
     *
     * @magentoDataFixture Magento/Weee/_files/product_with_fpt.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/catalog_load.php
     * @magentoConfigFixture current_store tax/weee/display_list 0
     */
    public function testProductsWithoutFixedTaxSkipTheWeeeCalculation(): void
    {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(StoreManagerInterface::class)->getStore();
        $config = $om->get(MutableScopeConfigInterface::class);
        $catalog = $om->get(Catalog::class);
        $input = ['query' => 'ucp-load-', 'pagination' => ['limit' => 50]];
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $counts = [];
        try {
            foreach (['disabled' => 0, 'enabled' => 1] as $label => $enabled) {
                $config->setValue('tax/weee/enable', $enabled, 'store', $store->getCode());
                // Warm framework metadata, then measure SQL actually sent to the adapter.
                $catalog->execute('search', $input, (int) $store->getId());
                $db->setProfiler($profiler);
                $profiler->clear();
                $result = $catalog->execute('search', $input, (int) $store->getId());
                $counts[$label] = $profiler->getTotalNumQueries();
                $db->setProfiler($original);
                self::assertCount(50, $result['products']);
            }
        } finally {
            $db->setProfiler($original);
        }
        self::assertLessThanOrEqual($counts['disabled'] + 2, $counts['enabled'], (string) json_encode($counts));
        $taxed = $catalog->execute('lookup', ['ids' => ['simple-with-ftp']], (int) $store->getId());
        self::assertSame(11270, $taxed['products'][0]['variants'][0]['price']['amount']);
    }

    /** @return array<string, array{bool, int, bool, bool, int, bool, string, int}> */
    public static function displayPrices(): array
    {
        return [
            'FPT disabled' => [false, 0, true, false, 2, false, 'USD', 12300],
            'FPT excluded from catalog display' => [true, 3, true, false, 2, false, 'USD', 12300],
            'untaxed FPT plus product VAT' => [true, 0, false, false, 2, false, 'USD', 13570],
            'taxable FPT and inclusive display' => [true, 1, true, false, 2, false, 'USD', 13862],
            'taxable FPT and exclusive display' => [true, 0, true, false, 1, false, 'USD', 11270],
            'prices contain VAT and display includes VAT' => [true, 2, true, true, 2, false, 'USD', 11270],
            'prices contain VAT and display excludes VAT' => [true, 0, true, true, 1, false, 'USD', 9163],
            'guest tax class overrides default customer class' => [true, 0, true, false, 2, true, 'USD', 11270],
            'FPT converts with the product price' => [true, 0, true, false, 2, false, 'EUR', 20793],
        ];
    }
}
