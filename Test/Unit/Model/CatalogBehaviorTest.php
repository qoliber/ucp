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

use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Catalog;
use Qoliber\Ucp\Model\CatalogProjection;
use Qoliber\Ucp\Model\Cursor;
use Qoliber\Ucp\Model\GuestCatalogPolicy;
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;

class CatalogBehaviorTest extends TestCase
{
    private const SMALL = 'gid://qoliber/Variant/11';
    private const MEDIUM = 'gid://qoliber/Variant/12';

    public function testExactSelectionReportsAlternativeExistenceAndStock(): void
    {
        $result = $this->catalog()->execute(
            'product',
            ['id' => 'parent', 'selected' => [['name' => 'Size', 'label' => 'M']]],
            1,
        );
        self::assertSame([self::MEDIUM], array_column($result['product']['variants'], 'id'));
        self::assertSame(
            [
                ['label' => 'S', 'exists' => true, 'available' => true],
                ['label' => 'M', 'exists' => true, 'available' => false],
            ],
            $result['product']['options'][0]['values'],
        );
    }

    public function testUnavailableSelectionReturnsBusinessErrorAndRestoresEmulation(): void
    {
        $catalog = $this->catalog();
        try {
            $catalog->execute(
                'product',
                ['id' => 'parent', 'selected' => [['name' => 'Size', 'label' => 'XL']]],
                1,
            );
            self::fail('An unavailable option must not silently select another variant.');
        } catch (ProtocolException $error) {
            self::assertSame('selection_unavailable', $error->protocolCode);
            self::assertSame(200, $error->httpStatus);
        }
    }

    public function testPreferenceAllowsDroppingUnavailableSelection(): void
    {
        $result = $this->catalog()->execute(
            'product',
            [
                'id' => 'parent',
                'selected' => [['name' => 'Size', 'label' => 'XL']],
                'preferences' => ['Size'],
            ],
            1,
        );
        self::assertCount(2, $result['product']['variants']);
        self::assertSame([], $result['product']['selected']);
    }

    public function testDetailByVariantIdSelectsThatVariantAndKeepsEveryOptionValue(): void
    {
        $result = $this->catalog(variantId: 12)->execute('product', ['id' => self::MEDIUM], 1);
        self::assertSame([['name' => 'Size', 'label' => 'M']], $result['product']['selected']);
        self::assertSame([self::MEDIUM], array_column($result['product']['variants'], 'id'));
        self::assertSame(['S', 'M'], array_column($result['product']['options'][0]['values'], 'label'));
    }

    public function testDetailWithoutSelectionAnchorsTheFirstPurchasableVariant(): void
    {
        $result = $this->catalog(available: ['medium'])->execute('product', ['id' => 'parent'], 1);
        self::assertSame([['name' => 'Size', 'label' => 'M']], $result['product']['selected']);
    }

    public function testVariantIdentifierOverridesConflictingSelections(): void
    {
        $result = $this->catalog(variantId: 12)->execute('product', [
            'id' => self::MEDIUM,
            'selected' => [['name' => 'Size', 'label' => 'S']],
            'preferences' => ['Size'],
        ], 1);
        self::assertSame([['name' => 'Size', 'label' => 'M']], $result['product']['selected']);
        self::assertSame([self::MEDIUM], array_column($result['product']['variants'], 'id'));
    }

    public function testExplicitEmptySelectionClearsTheDefaultSelections(): void
    {
        $result = $this->catalog()->execute('product', ['id' => 'parent', 'selected' => []], 1);
        self::assertSame([], $result['product']['selected']);
        self::assertCount(2, $result['product']['variants']);
    }

    public function testRequestedVariantIsFirstWhenOtherVariantsShareItsOptions(): void
    {
        $result = $this->catalog(variantId: 12, sameOptions: true)
            ->execute('product', ['id' => self::MEDIUM], 1);
        self::assertSame([self::MEDIUM, self::SMALL], array_column($result['product']['variants'], 'id'));
    }

    public function testPriceFiltersDoNotRelaxAnExistingOptionSelection(): void
    {
        $result = $this->catalog()->execute('product', [
            'id' => 'parent',
            'selected' => [['name' => 'Size', 'label' => 'M']],
            'preferences' => ['Size'],
            'filters' => ['price' => ['max' => 3000]],
        ], 1);
        self::assertSame('error', $result['ucp']['status']);
        self::assertSame('not_found', $result['messages'][0]['code']);
        self::assertArrayNotHasKey('product', $result);
    }

