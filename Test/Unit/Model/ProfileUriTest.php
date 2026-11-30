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
use Qoliber\Ucp\Model\ProfileUri;

class ProfileUriTest extends TestCase
{
    public function testNonStringDiscoveryKeysFailValidationPredictably(): void
    {
        // Numeric JSON object keys become integer array keys after get_object_vars().
        foreach ([123, null, []] as $uri) {
            self::assertFalse(ProfileUri::isValid($uri));
        }
    }
}
