<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Config as CatalogConfig;
use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute as CatalogAttribute;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\AreProductsSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Loads eligible catalog products and projects them into UCP product data for one request.
 */
class CatalogProjection
{
    public const SUPPORTED_TYPES = ['simple', 'virtual', 'downloadable', 'configurable'];
    public const VARIANT_LIMIT = 200;
    public const REQUEST_VARIANT_LIMIT = 1000;
    private const ATTRIBUTES = [
        'name', 'description', 'short_description', 'image', 'url_key', 'status', 'visibility',
        'price', 'special_price', 'special_from_date', 'special_to_date', 'tax_class_id',
    ];

    /** @var array<string, Product|null> */
    private array $loaded = [];
    /** @var array<string, array<string, mixed>|null> */
    private array $projected = [];
    /** @var array<int, int> */
    private array $stockIds = [];
    /** @var array<string, bool> */
    private array $availability = [];
    /** @var array<int|string, array<int|string, array{string, int}>> */
    private array $optionLabels = [];
    /** @var list<string>|null */
    private ?array $attributeCodes = null;
    /** @var int */
    private int $variantCount = 0;
    /** @var array<int, list<int>> */
    private array $parentIds = [];
    /** @var array<int, list<int>> */
    private array $childIds = [];
    /** @var array<string, list<string>> */
    private array $categories = [];

    /**
     * Initialize the catalog collaborators.
     *
     * @param StoreManagerInterface $stores
     * @param StockResolverInterface $stockResolver
     * @param AreProductsSalableInterface $salable
     * @param CollectionFactory $collections
     * @param CatalogConfig $catalogConfig
     * @param ResourceConnection $resource
     * @param ProductPricing $pricing
     * @param TableMaintainer $categoryIndex
     * @param MetadataPool $metadataPool
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stockResolver,
        private readonly AreProductsSalableInterface $salable,
        private readonly CollectionFactory $collections,
        private readonly CatalogConfig $catalogConfig,
        private readonly ResourceConnection $resource,
        private readonly ProductPricing $pricing,
        private readonly TableMaintainer $categoryIndex,
        private readonly MetadataPool $metadataPool,
    ) {
    }

    /**
     * Clear product projections, stock and option data between requests.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->loaded = $this->projected = $this->stockIds = $this->availability = $this->optionLabels = [];
        $this->parentIds = $this->childIds = $this->categories = [];
        $this->attributeCodes = null;
        $this->variantCount = 0;
        $this->pricing->reset();
    }

    /**
     * List the product attributes a projection reads.
     *
     * Storefront listing attributes keep price-related data from other modules; super attribute
     * codes let every child report its option values.
     *
     * @return list<string>
     */
    public function attributeCodes(): array
    {
        if ($this->attributeCodes === null) {
            $db = $this->resource->getConnection();
            $super = $db->fetchCol(
                $db->select()
                    ->distinct()
                    ->from(['super' => $this->resource->getTableName('catalog_product_super_attribute')], [])
                    ->join(
                        ['attribute' => $this->resource->getTableName('eav_attribute')],
                        'attribute.attribute_id = super.attribute_id',
                        ['attribute_code'],
                    ),
            );
            $this->attributeCodes = array_values(array_unique(array_map(
                'strval',
                [...self::ATTRIBUTES, ...$this->catalogConfig->getProductAttributes(), ...$super],
            )));
        }
        return $this->attributeCodes;
    }

