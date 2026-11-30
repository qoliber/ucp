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

class ProfileUri
{
    /**
     * Validate a bounded HTTPS discovery URI without retrieving it.
     *
     * @param mixed $uri
     * @return bool
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- This shared validator is pure and has no dependencies.
    public static function isValid(mixed $uri): bool
    {
        if (!is_string($uri) ||
            strlen($uri) > 2048 ||
            preg_match('/[\x00-\x20\x7f\\\\]/', $uri) === 1 ||
            filter_var($uri, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Inspect only a previously validated URI.
        $parts = parse_url($uri);
        return is_array($parts) &&
            ($parts['scheme'] ?? '') === 'https' &&
            isset($parts['host']) &&
            !isset($parts['user']) &&
            !isset($parts['pass']) &&
            !isset($parts['query']) &&
            !isset($parts['fragment']) &&
            ($parts['path'] ?? '') === '/.well-known/ucp';
    }
}
