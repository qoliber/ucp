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

/**
 * Converts catalog prices to integer amounts in a currency's minor units.
 */
class Money
{
    /** @var array<string, int> */
    private array $precisions = [];

    /**
     * Convert a nonnegative price to the currency minor-unit precision.
     *
     * Rounds the way Magento's PriceCurrency::round() does: the string cast removes binary float
     * noise first, so a gross price such as 2.5 + 2.5 * 0.19 gives the same result on PHP 8.1 to 8.5.
     *
     * @param float $amount
     * @param string $currency
     * @return array{amount:int,currency:string}
     */
    public function price(float $amount, string $currency): array
    {
        if (!is_finite($amount) || $amount < 0 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('Invalid catalog price or currency.');
        }
        $precision = $this->precisions[$currency] ??= $this->precision($currency);
        $rounded = round((float) (string) $amount, $precision);
        // PHP_INT_MAX rounds up to 2^63 as a float on 64-bit PHP; casting that boundary wraps negative.
        if ($rounded * 10 ** $precision >= PHP_INT_MAX) {
            throw new \InvalidArgumentException('Unsupported catalog price range.');
        }
        return [
            'amount' => (int) round($rounded * 10 ** $precision),
            'currency' => $currency,
        ];
    }

    /**
     * Read the ISO minor-unit precision of a currency.
     *
     * @param string $currency
     * @return int
     */
    private function precision(string $currency): int
    {
        $formatter = new \NumberFormatter('en_US', \NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $currency);
        $precision = $formatter->getAttribute(\NumberFormatter::FRACTION_DIGITS);
        if (!is_int($precision) || $precision < 0 || $precision > 4) {
            throw new \InvalidArgumentException('Unsupported currency precision.');
        }
        return $precision;
    }
}
