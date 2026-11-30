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

class Search extends AbstractCatalog
{
    /**
     * Identify the catalog search operation.
     *
     * @return string
     */
    protected function operation(): string
    {
        return 'search';
    }
}
