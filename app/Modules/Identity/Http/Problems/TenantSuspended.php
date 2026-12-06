<?php

namespace App\Modules\Identity\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 403 tenant_suspended (арх. 7.11, задача 1.2.9): кабінет призупинено оператором (tenant:suspend) — вхід і API майстра
 * недоступні, доки його не відновлять (tenant:resume). Дані не змінюються.
 */
final class TenantSuspended extends ApiProblem
{
    public const int STATUS = 403;

    public const string CODE = 'tenant_suspended';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE);
    }
}
