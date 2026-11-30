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

class MalformedCapabilitiesTest extends TestCase
{
    /**
     * @param mixed $capabilities
     * @dataProvider malformedCapabilities
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedCapabilities')]
    public function testMalformedCachedCapabilityListsReturnProtocolError(mixed $capabilities): void
    {
        try {
            (new Protocol())->negotiate(
                'profile="https://agent.test/.well-known/ucp"',
                'cache-validation',
                [
                    'https://agent.test/.well-known/ucp' => [
                        'ucp' => [
                            'version' => Protocol::VERSION,
                            'capabilities' => [Protocol::SEARCH => $capabilities],
                        ],
                    ],
                ],
                Protocol::SEARCH,
            );
            self::fail('Malformed cached capabilities cannot negotiate successfully.');
        } catch (ProtocolException $error) {
            self::assertSame('capabilities_incompatible', $error->protocolCode);
            self::assertSame(200, $error->httpStatus);
        }
    }

    /** @return list<array{mixed}> */
    public static function malformedCapabilities(): array
    {
        return [['invalid'], [123], [['version' => Protocol::VERSION]], [[['version' => 123]]]];
    }
}
