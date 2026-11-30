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
use Qoliber\Ucp\Model\InputValidator;
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;
use Qoliber\Ucp\Model\RequestValidationException;

class ValidationBoundariesTest extends TestCase
{
    /** @dataProvider invalidInputs */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
    public function testWrongJsonShapesAndExplicitNullsAreRejected(string $body): void
    {
        $this->expectException(RequestValidationException::class);
        (new InputValidator())->decode($body);
    }

    /** @return array<string, array{string}> */
    public static function invalidInputs(): array
    {
        $cases = [
            // A valid JSON object, so only the size cap can reject it.
            'over body limit' => [(string) json_encode(['query' => str_repeat('x', 65530)])],
            'over identifier limit' => [(string) json_encode(['id' => str_repeat('x', 257)])],
            'price list' => ['{"filters":{"price":[]}}'],
            'null price bound' => ['{"filters":{"price":{"min":null}}}'],
            'null pagination limit' => ['{"pagination":{"limit":null}}'],
            'null currency' => ['{"context":{"currency":null}}'],
            'duplicate selected option' => [
                '{"selected":[{"name":"Size","label":"S"},{"name":"Size","label":"M"}]}',
            ],
        ];
        foreach (['context', 'filters', 'pagination', 'signals', 'attribution'] as $name) {
            $cases[$name . ' list'] = ['{"' . $name . '":[]}'];
            $cases[$name . ' null'] = ['{"' . $name . '":null}'];
        }
        foreach (['query', 'id', 'ids', 'selected', 'preferences'] as $name) {
            $cases[$name . ' null'] = ['{"' . $name . '":null}'];
        }
        // An associative decode would turn these objects into empty lists.
        foreach (['ids', 'selected', 'preferences'] as $name) {
            $cases[$name . ' object'] = ['{"' . $name . '":{}}'];
        }
        $cases['categories object'] = ['{"filters":{"categories":{}}}'];
        $cases['keyed ids object'] = ['{"ids":{"0":"sku"}}'];
        return $cases;
    }

    public function testEmptyPreferencesAreValidWithoutEnablingRelaxation(): void
    {
        self::assertSame(['preferences' => []], (new InputValidator())->decode('{"preferences":[]}'));
    }

    public function testOversizedLookupBatchHasTheRequiredTransportError(): void
    {
        try {
            (new InputValidator())->decode((string) json_encode(['ids' => array_fill(0, 51, 'product')]));
            self::fail('An oversized lookup batch must be refused.');
        } catch (ProtocolException $error) {
            self::assertSame(400, $error->httpStatus);
            self::assertSame('request_too_large', $error->protocolCode);
        }
    }

    public function testBodyAtTheSizeLimitIsAccepted(): void
    {
        $prefix = '{"signals":{"pad":"';
        $body = $prefix . str_repeat('x', 65536 - strlen($prefix) - 3) . '"}}';
        self::assertSame(65536, strlen($body));
        self::assertArrayHasKey('signals', (new InputValidator())->decode($body));
    }

    /** @dataProvider invalidHeaders */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidHeaders')]
    public function testInvalidHeadersFailBeforeCatalogNegotiation(
        string $agent,
        string $requestId,
        string $code,
    ): void {
        $profiles = [
            'https://agent.test/.well-known/ucp' => (new Protocol())->profile('https://agent.test/ucp'),
        ];
        try {
            (new Protocol())->negotiate($agent, $requestId, $profiles, Protocol::SEARCH);
            self::fail('Malformed headers must be rejected.');
        } catch (ProtocolException $error) {
            self::assertSame(400, $error->httpStatus);
            self::assertSame($code, $error->protocolCode);
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function invalidHeaders(): array
    {
        $valid = 'profile="https://agent.test/.well-known/ucp"';
        return [
            'missing request ID' => [$valid, '', 'invalid_request_id'],
            'long request ID' => [$valid, str_repeat('x', 129), 'invalid_request_id'],
            'control request ID' => [$valid, "request\n", 'invalid_request_id'],
            'missing agent' => ['', 'id', 'invalid_profile_url'],
            'non HTTPS' => ['profile="http://agent.test/.well-known/ucp"', 'id', 'invalid_profile_url'],
            'URI credentials' => [
                'profile="https://user:secret@agent.test/.well-known/ucp"',
                'id',
                'invalid_profile_url',
            ],
            'query URI' => ['profile="https://agent.test/.well-known/ucp?x=1"', 'id', 'invalid_profile_url'],
            'control agent' => [$valid . "\n", 'id', 'invalid_profile_url'],
            'duplicate profile key' => [
                $valid . ', profile="https://other.test/.well-known/ucp"',
                'id',
                'invalid_profile_url',
            ],
        ];
    }
}
