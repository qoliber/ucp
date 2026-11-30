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

use Magento\TestFramework\Helper\Bootstrap;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class CatalogTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testLookupDeduplicatesRealMagentoIdentifiersAndPreservesCorrelation(): void
    {
        $om = Bootstrap::getObjectManager();
        $product = $om->get(ProductRepositoryInterface::class)->get('simple');
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $id = 'gid://qoliber/Product/' . $product->getId();
        $result = $om
            ->get(Catalog::class)
            ->execute('lookup', ['ids' => ['simple', $id, 'simple', 'not-a-product']], $storeId);
        self::assertCount(1, $result['products']);
        self::assertSame($id, $result['products'][0]['id']);
        self::assertCount(2, $result['products'][0]['variants'][0]['inputs']);
        self::assertIsInt($result['products'][0]['variants'][0]['price']['amount']);
        self::assertSame('not-a-product', $result['messages'][0]['content']);
    }
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testDisabledProductsAreNotExposedByIdentifier(): void
    {
        $om = Bootstrap::getObjectManager();
        $product = $om->get(ProductRepositoryInterface::class)->get('simple');
        $product->setStatus(2);
        $om->get(ProductRepositoryInterface::class)->save($product);
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $result = $om->get(Catalog::class)->execute('lookup', ['ids' => ['simple']], $storeId);
        self::assertSame([], $result['products']);
    }
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testSearchUsesStoreCatalogAndReturnsCursorMetadata(): void
    {
        $om = Bootstrap::getObjectManager();
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $result = $om
            ->get(Catalog::class)
            ->execute('search', ['query' => 'simple', 'pagination' => ['limit' => 1]], $storeId);
        self::assertCount(1, $result['products']);
        self::assertArrayHasKey('has_next_page', $result['pagination']);
        self::assertSame('Simple Product', $result['products'][0]['title']);
    }
    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testConfigurableDetailContainsActualPurchasableVariants(): void
    {
        $om = Bootstrap::getObjectManager();
        $repository = $om->get(ProductRepositoryInterface::class);
        $product = $repository->get('configurable-product');
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $result = $om
            ->get(Catalog::class)
            ->execute('product', ['id' => 'gid://qoliber/Product/' . $product->getId()], $storeId);
        $child = $repository->get('configurable-child-s');
        // The selection is the variant's own options, the option value id included (1.1.0).
        self::assertSame(
            [['name' => 'Size', 'label' => 'S']],
            array_map(
                static fn(array $option): array => array_diff_key($option, ['id' => true]),
                $result['product']['selected'],
            ),
        );
        self::assertSame($result['product']['variants'][0]['options'], $result['product']['selected']);
        self::assertCount(1, $result['product']['options']);
        self::assertSame('Size', $result['product']['options'][0]['name']);
        $values = $result['product']['options'][0]['values'];
        self::assertSame(
            [
                ['label' => 'S', 'exists' => true, 'available' => true],
                ['label' => 'M', 'exists' => true, 'available' => true],
                ['label' => 'L', 'exists' => true, 'available' => true],
            ],
            array_map(static fn(array $value): array => array_diff_key($value, ['id' => true]), $values),
        );
        // Every value carries the attribute option's stable id (1.1.0).
        self::assertContainsOnly('string', array_column($values, 'id'));
        self::assertCount(3, array_unique(array_column($values, 'id')));
        self::assertCount(1, $result['product']['variants']);
        $variant = $result['product']['variants'][0];
        self::assertSame('gid://qoliber/Variant/' . $child->getId(), $variant['id']);
        self::assertSame('configurable-child-s', $variant['sku']);
        self::assertSame(['amount' => 1999, 'currency' => 'USD'], $variant['price']);
        self::assertSame(['available' => true], $variant['availability']);
        self::assertSame([['name' => 'Size', 'id' => $values[0]['id'], 'label' => 'S']], $variant['options']);
        self::assertStringContainsString('#', $variant['url']);
        self::assertSame(1999, $result['product']['price_range']['min']['amount']);
        self::assertSame(2999, $result['product']['price_range']['max']['amount']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testWrongGidKindDoesNotResolve(): void
    {
        $om = Bootstrap::getObjectManager();
        $repository = $om->get(ProductRepositoryInterface::class);
        $parentId = (int) $repository->get('configurable-product')->getId();
        $childId = (int) $repository->get('configurable-child-m')->getId();
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $result = $om->get(Catalog::class)->execute('lookup', ['ids' => [
            'gid://qoliber/Product/' . $childId, 'gid://qoliber/Variant/' . $parentId,
            'gid://qoliber/Variant/' . $childId, 'configurable-child-m', 'gid://qoliber/Product/' . $parentId,
        ]], $storeId);
        self::assertSame(
            [['type' => 'info', 'code' => 'not_found', 'content' => 'gid://qoliber/Product/' . $childId],
                ['type' => 'info', 'code' => 'not_found', 'content' => 'gid://qoliber/Variant/' . $parentId]],
            $result['messages'],
            'A hidden child is published only as a Variant and a configurable only as a Product.'
        );
        self::assertCount(1, $result['products']);
        self::assertSame('gid://qoliber/Product/' . $parentId, $result['products'][0]['id']);
        $inputs = array_merge(...array_column($result['products'][0]['variants'], 'inputs'));
        self::assertContains(['id' => 'gid://qoliber/Variant/' . $childId, 'match' => 'exact'], $inputs);
        self::assertContains(['id' => 'configurable-child-m', 'match' => 'exact'], $inputs);
        self::assertContains(['id' => 'gid://qoliber/Product/' . $parentId, 'match' => 'featured'], $inputs);
        $detail = $om->get(Catalog::class)->execute('product', ['id' => 'gid://qoliber/Product/' . $childId], $storeId);
        self::assertSame('not_found', $detail['messages'][0]['code']);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testSelectedOptionMembersMayAppearInEitherOrder(): void
    {
        $om = Bootstrap::getObjectManager();
        $storeId = (int) $om->get(StoreManagerInterface::class)->getStore()->getId();
        $validator = $om->get(\Qoliber\Ucp\Model\InputValidator::class);
        $catalog = $om->get(Catalog::class);
        $ordered = $catalog->execute(
            'product',
            $validator->decode('{"id":"configurable-product","selected":[{"name":"Size","label":"M"}]}'),
            $storeId,
        );
        $reversed = $catalog->execute(
            'product',
            $validator->decode('{"id":"configurable-product","selected":[{"label":"M","name":"Size"}]}'),
            $storeId,
        );
        self::assertSame($ordered['product'], $reversed['product']);
        self::assertSame(['configurable-child-m'], array_column($reversed['product']['variants'], 'sku'));
        $values = $reversed['product']['options'][0]['values'];
        self::assertSame(['S', 'M', 'L'], array_column($values, 'label'));
        self::assertSame([true, true, true], array_column($values, 'exists'));
        $large = $values[2]['id'];
        self::assertSame(
            $reversed['product']['variants'][0]['options'][0]['id'],
            $values[1]['id'],
            'Variant options and values share stable IDs.',
        );
        $byId = $catalog->execute(
            'product',
            ['id' => 'configurable-product', 'selected' => [['id' => $large, 'label' => 'Large', 'name' => 'Size']]],
            $storeId,
        );
        self::assertSame(
            ['configurable-child-l'],
            array_column($byId['product']['variants'], 'sku'),
            'A value ID selects by ID; the label is display text.',
        );
    }
}
