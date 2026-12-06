<?php

/*
 * Тексти сповіщень (арх. 9.3): майстру — у стрічці застосунку й push, власнику системи — журнал і пошта. Майстру —
 * лише відсотки, без сум.
 */

return [

    'credits' => [
        'low_title' => 'Кредити AI і SMS закінчуються',
        'low_body' => 'Залишилось :percent% кредитів на цей місяць.',
        'exhausted_title' => 'Кредити AI і SMS вичерпано',
        'exhausted_body' => 'Голосовий помічник і SMS зупинено до нового місяця чи поповнення. Розклад, записи й онлайн-запис працюють як завжди.',
        'daily_title' => 'Денний ліміт AI вичерпано',
        'daily_body' => 'Він оновиться о 00:00. Дії можна виконати вручну.',
    ],

    'owner' => [
        'usage_subject' => 'Кредити тенанта :slug: використано :percent%',
        'usage_body' => "Тенант :slug (:tenant) використав :percent% кредитів за :period.\nЗвіт: credits:report --tenant=:slug",
        'daily_subject' => 'Денний ліміт AI тенанта :slug вичерпано',
        'daily_body' => "Тенант :slug (:tenant) вичерпав денний ліміт AI на :day.\nЗвіт: credits:report --tenant=:slug",
    ],

];
