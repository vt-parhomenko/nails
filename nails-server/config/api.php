<?php

/*
 * API майстра (/api/v1) і публічний API (арх. 7).
 */

return [

    /*
     * Мінімальний versionCode Android-застосунку (заголовок X-App-Version, арх. 7.1). Старші збірки отримують
     * 426 app_update_required. Піднімається, коли сервер перестає підтримувати поведінку старих збірок.
     */
    'min_app_version' => (int) env('MIN_APP_VERSION', 1),

    /*
     * Курсорна пагінація списків (арх. 7.1): розмір сторінки за замовчуванням і найбільший (параметр per_page).
     */
    'pagination' => [
        'per_page' => 50,
        'max_per_page' => 100,
    ],

    /*
     * Ліміти — стартові значення арх. 7.10 [П] (App\Platform\Http\RateLimits).
     *
     * Публічний API сторінки запису (/api/public/v1/{slug}/…, арх. 7.5): GET доступності й тексту згоди — на IP
     * і тенант; POST запису — на IP (усі спроби, зокрема невдалі) і на телефон (лише створені записи);
     * керування записом за посиланням (/b/{code}, 1.3.3) — на IP.
     */
    'public' => [
        'reads_per_minute' => 60,
        // PUBLIC_BOOKINGS_PER_WINDOW — лише для стендів E2E (dev, CI e2e-public): Playwright робить кілька справжніх
        // записів поспіль з одного IP. На сервері змінну не задають (5, арх. 7.10).
        'bookings_per_window' => (int) env('PUBLIC_BOOKINGS_PER_WINDOW', 5),
        'bookings_window_minutes' => 10,
        'bookings_per_phone_per_hour' => 3,
        // PUBLIC_MANAGE_PER_MINUTE — так само лише для стендів E2E: сценарії керування записом відкривають /b/{code} і його
        // API десятки разів поспіль з одного IP. На сервері змінну не задають (30, арх. 7.10).
        'manage_per_minute' => (int) env('PUBLIC_MANAGE_PER_MINUTE', 30),
    ],

    // API майстра (/api/v1 з токеном): на токен.
    'staff' => [
        'requests_per_minute' => 300,
    ],

    // POST /auth/otp (SMS-код входу): на телефон і на IP.
    'auth_otp' => [
        'per_phone_per_minute' => 1,
        'per_phone_per_hour' => 5,
        'per_ip_per_hour' => 20,
    ],

    // POST /agent/turns (1.5): на користувача; кредити — окремо (арх. 8.9).
    'agent' => [
        'turns_per_minute' => 20,
    ],

];
