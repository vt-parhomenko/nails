<?php

namespace App\Platform\Http\Problems;

use App\Platform\Http\Middleware\RequireIfMatch;

/**
 * 428 precondition_required (арх. 7.1, 7.11, RFC 6585): зміна ресурсу без заголовка If-Match з його версією
 * (або з нечисловим значенням). Це помилка клієнта-програми, а не людини: версію він бере з поля version
 * останньої відповіді.
 */
final class IfMatchRequired extends ApiProblem
{
    public const int STATUS = 428;

    public const string CODE = 'precondition_required';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE, detail: __('problems.details.if_match_required', ['header' => RequireIfMatch::HEADER]));
    }
}
