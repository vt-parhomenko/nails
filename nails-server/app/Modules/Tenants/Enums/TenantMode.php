<?php

namespace App\Modules\Tenants\Enums;

/**
 * Режим тенанта (глосарій, арх. 1.4). В інтерфейсі «Соло» / «Салон».
 */
enum TenantMode: string
{
    case Solo = 'solo';

    case Studio = 'studio';
}
