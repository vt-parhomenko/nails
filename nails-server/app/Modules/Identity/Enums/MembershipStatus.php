<?php

namespace App\Modules\Identity\Enums;

/**
 * Стан членства (tenant_memberships.status). Доступ до API тенанта дає лише active.
 */
enum MembershipStatus: string
{
    case Active = 'active';

    case Disabled = 'disabled';
}