    public function testUnrecognizedFiltersDoNotTurnAnEmptySearchIntoCatalogBrowsing(): void
    {
        $catalog = $this->catalog();
        $this->expectException(\Qoliber\Ucp\Model\RequestValidationException::class);
        $catalog->execute('search', ['filters' => ['unsupported' => true]], 1);
    }

    public function testDetailFeaturesAVariantThePriceFilterAllows(): void
    {
        // S (25.00) is purchasable and would be featured, but only M (40.00) is inside the filter.
        $result = $this->catalog()->execute(
            'product',
            ['id' => 'parent', 'filters' => ['price' => ['min' => 3000, 'max' => 5000]]],
            1,
        );
        self::assertSame([self::MEDIUM], array_column($result['product']['variants'], 'id'));
        self::assertSame([['name' => 'Size', 'label' => 'M']], $result['product']['selected']);
    }

    public function testPriceAndCategoryFiltersPreserveEligibleVariant(): void
    {
        $result = $this->catalog()->execute(
            'lookup',
            [
                'ids' => ['parent'],
                'filters' => ['price' => ['min' => 3000, 'max' => 5000], 'categories' => ['42']],
            ],
            1,
        );
        self::assertSame(self::MEDIUM, $result['products'][0]['variants'][0]['id']);
        self::assertSame('featured', $result['products'][0]['variants'][0]['inputs'][0]['match']);
    }

    public function testLookupFeaturesAPurchasableVariantBeforeAnUnavailableOne(): void
    {
        $result = $this->catalog(available: ['medium'])->execute('lookup', ['ids' => ['parent']], 1);
        self::assertSame(self::MEDIUM, $result['products'][0]['variants'][0]['id']);
        self::assertTrue($result['products'][0]['variants'][0]['availability']['available']);
        self::assertSame(['min' => 2500, 'max' => 4000], [
            'min' => $result['products'][0]['price_range']['min']['amount'],
            'max' => $result['products'][0]['price_range']['max']['amount'],
        ]);
    }

    public function testLookupByVariantIdReturnsThatVariantAsAnExactMatch(): void
    {
        $result = $this->catalog(variantId: 12)->execute('lookup', ['ids' => [self::MEDIUM]], 1);
        $variant = $result['products'][0]['variants'][0];
        self::assertSame(self::MEDIUM, $variant['id']);
        self::assertSame('exact', $variant['inputs'][0]['match']);
        self::assertFalse($variant['availability']['available']);
    }

    public function testLookupMatchesSkuCaseInsensitivelyAsExact(): void
    {
        $result = $this->catalog(available: ['small'])->execute('lookup', ['ids' => ['SMALL']], 1);
        self::assertSame('exact', $result['products'][0]['variants'][0]['inputs'][0]['match']);
    }

    public function testRejectedCategoryProducesCorrelatedMissingIdentifier(): void
    {
        $result = $this->catalog()->execute(
            'lookup',
            ['ids' => ['parent', 'parent'], 'filters' => ['categories' => ['99']]],
            1,
        );
        self::assertSame([], $result['products']);
        self::assertSame(
            [['type' => 'info', 'code' => 'not_found', 'content' => 'parent']],
            $result['messages'],
        );
    }

    public function testLookupDeduplicatesAliasesAndPreservesEveryDistinctInput(): void
    {
        $result = $this->catalog()->execute('lookup', ['ids' => ['parent', 'alias', 'parent']], 1);
        self::assertCount(1, $result['products']);
        self::assertSame(
            ['parent', 'alias'],
            array_column($result['products'][0]['variants'][0]['inputs'], 'id'),
        );
    }

    public function testOversizedProductIsReportedPerIdentifierWithoutFailingTheBatch(): void
    {
        $limit = new ProtocolException('catalog_complexity_limit', 'Too many variants.', 200);
        $result = $this->catalog(failure: $limit)->execute('lookup', ['ids' => ['parent']], 1);
        self::assertSame([], $result['products']);
        self::assertSame(
            [['type' => 'info', 'code' => 'catalog_complexity_limit', 'content' => 'parent']],
            $result['messages'],
        );
    }

    public function testUnexpectedProjectionFailureStillRestoresStoreEmulation(): void
    {
        $catalog = $this->catalog(failure: new \RuntimeException('Test failure'));
        $this->expectException(\RuntimeException::class);
        $catalog->execute('product', ['id' => 'parent'], 1);
    }

