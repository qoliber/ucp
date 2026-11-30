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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads the UCP catalog configuration for a store view.
 */
class Config
{
    /**
     * Initialize the configuration reader.
     *
     * @param ScopeConfigInterface $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Read the effective catalog enablement for a store view.
     *
     * @param int $storeId
     * @return bool
     */
    public function isEnabled(int $storeId): bool
    {
        return $this->config->isSetFlag('qoliber_ucp/general/enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Read the verified platform profile snapshots for a store view.
     *
     * @param int $storeId
     * @return array<string,array<string,mixed>>
     */
    public function profiles(int $storeId): array
    {
        $value = trim((string) $this->config->getValue(
            'qoliber_ucp/general/platform_profiles',
            ScopeInterface::SCOPE_STORE,
            $storeId,
        ));
        if ($value === '') {
            return [];
        }
        if (!str_starts_with($value, '{')) {
            // Admin saves and config:set validate the value; one placed directly in env.php or config.php does not.
            $this->logger->error(
                'UCP Cached Platform Profiles are not a JSON object, so every agent request is refused.',
                ['store_id' => $storeId],
            );
            return [];
        }
        try {
            $profiles = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            $this->logger->error(
                'UCP Cached Platform Profiles are not valid JSON, so every agent request is refused.',
                ['store_id' => $storeId, 'error' => $error->getMessage()],
            );
            return [];
        }
        if (!is_array($profiles) || ($profiles !== [] && array_is_list($profiles))) {
            $this->logger->error(
                'UCP Cached Platform Profiles are not a JSON object, so every agent request is refused.',
                ['store_id' => $storeId],
            );
            return [];
        }
        return $profiles;
    }
}
