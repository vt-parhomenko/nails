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
    ],

];
