<?php

namespace App\Modules\Tenants\Exceptions;

use RuntimeException;

/**
 * Фото портфоліо немає серед фото поточного тенанта (чужий чи невідомий id): 404.
 */
final class PortfolioItemNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The portfolio item does not exist.');
    }
}
