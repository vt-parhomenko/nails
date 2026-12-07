<?php

namespace App\Modules\Identity\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 403 no_active_membership (арх. 7.11): код правильний, але в користувача немає жодного активного членства.
 * Відповідь можлива лише після вірного коду, тож нічого не розкриває стороннім.
 */
final class NoActiveMembership extends ApiProblem
{
    public const int STATUS = 403;

    public const string CODE = 'no_active_membership';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE);
    }
}