    /**
     * Batch-load the requested identifiers and their pricing metadata.
     *
     * @param list<string> $identifiers
     * @param int $storeId
     * @param bool $withUrls
     * @return void
     */
    private function preload(array $identifiers, int $storeId, bool $withUrls = true): void
    {
        $ids = $skus = [];
        foreach ($identifiers as $identifier) {
            $key = $this->key($identifier, $storeId);
            if (array_key_exists($key, $this->loaded)) {
                continue;
            }
            $this->loaded[$key] = null;
            if (preg_match('#^gid://qoliber/(?:Product|Variant)/(\d+)$#D', $identifier, $match) === 1) {
                $ids[] = (int) $match[1];
            } else {
                $skus[] = $identifier;
            }
        }
        if ($ids === [] && $skus === []) {
            return;
        }
        $collection = $this->collections
            ->create()
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addAttributeToSelect($this->attributeCodes())
            ->addWebsiteNamesToResult();
        // Lookup and detail must keep unavailable products and variants to report availability.
        // Without this flag, CatalogInventory's frontend beforeLoad plugin (AddStockStatusToCollection)
        // hides them whenever the store does not display out-of-stock products.
        $collection->setFlag('has_stock_status_filter', true);
        $filters = [];
        if ($ids !== []) {
            $filters[] = ['attribute' => 'entity_id', 'in' => $ids];
        }
        if ($skus !== []) {
            $filters[] = ['attribute' => 'sku', 'in' => $skus];
        }
        $collection->addAttributeToFilter($filters);
        if ($withUrls) {
            $collection->addUrlRewrite();
        }
        $collection->load()->addTierPriceData();
        /** @var list<Product> $items */
        $items = array_values($collection->getItems());
        $this->rememberProducts($items, $storeId);
    }

    /**
     * Resolve many identifiers, loading every product and configurable parent in shared batches.
     *
     * @param list<string> $identifiers
     * @param int $storeId
     * @return array<string, array{product:Product,variant_id:int|null}|null>
     */
    public function resolveMany(array $identifiers, int $storeId): array
    {
        $this->preload($identifiers, $storeId);
        $children = [];
        foreach ($identifiers as $identifier) {
            $item = $this->load($identifier, $storeId);
            if ($item instanceof Product &&
                (int) $item->getVisibility() === 1 &&
                $this->eligible($item, $storeId, false)
            ) {
                $children[] = (int) $item->getId();
            }
        }
        $this->parents($children, $storeId);
        $resolved = [];
        foreach ($identifiers as $identifier) {
            $resolved[$identifier] = $this->resolve($identifier, $storeId);
        }
        return $resolved;
    }

    /**
     * Hydrate the variants of upcoming configurables in one batch, within the remaining request budget.
     *
     * This only warms the request cache: project() still reserves the budget and reports products
     * that are too large or no longer fit.
     *
     * @param list<Product> $products
     * @param int $storeId
     * @return void
     */
    public function prepare(array $products, int $storeId): void
    {
        $parents = [];
        foreach ($products as $product) {
            $id = (int) $product->getId();
            if ($product->getTypeId() === 'configurable' &&
                !array_key_exists($storeId . ':' . $id, $this->projected) &&
                $this->eligible($product, $storeId, true)
            ) {
                $parents[$id] = $id;
            }
        }
        $children = $this->children(array_values($parents));
        $budget = self::REQUEST_VARIANT_LIMIT - $this->variantCount;
        $identifiers = [];
        foreach ($parents as $parentId) {
            $count = count($children[$parentId]);
            if ($count > self::VARIANT_LIMIT || $count > $budget) {
                continue;
            }
            $budget -= $count;
            foreach ($children[$parentId] as $childId) {
                $identifiers[] = 'gid://qoliber/Variant/' . $childId;
            }
        }
        $this->preload($identifiers, $storeId, false);
    }

    /**
     * Select products in store categories, including anchor categories' subcategory products.
     *
     * Uses Magento's category product index, as storefront category pages do, so inactive
     * categories and categories outside the store's root never match.
     *
     * @param list<int> $categoryIds
     * @param int $storeId
     * @return Select
     */
    public function categoryFilter(array $categoryIds, int $storeId): Select
    {
        $db = $this->resource->getConnection();
        return $db->select()
            ->from($this->categoryIndex->getMainTable($storeId), ['product_id'])
            ->where('category_id IN (?)', $categoryIds)
            ->where('category_id != ?', $this->rootCategoryId($storeId));
    }

