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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\GuestCatalogPolicy;
use Qoliber\Ucp\Model\ProtocolException;

class GuestCatalogPolicyTest extends TestCase
{
    /**
     * @param array<string, string|null> $restrictions
     * @param list<string> $enabledModules
     * @param list<string> $activeFlags
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testOnlyAnActiveEnabledPermissionModuleRestrictsTheStore(
        array $restrictions,
        array $enabledModules,
        array $activeFlags,
        bool $restricted,
    ): void {
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')
            ->willReturnCallback(static fn (string $module): bool => in_array($module, $enabledModules, true));
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn (string $flag, string $scope, int $storeId): bool
            => $scope === 'store' && $storeId === 5 && in_array($flag, $activeFlags, true));
        $policy = new GuestCatalogPolicy($modules, $config, $restrictions);
        self::assertSame($restricted, $policy->isRestricted(5));
        try {
            $policy->assertPublic(5);
            self::assertFalse($restricted);
        } catch (ProtocolException $error) {
            self::assertTrue($restricted);
            self::assertSame('catalog_restricted', $error->protocolCode);
            self::assertSame(404, $error->httpStatus);
        }
    }

    /** @return array<string, array{array<string, string|null>, list<string>, list<string>, bool}> */
    public static function stores(): array
    {
        $category = 'catalog/magento_catalogpermissions/enabled';
        $shared = 'btob/website_configuration/sharedcatalog_active';
        $permissions = ['Magento_CatalogPermissions' => $category, 'Magento_SharedCatalog' => $shared];
        return [
            'open source store' => [$permissions, [], [$category], false],
            'permissions installed but off' => [$permissions, ['Magento_CatalogPermissions'], [], false],
            'category permissions active' => [$permissions, ['Magento_CatalogPermissions'], [$category], true],
            'shared catalog active' => [$permissions, ['Magento_SharedCatalog'], [$shared], true],
            'adapter removed the restriction' => [
                ['Magento_CatalogPermissions' => null],
                ['Magento_CatalogPermissions'],
                [$category],
                false,
            ],
        ];
    }
}
