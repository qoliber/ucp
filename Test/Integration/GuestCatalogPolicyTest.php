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

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\TestCase\AbstractController;
use Qoliber\Ucp\Model\Catalog;
use Qoliber\Ucp\Model\GuestCatalogPolicy;
use Qoliber\Ucp\Model\Protocol;

/**
 * A store whose guest catalog is narrowed by a permission module never projects products through UCP.
 *
 * Adobe Commerce category permissions are not part of Mage-OS, so an installed module stands in for one: the
 * policy is configured exactly as etc/di.xml configures Magento_CatalogPermissions, with its own store flag.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class GuestCatalogPolicyTest extends AbstractController
{
    private const FLAG = 'qoliber_ucp/test/guest_catalog_restricted';

    public function testShippedPolicyCoversCommerceCategoryPermissionsAndSharedCatalogs(): void
    {
        $restrictions = (new \ReflectionProperty(GuestCatalogPolicy::class, 'restrictions'))
            ->getValue($this->_objectManager->get(GuestCatalogPolicy::class));
        self::assertSame([
            'Magento_CatalogPermissions' => 'catalog/magento_catalogpermissions/enabled',
            'Magento_SharedCatalog' => 'btob/website_configuration/sharedcatalog_active',
        ], $restrictions);
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @param array<string, mixed> $input
     * @dataProvider operations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('operations')]
    public function testRestrictedCatalogIsNeverProjected(string $operation, array $input): void
    {
        $this->configure(false);
        $storeId = (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getStore()->getId();
        $public = Bootstrap::getObjectManager()->get(Catalog::class)->execute($operation, $input, $storeId);
        self::assertStringContainsString(
            'gid://qoliber/Variant/',
            (string) json_encode($public, JSON_UNESCAPED_SLASHES),
            'The public store projects the product.',
        );

        $this->configure(true);
        $this->dispatchCatalog($operation, $input);
        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
        self::assertSame(
            [
                'code' => 'catalog_restricted',
                'content' => 'UCP catalog is unavailable on stores with restricted guest catalog permissions.',
            ],
            json_decode($this->getResponse()->getBody(), true, 8, JSON_THROW_ON_ERROR)
        );
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function operations(): array
    {
        return [
            'search' => ['search', ['query' => 'Simple Product']],
            'lookup of parent, child and simple' => [
                'lookup',
                ['ids' => ['configurable-product', 'configurable-child-s', 'simple']],
            ],
            'detail of a child' => ['product', ['id' => 'configurable-child-m']],
        ];
    }

    /**
     * @magentoConfigFixture current_store web/secure/base_url https://store.example.test/
     * @magentoConfigFixture current_store web/secure/base_link_url https://store.example.test/
     * @magentoConfigFixture current_store web/secure/use_in_frontend 1
     */
    public function testRestrictedStoreDoesNotAdvertiseDiscovery(): void
    {
        $this->configure(true);
        $request = $this->getRequest();
        self::assertInstanceOf(\Magento\TestFramework\Request::class, $request);
        $request->setMethod('GET');
        $this->dispatch('/.well-known/ucp');
        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
        $body = json_decode($this->getResponse()->getBody(), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('catalog_restricted', $body['code']);
    }

    private function configure(bool $restricted): void
    {
        $objects = $this->_objectManager;
        self::assertInstanceOf(\Magento\TestFramework\ObjectManager::class, $objects);
        $objects->addSharedInstance(
            $objects->create(GuestCatalogPolicy::class, ['restrictions' => ['Magento_Catalog' => self::FLAG]]),
            GuestCatalogPolicy::class
        );
        $objects->removeSharedInstance(Catalog::class);
        $config = Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class);
        $storeCode = Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getStore()->getCode();
        $config->setValue(self::FLAG, $restricted ? '1' : '0', 'store', $storeCode);
        $config->setValue('qoliber_ucp/general/enabled', '1', 'store', $storeCode);
        $profiles = ['https://agent.example.test/.well-known/ucp' => ['ucp' => [
            'version' => Protocol::VERSION,
            'capabilities' => [
                Protocol::SEARCH => [['version' => Protocol::VERSION]],
                Protocol::LOOKUP => [['version' => Protocol::VERSION]],
            ],
        ]]];
        $config->setValue(
            'qoliber_ucp/general/platform_profiles',
            json_encode($profiles, JSON_THROW_ON_ERROR),
            'store',
            $storeCode,
        );
    }

    /** @param array<string, mixed> $input */
    private function dispatchCatalog(string $operation, array $input): void
    {
        $request = $this->getRequest();
        self::assertInstanceOf(\Magento\TestFramework\Request::class, $request);
        $request->setMethod('POST')->setContent(json_encode($input, JSON_THROW_ON_ERROR));
        $headers = $request->getHeaders();
        self::assertInstanceOf(\Laminas\Http\Headers::class, $headers);
        $headers->addHeaderLine('UCP-Agent', 'profile="https://agent.example.test/.well-known/ucp"');
        $headers->addHeaderLine('Request-Id', 'guest-policy-' . $operation);
        $headers->addHeaderLine('Content-Type', 'application/json');
        $this->dispatch('/ucp/catalog/' . $operation);
    }

    public function getResponse(): \Magento\Framework\App\Response\Http
    {
        $response = parent::getResponse();
        self::assertInstanceOf(\Magento\Framework\App\Response\Http::class, $response);
        return $response;
    }
}
