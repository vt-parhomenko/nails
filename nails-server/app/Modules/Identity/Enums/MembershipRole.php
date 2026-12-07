<?php

namespace App\Modules\Identity\Enums;

/**
 * Роль користувача в тенанті (tenant_memberships.role, глосарій арх. 1.4; видимість — арх. 5.6).
 */
enum MembershipRole: string
{
    case Owner = 'owner';

    case Master = 'master';
}