    public function testSearchReportsACandidateThatCannotFitAFreshRequestBudget(): void
    {
        $first = $this->createMock(Product::class);
        $first->method('getId')->willReturn(5);
        $second = $this->createMock(Product::class);
        $second->method('getId')->willReturn(6);
        $collection = $this->createMock(Collection::class);
        foreach ([
            'setStoreId', 'addStoreFilter', 'addAttributeToSelect', 'addWebsiteNamesToResult',
            'addAttributeToFilter', 'addFieldToFilter', 'setOrder', 'setPageSize', 'addUrlRewrite',
            'load', 'addTierPriceData',
        ] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getItems')->willReturn([5 => $first, 6 => $second]);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->method('create')->willReturn($collection);
        $projection = $this->createMock(CatalogProjection::class);
        $projection->method('resolve')->willReturnCallback(
            static fn(string $id): array => [
                'product' => str_ends_with($id, '/5') ? $first : $second,
                'variant_id' => null,
            ],
        );
        // The first candidate of a page sees an empty budget, so retrying it on the next page could never succeed.
        $projection->method('project')->willReturnCallback(
            static fn(Product $product): array => $product === $first
                ? throw new ProtocolException('catalog_request_limit', 'Too much work.', 200)
                : [
                    'id' => 'gid://qoliber/Product/6',
                    'categories' => [],
                    'variants' => [[
                        'id' => 'gid://qoliber/Variant/6',
                        'price' => ['amount' => 100, 'currency' => 'USD'],
                        'availability' => ['available' => true],
                    ]],
                ],
        );
        $result = $this->newCatalog($collections, $projection)->execute('search', ['query' => 'shoe'], 1);
        self::assertSame(['gid://qoliber/Product/6'], array_column($result['products'], 'id'));
        self::assertSame(
            [['type' => 'info', 'code' => 'catalog_request_limit', 'content' => 'gid://qoliber/Product/5']],
            $result['messages'],
        );
        self::assertSame(['has_next_page' => false], $result['pagination']);
    }

    /**
     * Build a catalog over one configurable with an available S (25.00) and an unavailable M (40.00).
     *
     * @param \Throwable|null $failure
     * @param list<string> $available
     * @param int|null $variantId
     * @param bool $sameOptions
     * @return Catalog
     */
    private function catalog(
        ?\Throwable $failure = null,
        array $available = ['small'],
        ?int $variantId = null,
        bool $sameOptions = false,
    ): Catalog {
        $product = $this->createMock(Product::class);
        $projection = $this->createMock(CatalogProjection::class);
        $projection->expects(self::exactly(2))->method('reset');
        $resolution = ['product' => $product, 'variant_id' => $variantId];
        $projection->method('resolve')->willReturn($resolution);
        $projection->method('resolveMany')->willReturnCallback(
            static fn(array $ids): array => array_fill_keys($ids, $resolution),
        );
        if ($failure !== null) {
            $projection->method('project')->willThrowException($failure);
        } else {
            $projection->method('project')->willReturn([
                'id' => 'gid://qoliber/Product/10',
                'categories' => [['value' => '42', 'taxonomy' => 'merchant']],
                'price_range' => [
                    'min' => ['amount' => 2500, 'currency' => 'USD'],
                    'max' => ['amount' => 4000, 'currency' => 'USD'],
                ],
                'variants' => [
                    [
                        'id' => self::SMALL,
                        'sku' => 'small',
                        'price' => ['amount' => 2500, 'currency' => 'USD'],
                        'availability' => ['available' => in_array('small', $available, true)],
                        'options' => [['name' => 'Size', 'label' => 'S']],
                    ],
                    [
                        'id' => self::MEDIUM,
                        'sku' => 'medium',
                        'price' => ['amount' => 4000, 'currency' => 'USD'],
                        'availability' => ['available' => in_array('medium', $available, true)],
                        'options' => [['name' => 'Size', 'label' => $sameOptions ? 'S' : 'M']],
                    ],
                ],
                'options' => [['name' => 'Size', 'values' => [['label' => 'S'], ['label' => 'M']]]],
            ]);
        }
        return $this->newCatalog($this->createMock(CollectionFactory::class), $projection);
    }

    /**
     * Build a catalog for store 1 in USD that must start and stop store emulation once.
     *
     * @param CollectionFactory $collections
     * @param CatalogProjection $projection
     * @return Catalog
     */
    private function newCatalog(CollectionFactory $collections, CatalogProjection $projection): Catalog
    {
        $store = $this->createMock(Store::class);
        $store->method('getDefaultCurrencyCode')->willReturn('USD');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $emulation = $this->createMock(Emulation::class);
        $emulation->expects(self::once())->method('startEnvironmentEmulation')->with(1, 'frontend', true);
        $emulation->expects(self::once())->method('stopEnvironmentEmulation');
        $policy = new GuestCatalogPolicy(
            $this->createStub(ModuleManager::class),
            $this->createStub(ScopeConfigInterface::class),
        );
        return new Catalog($collections, $stores, $emulation, $projection, new Cursor(), new Protocol(), $policy);
    }

    /**
     * Build a catalog over one configurable with the given variants: [id, amount, available, options].
     *
     * @param list<array{0:string,1:int,2:bool,3:list<array<string,string>>}> $rows
     * @return Catalog
     */
    private function catalogOver(array $rows): Catalog
    {
        $variants = [];
        $values = [];
        foreach ($rows as [$id, $amount, $available, $options]) {
            $variants[] = [
                'id' => $id,
                'sku' => $id,
                'price' => ['amount' => $amount, 'currency' => 'USD'],
                'availability' => ['available' => $available],
                'options' => $options,
            ];
            foreach ($options as $option) {
                $value = array_diff_key($option, ['name' => true]);
                $values[$option['name']][$option['id'] ?? $option['label']] = $value;
            }
        }
        $amounts = array_column(array_column($variants, 'price'), 'amount');
        $projection = $this->createMock(CatalogProjection::class);
        $projection->method('resolve')
            ->willReturn(['product' => $this->createMock(Product::class), 'variant_id' => null]);
        $projection->method('project')->willReturn([
            'id' => 'gid://qoliber/Product/10',
            'categories' => [],
            'price_range' => [
                'min' => ['amount' => min($amounts), 'currency' => 'USD'],
                'max' => ['amount' => max($amounts), 'currency' => 'USD'],
            ],
            'variants' => $variants,
            'options' => array_map(
                static fn(string $name, array $list): array => ['name' => $name, 'values' => array_values($list)],
                array_keys($values),
                array_values($values),
            ),
        ]);
        return $this->newCatalog($this->createMock(CollectionFactory::class), $projection);
    }

    /**
     * Expected option values for a label-only option: label => [exists, available].
     *
     * @param array<string,array{0:bool,1:bool}> $signals
     * @return list<array<string,mixed>>
     */
    private function signals(array $signals): array
    {
        $values = [];
        foreach ($signals as $label => [$exists, $available]) {
            $values[] = ['label' => (string) $label, 'exists' => $exists, 'available' => $available];
        }
        return $values;
    }

    public function testRestrictedGuestCatalogIsRefusedBeforeAnyCatalogWork(): void
    {
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->willReturnMap([['Magento_CatalogPermissions', true]]);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->with('catalog/magento_catalogpermissions/enabled', 'store', 1)->willReturn(true);
        $policy = new GuestCatalogPolicy(
            $modules,
            $config,
            ['Magento_CatalogPermissions' => 'catalog/magento_catalogpermissions/enabled'],
        );
        $projection = $this->createMock(CatalogProjection::class);
        $projection->expects(self::never())->method('reset');
        $projection->expects(self::never())->method('resolve');
        $emulation = $this->createMock(Emulation::class);
        $emulation->expects(self::never())->method('startEnvironmentEmulation');
        $catalog = new Catalog(
            $this->createMock(CollectionFactory::class),
            $this->createMock(StoreManagerInterface::class),
            $emulation,
            $projection,
            new Cursor(),
            new Protocol(),
            $policy,
        );
        $operations = ['search' => ['query' => 'x'], 'lookup' => ['ids' => ['x']], 'product' => ['id' => 'x']];
        foreach ($operations as $operation => $input) {
            try {
                $catalog->execute($operation, $input, 1);
                self::fail($operation . ' must not project a restricted guest catalog.');
            } catch (ProtocolException $error) {
                self::assertSame('catalog_restricted', $error->protocolCode);
                self::assertSame(404, $error->httpStatus);
            }
        }
    }

    public function testSelectedOptionMembersMayAppearInEitherOrder(): void
    {
        $ordered = $this->catalog()
            ->execute('product', ['id' => 'parent', 'selected' => [['name' => 'Size', 'label' => 'M']]], 1);
        $reversed = $this->catalog()
            ->execute('product', ['id' => 'parent', 'selected' => [['label' => 'M', 'name' => 'Size']]], 1);
        self::assertSame($ordered['product'], $reversed['product']);
        self::assertSame([['name' => 'Size', 'label' => 'M']], $reversed['product']['selected']);
    }

    public function testValueIdSelectsOneOfSeveralValuesSharingALabel(): void
    {
        $rows = [
            ['blue-a', 1000, true, [['name' => 'Color', 'id' => '10', 'label' => 'Blue']]],
            ['blue-b', 1000, false, [['name' => 'Color', 'id' => '11', 'label' => 'Blue']]],
            ['red', 1000, false, [['name' => 'Color', 'id' => '12', 'label' => 'Red']]],
        ];
        $byLabel = $this->catalogOver($rows)
            ->execute('product', ['id' => 'parent', 'selected' => [['name' => 'Color', 'label' => 'Blue']]], 1);
        $labelIds = array_column($byLabel['product']['variants'], 'id');
        sort($labelIds);
        self::assertSame(['blue-a', 'blue-b'], $labelIds);
        $byId = $this->catalogOver($rows)->execute(
            'product',
            ['id' => 'parent', 'selected' => [['label' => 'Blue', 'id' => '11', 'name' => 'Color']]],
            1,
        );
        self::assertSame(['blue-b'], array_column($byId['product']['variants'], 'id'));
        self::assertSame([['name' => 'Color', 'id' => '11', 'label' => 'Blue']], $byId['product']['selected']);
        self::assertSame([
            ['id' => '10', 'label' => 'Blue', 'exists' => true, 'available' => true],
            ['id' => '11', 'label' => 'Blue', 'exists' => true, 'available' => false],
            ['id' => '12', 'label' => 'Red', 'exists' => true, 'available' => false],
        ], $byId['product']['options'][0]['values']);
    }

    public function testTwoValuesForOneOptionMatchNoVariant(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('No variant matches');
        $this->catalog()->execute(
            'product',
            ['id' => 'parent', 'selected' => [['name' => 'Size', 'label' => 'S'], ['name' => 'Size', 'label' => 'M']]],
            1,
        );
    }

    public function testAvailabilitySignalsFollowPartialSelectionAcrossSeveralOptions(): void
    {
        $option = static fn(string $color, string $size): array => [
            ['name' => 'Color', 'label' => $color],
            ['name' => 'Size', 'label' => $size],
        ];
        $rows = [
            ['red-s', 1000, true, $option('Red', 'S')],
            ['red-m', 1000, false, $option('Red', 'M')],
            ['blue-s', 1000, false, $option('Blue', 'S')],
            ['blue-m', 1000, true, $option('Blue', 'M')],
            ['blue-l', 1000, true, $option('Blue', 'L')],
        ];
        $partial = $this->catalogOver($rows)
            ->execute('product', ['id' => 'parent', 'selected' => [['name' => 'Color', 'label' => 'Red']]], 1);
        $partialIds = array_column($partial['product']['variants'], 'id');
        sort($partialIds);
        self::assertSame(['red-m', 'red-s'], $partialIds);
        self::assertSame(
            $this->signals(['Red' => [true, true], 'Blue' => [true, true]]),
            $partial['product']['options'][0]['values'],
        );
        self::assertSame(
            $this->signals(['S' => [true, true], 'M' => [true, false], 'L' => [false, false]]),
            $partial['product']['options'][1]['values'],
        );

        $full = $this->catalogOver($rows)->execute(
            'product',
            [
                'id' => 'parent',
                'selected' => [['name' => 'Size', 'label' => 'M'], ['name' => 'Color', 'label' => 'Red']],
            ],
            1,
        );
        self::assertSame(['red-m'], array_column($full['product']['variants'], 'id'));
        self::assertSame(
            $this->signals(['Red' => [true, false], 'Blue' => [true, true]]),
            $full['product']['options'][0]['values'],
        );
        self::assertSame(
            $this->signals(['S' => [true, true], 'M' => [true, false], 'L' => [false, false]]),
            $full['product']['options'][1]['values'],
        );
    }
}
