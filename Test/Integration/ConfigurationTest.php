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

use Magento\Config\Model\Config\Structure;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ConfigurationTest extends TestCase
{
    public function testSectionSitsOnTheQoliberTab(): void
    {
        /** @var Structure $structure */
        $structure = Bootstrap::getObjectManager()->get(Structure::class);
        self::assertInstanceOf(
            \Magento\Config\Model\Config\Structure\Element\Iterator\Tab::class,
            $structure->getTabs(),
        );
        $section = $structure->getElement('qoliber_ucp');
        self::assertNotNull($section);
        self::assertSame('qoliber_ucp', $section->getId());
        self::assertSame('qoliber', $section->getData()['tab']);
        self::assertNotNull($structure->getElement('qoliber'));
    }

    public function testProfileCacheOverTheColumnSizeIsRejectedAndTheMaximumIsStoredIntact(): void
    {
        $om = Bootstrap::getObjectManager();
        $save = static fn(string $value) => $om
            ->create(\Qoliber\Ucp\Model\Config\Backend\PlatformProfiles::class)
            ->setPath('qoliber_ucp/general/platform_profiles')
            ->setScope('default')
            ->setScopeId(0)
            ->setValue($value)
            ->save();
        $padded = static function (int $bytes): string {
            $encode = static fn(string $pad): string => (string) json_encode([
                'https://agent.test/.well-known/ucp' => [
                    'ucp' => ['version' => '2026-08-25', 'capabilities' => new \stdClass(), 'padding' => $pad],
                ],
            ]);
            return $encode(str_repeat('x', $bytes - strlen($encode(''))));
        };
        // Validate without save(): a rolled-back save cannot complete inside the fixture transaction.
        $oversized = $om
            ->create(\Qoliber\Ucp\Model\Config\Backend\PlatformProfiles::class)
            ->setPath('qoliber_ucp/general/platform_profiles')
            ->setValue($padded(65536));
        try {
            $oversized->beforeSave();
            self::fail('A cache the TEXT column would truncate must be rejected.');
        } catch (\Magento\Framework\Exception\LocalizedException $error) {
            self::assertStringContainsString('64 KiB', (string) $error->getMessage());
        }
        $maximum = $padded(65535);
        $save($maximum);
        $resource = $om->get(\Magento\Framework\App\ResourceConnection::class);
        self::assertSame(
            $maximum,
            $resource->getConnection()->fetchOne(
                $resource->getConnection()->select()
                    ->from($resource->getTableName('core_config_data'), 'value')
                    ->where('path = ?', 'qoliber_ucp/general/platform_profiles')
                    ->where('scope = ?', 'default'),
            ),
        );
    }

    /**
     * Real save transactions must roll back immediately, without the framework outer fixture transaction.
     * @magentoDbIsolation disabled
     */
    public function testNativeConfigSaveReloadAndRejectedSaveAreAtomic(): void
    {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore(1);
        $resource = $om->get(\Magento\Framework\App\ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName('core_config_data');
        $condition = ['scope = ?' => 'stores', 'scope_id = ?' => 1, 'path LIKE ?' => 'qoliber_ucp/%'];
        $before = $db->fetchAll(
            $db
                ->select()
                ->from($table)
                ->where('scope = ?', 'stores')
                ->where('scope_id = ?', 1)
                ->where('path LIKE ?', 'qoliber_ucp/%'),
        );
        try {
            $data = [
                'section' => 'qoliber_ucp',
                'store' => $store->getCode(),
                'groups' => [
                    'general' => [
                        'fields' => [
                            'enabled' => ['value' => '1'],
                            'platform_profiles' => ['value' => '{}'],
                        ],
                    ],
                ],
            ];
            $om->create(\Magento\Config\Model\Config::class, ['data' => $data])->save();
            $config = $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class);
            $config->reinit();
            self::assertTrue($om->get(\Qoliber\Ucp\Model\Config::class)->isEnabled(1));
            self::assertSame([], $om->get(\Qoliber\Ucp\Model\Config::class)->profiles(1));
            $data['groups']['general']['fields']['enabled']['value'] = '0';
            $data['groups']['general']['fields']['platform_profiles']['value'] = '[]';
            try {
                $om->create(\Magento\Config\Model\Config::class, ['data' => $data])->save();
                self::fail('Malformed cached profiles must reject the complete save.');
            } catch (\Magento\Framework\Exception\LocalizedException) {
                $config->reinit();
                self::assertTrue($om->get(\Qoliber\Ucp\Model\Config::class)->isEnabled(1));
            }
        } finally {
            $db->delete($table, $condition);
            foreach ($before as $row) {
                $db->insert($table, $row);
            }
            $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        }
    }

    public function testNativeInheritanceDeletesStoreOverrideAndUsesWebsiteValue(): void
    {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore(1);
        $writer = $om->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
        $writer->save('qoliber_ucp/general/enabled', '0', 'websites', (int) $store->getWebsiteId());
        $writer->save('qoliber_ucp/general/enabled', '1', 'stores', 1);
        $om->create(\Magento\Config\Model\Config::class, [
            'data' => [
                'section' => 'qoliber_ucp',
                'store' => $store->getCode(),
                'groups' => [
                    'general' => [
                        'fields' => [
                            'enabled' => ['inherit' => '1', 'value' => '1'],
                        ],
                    ],
                ],
            ],
        ])->save();
        $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        self::assertFalse($om->get(\Qoliber\Ucp\Model\Config::class)->isEnabled(1));
        $resource = $om->get(\Magento\Framework\App\ResourceConnection::class);
        self::assertFalse(
            $resource
                ->getConnection()
                ->fetchOne(
                    $resource
                        ->getConnection()
                        ->select()
                        ->from($resource->getTableName('core_config_data'), 'value')
                        ->where('scope = ?', 'stores')
                        ->where('scope_id = ?', 1)
                        ->where('path = ?', 'qoliber_ucp/general/enabled'),
                ),
        );
    }
}
