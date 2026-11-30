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
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class MultiWebsiteInventoryTest extends TestCase
{
    /**
     * @magentoDataFixture Magento_InventoryApi::Test/_files/sources.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/stocks.php
     * @magentoDataFixture Magento_InventorySalesApi::Test/_files/websites_with_stores.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/stock_source_links.php
     * @magentoDataFixture Magento_InventorySalesApi::Test/_files/stock_website_sales_channels.php
     * @magentoDataFixture Magento_InventoryIndexer::Test/_files/reindex_inventory.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testVariantsUseTheirWebsitesStockAndExcludeDisabledOrUnassignedChildren(): void
    {
        $om = Bootstrap::getObjectManager();
        $manager = $om->get(StoreManagerInterface::class);
        $repository = $om->get(ProductRepositoryInterface::class);
        $eu = $manager->getStore('store_for_eu_website');
        $us = $manager->getStore('store_for_us_website');
        $websiteIds = [1, (int) $eu->getWebsiteId(), (int) $us->getWebsiteId()];
        $childIds = [];
        foreach (['configurable-child-s', 'configurable-child-m', 'configurable-child-l'] as $sku) {
            $product = $repository->get($sku, false, 0, true);
            $childIds[] = (int) $product->getId();
            $product->setWebsiteIds($websiteIds);
            $repository->save($product);
        }
        $sourceItems = [];
        foreach (['configurable-child-s', 'configurable-child-m', 'configurable-child-l'] as $sku) {
            foreach (['eu-1' => 100, 'us-1' => 0] as $sourceCode => $quantity) {
                $item = $om->create(SourceItemInterface::class);
                $item->setSourceCode($sourceCode);
                $item->setSku($sku);
                $item->setQuantity($quantity);
                $item->setStatus($quantity > 0 ? 1 : 0);
                $sourceItems[] = $item;
            }
        }
        $om->get(SourceItemsSaveInterface::class)->execute($sourceItems);
        $parent = $repository->get('configurable-product', true, 0, true)->setWebsiteIds($websiteIds);
        $extension = $parent->getExtensionAttributes();
        $extension->setConfigurableProductLinks($childIds);
        $parent->setExtensionAttributes($extension);
        $repository->save($parent);
        self::assertTrue($om->get(IsProductSalableInterface::class)->execute('configurable-child-s', 10));
        self::assertFalse($om->get(IsProductSalableInterface::class)->execute('configurable-child-s', 20));
        $originalStore = $manager->getStore()->getId();
        try {
            foreach ([$eu, $us] as $store) {
                $manager->setCurrentStore($store);
                $parent = $repository->get('configurable-product', false, $store->getId(), true);
                $variables = $om
                    ->get(Catalog::class)
                    ->execute(
                        'product',
                        ['id' => 'configurable-product', 'selected' => []],
                        (int) $store->getId(),
                    );
                self::assertSame(1999, $variables['product']['price_range']['min']['amount']);
                self::assertSame(2999, $variables['product']['price_range']['max']['amount']);
                $cases = [
                    'configurable-child-s' => 1999,
                    'configurable-child-m' => 2499,
                    'configurable-child-l' => 2999,
                ];
                foreach ($cases as $sku => $amount) {
                    $detail = $om
                        ->get(Catalog::class)
                        ->execute('product', ['id' => $sku], (int) $store->getId());
                    self::assertSame(
                        ['amount' => $amount, 'currency' => 'USD'],
                        $detail['product']['variants'][0]['price'],
                    );
                    self::assertSame(
                        $store === $eu,
                        $detail['product']['variants'][0]['availability']['available'],
                    );
                }
            }
            $disabled = $repository->get('configurable-child-m', false, 0, true)->setStatus(2);
            $repository->save($disabled);
            $unassigned = $repository
                ->get('configurable-child-l', false, 0, true)
                ->setWebsiteIds([1, (int) $eu->getWebsiteId()]);
            $repository->save($unassigned);
            $parent = $repository->get('configurable-product', false, $us->getId(), true);
            $variants = $om
                ->get(Catalog::class)
                ->execute(
                    'lookup',
                    ['ids' => ['configurable-child-s', 'configurable-child-m', 'configurable-child-l']],
                    (int) $us->getId(),
                );
            self::assertSame(
                ['configurable-child-s'],
                array_column($variants['products'][0]['variants'], 'sku'),
            );
            self::assertCount(2, $variants['messages']);
        } finally {
            $manager->setCurrentStore($originalStore);
        }
    }
}
