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
use Magento\TestFramework\TestCase\AbstractController;
use Qoliber\Ucp\Model\Protocol;
use Symfony\Component\Process\Process;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ProtocolContractTest extends AbstractController
{
    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     */
    public function testNumericOptionNamesRemainStringsAndSupportSelection(): void
    {
        $this->configureProfiles();
        $resource = $this->objects()->get(\Magento\Framework\App\ResourceConnection::class);
        $db = $resource->getConnection();
        $parent = $this->objects()->get(\Magento\Catalog\Api\ProductRepositoryInterface::class)
            ->get('configurable-product');
        $attributes = $db->fetchCol($db->select()
            ->from($resource->getTableName('catalog_product_super_attribute'), 'product_super_attribute_id')
            ->where('product_id = ?', $parent->getId()));
        $db->update(
            $resource->getTableName('catalog_product_super_attribute_label'),
            ['value' => '123', 'use_default' => 0],
            ['product_super_attribute_id IN (?)' => $attributes],
        );
        $this->getRequest()->setMethod('POST')->setContent((string) json_encode([
            'id' => 'configurable-product',
            'selected' => [['name' => '123', 'label' => 'M']],
        ]));
        $this->headers()->addHeaderLine('UCP-Agent', 'profile="https://agent.example.test/.well-known/ucp"');
        $this->headers()->addHeaderLine('Request-Id', 'numeric-option-name');
        $this->headers()->addHeaderLine('Content-Type', 'application/json');
        $this->dispatch('/ucp/catalog/product');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        $payload = json_decode($this->getResponse()->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('123', $payload['product']['options'][0]['name']);
        self::assertSame([['name' => '123', 'label' => 'M']], $payload['product']['selected']);
        self::assertSame('configurable-child-m', $payload['product']['variants'][0]['sku']);
        $this->validateContract('product', $this->getResponse()->getBody());
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_simple_in_stock.php
     * @param array<string, mixed> $input
     * @dataProvider catalogOperations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('catalogOperations')]
    public function testRealCatalogResponseMatchesPinnedOfficialSchema(string $operation, array $input): void
    {
        $this->configureProfiles();
        $this->getRequest()->setMethod('POST')->setContent(json_encode($input, JSON_THROW_ON_ERROR));
        $this->headers()->addHeaderLine('UCP-Agent', 'profile="https://agent.example.test/.well-known/ucp"');
        $this->headers()->addHeaderLine('Request-Id', 'native-contract-' . $operation);
        $this->headers()->addHeaderLine('Content-Type', 'application/json; charset=utf-8');
        $this->dispatch('/ucp/catalog/' . $operation);
        self::assertSame(200, $this->getResponse()->getHttpResponseCode(), $this->getResponse()->getBody());
        $this->validateContract($operation . '_request', json_encode($input, JSON_THROW_ON_ERROR));
        $this->validateContract($operation, $this->getResponse()->getBody());
    }

    /** @return list<array{string, array<string, mixed>}> */
    public static function catalogOperations(): array
    {
        return [
            ['search', ['query' => 'simple']],
            ['lookup', ['ids' => ['simple', 'missing']]],
            ['product', ['id' => 'simple']],
        ];
    }

    /**
     * @magentoDataFixture Qoliber_Ucp::Test/Integration/_files/product_configurable_with_children.php
     * @param array<string, mixed> $input
     * @dataProvider configurableOperations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configurableOperations')]
    public function testConfigurableResponsesMatchPinnedOfficialSchema(string $operation, array $input): void
    {
        $this->configureProfiles();
        $this->getRequest()->setMethod('POST')->setContent(json_encode($input, JSON_THROW_ON_ERROR));
        $this->headers()->addHeaderLine('UCP-Agent', 'profile="https://agent.example.test/.well-known/ucp"');
        $this->headers()->addHeaderLine('Request-Id', 'native-configurable-' . $operation);
        $this->headers()->addHeaderLine('Content-Type', 'application/json');
        $this->dispatch('/ucp/catalog/' . $operation);
        self::assertSame(200, $this->getResponse()->getHttpResponseCode(), $this->getResponse()->getBody());
        $payload = json_decode($this->getResponse()->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('success', $payload['ucp']['status'], $this->getResponse()->getBody());
        $this->validateContract($operation . '_request', json_encode($input, JSON_THROW_ON_ERROR));
        $this->validateContract($operation, $this->getResponse()->getBody());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function configurableOperations(): array
    {
        return [
            'search' => ['search', ['query' => 'Configurable Product']],
            'lookup' => ['lookup', ['ids' => ['configurable-product', 'configurable-child-m', 'missing']]],
            'detail with label-first selection' => [
                'product',
                ['id' => 'configurable-product', 'selected' => [['label' => 'L', 'name' => 'Size']]],
            ],
            'detail with relaxed selection' => [
                'product',
                [
                    'id' => 'configurable-product',
                    'selected' => [['name' => 'Size', 'label' => 'XL']],
                    'preferences' => ['Size'],
                ],
            ],
        ];
    }

    /**
     * @magentoConfigFixture current_store web/secure/base_url https://store.example.test/
     * @magentoConfigFixture current_store web/secure/base_link_url https://store.example.test/
     * @magentoConfigFixture current_store web/secure/use_in_frontend 1
     */
    public function testRealDiscoveryMatchesPinnedBusinessProfileSchema(): void
    {
        $this->configureProfiles();
        $this->getRequest()->setMethod('GET');
        $this->dispatch('/.well-known/ucp');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->validateContract('discovery', $this->getResponse()->getBody());
    }

    /**
     * @param array<string, string> $headers
     * @dataProvider transportErrors
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('transportErrors')]
    public function testTransportFailuresHaveExactStatusCodeAndSafeContract(
        array $headers,
        string $body,
        int $status,
        string $code,
    ): void {
        $this->configureProfiles();
        $this->getRequest()->setMethod('POST')->setContent($body);
        foreach ($headers as $name => $value) {
            $this->headers()->addHeaderLine($name, $value);
        }
        $this->dispatch('/ucp/catalog/search');
        self::assertSame($status, $this->getResponse()->getHttpResponseCode());
        $payload = $this->getResponse()->getBody();
        self::assertSame($code, json_decode($payload, true, 32, JSON_THROW_ON_ERROR)['code']);
        $this->validateContract('transport_error', $payload);
        $cacheHeader = $this->getResponse()->getHeader('Cache-Control');
        self::assertInstanceOf(\Laminas\Http\Header\HeaderInterface::class, $cacheHeader);
        self::assertSame('no-store', $cacheHeader->getFieldValue());
    }

    /** @return array<string, array{array<string, string>, string, int, string}> */
    public static function transportErrors(): array
    {
        $headers = [
            'UCP-Agent' => 'profile="https://agent.example.test/.well-known/ucp"',
            'Request-Id' => 'native-errors',
            'Content-Type' => 'application/json',
        ];
        return [
            'missing request ID' => [
                array_diff_key($headers, ['Request-Id' => true]),
                '{}',
                400,
                'invalid_request_id',
            ],
            'missing agent' => [
                array_diff_key($headers, ['UCP-Agent' => true]),
                '{}',
                400,
                'invalid_profile_url',
            ],
            'unknown profile' => [
                array_replace($headers, [
                    'UCP-Agent' => 'profile="https://unknown.example.test/.well-known/ucp"',
                ]),
                '{}',
                424,
                'profile_unreachable',
            ],
            'unsupported version' => [
                array_replace($headers, [
                    'UCP-Agent' => 'profile="https://old.example.test/.well-known/ucp"',
                ]),
                '{}',
                422,
                'version_unsupported',
            ],
            'wrong media type' => [
                array_replace($headers, ['Content-Type' => 'text/plain']),
                '{}',
                415,
                'unsupported_media_type',
            ],
            'deceptive media type' => [
                array_replace($headers, ['Content-Type' => 'application/json-malicious']),
                '{}',
                415,
                'unsupported_media_type',
            ],
            'malformed JSON' => [$headers, '{broken', 400, 'invalid_request'],
            'array root' => [$headers, '[]', 400, 'invalid_request'],
            'null context' => [$headers, '{"query":"simple","context":null}', 400, 'invalid_request'],
            // Valid JSON, so only the 64 KiB body cap can reject it.
            'oversized body' => [
                $headers,
                '{"query":"simple","signals":{"pad":"' . str_repeat('x', 65520) . '"}}',
                400,
                'invalid_request',
            ],
            'excessive page size' => [
                $headers,
                '{"query":"simple","pagination":{"limit":51}}',
                400,
                'invalid_request',
            ],
            'malformed cursor' => [
                $headers,
                '{"query":"simple","pagination":{"cursor":"broken"}}',
                400,
                'invalid_request',
            ],
        ];
    }

    public function testIncompatibleCapabilitiesUseSchemaValidBusinessError(): void
    {
        $this->configureProfiles();
        $this->getRequest()->setMethod('POST')->setContent('{"query":"simple"}');
        $cases = [
            'UCP-Agent' => 'profile="https://empty.example.test/.well-known/ucp"',
            'Request-Id' => 'business-error',
            'Content-Type' => 'application/json',
        ];
        foreach ($cases as $name => $value) {
            $this->headers()->addHeaderLine($name, $value);
        }
        $this->dispatch('/ucp/catalog/search');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame(
            'capabilities_incompatible',
            json_decode($this->getResponse()->getBody(), true)['messages'][0]['code'],
        );
        $this->validateContract('business_error', $this->getResponse()->getBody());
    }

    public function testOversizedLookupBatchHasItsSpecifiedErrorCode(): void
    {
        $this->configureProfiles();
        $this->headers()->addHeaderLine('UCP-Agent', 'profile="https://agent.example.test/.well-known/ucp"');
        $this->headers()->addHeaderLine('Request-Id', 'native-oversized-batch');
        $this->headers()->addHeaderLine('Content-Type', 'application/json');
        $this->getRequest()->setMethod('POST')->setContent((string) json_encode([
            'ids' => array_fill(0, 51, 'simple'),
        ]));
        $this->dispatch('/ucp/catalog/lookup');
        self::assertSame(400, $this->getResponse()->getHttpResponseCode());
        $payload = $this->getResponse()->getBody();
        self::assertSame('request_too_large', json_decode($payload, true, 32, JSON_THROW_ON_ERROR)['code']);
        $this->validateContract('transport_error', $payload);
    }

    public function testInternalFailureDoesNotExposePrivateExceptionDetails(): void
    {
        $this->configureProfiles();
        $catalog = $this->createMock(\Qoliber\Ucp\Model\Catalog::class);
        $catalog
            ->method('execute')
            ->willThrowException(new \RuntimeException('private-database-exception-marker'));
        $this->objects()->addSharedInstance($catalog, \Qoliber\Ucp\Model\Catalog::class);
        $this->getRequest()->setMethod('POST')->setContent('{"query":"simple"}');
        $cases = [
            'UCP-Agent' => 'profile="https://agent.example.test/.well-known/ucp"',
            'Request-Id' => 'internal-error',
            'Content-Type' => 'application/json',
        ];
        foreach ($cases as $name => $value) {
            $this->headers()->addHeaderLine($name, $value);
        }
        $this->dispatch('/ucp/catalog/search');
        self::assertSame(500, $this->getResponse()->getHttpResponseCode());
        self::assertSame('internal_error', json_decode($this->getResponse()->getBody(), true)['code']);
        self::assertStringNotContainsString('private-database', $this->getResponse()->getBody());
        $this->validateContract('transport_error', $this->getResponse()->getBody());
    }

    /**
     * @param array<string, mixed> $input
     * @dataProvider catalogOperations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('catalogOperations')]
    public function testDisabledCatalogOperationsNeverAdvertiseCapabilities(
        string $operation,
        array $input,
    ): void {
        $this->getRequest()->setMethod('POST')->setContent(json_encode($input, JSON_THROW_ON_ERROR));
        $this->dispatch('/ucp/catalog/' . $operation);
        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
        self::assertSame('disabled', json_decode($this->getResponse()->getBody(), true)['code']);
        $this->validateContract('transport_error', $this->getResponse()->getBody());
    }

    private function configureProfiles(): void
    {
        $config = $this->objects()->get(MutableScopeConfigInterface::class);
        \PHPUnit\Framework\Assert::assertInstanceOf(MutableScopeConfigInterface::class, $config);
        $manager = $this->objects()->get(\Magento\Store\Model\StoreManagerInterface::class);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Store\Model\StoreManagerInterface::class, $manager);
        $storeCode = $manager->getStore()->getCode();
        $config->setValue('qoliber_ucp/general/enabled', '1', 'store', $storeCode);
        $profiles = [];
        foreach (['agent', 'old', 'empty'] as $name) {
            $profiles['https://' . $name . '.example.test/.well-known/ucp'] = [
                'ucp' => [
                    'version' => $name === 'old' ? '2026-01-11' : Protocol::VERSION,
                    'capabilities' =>
                        $name === 'empty'
                            ? new \stdClass()
                            : [
                                Protocol::SEARCH => [['version' => Protocol::VERSION]],
                                Protocol::LOOKUP => [['version' => Protocol::VERSION]],
                            ],
                ],
            ];
        }
        $config->setValue(
            'qoliber_ucp/general/platform_profiles',
            json_encode($profiles, JSON_THROW_ON_ERROR),
            'store',
            $storeCode,
        );
    }

    private function validateContract(string $operation, string $payload): void
    {
        $script = dirname(__DIR__) . '/Contract/validate.py';
        $python = getenv('UCP_CONTRACT_PYTHON');
        $process = new Process([
            $python !== false && $python !== '' ? $python : 'python3',
            $script,
            '--operation',
            $operation,
        ]);
        $process->setInput($payload);
        $exitCode = $process->run();
        self::assertSame(
            0,
            $exitCode,
            $operation . ': ' . $process->getOutput() . $process->getErrorOutput(),
        );
    }
    public function getRequest(): \Magento\TestFramework\Request
    {
        $request = parent::getRequest();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Magento\TestFramework\Request::class, $request);
        return $request;
    }

    public function getResponse(): \Magento\Framework\App\Response\Http
    {
        $response = parent::getResponse();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Magento\Framework\App\Response\Http::class, $response);
        return $response;
    }

    private function objects(): \Magento\TestFramework\ObjectManager
    {
        \PHPUnit\Framework\Assert::assertInstanceOf(\Magento\TestFramework\ObjectManager::class, $this->_objectManager);
        return $this->_objectManager;
    }

    private function headers(): \Laminas\Http\Headers
    {
        $headers = $this->getRequest()->getHeaders();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Laminas\Http\Headers::class, $headers);
        return $headers;
    }
}
