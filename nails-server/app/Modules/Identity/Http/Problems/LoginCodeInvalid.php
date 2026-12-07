<?php

namespace App\Modules\Identity\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 422 login_code_invalid (арх. 7.11): неправильний або прострочений код, невідомий номер чи вимкнений користувач —
 * навмисно одна відповідь. errors.code дає застосунку підсвітити поле коду.
 */
final class LoginCodeInvalid extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'login_code_invalid';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE, errors: ['code' => [__('auth.login_code_invalid')]]);
    }
}
