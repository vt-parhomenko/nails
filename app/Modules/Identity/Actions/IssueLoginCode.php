<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Exceptions\LoginNotAllowed;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\LoginCodes;

/**
 * Одноразовий код входу для наявного й не вимкненого користувача (арх. 7.3, команда auth:login-code).
 * users — глобальна таблиця, тож читання йде під nails_app без контексту тенанта.
 */
final class IssueLoginCode
{
    public function __construct(private readonly LoginCodes $codes) {}

    /**
     * @param  string  $phoneE164  уже нормалізований номер
     * @return array{code: string, ttl_minutes: int}
     *
     * @throws LoginNotAllowed
     */
    public function handle(string $phoneE164): array
    {
        $user = User::query()->where('phone_e164', $phoneE164)->first();

        if ($user === null) {
            throw LoginNotAllowed::unknownPhone();
        }

        if ($user->isDisabled()) {
            throw LoginNotAllowed::userDisabled();
        }

        return ['code' => $this->codes->issue($phoneE164), 'ttl_minutes' => $this->codes->ttlMinutes()];
    }
}
