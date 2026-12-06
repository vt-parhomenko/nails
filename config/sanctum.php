<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

/*
 * Sanctum (арх. 7.3). Зараз — лише Bearer-токени API майстра; stateful-сесії SPA (веб-адмінка на
 * app.example.ua) з'являться на етапі 3: тоді додати домен у stateful, 'web' у guard і ввімкнути routes.
 *
 * Строк дії задає обов'язковий personal_access_tokens.expires_at (90 днів, ковзний — config/auth.php, staff_tokens),
 * тож глобального expiration немає. Модель токена — App\Modules\Identity\Models\PersonalAccessToken.
 */

return [

    'stateful' => [],

    // Порожньо: auth:sanctum не перевіряє сесійних guard-ів, лише Bearer-токен.
    'guard' => [],

    'expiration' => null,

    // Стандартний запис last_used_at на кожному запиті вимкнено: його робить рідше й разом із продовженням
    // строку дії App\Modules\Identity\Listeners\RenewStaffToken (задача 1.1.8).
    'last_used_at' => false,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    // Маршрут /sanctum/csrf-cookie потрібен лише SPA з cookie-сесією (етап 3).
    'routes' => false,

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
