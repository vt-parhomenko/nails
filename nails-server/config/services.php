<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Cloudflare Turnstile на публічній формі запису (арх. 7.9). Ключі видає замовник у Cloudflare для домену (Z1–Z3);
     * до того — офіційні тестові ключі Cloudflare (dev, CI): sitekey 1x00000000000000000000AA,
     * secret 1x0000000000000000000000000000000AA. Відповідь на тестовий ключ проходить лише з allow_test_keys.
     */
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        // Очікуваний hostname у відповіді siteverify: хост публічних сторінок.
        'hostname' => env('TURNSTILE_HOSTNAME', parse_url((string) env('PUBLIC_BASE_URL', 'https://example.ua'), PHP_URL_HOST)),
        'allow_test_keys' => filter_var(env('TURNSTILE_ALLOW_TEST_KEYS', false), FILTER_VALIDATE_BOOL),
    ],

    /*
     * API Cloudflare для purge HTML публічних сторінок за URL (арх. 11.3, App\Platform\EdgeCache). Id зони домену
     * й токен API з правом Zone → Cache Purge видає замовник (Z1–Z3); порожні — purge лише пишеться в журнал.
     */
    'cloudflare' => [
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
