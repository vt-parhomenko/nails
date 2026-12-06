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
     * Публічний API сторінки запису (/api/public/v1/{slug}/…, арх. 7.5). Ліміти — стартові значення арх. 7.10 [П]:
     * GET доступності й тексту згоди — на IP і тенант, POST запису — на IP (усі спроби, зокрема невдалі).
     */
    'public' => [
        'reads_per_minute' => 60,
        'bookings_per_window' => 5,
        'bookings_window_minutes' => 10,
    ],

];
