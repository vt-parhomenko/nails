<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 402 credits_exhausted (арх. 7.11, 8.9): кредити тенанта за період вичерпано — команду агенту не прийнято, ручний
 * інтерфейс працює далі.
 */
final class CreditsExhausted extends ApiProblem
{
    public const int STATUS = 402;

    public const string CODE = 'credits_exhausted';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE, detail: (string) __('agent.failed.credits_exhausted'));
    }
}
