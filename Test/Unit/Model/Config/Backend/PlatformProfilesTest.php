<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;
use Qoliber\Ucp\Model\Config\Backend\PlatformProfiles;
use Qoliber\Ucp\Model\Protocol;

class PlatformProfilesTest extends TestCase
{
    private function backend(string $value): PlatformProfiles
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));
        $backend = new PlatformProfiles(
            $context,
            new Registry(),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TypeListInterface::class),
        );
        $backend->setData('value', $value);
        return $backend;
    }

    /** @dataProvider invalidProfiles */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProfiles')]
    public function testInvalidSaveIsRejectedWithoutReplacingItsValue(string $value): void
    {
        $backend = $this->backend($value);
        try {
            $backend->beforeSave();
            self::fail('Invalid cached profile must not be saved.');
        } catch (LocalizedException) {
            self::assertSame($value, $backend->getValue());
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidProfiles(): array
    {
        $profile = ['ucp' => ['version' => Protocol::VERSION, 'capabilities' => new \stdClass()]];
        $encode = static fn(array $profiles): string => (string) json_encode($profiles, JSON_THROW_ON_ERROR);
        $cases = [
            'array instead of object' => ['[]'],
            'broken JSON' => ['{broken}'],
            // Valid profiles, so only the 64 KiB cap (the TEXT column size) can reject them.
            'oversized' => [self::padded(PlatformProfiles::MAX_BYTES + 1)],
        ];
        $invalidUrls = [
            'http://agent.test/.well-known/ucp',
            'https://user:secret@agent.test/.well-known/ucp',
            'https://agent.test?x/.well-known/ucp',
            'https://agent.test:99999/.well-known/ucp',
            'https://agent.test/.well-known/ucp?x=1',
            'https://agent.test/.well-known/ucp#x',
            "https://agent.test\n/.well-known/ucp",
        ];
        foreach ($invalidUrls as $url) {
            $cases[$url] = [$encode([$url => $profile])];
        }
        $cases['invalid protocol date'] = [
            $encode([
                'https://agent.test/.well-known/ucp' => [
                    'ucp' => ['version' => 'not-a-version', 'capabilities' => new \stdClass()],
                ],
            ]),
        ];
        $cases['capabilities list'] = [
            $encode([
                'https://agent.test/.well-known/ucp' => [
                    'ucp' => ['version' => Protocol::VERSION, 'capabilities' => []],
                ],
            ]),
        ];
        $invalidCapabilities = [
            'scalar capability' => 'invalid',
            'capability dictionary' => new \stdClass(),
            'empty capability list' => [],
            'unversioned capability' => [new \stdClass()],
            'invalid capability version' => [['version' => 123]],
        ];
        foreach ($invalidCapabilities as $name => $capabilities) {
            $cached = $profile;
            $cached['ucp']['capabilities'] = [Protocol::SEARCH => $capabilities];
            $cases[$name] = [$encode(['https://agent.test/.well-known/ucp' => $cached])];
        }
        $many = [];
        for ($i = 0; $i < 51; $i++) {
            $many['https://agent-' . $i . '.test/.well-known/ucp'] = $profile;
        }
        $cases['too many profiles'] = [$encode($many)];
        return $cases;
    }

    public function testValidProfilesAndEmptyCacheCanBeSaved(): void
    {
        $cases = [
            '{}',
            self::padded(PlatformProfiles::MAX_BYTES),
            (string) json_encode(
                [
                    'https://agent.test:8443/.well-known/ucp' => (new Protocol())->profile(
                        'https://agent.test/ucp',
                    ),
                ],
                JSON_THROW_ON_ERROR,
            ),
        ];
        foreach ($cases as $value) {
            $backend = $this->backend($value);
            self::assertSame($backend, $backend->beforeSave());
            self::assertSame($value, $backend->getValue());
        }
    }

    /**
     * Encode one valid profile padded to an exact byte length.
     *
     * @param int $bytes
     * @return string
     */
    private static function padded(int $bytes): string
    {
        $encode = static fn(string $padding): string => (string) json_encode(
            ['https://agent.test/.well-known/ucp' => [
                'ucp' => ['version' => Protocol::VERSION, 'capabilities' => new \stdClass(), 'padding' => $padding],
            ]],
            JSON_THROW_ON_ERROR,
        );
        $value = $encode(str_repeat('x', $bytes - strlen($encode(''))));
        self::assertSame($bytes, strlen($value));
        return $value;
    }
}
