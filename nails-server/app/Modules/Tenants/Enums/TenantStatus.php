<?php

namespace App\Modules\Tenants\Enums;

/**
 * Стан тенанта: оператор призупиняє й відновлює його консоллю (tenant:suspend|resume, арх. 14.7).
 */
enum TenantStatus: string
{
    case Active = 'active';

    case Suspended = 'suspended';
}