    /**
     * Reuse hydrated collection products within the current request.
     *
     * @param list<Product> $products
     * @param int $storeId
     * @return void
     */
    public function rememberProducts(array $products, int $storeId): void
    {
        foreach ($products as $product) {
            $this->loaded[$storeId . ':id:' . $product->getId()] = $product;
            $this->loaded[$this->key((string) $product->getSku(), $storeId)] = $product;
        }
        $this->pricing->prime($products, $storeId);
        $this->primeAvailability(
            array_map(static fn(Product $product): string => (string) $product->getSku(), $products),
            $storeId,
        );
        $this->primeCategories($products, $storeId);
    }

    /**
     * Build a store-scoped cache key for an identifier or SKU.
     *
     * SKUs are matched case-insensitively, as Magento's database collation does.
     *
     * @param string $identifier
     * @param int $storeId
     * @return string
     */
    private function key(string $identifier, int $storeId): string
    {
        return preg_match('#^gid://qoliber/(?:Product|Variant)/(\d+)$#D', $identifier, $match) === 1
            ? $storeId . ':id:' . (int) $match[1]
            : $storeId . ':sku:' . mb_strtolower($identifier, 'UTF-8');
    }

    /**
     * Load one identifier through the request-scoped product cache.
     *
     * @param string $identifier
     * @param int $storeId
     * @param bool $withUrls
     * @return Product|null
     */
    private function load(string $identifier, int $storeId, bool $withUrls = true): ?Product
    {
        $key = $this->key($identifier, $storeId);
        if (!array_key_exists($key, $this->loaded)) {
            $this->preload([$identifier], $storeId, $withUrls);
        }
        return $this->loaded[$key];
    }

    /**
     * Resolve public products and eligible configurable child variants.
     *
     * A child that is not visible on its own resolves only by Variant GID or SKU, through its eligible parent.
     *
     * @param string $identifier
     * @param int $storeId
     * @return array{product:Product,variant_id:int|null}|null
     */
    public function resolve(string $identifier, int $storeId): ?array
    {
        preg_match('#^gid://qoliber/(Product|Variant)/(\d+)$#D', $identifier, $matches);
        $kind = $matches[1] ?? null;
        $item = $this->load($identifier, $storeId);
        if (!($item instanceof Product) || !$this->eligible($item, $storeId, false)) {
            return null;
        }
        // A Product GID names a product visible on its own; a Variant GID names a standalone simple product or a
        // configurable child. The wrong kind of GID does not resolve; a SKU resolves either way.
        if ((int) $item->getVisibility() !== 1) {
            if ($kind === 'Variant' && $item->getTypeId() === 'configurable') {
                return null;
            }
            return [
                'product' => $item,
                'variant_id' => $kind === 'Variant' ? (int) $item->getId() : null,
            ];
        }
        if ($kind === 'Product') {
            return null;
        }
        foreach ($this->parents([(int) $item->getId()], $storeId)[(int) $item->getId()] as $parentId) {
            $parent = $this->load('gid://qoliber/Product/' . $parentId, $storeId);
            if ($parent instanceof Product && $this->eligible($parent, $storeId, true)) {
                return ['product' => $parent, 'variant_id' => (int) $item->getId()];
            }
        }
        return null;
    }

    /**
     * Check website assignment, status, visibility and supported product type.
     *
     * @param Product $product
     * @param int $storeId
     * @param bool $requireVisible
     * @return bool
     */
    private function eligible(Product $product, int $storeId, bool $requireVisible): bool
    {
        return (int) $product->getStatus() === 1 &&
            (!$requireVisible || in_array((int) $product->getVisibility(), [2, 3, 4], true)) &&
            in_array(
                (int) $this->stores->getStore($storeId)->getWebsiteId(),
                array_map('intval', $product->getWebsiteIds()),
                true,
            ) &&
            in_array($product->getTypeId(), self::SUPPORTED_TYPES, true);
    }

