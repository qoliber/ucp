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

use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Money;

class MoneyTest extends TestCase
{
    /** @dataProvider currencies */
    #[\PHPUnit\Framework\Attributes\DataProvider('currencies')]
    public function testMinorUnitsReflectCurrencyPrecision(
        float $amount,
        string $currency,
        int $expected,
    ): void {
        self::assertSame(
            ['amount' => $expected, 'currency' => $currency],
            (new Money())->price($amount, $currency),
        );
    }
    /** @return list<array{float, string, int}> */
    public static function currencies(): array
    {
        return [
            [12.345, 'USD', 1235],
            [1234.0, 'JPY', 1234],
            [1.234, 'KWD', 1234],
            [0.0, 'EUR', 0],
            [12.345, 'CLF', 123450],
            // Computed gross prices one float step below a half cent: 8.4+ rounds these down
            // unless the amount is rounded the way Magento's PriceCurrency::round() does.
            [2.5 + 2.5 * 0.19, 'EUR', 298],
            [3.5 + 3.5 * 0.21, 'EUR', 424],
            [29.5 + 29.5 * (23 / 100), 'PLN', 3629],
            [1.005, 'USD', 101],
        ];
    }
    public function testNegativePriceIsADataErrorNotARequestError(): void
    {
        try {
            (new Money())->price(-1, 'EUR');
            self::fail('A negative catalog price must be rejected.');
        } catch (\InvalidArgumentException $error) {
            self::assertNotInstanceOf(\Qoliber\Ucp\Model\RequestValidationException::class, $error);
        }
    }

    public function testFloatAtTheIntegerBoundaryCannotBecomeNegativeMinorUnits(): void
    {
        $precision = ini_set('precision', '17');
        try {
            $this->expectException(\InvalidArgumentException::class);
            (new Money())->price((float) PHP_INT_MAX, 'JPY');
        } finally {
            ini_set('precision', (string) $precision);
        }
    }

    public function testCurrencyWithATrailingNewlineIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Money())->price(10.0, "USD\n");
    }
}
