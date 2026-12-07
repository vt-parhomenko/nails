<?php

namespace App\Modules\Tenants\Enums;

/**
 * Як показувати адресу майстра (арх. 4.2, 4.11): точно чи лише район.
 */
enum AddressPrecision: string
{
    case Exact = 'exact';

    case District = 'district';
}
