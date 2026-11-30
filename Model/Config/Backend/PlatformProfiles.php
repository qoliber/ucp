<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Qoliber\Ucp\Model\ProfileUri;

/**
 * Validates the merchant-maintained platform profile snapshots before they are saved.
 */
class PlatformProfiles extends Value
{
    /**
     * Largest value core_config_data.value (TEXT) stores without truncation.
     */
    public const MAX_BYTES = 65535;

    /**
     * Validate cached platform profiles before replacing saved configuration.
     *
     * @return Value
     */
    public function beforeSave()
    {
        $value = (string) $this->getValue();
        if (strlen($value) > self::MAX_BYTES || !str_starts_with(ltrim($value), '{')) {
            throw new LocalizedException(
                __('Platform profiles must be a JSON object no larger than 64 KiB.'),
            );
        }
        try {
            $profiles = json_decode($value, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LocalizedException(__('Platform profiles contain invalid JSON.'));
        }
        if (!($profiles instanceof \stdClass) || count(get_object_vars($profiles)) > 50) {
            throw new LocalizedException(__('Configure at most 50 cached platform profiles.'));
        }
        foreach (get_object_vars($profiles) as $url => $profile) {
            if (!ProfileUri::isValid($url) ||
                !($profile instanceof \stdClass) ||
                !(($profile->ucp ?? null) instanceof \stdClass) ||
                !is_string($profile->ucp->version ?? null) ||
                preg_match('/^\d{4}-\d{2}-\d{2}(?:\.pre[1-9]\d*)?$/D', $profile->ucp->version) !== 1 ||
                !(($profile->ucp->capabilities ?? null) instanceof \stdClass)
            ) {
                throw new LocalizedException(
                    __(
                        'Each cached profile requires an HTTPS discovery URI, protocol version and capabilities.',
                    ),
                );
            }
            foreach (get_object_vars($profile->ucp->capabilities) as $candidates) {
                if (!is_array($candidates) || !array_is_list($candidates) || $candidates === []) {
                    throw new LocalizedException(
                        __('Each capability requires a nonempty list of versioned objects.'),
                    );
                }
                foreach ($candidates as $candidate) {
                    if (!($candidate instanceof \stdClass) ||
                        !is_string($candidate->version ?? null) ||
                        preg_match('/^\d{4}-\d{2}-\d{2}(?:\.pre[1-9]\d*)?$/D', $candidate->version) !== 1
                    ) {
                        throw new LocalizedException(
                            __('Each cached capability requires a valid protocol version.'),
                        );
                    }
                }
            }
        }
        return parent::beforeSave();
    }
}
