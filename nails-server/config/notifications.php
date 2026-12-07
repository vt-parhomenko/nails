<?php

/*
 * Сповіщення (арх. 9.3). Майстру — стрічка в застосунку (staff_notifications) і push (FCM — задача 1.4.6; до того push
 * лише пишеться в журнал, App\Modules\Notifications\Support\LogStaffPush). Власнику системи — журнал і пошта; службовий
 * Telegram-бот додасть задача 1.7.3 (Z12).
 */

return [

    /*
     * Пошта власника системи для алертів (пороги кредитів тенантів, денний ліміт AI). Порожня — алерт лише в журналі.
     * Поштовий транспорт — MAIL_* (config/mail.php): SMTP чи інший сервіс задає замовник (Z12).
     */
    'owner_email' => env('OPS_ALERT_EMAIL'),

    /*
     * Push майстру (FCM, задача 1.4.6; App\Modules\Notifications\Contracts\StaffPush). Поки Firebase-проєкту немає (Z8),
     * вимкнено: сповіщення лишається в стрічці staff_notifications, а відкритий застосунок дізнається про нього з realtime
     * notification.created (арх. 7.7). Увімкнути — STAFF_PUSH_ENABLED=true разом із FCM.
     */
    'push' => [
        'enabled' => (bool) env('STAFF_PUSH_ENABLED', false),
    ],

];
