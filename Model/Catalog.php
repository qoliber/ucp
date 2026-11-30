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

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Runs UCP catalog search, lookup and product detail against the public store catalog.
 */
class Catalog
{
    private const SCAN_LIMIT = 200;

    /**
     * Initialize the catalog collaborators.
     *
     * @param CollectionFactory $collections
     * @param StoreManagerInterface $stores
     * @param Emulation $emulation
     * @param CatalogProjection $projection
     * @param Cursor $cursor
     * @param Protocol $protocol
     * @param GuestCatalogPolicy $policy
     */
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly CatalogProjection $projection,
        private readonly Cursor $cursor,
        private readonly Protocol $protocol,
        private readonly GuestCatalogPolicy $policy,
    ) {
    }

    /**
     * Execute one public catalog read in the requested store environment.
     *
     * @param string $operation
     * @param array<string,mixed> $input
     * @param int $storeId
     * @return array<string,mixed>
     */
    public function execute(string $operation, array $input, int $storeId): array
    {
        $this->policy->assertPublic($storeId);
        $this->emulation->startEnvironmentEmulation(
            $storeId,
            \Magento\Framework\App\Area::AREA_FRONTEND,
            true,
        );
        $this->projection->reset();
        try {
            return match ($operation) {
                'search' => $this->search($input, $storeId),
                'lookup' => $this->lookup($input, $storeId),
                'product' => $this->detail($input, $storeId),
                default => throw new \InvalidArgumentException('Unknown catalog operation.'),
            };
        } finally {
            $this->projection->reset();
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * Project a bounded page of matching public catalog products.
     *
     * @param array<string,mixed> $input
     * @param int $storeId
     * @return array<string,mixed>
     */
    private function search(array $input, int $storeId): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        $filters = $input['filters'] ?? [];
        $hasFilters = isset($filters['categories']) ||
            isset($filters['price']['min']) || isset($filters['price']['max']);
        if ($query === '' && !$hasFilters) {
            throw new RequestValidationException('Search requires query text or filters.');
        }
        $this->currency($input, $storeId);
        $limit = $input['pagination']['limit'] ?? 10;
        $scan = min(self::SCAN_LIMIT, $limit * 4);
        $criteria = $this->searchCriteria($query, $filters, $storeId);
        $after = isset($input['pagination']['cursor'])
            ? $this->cursor->decode($input['pagination']['cursor'], $storeId, $criteria)
            : 0;
        /** @var \Magento\Catalog\Model\ResourceModel\Product\Collection $collection */
        $collection = $this->collections->create();
        $collection
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addAttributeToSelect($this->projection->attributeCodes())
            ->addWebsiteNamesToResult()
            ->addAttributeToFilter('status', ['eq' => 1])
            // Text search shows what storefront search shows; filter-only browsing what category pages show.
            ->addAttributeToFilter('visibility', ['in' => $query !== '' ? [3, 4] : [2, 4]])
            ->addAttributeToFilter('type_id', ['in' => CatalogProjection::SUPPORTED_TYPES])
            ->addFieldToFilter('entity_id', ['gt' => $after])
            ->setOrder('entity_id', 'ASC')
            ->setPageSize($scan + 1);
        if (isset($filters['categories'])) {
            $categories = array_values(array_map('intval', preg_grep('/^\d+$/D', $filters['categories']) ?: ['0']));
            $collection->getSelect()->where(
                $collection->getConnection()->prepareSqlCondition(
                    'e.entity_id',
                    ['in' => $this->projection->categoryFilter($categories, $storeId)],
                ),
            );
        }
        if ($query !== '') {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Escape only SQL LIKE wildcard characters.
            $escaped = addcslashes($query, '%_\\');
            $collection->addAttributeToFilter([
                ['attribute' => 'name', 'like' => '%' . $escaped . '%'],
                ['attribute' => 'sku', 'like' => '%' . $escaped . '%'],
            ]);
        }
        $collection->addUrlRewrite();
        $collection->load()->addTierPriceData();
        /** @var list<Product> $items */
        $items = array_values($collection->getItems());
        $this->projection->rememberProducts($items, $storeId);
        $products = $messages = [];
        $last = $after;
        $hasNext = false;
        $prepared = 0;
        foreach ($items as $index => $item) {
            if (count($products) >= $limit || $index >= $scan) {
                $hasNext = true;
                break;
            }
            if ($index >= $prepared) {
                // Hydrate variants for as many candidates as the page still needs, in one batch.
                $prepared = min($scan, $index + $limit - count($products));
                $this->projection->prepare(array_slice($items, $index, $prepared - $index), $storeId);
            }
            $previous = $last;
            $last = (int) $item->getId();
            $id = 'gid://qoliber/Product/' . $last;
            $resolved = $this->projection->resolve($id, $storeId);
            try {
                $data = $resolved === null ? null : $this->projection->project($resolved['product'], $storeId);
            } catch (ProtocolException $error) {
                if ($error->protocolCode === 'catalog_request_limit' && $previous !== $after) {
                    // Retry this candidate on the next page with a fresh request budget.
                    $last = $previous;
                    $hasNext = true;
                    break;
                }
                // An oversized configurable, or one too large for even a fresh budget, is reported and
                // skipped; the cursor still moves past it, so pagination always makes progress.
                $messages[] = $this->complexityMessage($error, $id);
                continue;
            }
            if ($data !== null && $this->filter($data, $filters)) {
                $data['variants'] = [$this->featured($data['variants'])];
                $products[] = $data;
            }
        }
        $pagination = ['has_next_page' => $hasNext];
        if ($hasNext) {
            $pagination['cursor'] = $this->cursor->encode($last, $storeId, $criteria);
        }
        $result = [
            'ucp' => $this->protocol->metadata(Protocol::SEARCH),
            'products' => $products,
            'pagination' => $pagination,
        ];
        if ($messages !== []) {
            $result['messages'] = $messages;
        }
        return $result;
    }

    /**
     * Resolve requested identifiers and preserve variant input correlation.
     *
     * @param array<string,mixed> $input
     * @param int $storeId
     * @return array<string,mixed>
     */
    private function lookup(array $input, int $storeId): array
    {
        if (!isset($input['ids']) || $input['ids'] === []) {
            throw new RequestValidationException('Lookup requires a nonempty ids array.');
        }
        $this->currency($input, $storeId);
        $products = $variants = $messages = [];
        $ids = array_values(array_unique($input['ids']));
        $resolutions = $this->projection->resolveMany($ids, $storeId);
        $this->projection->prepare(array_column(array_filter($resolutions), 'product'), $storeId);
        foreach ($ids as $id) {
            $resolved = $resolutions[$id];
            try {
                $data = $resolved === null ? null : $this->projection->project($resolved['product'], $storeId);
            } catch (ProtocolException $error) {
                $messages[] = $this->complexityMessage($error, $id);
                continue;
            }
            $variant = $data !== null && $this->filter($data, $input['filters'] ?? [])
                ? $this->requested($data['variants'], $resolved['variant_id'] ?? null)
                : null;
            if ($variant === null) {
                $messages[] = ['type' => 'info', 'code' => 'not_found', 'content' => $id];
                continue;
            }
            $exact = ($resolved['variant_id'] ?? null) !== null ||
                mb_strtolower($id, 'UTF-8') === mb_strtolower($variant['sku'], 'UTF-8');
            $correlation = ['id' => $id, 'match' => $exact ? 'exact' : 'featured'];
            $key = (string) $data['id'];
            $products[$key] ??= $data;
            $variant['inputs'] = [...($variants[$key][$variant['id']]['inputs'] ?? []), $correlation];
            $variants[$key][$variant['id']] = $variant;
        }
        $result = [];
        foreach ($products as $key => $product) {
            $product['variants'] = array_values($variants[$key]);
            $result[] = $product;
        }
        return [
            'ucp' => $this->protocol->metadata(Protocol::LOOKUP),
            'products' => $result,
            'messages' => $messages,
        ];
    }

    /**
     * Project product detail with the requested option selection.
     *
     * @param array<string,mixed> $input
     * @param int $storeId
     * @return array<string,mixed>
     */
    private function detail(array $input, int $storeId): array
    {
        if (!isset($input['id'])) {
            throw new RequestValidationException('Product detail requires id.');
        }
        $this->currency($input, $storeId);
        $resolved = $this->projection->resolve($input['id'], $storeId);
        $data = $resolved === null ? null : $this->projection->project($resolved['product'], $storeId);
        $variantId = $resolved['variant_id'] ?? null;
        $requested = $data !== null
            ? $this->requested($this->defaultCandidates($data, $input, $variantId), $variantId)
            : null;
        if ($data === null || $requested === null) {
            return $this->notFound();
        }
        if (($data['options'] ?? []) !== []) {
            // A variant ID fixes the selection; an explicitly empty selection clears product defaults.
            $selections = $variantId !== null ? $requested['options'] : ($input['selected'] ?? $requested['options']);
            $data = $this->select(
                $data,
                $selections,
                $variantId !== null ? [] : ($input['preferences'] ?? []),
            );
        }
        // Filters narrow the effective selection and must never cause an otherwise valid option to relax.
        if (!$this->filter($data, $input['filters'] ?? [])) {
            return $this->notFound();
        }
        if ($variantId !== null) {
            $id = $requested['id'];
            usort(
                $data['variants'],
                static fn(array $left, array $right): int =>
                    ($left['id'] !== $id) <=> ($right['id'] !== $id),
            );
            if ($data['variants'][0]['id'] !== $id) {
                return $this->notFound();
            }
        }
        return ['ucp' => $this->protocol->metadata(Protocol::LOOKUP), 'product' => $data];
    }

    /**
     * List the variants a default selection may come from.
     *
     * A variant ID or an explicit selection is applied before filters. Without either, the
     * featured variant must be one the filters allow, or a matching product would be reported missing.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $input
     * @param int|null $variantId
     * @return list<array<string,mixed>>
     */
    private function defaultCandidates(array $data, array $input, ?int $variantId): array
    {
        if ($variantId !== null || array_key_exists('selected', $input)) {
            return $data['variants'];
        }
        return $this->filter($data, $input['filters'] ?? []) ? $data['variants'] : [];
    }

    /**
     * Report a missing or filtered-out product through the business error envelope.
     *
     * @return array<string,mixed>
     */
    private function notFound(): array
    {
        return [
            'ucp' => $this->protocol->metadata(Protocol::LOOKUP, false),
            'messages' => [[
                'type' => 'error',
                'code' => 'not_found',
                'content' => 'Product not found.',
                'severity' => 'unrecoverable',
            ]],
        ];
    }

    /**
     * Report product or request variant limits for one identifier, rethrowing other failures.
     *
     * @param ProtocolException $error
     * @param string $id
     * @return array{type: string, code: string, content: string}
     * @throws ProtocolException When the failure is not the variant limit.
     */
    private function complexityMessage(ProtocolException $error, string $id): array
    {
        if (!in_array($error->protocolCode, ['catalog_complexity_limit', 'catalog_request_limit'], true)) {
            throw $error;
        }
        return ['type' => 'info', 'code' => $error->protocolCode, 'content' => $id];
    }

    /**
     * Pick the requested variant, or the featured one when a product identifier was requested.
     *
     * @param list<array<string,mixed>> $variants
     * @param int|null $variantId
     * @return array<string,mixed>|null
     */
    private function requested(array $variants, ?int $variantId): ?array
    {
        if ($variantId === null) {
            return $variants === [] ? null : $this->featured($variants);
        }
        foreach ($variants as $variant) {
            if ($variant['id'] === 'gid://qoliber/Variant/' . $variantId) {
                return $variant;
            }
        }
        return null;
    }

    /**
     * Feature the first purchasable variant, or the first variant when none can be bought.
     *
     * @param list<array<string,mixed>> $variants
     * @return array<string,mixed>
     */
    private function featured(array $variants): array
    {
        foreach ($variants as $variant) {
            if ($variant['availability']['available']) {
                return $variant;
            }
        }
        return $variants[0];
    }

    /**
     * Bind cursors to effective filters, independent of JSON key order and category OR order.
     *
     * @param string $query
     * @param array<string,mixed> $filters
     * @param int $storeId
     * @return string
     */
    private function searchCriteria(string $query, array $filters, int $storeId): string
    {
        $normalized = [];
        if (isset($filters['categories'])) {
            $categories = array_values(array_unique($filters['categories']));
            sort($categories, SORT_STRING);
            $normalized['categories'] = $categories;
        }
        if (isset($filters['price'])) {
            $normalized['price'] = [
                'min' => $filters['price']['min'] ?? 0,
                'max' => $filters['price']['max'] ?? PHP_INT_MAX,
            ];
        }
        return (string) json_encode(
            ['query' => $query, 'filters' => $normalized, 'currency' => $this->defaultCurrency($storeId)],
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Apply selected options and report compatible purchasable variants.
     *
     * A selection matches a variant option of the same name by its option value id when both carry one, and by
     * label otherwise, so values that share a label stay apart and JSON member order never matters.
     *
     * @param array<string,mixed> $data
     * @param list<array<string,string>> $selected name, optional id, label
     * @param list<string> $preferences
     * @return array<string,mixed>
     */
    private function select(array $data, array $selected, array $preferences): array
    {
        $all = $data['variants'];
        $memberships = array_map(fn(array $variant): array => $this->membership($variant['options']), $all);
        $selected = array_map(
            static fn(array $selection): array => ['name' => (string) $selection['name']]
                + (isset($selection['id']) ? ['id' => (string) $selection['id']] : [])
                + ['label' => (string) $selection['label']],
            $selected,
        );
        while (true) {
            $matching = $this->matching($memberships, $selected);
            if ($matching !== [] || $preferences === []) {
                break;
            }
            $drop = array_pop($preferences);
            $selected = array_values(
                array_filter($selected, static fn(array $selection): bool => $selection['name'] !== $drop),
            );
        }
        if ($matching === []) {
            throw new ProtocolException(
                'selection_unavailable',
                'No variant matches the requested option selections.',
                200,
            );
        }
        foreach ($data['options'] as &$option) {
            $name = $option['name'];
            $others = array_values(
                array_filter($selected, static fn(array $selection): bool => $selection['name'] !== $name),
            );
            $signals = [];
            foreach ($this->matching($memberships, $others) as $index) {
                foreach ($memberships[$index][$name] ?? [] as $member) {
                    $key = $this->valueKey($member);
                    $signals[$key] = ($signals[$key] ?? false) || (bool) $all[$index]['availability']['available'];
                }
            }
            foreach ($option['values'] as &$value) {
                $key = $this->valueKey($value);
                $value['exists'] = isset($signals[$key]);
                $value['available'] = $signals[$key] ?? false;
            }
            unset($value);
        }
        unset($option);
        $data['selected'] = $selected;
        $data['variants'] = array_map(static fn(int $index): array => $all[$index], $matching);
        return $data;
    }

    /**
     * Group a variant's options by option name.
     *
     * @param list<array<string,mixed>> $options
     * @return array<string,list<array<string,mixed>>>
     */
    private function membership(array $options): array
    {
        $membership = [];
        foreach ($options as $option) {
            $membership[(string) $option['name']][] = $option;
        }
        return $membership;
    }

    /**
     * List the indexes of the variants whose options satisfy every selection.
     *
     * @param array<int,array<string,list<array<string,mixed>>>> $memberships
     * @param list<array<string,string>> $selected
     * @return list<int>
     */
    private function matching(array $memberships, array $selected): array
    {
        $indexes = [];
        foreach ($memberships as $index => $membership) {
            foreach ($selected as $selection) {
                $found = false;
                foreach ($membership[$selection['name']] ?? [] as $option) {
                    $found = isset($selection['id'], $option['id'])
                        ? $selection['id'] === (string) $option['id']
                        : $selection['label'] === (string) $option['label'];
                    if ($found) {
                        break;
                    }
                }
                if (!$found) {
                    continue 2;
                }
            }
            $indexes[] = $index;
        }
        return $indexes;
    }

    /**
     * Identify an option value by its id when it has one, by its label otherwise.
     *
     * @param array<string,mixed> $value
     * @return string
     */
    private function valueKey(array $value): string
    {
        return isset($value['id']) ? 'id:' . $value['id'] : 'label:' . $value['label'];
    }

    /**
     * Apply category and price filters to projected product data.
     *
     * @param array<string,mixed> $product
     * @param array<string,mixed> $filters
     * @return bool
     */
    private function filter(array &$product, array $filters): bool
    {
        if (isset($filters['categories']) &&
            array_intersect($filters['categories'], array_column($product['categories'], 'value')) === []
        ) {
            return false;
        }
        if (isset($filters['price'])) {
            $min = $filters['price']['min'] ?? 0;
            $max = $filters['price']['max'] ?? PHP_INT_MAX;
            $product['variants'] = array_values(
                array_filter(
                    $product['variants'],
                    static fn(array $v): bool => $v['price']['amount'] >= $min &&
                        $v['price']['amount'] <= $max,
                ),
            );
            if ($product['variants'] === []) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve the store default presentment currency.
     *
     * @param int $storeId
     * @return string
     */
    private function defaultCurrency(int $storeId): string
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore($storeId);
        return (string) $store->getDefaultCurrencyCode();
    }

    /**
     * Reject a request for a currency outside the selected store market.
     *
     * @param array<string,mixed> $input
     * @param int $storeId
     * @return void
     */
    private function currency(array $input, int $storeId): void
    {
        // Market comes from the store endpoint. Arbitrary buyer signals do not change merchant pricing.
        $currency = $input['context']['currency'] ?? null;
        if ($currency !== null && $currency !== $this->defaultCurrency($storeId)) {
            throw new RequestValidationException('Use the store endpoint matching the requested currency.');
        }
    }
}
