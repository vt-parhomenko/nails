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

];
