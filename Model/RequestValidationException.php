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
 * A catalog request the agent must correct; reported as HTTP 400 with its message.
 */
class RequestValidationException extends \InvalidArgumentException
{
}
