<?php

use App\Modules\Identity\Models\User;

/*
 * Автентифікація (арх. 7.3). Майстер — глобальна модель users (модуль Identity), паролів немає.
 *
 * - API майстра: Bearer-токен Sanctum (guard sanctum реєструє сам пакет), тенант — із токена (tenant.token).
 * - Guard web (сесії) — для веб-адмінки етапу 3.
 * Скидання пароля не використовується, тож брокерів паролів немає.
 */

return [

    'defaults' => [
        'guard' => 'web',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
    ],

    /*
     * Одноразові коди входу (арх. 7.3): видає auth:login-code (пілот без SMS), перевірить POST /api/v1/auth/token.
     * У сховищі кешу (redis-cache) лежить лише HMAC коду (App\Modules\Identity\Support\LoginCodes).
     */
    'login_codes' => [
        'ttl_minutes' => 15,
        'max_attempts' => 5,

        /*
         * Постійний код демо-майстра для локальної розробки (ТЗ «Тестовий акаунт для локальної розробки», арх. 14.7):
         * задається лише в deploy/env/dev.env. Діє тільки за APP_ENV=local — це перевіряє код
         * (App\Modules\Identity\Support\LocalLoginCode), а не цей файл: у production і staging значення ігноруються.
         */
        'local' => [
            'phone' => env('LOCAL_LOGIN_PHONE'),
            'code' => env('LOCAL_LOGIN_CODE'),
        ],
    ],

    /*
     * Токени майстра (арх. 7.3; App\Modules\Identity\Actions\IssueStaffToken, Listeners\RenewStaffToken):
     * - строк дії 90 днів, ковзний: коли лишилося менше 60 днів, запит токеном продовжує його знову до 90;
     * - last_used_at пишеться не частіше ніж раз на 15 хв (замість кожного запиту, як у Sanctum);
     * - POST /api/v1/auth/token — до 10 запитів за 15 хв з однієї IP-адреси (арх. 7.10).
     */
    'staff_tokens' => [
        'ttl_days' => 90,
        'renew_below_days' => 60,
        'last_used_resolution_minutes' => 15,
        'login_attempts_per_ip' => 10,
        'login_attempts_window_minutes' => 15,
    ],

];
