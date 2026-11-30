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

use Magento\TestFramework\TestCase\AbstractController;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 */
class DiscoveryTest extends AbstractController
{
    public function testDisabledDiscoveryDoesNotAdvertiseCommerceCapabilities(): void
    {
        /** @var \Magento\Framework\Interception\PluginListInterface $plugins */
        $plugins = $this->_objectManager->get(\Magento\Framework\Interception\PluginListInterface::class);
        self::assertNotNull($plugins->getNext(\Magento\Framework\App\Router\Base::class, 'match'));
        /** @var \Magento\Framework\App\Route\ConfigInterface $routes */
        $routes = $this->_objectManager->get(\Magento\Framework\App\Route\ConfigInterface::class);
        self::assertSame(['Qoliber_Ucp'], $routes->getModulesByFrontName('ucp'));
        /** @var \Magento\TestFramework\Request $request */
        $request = $this->getRequest();
        $request->setMethod('GET');
        $this->dispatch('/.well-known/ucp');
        self::assertSame(
            '/ucp/discovery/index',
            $request->getPathInfo(),
            'Alias must rewrite the path internally.',
        );
        self::assertSame('ucp', $request->getRouteName());
        /** @var \Magento\Framework\App\Response\Http $response */
        $response = $this->getResponse();
        self::assertSame(404, $response->getHttpResponseCode());
        $data = json_decode($response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('disabled', $data['code']);
    }
}
