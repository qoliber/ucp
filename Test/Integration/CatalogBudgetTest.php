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

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class CatalogBudgetTest extends TestCase
{
    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_request_budget.php
     */
    public function testAggregateVariantBudgetPreservesPaginationAliasesAndSubsequentRequests(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $input = ['query' => 'UCP Aggregate Product', 'pagination' => ['limit' => 50]];
        $first = $catalog->execute('search', $input, $storeId);
        self::assertCount(5, $first['products']);
        self::assertTrue($first['pagination']['has_next_page']);
        $input['pagination']['cursor'] = $first['pagination']['cursor'];
        $second = $catalog->execute('search', $input, $storeId);
        self::assertCount(1, $second['products']);
        self::assertFalse($second['pagination']['has_next_page']);
        self::assertSame(
            [],
            array_intersect(array_column($first['products'], 'id'), array_column($second['products'], 'id')),
        );
        $input['filters'] = ['price' => ['max' => 0]];
        unset($input['pagination']['cursor']);
        $empty = $catalog->execute('search', $input, $storeId);
        self::assertSame([], $empty['products']);
        self::assertTrue($empty['pagination']['has_next_page']);
        $input['pagination']['cursor'] = $empty['pagination']['cursor'];
        $last = $catalog->execute('search', $input, $storeId);
        self::assertSame([], $last['products']);
        self::assertFalse($last['pagination']['has_next_page']);
        $ids = ['configurable-product', ...array_map(static fn($i) => 'ucp-aggregate-' . $i, range(1, 5))];
        $lookup = $catalog->execute('lookup', ['ids' => [...$ids, 'configurable-child-m']], $storeId);
        self::assertCount(5, $lookup['products']);
        self::assertSame(
            [['type' => 'info', 'code' => 'catalog_request_limit', 'content' => 'ucp-aggregate-5']],
            $lookup['messages'],
        );
        self::assertSame(
            ['configurable-child-m'],
            array_column($lookup['products'][0]['variants'][1]['inputs'], 'id'),
        );
        $retry = $catalog->execute('lookup', ['ids' => ['ucp-aggregate-5']], $storeId);
        self::assertCount(1, $retry['products']);
        self::assertSame([], $retry['messages']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/catalog_load.php
     */
    public function testMaximumPageAndRepeatedBatchesHaveABoundedDatabaseBudget(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $db->setProfiler($profiler);
        try {
            // Warm framework metadata, then measure SQL actually sent to the adapter.
            $catalog->execute('search', ['query' => 'ucp-load-', 'pagination' => ['limit' => 1]], $storeId);
            for ($request = 0; $request < 5; $request++) {
                $profiler->clear();
                $result = $catalog->execute(
                    'search',
                    ['query' => 'ucp-load-', 'pagination' => ['limit' => 50]],
                    $storeId,
                );
                $queries = $profiler->getTotalNumQueries();
                self::assertCount(50, $result['products']);
                self::assertLessThanOrEqual(
                    250,
                    $queries,
                    '50-product search SQL query budget exceeded: ' . $queries,
                );
                self::assertTrue($result['pagination']['has_next_page']);
                $next = $catalog->execute(
                    'search',
                    [
                        'query' => 'ucp-load-',
                        'pagination' => [
                            'limit' => 50,
                            'cursor' => $result['pagination']['cursor'],
                        ],
                    ],
                    $storeId,
                );
                self::assertCount(50, $next['products']);
                self::assertTrue($next['pagination']['has_next_page']);
                self::assertSame(
                    [],
                    array_intersect(
                        array_column($result['products'], 'id'),
                        array_column($next['products'], 'id'),
                    ),
                );
            }
        } finally {
            $db->setProfiler($original);
        }
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/catalog_load.php
     */
    public function testMaximumLookupBatchAndAliasesStayWithinQueryBudget(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $catalog->execute('lookup', ['ids' => ['ucp-load-0']], $storeId);
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $db->setProfiler($profiler);
        try {
            $result = $catalog->execute(
                'lookup',
                ['ids' => array_map(static fn($i) => 'ucp-load-' . $i, range(0, 49))],
                $storeId,
            );
            self::assertCount(50, $result['products']);
            self::assertLessThanOrEqual(
                250,
                $profiler->getTotalNumQueries(),
                'Maximum lookup SQL budget exceeded.',
            );
            $product = $result['products'][0];
            $profiler->clear();
            $aliases = $catalog->execute(
                'lookup',
                ['ids' => [$product['id'], $product['variants'][0]['id'], 'ucp-load-0']],
                $storeId,
            );
            self::assertCount(1, $aliases['products']);
            self::assertCount(3, $aliases['products'][0]['variants'][0]['inputs']);
            self::assertLessThanOrEqual(
                40,
                $profiler->getTotalNumQueries(),
                'Aliases must reuse the request projection.',
            );
        } finally {
            $db->setProfiler($original);
        }
    }

    /**
     * A page of configurables and a lookup of their variant IDs batch parent, child and price data.
     *
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_many.php
     */
    public function testManyConfigurablesAndTheirVariantIdsShareBatchedQueries(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        // Warm framework metadata, then measure SQL actually sent to the adapter.
        $catalog->execute('lookup', ['ids' => ['ucp-many-0']], $storeId);
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $db->setProfiler($profiler);
        $counts = [];
        try {
            $search = $catalog->execute(
                'search',
                ['query' => 'UCP Many Product', 'pagination' => ['limit' => 30]],
                $storeId,
            );
            $counts['search'] = $profiler->getTotalNumQueries();
            self::assertCount(30, $search['products']);
            $variants = array_column(array_column(array_column($search['products'], 'variants'), 0), 'id');
            $profiler->clear();
            $lookup = $catalog->execute('lookup', ['ids' => $variants], $storeId);
            $counts['variant lookup'] = $profiler->getTotalNumQueries();
            self::assertSame(array_column($search['products'], 'id'), array_column($lookup['products'], 'id'));
            foreach ($lookup['products'] as $index => $product) {
                self::assertSame(
                    [['id' => $variants[$index], 'match' => 'exact']],
                    $product['variants'][0]['inputs'],
                );
            }
            $profiler->clear();
            $parents = $catalog->execute(
                'lookup',
                ['ids' => array_map(static fn(int $index): string => 'ucp-many-' . $index, range(0, 29))],
                $storeId,
            );
            $counts['product lookup'] = $profiler->getTotalNumQueries();
            self::assertCount(30, $parents['products']);
        } finally {
            $db->setProfiler($original);
        }
        // Loading parents and children per product cost 339, 549 and 308 queries; batching measures about 110.
        foreach ($counts as $label => $count) {
            self::assertLessThanOrEqual(150, $count, $label . ' queries: ' . json_encode($counts));
        }
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/catalog_load.php
     */
    public function testEmptyFilteredPageStopsAtCandidateLimitAndContinuationMakesProgress(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $input = [
            'query' => 'ucp-load-',
            'filters' => ['price' => ['max' => 0]],
            'pagination' => ['limit' => 50],
        ];
        $first = $catalog->execute('search', $input, $storeId);
        self::assertSame([], $first['products']);
        self::assertTrue($first['pagination']['has_next_page']);
        $input['pagination']['cursor'] = $first['pagination']['cursor'];
        $last = $catalog->execute('search', $input, $storeId);
        self::assertSame([], $last['products']);
        self::assertFalse($last['pagination']['has_next_page']);
        self::assertArrayNotHasKey('cursor', $last['pagination']);
    }

    /**
     * Search and lookup feature one variant, so their cost must not grow with the variant count.
     *
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_large.php
     */
    public function testConfigurableSearchAndVariantLookupStayWithinASingleProductBudget(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $db->setProfiler($profiler);
        $counts = [];
        $requests = [
            'search' => ['search', ['query' => 'Configurable Product', 'pagination' => ['limit' => 1]]],
            'lookup' => ['lookup', ['ids' => ['configurable-child-m']]],
        ];
        try {
            foreach ($requests as $label => [$operation, $input]) {
                $profiler->clear();
                $result = $catalog->execute($operation, $input, $storeId);
                self::assertCount(1, $result['products']);
                $counts[$label] = $profiler->getTotalNumQueries();
            }
        } finally {
            $db->setProfiler($original);
        }
        // Cold first request for a 200-variant product: 818 queries before batching, about 21 after.
        self::assertLessThanOrEqual(40, $counts['search'], 'Configurable search queries: ' . json_encode($counts));
        self::assertLessThanOrEqual(40, $counts['lookup'], 'Configurable lookup queries: ' . json_encode($counts));
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_large.php
     * @magentoConfigFixture current_store cataloginventory/options/show_out_of_stock 1
     */
    public function testTwoHundredRealVariantsAreBoundedAndAnExtraVariantFailsPredictably(): void
    {
        $om = Bootstrap::getObjectManager();
        $catalog = $om->get(Catalog::class);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $db = $om->get(ResourceConnection::class)->getConnection();
        $original = $db->getProfiler();
        $profiler = new \Magento\Framework\DB\Profiler(true);
        $db->setProfiler($profiler);
        try {
            $result = $catalog->execute(
                'product',
                [
                    'id' => 'configurable-product',
                    'selected' => [['name' => 'Size', 'label' => 'XL']],
                    'preferences' => ['Size'],
                ],
                $storeId,
            );
            self::assertCount(200, $result['product']['variants']);
            // Parent and child stock statuses are read in batches even when detail returns all variants.
            self::assertLessThanOrEqual(
                40,
                $profiler->getTotalNumQueries(),
                'Maximum configurable detail SQL budget exceeded.',
            );
        } finally {
            $db->setProfiler($original);
        }
        $registry = $om->get(\Magento\CatalogInventory\Api\StockRegistryInterface::class);
        foreach ($result['product']['variants'] as $variant) {
            $stock = $registry->getStockItemBySku($variant['sku']);
            $stock->setIsInStock(false)->setQty(0);
            $registry->updateStockItemBySku($variant['sku'], $stock);
        }
        $om->get(\Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage::class)->_resetState();
        $db->setProfiler($profiler);
        try {
            foreach ([
                ['search', ['query' => 'Configurable Product']],
                ['lookup', ['ids' => ['configurable-product']]],
                ['product', ['id' => 'configurable-product', 'selected' => []]],
            ] as [$operation, $input]) {
                $profiler->clear();
                $unavailable = $catalog->execute($operation, $input, $storeId);
                $product = $operation === 'product' ? $unavailable['product'] : $unavailable['products'][0];
                self::assertNotEmpty($product['variants']);
                self::assertNotContains(
                    true,
                    array_column(array_column($product['variants'], 'availability'), 'available'),
                );
                self::assertLessThanOrEqual(
                    40,
                    $profiler->getTotalNumQueries(),
                    'All-out-of-stock ' . $operation . ' SQL queries: ' . $profiler->getTotalNumQueries(),
                );
            }
        } finally {
            $db->setProfiler($original);
        }
        $repository = $om->get(\Magento\Catalog\Api\ProductRepositoryInterface::class);
        $parent = $repository->get('configurable-product', true, 0, true);
        $attribute = $om
            ->get(\Magento\Eav\Model\Config::class)
            ->getAttribute('catalog_product', 'test_configurable_size');
        $extra = $om
            ->create(\Magento\Catalog\Model\Product::class)
            ->setTypeId('simple')
            ->setAttributeSetId(4)
            ->setWebsiteIds([1])
            ->setName('UCP Extra Variant')
            ->setSku('ucp-scale-child-197')
            ->setPrice(19.99)
            ->setVisibility(1)
            ->setStatus(1)
            ->setTestConfigurableSize($attribute->getSource()->getOptionId('Scale 197'));
        $extra = $repository->save($extra);
        $extension = $parent->getExtensionAttributes();
        $extension->setConfigurableProductLinks([
            ...$extension->getConfigurableProductLinks(),
            (int) $extra->getId(),
        ]);
        $parent->setExtensionAttributes($extension);
        $repository->save($parent);
        try {
            $catalog->execute('product', ['id' => 'configurable-product'], $storeId);
            self::fail('The 201st linked variant must exceed the documented work limit.');
        } catch (\Qoliber\Ucp\Model\ProtocolException $error) {
            self::assertSame('catalog_complexity_limit', $error->protocolCode);
            self::assertSame(200, $error->httpStatus);
        }
    }
}
