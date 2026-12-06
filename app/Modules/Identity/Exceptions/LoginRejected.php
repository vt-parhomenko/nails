<?php

namespace App\Modules\Identity\Exceptions;

use RuntimeException;

/**
 * Вхід майстра відхилено (арх. 7.3).
 *
 * - invalid_code — код неправильний, прострочений, використаний, вичерпано спроби, або номера немає чи користувача
 *   вимкнено: ці випадки навмисно не розрізняються, щоб відповідь не розкривала зареєстровані номери;
 * - tenant_not_allowed — у вказаному кабінеті немає активного членства;
 * - no_membership — код правильний, але активних членств немає взагалі;
 * - tenant_suspended — членства є, але лише в призупинених кабінетах (tenant:suspend), або вказаний кабінет призупинено.
 */
final class LoginRejected extends RuntimeException
{
    public const string INVALID_CODE = 'invalid_code';

    public const string TENANT_NOT_ALLOWED = 'tenant_not_allowed';

    public const string NO_MEMBERSHIP = 'no_membership';

    public const string TENANT_SUSPENDED = 'tenant_suspended';

    private function __construct(public readonly string $reason)
    {
        parent::__construct("Login rejected: {$reason}.");
    }

    public static function invalidCode(): self
    {
        return new self(self::INVALID_CODE);
    }

    public static function tenantNotAllowed(): self
    {
        return new self(self::TENANT_NOT_ALLOWED);
    }

    public static function noMembership(): self
    {
        return new self(self::NO_MEMBERSHIP);
    }

    public static function tenantSuspended(): self
    {
        return new self(self::TENANT_SUSPENDED);
    }
}
