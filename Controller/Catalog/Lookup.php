<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Controller\Catalog;

class Lookup extends AbstractCatalog
{
    /**
     * Identify the catalog lookup operation.
     *
     * @return string
     */
    protected function operation(): string
    {
        return 'lookup';
    }
}
