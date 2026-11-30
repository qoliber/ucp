<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'Qoliber_Ucp',
    __DIR__
);
