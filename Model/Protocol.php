<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Model;

class Protocol
{
    public const VERSION = '2026-08-25';
    public const SEARCH = 'dev.ucp.shopping.catalog.search';
    public const LOOKUP = 'dev.ucp.shopping.catalog.lookup';

    /**
     * @var StructuredField
     */
    private readonly StructuredField $structuredFields;

    /**
     * @param StructuredField|null $structuredFields parses the RFC 8941 UCP-Agent header
     */
    public function __construct(?StructuredField $structuredFields = null)
    {
        // Magento's interceptor generator cannot copy a `new` default value; qoliber/ucp-mcp plugs into this class.
        $this->structuredFields = $structuredFields ?? new StructuredField();
    }

    /**
     * Build the HTTPS business discovery profile.
     *
     * @param string $endpoint
     * @return array<string,mixed>
     */
    public function profile(string $endpoint): array
    {
        if (preg_match('#^https://[^/]+/#', $endpoint) !== 1) {
            throw new ProtocolException(
                'https_required',
                'UCP discovery requires an HTTPS storefront endpoint.',
                503,
            );
        }
        $capabilities = [];
        foreach ([self::SEARCH => 'catalog_search', self::LOOKUP => 'catalog_lookup'] as $name => $schema) {
            $capabilities[$name] = [
                [
                    'version' => self::VERSION,
                    'spec' =>
                        'https://ucp.dev/' .
                        self::VERSION .
                        '/specification/shopping/catalog/' .
                        ($schema === 'catalog_search' ? 'search' : 'lookup'),
                    'schema' => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/' . $schema . '.json',
                ],
            ];
        }
        return [
            'ucp' => [
                'version' => self::VERSION,
                'services' => [
                    'dev.ucp.shopping' => [
                        [
                            'version' => self::VERSION,
                            'transport' => 'rest',
                            'endpoint' => rtrim($endpoint, '/'),
                            'spec' => 'https://ucp.dev/' . self::VERSION . '/specification/overview',
                            'schema' =>
                                'https://ucp.dev/' . self::VERSION . '/services/shopping/rest.openapi.json',
                        ],
                    ],
                ],
                'capabilities' => $capabilities,
                'payment_handlers' => new \stdClass(),
            ],
        ];
    }
    /**
     * Describe the negotiated catalog capability and outcome.
     *
     * @param string $capability
     * @param bool $success
     * @return array<string,mixed>
     */
    public function metadata(string $capability, bool $success = true): array
    {
        return [
            'version' => self::VERSION,
            'status' => $success ? 'success' : 'error',
            'capabilities' => [$capability => [['version' => self::VERSION]]],
        ];
    }
    /**
     * Validate request headers and intersect cached platform capabilities.
     *
     * @param string $agent
     * @param string $requestId
     * @param array<string,array<string,mixed>> $cachedProfiles
     * @param string $capability
     * @return void
     */
    public function negotiate(
        string $agent,
        string $requestId,
        array $cachedProfiles,
        string $capability,
    ): void {
        if ($requestId === '' ||
            strlen($requestId) > 128 ||
            preg_match('/[\x00-\x20\x7f]/', $requestId) === 1
        ) {
            throw new ProtocolException(
                'invalid_request_id',
                'A bounded Request-Id header is required.',
                400,
            );
        }
        // UCP-Agent is an RFC 8941 Dictionary whose `profile` member must be a String. The whole field is parsed,
        // so other members, their parameters and quoted values are ignored safely; malformed fields and repeated
        // keys are rejected.
        try {
            $members = strlen($agent) > 2048 ? [] : $this->structuredFields->parseDictionary($agent);
        } catch (\InvalidArgumentException) {
            $members = [];
        }
        $profileMember = $members['profile'] ?? null;
        if ($profileMember === null || $profileMember['type'] !== 'string') {
            throw new ProtocolException(
                'invalid_profile_url',
                'A valid UCP-Agent profile URI is required.',
                400,
            );
        }
        $this->negotiateProfile((string) $profileMember['value'], $cachedProfiles, $capability);
    }

    /**
     * Negotiate a catalog capability from an onboarded platform snapshot.
     *
     * @param string $url
     * @param array<string,array<string,mixed>> $cachedProfiles
     * @param string $capability
     * @return void
     */
    public function negotiateProfile(string $url, array $cachedProfiles, string $capability): void
    {
        if (!ProfileUri::isValid($url)) {
            throw new ProtocolException(
                'invalid_profile_url',
                'Agent profiles must use HTTPS /.well-known/ucp.',
                400,
            );
        }
        $profile = $cachedProfiles[$url] ?? null;
        if (!is_array($profile)) {
            throw new ProtocolException(
                'profile_unreachable',
                'Platform profile is not present in the merchant-maintained discovery cache.',
                424,
            );
        }
        if (($profile['ucp']['version'] ?? null) !== self::VERSION) {
            throw new ProtocolException(
                'version_unsupported',
                'This catalog supports protocol version ' . self::VERSION . '.',
                422,
            );
        }
        $candidates = $profile['ucp']['capabilities'][$capability] ?? [];
        if (!is_array($candidates) || !array_is_list($candidates)) {
            throw new ProtocolException(
                'capabilities_incompatible',
                'No compatible catalog capability was negotiated.',
                200,
            );
        }
        foreach ($candidates as $candidate) {
            if (is_array($candidate) && ($candidate['version'] ?? null) === self::VERSION) {
                return;
            }
        }
        throw new ProtocolException(
            'capabilities_incompatible',
            'No compatible catalog capability was negotiated.',
            200,
        );
    }
}
