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

/**
 * Encodes keyset pagination cursors bound to a store and its search criteria.
 */
class Cursor
{
    /**
     * Encode a keyset cursor bound to its store and search criteria.
     *
     * @param int $afterId
     * @param int $storeId
     * @param string $criteria
     * @return string
     */
    public function encode(int $afterId, int $storeId, string $criteria): string
    {
        return rtrim(
            strtr(
                base64_encode(
                    (string) json_encode(
                        ['after' => $afterId, 'store' => $storeId, 'criteria' => hash('sha256', $criteria)],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
                '+/',
                '-_',
            ),
            '=',
        );
    }
    /**
     * Validate a cursor and recover its last scanned product identifier.
     *
     * @param string $token
     * @param int $storeId
     * @param string $criteria
     * @return int
     */
    public function decode(string $token, int $storeId, string $criteria): int
    {
        if (strlen($token) > 512 || preg_match('/^[A-Za-z0-9_-]+$/D', $token) !== 1) {
            throw new RequestValidationException('Invalid pagination cursor.');
        }
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Strictly decode a bounded JSON cursor.
            $json = base64_decode(strtr($token, '-_', '+/'), true);
            $data = json_decode($json !== false ? $json : '', true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RequestValidationException('Invalid pagination cursor.');
        }
        if (!is_array($data) ||
            ($data['store'] ?? null) !== $storeId ||
            !is_int($data['after'] ?? null) ||
            $data['after'] < 0 ||
            !is_string($data['criteria'] ?? null) ||
            !hash_equals(hash('sha256', $criteria), $data['criteria'])
        ) {
            throw new RequestValidationException('Pagination cursor belongs to another store or request.');
        }
        return $data['after'];
    }
}
