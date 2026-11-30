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
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;

class ProtocolTest extends TestCase
{
    public function testDiscoveryAdvertisesOnlyImplementedCapabilities(): void
    {
        $profile = (new Protocol())->profile('https://shop.test/en/ucp');
        self::assertSame([Protocol::SEARCH, Protocol::LOOKUP], array_keys($profile['ucp']['capabilities']));
        self::assertInstanceOf(\stdClass::class, $profile['ucp']['payment_handlers']);
        self::assertSame('rest', $profile['ucp']['services']['dev.ucp.shopping'][0]['transport']);
    }
    public function testUnknownAgentDoesNotCauseNetworkDiscovery(): void
    {
        try {
            (new Protocol())->negotiate(
                'profile="https://evil.test/.well-known/ucp"',
                'id-1',
                [],
                Protocol::SEARCH,
            );
            self::fail('Unknown profile must be rejected.');
        } catch (ProtocolException $error) {
            self::assertSame(424, $error->httpStatus);
            self::assertSame('profile_unreachable', $error->protocolCode);
        }
    }
    public function testCompatibleCachedPlatformIsNegotiated(): void
    {
        (new Protocol())->negotiate(
            'profile="https://agent.test/.well-known/ucp"',
            'id-1',
            [
                'https://agent.test/.well-known/ucp' => [
                    'ucp' => [
                        'version' => Protocol::VERSION,
                        'capabilities' => [Protocol::SEARCH => [['version' => Protocol::VERSION]]],
                    ],
                ],
            ],
            Protocol::SEARCH,
        );
        self::assertTrue(true);
    }
    public function testIncompatibleVersionUsesTransportError(): void
    {
        try {
            (new Protocol())->negotiate(
                'profile="https://agent.test/.well-known/ucp"',
                'id-1',
                ['https://agent.test/.well-known/ucp' => ['ucp' => ['version' => '2026-01-11']]],
                Protocol::SEARCH,
            );
            self::fail('Unsupported version must be rejected.');
        } catch (ProtocolException $error) {
            self::assertSame(422, $error->httpStatus);
            self::assertSame('version_unsupported', $error->protocolCode);
        }
    }
}
