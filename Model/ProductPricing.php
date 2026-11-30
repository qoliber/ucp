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

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\CatalogRule\Observer\RulePricesStorage;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\AddressFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Public guest unit prices in the store's presentment currency, with default-destination tax.
 */
class ProductPricing
{
    /** @var array<int, array{address: Address, class: int, include: bool}> */
    private array $taxContexts = [];
    /** @var array<string,true> */
    private array $primed = [];

    /**
     * Initialize the pricing collaborators.
     *
     * @param CatalogHelper $catalogHelper
     * @param PriceCurrencyInterface $priceCurrency
     * @param ScopeConfigInterface $config
     * @param StoreManagerInterface $stores
     * @param AddressFactory $addresses
     * @param Rule $rules
     * @param RulePricesStorage $rulePrices
     * @param TimezoneInterface $timezone
     * @param GroupManagementInterface $groups
     * @param Money $money
     * @param FixedProductTax $fixedTax
     */
    public function __construct(
        private readonly CatalogHelper $catalogHelper,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly AddressFactory $addresses,
        private readonly Rule $rules,
        private readonly RulePricesStorage $rulePrices,
        private readonly TimezoneInterface $timezone,
        private readonly GroupManagementInterface $groups,
        private readonly Money $money,
        private readonly FixedProductTax $fixedTax,
    ) {
    }

    /**
     * Forget tax settings and primed prices so each request reads current configuration and rules.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->taxContexts = $this->primed = [];
        $this->fixedTax->reset();
    }

    /**
     * Load guest catalog rule prices and FPT assignments for many products with one query each.
     *
     * Magento's final-price observer caches rule prices under this key, so getFinalPrice()
     * reuses the batch instead of querying once per product. A changed key only costs queries.
     *
     * @param list<Product> $products
     * @param int $storeId
     * @return void
     */
    public function prime(array $products, int $storeId): void
    {
        $this->fixedTax->prime(
            array_map(static fn(Product $product): int => (int) $product->getId(), $products),
            $storeId,
        );
        $date = $this->timezone->scopeDate($storeId);
        $websiteId = (int) $this->stores->getStore($storeId)->getWebsiteId();
        $prefix = $date->format('Y-m-d H:i:s') . '|' . $websiteId . '|0|';
        $pending = [];
        foreach ($products as $product) {
            $id = (string) $product->getId();
            if (!isset($this->primed[$prefix . $id])) {
                $pending[$id] = $id;
            }
        }
        if ($pending === []) {
            return;
        }
        $pending = array_values($pending);
        $prices = $this->rules->getRulePrices($date, $websiteId, 0, $pending);
        foreach ($pending as $id) {
            $this->rulePrices->setRulePrice($prefix . $id, $prices[$id] ?? false);
            $this->primed[$prefix . $id] = true;
        }
    }

    /**
     * Price one purchasable product for a guest, as the storefront shows it.
     *
     * @param Product $product
     * @param int $storeId
     * @return array{amount:int,currency:string}
     */
    public function price(Product $product, int $storeId): array
    {
        /** @var Store $store */
        $store = $this->stores->getStore($storeId);
        $currency = (string) $store->getDefaultCurrencyCode();
        $tax = $this->taxContext($storeId);
        $product->setCustomerGroupId(0)->unsetData('final_price')->unsetData('calculated_final_price');
        $amount = (float) $this->catalogHelper->getTaxPrice(
            $product,
            (float) $product->getFinalPrice(1),
            $tax['include'],
            $tax['address'],
            $tax['address'],
            $tax['class'],
            $storeId,
            null,
            false,
        );
        $amount += $this->fixedTax->amount($product, $storeId, $tax['address'], $tax['class'], $tax['include']);
        return $this->money->price((float) $this->priceCurrency->convert($amount, $store, $currency), $currency);
    }

    /**
     * Build the default tax destination and display mode once per store.
     *
     * @param int $storeId
     * @return array{address: Address, class: int, include: bool}
     */
    private function taxContext(int $storeId): array
    {
        if (isset($this->taxContexts[$storeId])) {
            return $this->taxContexts[$storeId];
        }
        $value = fn(string $path): mixed => $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        $country = $value('tax/defaults/country');
        $address = $this->addresses->create();
        $address->setCountryId(
            (string) ($country !== null && $country !== '' ? $country : $value('general/country/default')),
        );
        $address->setRegionId((int) $value('tax/defaults/region'));
        $address->setPostcode((string) $value('tax/defaults/postcode'));
        return $this->taxContexts[$storeId] = [
            'address' => $address,
            'class' => (int) $this->groups->getNotLoggedInGroup()->getTaxClassId(),
            'include' => (int) $value('tax/display/type') !== 1,
        ];
    }
}
