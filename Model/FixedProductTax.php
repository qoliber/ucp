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
use Magento\Customer\Model\Address;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Model\Quote\Address as QuoteAddress;
use Magento\Quote\Model\Quote\AddressFactory as QuoteAddressFactory;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Weee\Model\Tax;

/**
 * Applies Magento's fixed product taxes to the public guest catalog display price.
 */
class FixedProductTax
{
    /** @var array<string, QuoteAddress> */
    private array $destinations = [];
    /** @var array<string, bool> */
    private array $taxed = [];

    /**
     * Initialize the FPT calculation collaborators.
     *
     * @param Tax $tax
     * @param ScopeConfigInterface $config
     * @param QuoteAddressFactory $addresses
     * @param QuoteFactory $quotes
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly Tax $tax,
        private readonly ScopeConfigInterface $config,
        private readonly QuoteAddressFactory $addresses,
        private readonly QuoteFactory $quotes,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
    ) {
    }

    /**
     * Forget destinations and FPT assignments so each request reads current data.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->destinations = $this->taxed = [];
    }

    /**
     * Find which products have any FPT value for the store's website, with one query.
     *
     * Products without one skip Magento's per-product WEEE calculation, which queries the database.
     *
     * @param list<int> $productIds
     * @param int $storeId
     * @return void
     */
    public function prime(array $productIds, int $storeId): void
    {
        if (!$this->applies($storeId)) {
            return;
        }
        $pending = [];
        foreach ($productIds as $productId) {
            if (!isset($this->taxed[$storeId . ':' . $productId])) {
                $this->taxed[$storeId . ':' . $productId] = false;
                $pending[] = $productId;
            }
        }
        if ($pending === []) {
            return;
        }
        $db = $this->resource->getConnection();
        $taxed = $db->fetchCol(
            $db->select()
                ->distinct()
                ->from($this->resource->getTableName('weee_tax'), ['entity_id'])
                ->where('entity_id IN (?)', $pending)
                ->where('website_id IN (?)', [0, (int) $this->stores->getStore($storeId)->getWebsiteId()]),
        );
        foreach ($taxed as $productId) {
            $this->taxed[$storeId . ':' . $productId] = true;
        }
    }

    /**
     * Calculate FPT with explicit guest tax class and destination, in the base currency.
     *
     * @param Product $product
     * @param int $storeId
     * @param Address $address
     * @param int $customerTaxClass
     * @param bool $includeTax
     * @return float
     */
    public function amount(
        Product $product,
        int $storeId,
        Address $address,
        int $customerTaxClass,
        bool $includeTax,
    ): float {
        if (!$this->applies($storeId) || ($this->taxed[$storeId . ':' . $product->getId()] ?? true) === false) {
            return 0.0;
        }
        $key = spl_object_id($address) . ':' . $customerTaxClass;
        $destination = $this->destinations[$key] ??= $this->destination($address, $customerTaxClass);
        $amount = 0.0;
        $attributes = $this->tax->getProductWeeeAttributes($product, $destination, $destination, null, true, false);
        foreach ($attributes as $attribute) {
            $amount += (float) $attribute->getAmountExclTax();
            if ($includeTax) {
                $amount += (float) $attribute->getTaxAmount();
            }
        }
        return $amount;
    }

    /**
     * Report whether FPT is enabled and shown in catalog list prices.
     *
     * @param int $storeId
     * @return bool
     */
    private function applies(int $storeId): bool
    {
        return $this->config->isSetFlag('tax/weee/enable', ScopeInterface::SCOPE_STORE, $storeId) &&
            (int) $this->config->getValue('tax/weee/display_list', ScopeInterface::SCOPE_STORE, $storeId) !==
                Tax::DISPLAY_EXCL;
    }

    /**
     * Build the guest destination as a shipping quote address.
     *
     * Magento's WEEE calculator reads the customer tax class from the destination's quote.
     *
     * @param Address $address
     * @param int $customerTaxClass
     * @return QuoteAddress
     */
    private function destination(Address $address, int $customerTaxClass): QuoteAddress
    {
        $destination = $this->addresses->create()
            ->setCountryId($address->getCountryId())
            ->setRegionId($address->getRegionId())
            ->setPostcode($address->getPostcode());
        $destination->setQuote($this->quotes->create()->setCustomerTaxClassId($customerTaxClass));
        return $destination;
    }
}