    /**
     * Project public product detail and guest prices for every eligible variant.
     *
     * Stock statuses are loaded in batches; both the parent and child must be salable.
     *
     * @param Product $product
     * @param int $storeId
     * @return array<string,mixed>|null
     * @throws ProtocolException When product or request variant limits are exceeded.
     */
    public function project(Product $product, int $storeId): ?array
    {
        $cacheKey = $storeId . ':' . $product->getId();
        if (array_key_exists($cacheKey, $this->projected)) {
            return $this->projected[$cacheKey];
        }
        if (!$this->eligible($product, $storeId, true)) {
            return $this->projected[$cacheKey] = null;
        }
        /** @var Store $store */
        $store = $this->stores->getStore($storeId);
        $currency = (string) $store->getDefaultCurrencyCode();
        // Agents receive the store's secure URLs, even when a request reached the endpoint over HTTP.
        $url = $product->getUrlModel()->getUrl(
            $product,
            ['_scope' => $storeId, '_ignore_category' => true, '_nosid' => true, '_forced_secure' => true],
        );
        [$children, $attributes] = $product->getTypeId() === 'configurable'
            ? $this->configurableChildren($product, $storeId)
            : [[$product], []];
        if ($product->getTypeId() !== 'configurable') {
            $this->reserveVariants(1);
        }
        $this->primeAvailability(
            array_map(static fn(Product $item): string => (string) $item->getSku(), [$product, ...$children]),
            $storeId,
        );
        $parentAvailable = $this->available((string) $product->getSku(), $storeId);
        $variants = [];
        $optionValues = [];
        foreach ($children as $child) {
            $options = [];
            $fragment = [];
            foreach ($attributes as $attribute) {
                $value = (string) $child->getData($attribute['code']);
                if (!isset($attribute['labels'][$value])) {
                    continue;
                }
                [$label, $position] = $attribute['labels'][$value];
                // The option ID keeps values apart when labels repeat; the label stays the display text.
                $options[] = ['name' => $attribute['name'], 'id' => $value, 'label' => $label];
                $optionValues[$attribute['name']][$value] = [(string) $label, $position];
                $fragment[$attribute['id']] = $value;
            }
            $variants[] = [
                'id' => 'gid://qoliber/Variant/' . $child->getId(),
                'sku' => (string) $child->getSku(),
                'title' => (string) $child->getName(),
                'description' => ['plain' => $this->description($child)],
                'url' => $url . ($fragment !== [] ? '#' . http_build_query($fragment) : ''),
                'price' => $this->pricing->price($child, $storeId),
                'availability' => [
                    'available' => $parentAvailable && $this->available((string) $child->getSku(), $storeId),
                ],
                'options' => $options,
            ];
        }
        if ($variants === []) {
            return $this->projected[$cacheKey] = null;
        }
        $amounts = array_column(array_column($variants, 'price'), 'amount');
        $options = [];
        foreach ($optionValues as $name => $values) {
            uasort($values, static fn(array $left, array $right): int => $left[1] <=> $right[1]);
            $options[] = [
                'name' => (string) $name,
                'values' => array_map(
                    static fn($id, array $value): array => ['id' => (string) $id, 'label' => $value[0]],
                    array_keys($values),
                    array_values($values),
                ),
            ];
        }
        $data = [
            'id' => 'gid://qoliber/Product/' . $product->getId(),
            'title' => (string) $product->getName(),
            'description' => ['plain' => $this->description($product)],
            'url' => $url,
            'price_range' => [
                'min' => ['amount' => min($amounts), 'currency' => $currency],
                'max' => ['amount' => max($amounts), 'currency' => $currency],
            ],
            'variants' => $variants,
            'options' => $options,
            'categories' => array_map(
                static fn(string $id): array => ['value' => $id, 'taxonomy' => 'merchant'],
                $this->categoryIds($product, $storeId),
            ),
        ];
        $image = $product->getData('image');
        if (is_string($image) && $image !== '' && $image !== 'no_selection') {
            $data['media'] = [
                [
                    'type' => 'image',
                    'url' =>
                        rtrim($store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA, true), '/') .
                        '/catalog/product/' .
                        ltrim($image, '/'),
                    'alt_text' => (string) $product->getName(),
                ],
            ];
        }
        return $this->projected[$cacheKey] = $data;
    }

    /**
     * Report whether a variant can be bought from the store's website stock.
     *
     * @param string $sku
     * @param int $storeId
     * @return bool
     */
    private function available(string $sku, int $storeId): bool
    {
        $this->primeAvailability([$sku], $storeId);
        return $this->availability[$this->key($sku, $storeId)];
    }

    /**
     * Resolve pending stock statuses in one MSI batch, including configurable parents.
     *
     * @param list<string> $skus
     * @param int $storeId
     * @return void
     */
    private function primeAvailability(array $skus, int $storeId): void
    {
        $pending = [];
        foreach ($skus as $sku) {
            $key = $this->key($sku, $storeId);
            if (!array_key_exists($key, $this->availability)) {
                $pending[$key] = $sku;
                // A missing MSI result must never advertise availability.
                $this->availability[$key] = false;
            }
        }
        if ($pending === []) {
            return;
        }
        $stockId = $this->stockId($storeId);
        foreach ($this->salable->execute(array_values($pending), $stockId) as $result) {
            $key = $this->key($result->getSku(), $storeId);
            if (isset($pending[$key]) && $result->getStockId() === $stockId) {
                $this->availability[$key] = $result->isSalable();
            }
        }
    }

    /**
     * Bound variant hydration and pricing across the whole request, before loading children.
     *
     * @param int $count
     * @return void
     * @throws ProtocolException When the remaining request budget cannot fit this product.
     */
    private function reserveVariants(int $count): void
    {
        if ($this->variantCount + $count > self::REQUEST_VARIANT_LIMIT) {
            throw new ProtocolException(
                'catalog_request_limit',
                'Catalog request exceeds the supported ' . self::REQUEST_VARIANT_LIMIT .
                    '-variant work limit. Split lookup identifiers into smaller batches.',
                200,
            );
        }
        $this->variantCount += $count;
    }

    /**
     * Load a configurable's eligible children and its option attributes.
     *
     * @param Product $product
     * @param int $storeId
     * @return array{
     *     list<Product>,
     *     list<array{name: string, code: string, id: string, labels: array<int|string, array{string, int}>}>
     * }
     * @throws ProtocolException When the product has more variants than the supported limit.
     */
    private function configurableChildren(Product $product, int $storeId): array
    {
        $ids = $this->children([(int) $product->getId()])[(int) $product->getId()];
        if (count($ids) > self::VARIANT_LIMIT) {
            throw new ProtocolException(
                'catalog_complexity_limit',
                'Product exceeds the supported ' . self::VARIANT_LIMIT . '-variant detail limit.',
                200,
            );
        }
        $this->reserveVariants(count($ids));
        $identifiers = array_map(static fn($id) => 'gid://qoliber/Variant/' . $id, $ids);
        $this->preload($identifiers, $storeId, false);
        $children = [];
        foreach ($identifiers as $identifier) {
            $child = $this->load($identifier, $storeId, false);
            if ($child instanceof Product && $this->eligible($child, $storeId, false)) {
                $children[] = $child;
            }
        }
        $attributes = [];
        $type = $product->getTypeInstance();
        if ($type instanceof ConfigurableType) {
            foreach ($type->getConfigurableAttributes($product) as $attribute) {
                $eav = $attribute->getProductAttribute();
                if ($eav instanceof CatalogAttribute) {
                    $attributes[] = [
                        'name' => (string) $attribute->getLabel(),
                        'code' => (string) $eav->getAttributeCode(),
                        'id' => (string) $eav->getAttributeId(),
                        'labels' => $this->optionLabels($eav),
                    ];
                }
            }
        }
        return [$children, $attributes];
    }

    /**
     * Map an attribute's option IDs to store labels and sort positions, once per request.
     *
     * @param CatalogAttribute $attribute
     * @return array<int|string, array{string, int}>
     */
    private function optionLabels(CatalogAttribute $attribute): array
    {
        $id = (string) $attribute->getAttributeId();
        if (!isset($this->optionLabels[$id])) {
            $labels = [];
            foreach (array_values($attribute->getSource()->getAllOptions()) as $position => $option) {
                $value = $option['value'] ?? null;
                $label = $option['label'] ?? null;
                // The empty placeholder option must never label a child without a value.
                if ((is_string($value) || is_int($value)) && (string) $value !== '' &&
                    (is_string($label) || $label instanceof \Stringable)
                ) {
                    $labels[(string) $value] = [(string) $label, $position];
                }
            }
            $this->optionLabels[$id] = $labels;
        }
        return $this->optionLabels[$id];
    }

    /**
     * Map invisible children to their configurable parents in one query, then load those parents together.
     *
     * @param list<int> $childIds
     * @param int $storeId
     * @return array<int, list<int>> Parent IDs in ascending order, keyed by child ID.
     */
    private function parents(array $childIds, int $storeId): array
    {
        $pending = array_values(array_diff($childIds, array_keys($this->parentIds)));
        if ($pending !== []) {
            foreach ($pending as $childId) {
                $this->parentIds[$childId] = [];
            }
            $db = $this->resource->getConnection();
            $rows = $db->fetchAll(
                $db->select()
                    ->from(
                        ['link' => $this->resource->getTableName('catalog_product_super_link')],
                        ['child_id' => 'product_id'],
                    )
                    ->join(
                        ['parent' => $this->resource->getTableName('catalog_product_entity')],
                        'parent.' . $this->linkField() . ' = link.parent_id',
                        ['parent_id' => 'entity_id'],
                    )
                    ->where('link.product_id IN (?)', $pending)
                    ->order(['link.product_id', 'parent.entity_id']),
            );
            foreach ($rows as $row) {
                $this->parentIds[(int) $row['child_id']][] = (int) $row['parent_id'];
            }
        }
        $parents = array_intersect_key($this->parentIds, array_flip($childIds));
        $identifiers = [];
        foreach ($parents as $parentIds) {
            foreach ($parentIds as $parentId) {
                $identifiers[] = 'gid://qoliber/Product/' . $parentId;
            }
        }
        $this->preload($identifiers, $storeId);
        return $parents;
    }

    /**
     * List each configurable's linked children in one query, as Magento's getChildrenIds() does.
     *
     * @param list<int> $parentIds
     * @return array<int, list<int>> Child IDs in link order, keyed by parent ID.
     */
    private function children(array $parentIds): array
    {
        $pending = array_values(array_diff($parentIds, array_keys($this->childIds)));
        if ($pending !== []) {
            foreach ($pending as $parentId) {
                $this->childIds[$parentId] = [];
            }
            $db = $this->resource->getConnection();
            $entities = $this->resource->getTableName('catalog_product_entity');
            $rows = $db->fetchAll(
                $db->select()
                    ->from(
                        ['link' => $this->resource->getTableName('catalog_product_super_link')],
                        ['child_id' => 'product_id'],
                    )
                    ->join(
                        ['parent' => $entities],
                        'parent.' . $this->linkField() . ' = link.parent_id',
                        ['parent_id' => 'entity_id'],
                    )
                    // Children with required custom options are not variants, as in Magento's own query.
                    ->join(
                        ['child' => $entities],
                        'child.entity_id = link.product_id AND child.required_options = 0',
                        [],
                    )
                    ->where('parent.entity_id IN (?)', $pending)
                    ->order(['parent.entity_id', 'link.link_id']),
            );
            foreach ($rows as $row) {
                $this->childIds[(int) $row['parent_id']][] = (int) $row['child_id'];
            }
        }
        return array_intersect_key($this->childIds, array_flip($parentIds));
    }

    /**
     * Load the store categories of many products from the category product index in one query.
     *
     * @param list<Product> $products
     * @param int $storeId
     * @return void
     */
    private function primeCategories(array $products, int $storeId): void
    {
        $pending = [];
        foreach ($products as $product) {
            $key = $storeId . ':' . $product->getId();
            if (!isset($this->categories[$key])) {
                $this->categories[$key] = [];
                $pending[] = (int) $product->getId();
            }
        }
        if ($pending === []) {
            return;
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()
                ->from($this->categoryIndex->getMainTable($storeId), ['product_id', 'category_id'])
                ->where('product_id IN (?)', $pending)
                // Every product belongs to the store root, so it carries no information.
                ->where('category_id != ?', $this->rootCategoryId($storeId))
                ->order(['product_id', 'category_id']),
        );
        foreach ($rows as $row) {
            $this->categories[$storeId . ':' . $row['product_id']][] = (string) $row['category_id'];
        }
    }

    /**
     * Return a product's store categories, including anchor categories above its own.
     *
     * @param Product $product
     * @param int $storeId
     * @return list<string>
     */
    private function categoryIds(Product $product, int $storeId): array
    {
        $this->primeCategories([$product], $storeId);
        return $this->categories[$storeId . ':' . $product->getId()];
    }

    /**
     * Read the root category of a store's catalog.
     *
     * @param int $storeId
     * @return int
     */
    private function rootCategoryId(int $storeId): int
    {
        /** @var Store $store */
        $store = $this->stores->getStore($storeId);
        return (int) $store->getRootCategoryId();
    }

    /**
     * Read the product link column, which differs from entity_id when content staging is installed.
     *
     * @return string
     */
    private function linkField(): string
    {
        return $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
    }

    /**
     * Resolve the website stock used for availability, once per store.
     *
     * @param int $storeId
     * @return int
     */
    private function stockId(int $storeId): int
    {
        if (!isset($this->stockIds[$storeId])) {
            /** @var Store $store */
            $store = $this->stores->getStore($storeId);
            /** @var \Magento\Store\Model\Website $website */
            $website = $store->getWebsite();
            $this->stockIds[$storeId] = (int) $this->stockResolver
                ->execute(SalesChannelInterface::TYPE_WEBSITE, (string) $website->getCode())
                ->getStockId();
        }
        return $this->stockIds[$storeId];
    }

    /**
     * Return plain catalog description text without storefront markup.
     *
     * Page Builder style blocks and CMS directives are removed, and block elements keep a space
     * between them. The short description is used when the description has no text.
     *
     * @param Product $product
     * @return string
     */
    private function description(Product $product): string
    {
        $text = $this->plainText((string) $product->getData('description'));
        return $text !== '' ? $text : $this->plainText((string) $product->getData('short_description'));
    }

    /**
     * Convert catalog HTML to readable plain text.
     *
     * @param string $html
     * @return string
     */
    private function plainText(string $html): string
    {
        $html = (string) preg_replace('#<(style|script)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('/\{\{.*?\}\}/s', ' ', $html);
        $html = (string) preg_replace(
            '#<(?:br|/?(?:p|div|li|ul|ol|h[1-6]|tr|td|th|table|section|article|figure|blockquote))\b[^>]*>#i',
            ' ',
            $html,
        );
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Produce plain catalog text after removing tags.
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) (preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text)));
    }
}
