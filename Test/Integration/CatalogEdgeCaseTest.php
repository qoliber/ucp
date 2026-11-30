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
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;
use Qoliber\Ucp\Model\InputValidator;

/**
 * Regression cases from the release reviews, each reproduced before its fix.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class CatalogEdgeCaseTest extends TestCase
{
    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     * @magentoConfigFixture current_store cataloginventory/options/show_out_of_stock 1
     */
    public function testParentStockControlsAvailabilityAcrossEveryCatalogOperation(): void
    {
        $om = Bootstrap::getObjectManager();
        $registry = $om->get(\Magento\CatalogInventory\Api\StockRegistryInterface::class);
        $stock = $registry->getStockItemBySku('configurable-product');
        $stock->setIsInStock(false);
        $registry->updateStockItemBySku('configurable-product', $stock);
        // Fixtures and stock saves populate Magento's request cache; simulate a new HTTP request.
        $om->get(\Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage::class)->_resetState();
        $salable = $om->get(\Magento\InventorySalesApi\Api\IsProductSalableInterface::class);
        self::assertFalse($salable->execute('configurable-product', 1));
        self::assertTrue($salable->execute('configurable-child-s', 1));
        $requests = [
            'search' => ['query' => 'Configurable Product'],
            'lookup' => ['ids' => ['configurable-product', 'configurable-child-s']],
            'product' => ['id' => 'configurable-product', 'selected' => []],
        ];
        foreach ($requests as $operation => $input) {
            $response = $this->catalog($operation, $input);
            $product = $operation === 'product' ? $response['product'] : $response['products'][0];
            foreach ($product['variants'] as $variant) {
                self::assertFalse($variant['availability']['available'], $operation);
            }
            if ($operation === 'product') {
                self::assertSame([false, false, false], array_column($product['options'][0]['values'], 'available'));
                self::assertSame([true, true, true], array_column($product['options'][0]['values'], 'exists'));
            }
        }
        $stock->setIsInStock(true);
        $registry->updateStockItemBySku('configurable-product', $stock);
        $om->get(\Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage::class)->_resetState();
        $response = $this->catalog('product', ['id' => 'configurable-product', 'selected' => []]);
        self::assertSame(
            [true, true, true],
            array_column(array_column($response['product']['variants'], 'availability'), 'available'),
        );
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testCursorAcceptsEquivalentFilterKeysBoundsAndCategoryOrder(): void
    {
        $om = Bootstrap::getObjectManager();
        // The repository derives the path from the parent; presetting one stores an unindexable path.
        $category = $om->create(\Magento\Catalog\Model\Category::class)->setName('UCP Cursor Category')
            ->setParentId(2)->setIsActive(true);
        $om->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class)->save($category);
        $categoryId = (string) $category->getId();
        $repository = $om->get(ProductRepositoryInterface::class);
        foreach (['simple', 'configurable-product'] as $sku) {
            $repository->save($repository->get($sku, true, 0, true)->setCategoryIds([(int) $categoryId]));
        }
        $this->reindexCategories(['simple', 'configurable-product']);
        $first = $this->catalog('search', [
            'query' => 'Product',
            'filters' => ['price' => ['min' => 0, 'max' => 10000], 'categories' => [$categoryId, '999999']],
            'pagination' => ['limit' => 1],
        ]);
        self::assertTrue($first['pagination']['has_next_page']);
        $next = [
            'query' => 'Product',
            'filters' => [
                'categories' => ['999999', $categoryId, $categoryId],
                'price' => ['max' => 10000, 'min' => 0],
            ],
            'pagination' => ['limit' => 1, 'cursor' => $first['pagination']['cursor']],
        ];
        $second = $this->catalog('search', $next);
        self::assertCount(1, $second['products']);
        self::assertNotSame($first['products'][0]['id'], $second['products'][0]['id']);
        $next['filters']['price']['max'] = 500;
        $this->expectException(\Qoliber\Ucp\Model\RequestValidationException::class);
        $this->catalog('search', $next);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_oversized.php
     */
    public function testSearchSkipsAnOversizedConfigurableAndReportsIt(): void
    {
        $parent = $this->product('configurable-product');
        $result = $this->catalog('search', ['query' => 'Configurable Product']);
        self::assertSame([], $result['products']);
        self::assertSame(
            [[
                'type' => 'info',
                'code' => 'catalog_complexity_limit',
                'content' => 'gid://qoliber/Product/' . $parent,
            ]],
            $result['messages'],
        );
        self::assertFalse($result['pagination']['has_next_page']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/configurable_oversized.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testLookupKeepsHealthyIdentifiersWhenAnotherIsOversized(): void
    {
        $result = $this->catalog('lookup', ['ids' => ['simple', 'configurable-product']]);
        $variants = array_merge(...array_column($result['products'], 'variants'));
        self::assertSame(['simple'], array_column($variants, 'sku'));
        self::assertSame(
            [['type' => 'info', 'code' => 'catalog_complexity_limit', 'content' => 'configurable-product']],
            $result['messages'],
        );
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testSelectionMatchesRegardlessOfJsonKeyOrder(): void
    {
        $input = (new InputValidator())->decode(
            '{"id":"configurable-product","selected":[{"label":"M","name":"Size"}]}',
        );
        $result = $this->catalog('product', $input);
        self::assertSame(['configurable-child-m'], array_column($result['product']['variants'], 'sku'));
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testDetailByVariantIdSelectsItAndOffersEveryOptionValue(): void
    {
        $child = $this->product('configurable-child-m');
        $result = $this->catalog('product', ['id' => 'gid://qoliber/Variant/' . $child]);
        // The selection is the variant's own options, the option value id included (1.1.0).
        self::assertSame(
            [['name' => 'Size', 'label' => 'M']],
            array_map(
                static fn(array $option): array => array_diff_key($option, ['id' => true]),
                $result['product']['selected'],
            ),
        );
        self::assertSame($result['product']['variants'][0]['options'], $result['product']['selected']);
        self::assertSame(['configurable-child-m'], array_column($result['product']['variants'], 'sku'));
        self::assertSame(['S', 'M', 'L'], array_column($result['product']['options'][0]['values'], 'label'));
        self::assertSame(1999, $result['product']['price_range']['min']['amount']);
        self::assertSame(2999, $result['product']['price_range']['max']['amount']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testVariantLookupKeepsTheWholeProductPriceRange(): void
    {
        $result = $this->catalog('lookup', ['ids' => ['configurable-child-m', 'configurable-child-l']]);
        self::assertCount(1, $result['products']);
        self::assertSame(
            ['configurable-child-m', 'configurable-child-l'],
            array_column($result['products'][0]['variants'], 'sku'),
        );
        self::assertSame(1999, $result['products'][0]['price_range']['min']['amount']);
        self::assertSame(2999, $result['products'][0]['price_range']['max']['amount']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testVariantIdKeepsItsSelectionWhenTheRequestNamesAnotherSize(): void
    {
        $child = $this->product('configurable-child-m');
        $result = $this->catalog('product', [
            'id' => 'gid://qoliber/Variant/' . $child,
            'selected' => [['name' => 'Size', 'label' => 'S']],
        ]);
        // The selection is the variant's own options, the option value id included (1.1.0).
        self::assertSame(
            [['name' => 'Size', 'label' => 'M']],
            array_map(
                static fn(array $option): array => array_diff_key($option, ['id' => true]),
                $result['product']['selected'],
            ),
        );
        self::assertSame($result['product']['variants'][0]['options'], $result['product']['selected']);
        self::assertSame(['configurable-child-m'], array_column($result['product']['variants'], 'sku'));
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testExplicitEmptySelectionsAndPreferencesReturnAllVariants(): void
    {
        $input = (new InputValidator())->decode('{"id":"configurable-product","selected":[],"preferences":[]}');
        $result = $this->catalog('product', $input);
        self::assertSame([], $result['product']['selected']);
        self::assertCount(3, $result['product']['variants']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testAnExistingSizeOverThePriceLimitIsNotReplacedWithACheaperSize(): void
    {
        $result = $this->catalog('product', [
            'id' => 'configurable-product',
            'selected' => [['name' => 'Size', 'label' => 'L']],
            'preferences' => ['Size'],
            'filters' => ['price' => ['max' => 2500]],
        ]);
        self::assertSame('error', $result['ucp']['status']);
        self::assertSame('not_found', $result['messages'][0]['code']);
        self::assertArrayNotHasKey('product', $result);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testUnknownFiltersDoNotActAsAnUnfilteredBrowseRequest(): void
    {
        $this->expectException(\Qoliber\Ucp\Model\RequestValidationException::class);
        $this->catalog('search', ['filters' => ['unsupported' => true]]);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testPageBuilderDescriptionBecomesReadablePlainText(): void
    {
        $repository = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $repository->save($repository->get('simple', true, 0, true)->setDescription(
            '<style>#html-body [data-pb-style=AB12]{justify-content:flex-start;display:flex}</style>' .
                '<div data-content-type="row" data-pb-style="AB12"><p>Soft cotton.</p>' .
                '<p>Machine washable. {{widget type="Magento\\Cms\\Block\\Widget\\Block" block_id="7"}}</p></div>',
        ));
        $plain = $this->catalog('product', ['id' => 'simple'])['product']['description']['plain'];
        self::assertSame('Soft cotton. Machine washable.', $plain);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testEmptyDescriptionFallsBackToShortDescription(): void
    {
        $repository = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $repository->save(
            $repository->get('simple', true, 0, true)->setDescription('<p> </p>')->setShortDescription('<p>Short.</p>'),
        );
        self::assertSame('Short.', $this->catalog('product', ['id' => 'simple'])['product']['description']['plain']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testSkuLookupIgnoresCase(): void
    {
        $result = $this->catalog('lookup', ['ids' => ['SIMPLE']]);
        self::assertSame('simple', $result['products'][0]['variants'][0]['sku']);
        self::assertSame('exact', $result['products'][0]['variants'][0]['inputs'][0]['match']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testGidWithATrailingNewlineDoesNotResolveAnExistingProduct(): void
    {
        $identifier = 'gid://qoliber/Product/' . $this->product('simple') . "\n";
        $result = $this->catalog('lookup', ['ids' => [$identifier]]);
        self::assertSame([], $result['products']);
        self::assertSame(
            [['type' => 'info', 'code' => 'not_found', 'content' => $identifier]],
            $result['messages'],
        );
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testTextSearchHidesCatalogOnlyProductsThatLookupStillFinds(): void
    {
        $repository = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $repository->save($repository->get('simple', true, 0, true)->setVisibility(2));
        self::assertSame([], $this->catalog('search', ['query' => 'Simple Product'])['products']);
        self::assertCount(1, $this->catalog('lookup', ['ids' => ['simple']])['products']);
    }

    /**
     * Category filters match what storefront category pages show, through Magento's category index.
     *
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     */
    public function testCategoryFiltersIncludeAnchorSubcategoriesAndExcludeInactiveCategories(): void
    {
        $om = Bootstrap::getObjectManager();
        $categories = $om->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class);
        $category = static fn(string $name, int $parentId, bool $active): \Magento\Catalog\Api\Data\CategoryInterface =>
            $categories->save(
                $om->create(\Magento\Catalog\Model\Category::class)->setName($name)
                    ->setParentId($parentId)->setIsActive($active)->setIsAnchor(true),
            );
        $anchor = $category('UCP Anchor', 2, true);
        $leaf = $category('UCP Leaf', (int) $anchor->getId(), true);
        $inactive = $category('UCP Inactive', 2, false);
        $repository = $om->get(ProductRepositoryInterface::class);
        $repository->save(
            $repository->get('simple', true, 0, true)->setCategoryIds([(int) $leaf->getId(), (int) $inactive->getId()]),
        );
        $this->reindexCategories(['simple']);
        $visible = [(string) $anchor->getId(), (string) $leaf->getId()];
        $product = $this->catalog('lookup', ['ids' => ['simple']])['products'][0];
        self::assertSame($visible, array_column($product['categories'], 'value'));
        foreach ($visible as $id) {
            self::assertCount(1, $this->catalog('search', ['filters' => ['categories' => [$id]]])['products'], $id);
        }
        // An inactive category and the store root (which holds every product) match nothing.
        foreach ([(string) $inactive->getId(), '2'] as $id) {
            self::assertSame([], $this->catalog('search', ['filters' => ['categories' => [$id]]])['products'], $id);
            self::assertSame(
                [],
                $this->catalog('lookup', ['ids' => ['simple'], 'filters' => ['categories' => [$id]]])['products'],
                $id,
            );
        }
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @magentoConfigFixture current_store web/secure/base_url https://ucp-secure.test/
     * @magentoConfigFixture current_store web/secure/base_link_url https://ucp-secure.test/
     * @magentoConfigFixture current_store web/secure/base_media_url https://ucp-secure.test/media/
     * @magentoConfigFixture current_store web/secure/use_in_frontend 0
     */
    public function testUrlsUseTheSecureStoreUrlsWhenTheRequestIsPlainHttp(): void
    {
        $om = Bootstrap::getObjectManager();
        $om->get(\Magento\Catalog\Model\Product\Action::class)
            ->updateAttributes([$this->product('simple')], ['image' => '/u/c/ucp.jpg'], 0);
        self::assertFalse($om->get(\Magento\Framework\App\Request\Http::class)->isSecure());
        $product = $this->catalog('product', ['id' => 'simple'])['product'];
        foreach ([$product['url'], $product['variants'][0]['url']] as $url) {
            self::assertStringStartsWith('https://ucp-secure.test/', $url);
            self::assertStringEndsWith('simple-product.html', $url);
        }
        self::assertSame('https://ucp-secure.test/media/catalog/product/u/c/ucp.jpg', $product['media'][0]['url']);
    }

    /**
     * Run one catalog operation in the current store.
     *
     * @param string $operation
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function catalog(string $operation, array $input): array
    {
        $om = Bootstrap::getObjectManager();
        return $om->get(Catalog::class)->execute(
            $operation,
            $input,
            (int) $om->get(StoreManagerInterface::class)->getStore()->getId(),
        );
    }

    /**
     * Refresh the category product index that category filters read, as Magento does after a save commits.
     *
     * Saves inside the isolated test transaction never commit, so their reindex callbacks do not run.
     *
     * @param list<string> $skus
     * @return void
     */
    private function reindexCategories(array $skus): void
    {
        Bootstrap::getObjectManager()
            ->get(\Magento\Framework\Indexer\IndexerRegistry::class)
            ->get('catalog_product_category')
            ->reindexList(array_map(fn(string $sku): int => $this->product($sku), $skus));
    }

    /**
     * Read a fixture product's entity ID.
     *
     * @param string $sku
     * @return int
     */
    private function product(string $sku): int
    {
        return (int) Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class)->get($sku)->getId();
    }
}
