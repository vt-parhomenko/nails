<?php

/*
 * Консоль оператора (арх. 14.7): команди запускаються як `docker compose run --rm ops <команда>`,
 * кожен виклик пишеться в ops_audit_log.
 */

return [

    /*
     * Хто запустив команду (ops_audit_log.operator). Сервіс ops у compose передає сюди користувача хоста
     * (SUDO_USER або USER). Якщо змінної немає — ім'я користувача процесу в контейнері.
     */
    'operator' => env('OPS_OPERATOR'),

];
