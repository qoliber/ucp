<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Test\Unit\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Plugin\StatelessSession;

class StatelessSessionTest extends TestCase
{
    /** @dataProvider paths */
    #[\PHPUnit\Framework\Attributes\DataProvider('paths')]
    public function testOnlyUcpRoutesSkipTheSession(string $path, bool $expected): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn($path);
        $plugin = new StatelessSession($request);
        self::assertSame($expected, $plugin->afterCheck($this->createMock(SessionStartChecker::class), true));
    }

    /** @return array<string, array{string, bool}> */
    public static function paths(): array
    {
        return [
            'domain-root discovery' => ['/.well-known/ucp', false],
            'routed discovery' => ['/ucp/discovery/index', false],
            'catalog search' => ['/ucp/catalog/search', false],
            'catalog product' => ['/ucp/catalog/product/', false],
            'storefront product' => ['/ucp-qa-1.html', true],
            'checkout' => ['/checkout/cart/', true],
            'other well-known file' => ['/.well-known/security.txt', true],
            'routed discovery without action' => ['/ucp/discovery', false],
            'catalog route with parameters' => ['/ucp/catalog/lookup/key/value', false],
            'page under the ucp prefix' => ['/ucp/about-our-catalog', true],
            'longer route name' => ['/ucp/catalog/searches', true],
            'product page with ucp prefix' => ['/ucp-qa-1.html', true],
        ];
    }

    public function testAnEarlierRefusalIsKept(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn('/checkout/cart/');
        $plugin = new StatelessSession($request);
        self::assertFalse($plugin->afterCheck($this->createMock(SessionStartChecker::class), false));
    }
}
