<?php

namespace App\Modules\Identity\Exceptions;

use RuntimeException;

/**
 * Код входу не видається: користувача з таким телефоном немає або його вимкнено (арх. 7.3).
 * Майстрів реєструє лише консоль оператора (tenant:create).
 */
final class LoginNotAllowed extends RuntimeException
{
    public const string UNKNOWN_PHONE = 'unknown_phone';

    public const string USER_DISABLED = 'user_disabled';

    private function __construct(public readonly string $reason)
    {
        parent::__construct("Login code is not allowed: {$reason}.");
    }

    public static function unknownPhone(): self
    {
        return new self(self::UNKNOWN_PHONE);
    }

    public static function userDisabled(): self
    {
        return new self(self::USER_DISABLED);
    }
}
