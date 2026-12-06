<?php

/*
 * Тексти консолі оператора (арх. 14.7).
 */

return [

    'tenant_create' => [
        'invalid_name' => 'Вкажіть назву тенанта (--name), до 100 символів.',
        'invalid_slug' => 'Неприпустимий slug «:slug»: 3–40 символів a-z, 0-9 і дефіс, без дефіса на краях, не зарезервоване слово.',
        'slug_taken' => 'Тенант зі slug «:slug» уже існує.',
        'invalid_phone' => 'Телефон власника (--owner-phone) має бути українським мобільним номером, наприклад +380671234567.',
        'invalid_owner_name' => "Ім'я власника (--owner-name) — до 100 символів.",
        'invalid_mode' => 'Режим (--mode) — solo або studio.',
        'invalid_timezone' => 'Невідомий часовий пояс «:timezone».',
        'created' => 'Тенант «:name» створено.',
        'owner_created' => 'новий користувач',
        'owner_existing' => 'наявний користувач',
        'next_steps' => 'Сторінка запису: :url. Код входу для власника: ops auth:login-code :phone',
    ],

    'login_code' => [
        'invalid_phone' => 'Телефон має бути українським мобільним номером, наприклад +380671234567.',
        'unknown_phone' => 'Користувача з таким телефоном немає. Майстрів реєструє tenant:create.',
        'user_disabled' => 'Користувача вимкнено, код не видається.',
        'issued' => 'Код входу для :phone: :code (дійсний :minutes хв, одноразовий).',
    ],

    'consent_publish' => [
        'invalid_kind' => 'Вид документа (--kind) — pd_consent або privacy.',
        'invalid_version' => 'Неприпустима версія «:version»: до 32 символів 0-9, A-Z, a-z, крапка, дефіс, підкреслення.',
        'file_missing' => 'Файл тексту не знайдено: :path',
        'published' => 'Опубліковано :kind версії :version (:locale), sha256 :sha.',
        'already_published' => ':kind версії :version (:locale) уже опубліковано з тим самим текстом — нічого не змінено.',
        'conflict' => ':kind версії :version (:locale) уже опубліковано з іншим текстом. Опублікований текст незмінний: збережіть зміни як нову версію.',
    ],

    'catalog_seed' => [
        'done' => 'Довідник оновлено. Категорії: +:categories_inserted, змінено :categories_updated, деактивовано :categories_deactivated. Послуги: +:services_inserted, змінено :services_updated, деактивовано :services_deactivated.',
        'unchanged' => 'Довідник уже актуальний — нічого не змінено.',
    ],

    'names_seed' => [
        'done' => 'Довідник імен оновлено: +:inserted, видалено :deleted; усього форм — :total.',
        'unchanged' => 'Довідник імен уже актуальний (:total форм) — нічого не змінено.',
    ],

    'staff_add' => [
        'invalid_phone' => 'Телефон майстра (--phone) має бути українським мобільним номером, наприклад +380501234567.',
        'invalid_name' => "Вкажіть ім'я майстра (--name), до 100 символів.",
        'invalid_role' => 'Роль (--role) — master або owner.',
        'exists' => 'Цей користувач уже учасник тенанта (staff_id :staff).',
        'added' => 'Майстра «:name» додано.',
        'switched_to_studio' => 'Тенант був у режимі «Соло» — тепер це студія.',
        'next_steps' => 'Графік майстру задають у застосунку (до того вікон немає). Код входу: ops auth:login-code :phone',
    ],

    'tenant_status' => [
        'suspended' => 'Тенант «:slug» призупинено: сторінки й застосунок недоступні, дані збережено.',
        'resumed' => 'Тенант «:slug» відновлено.',
        'already_suspended' => 'Тенант «:slug» уже призупинено — нічого не змінено.',
        'already_resumed' => 'Тенант «:slug» уже активний — нічого не змінено.',
    ],

    'tenant_not_found' => 'Тенанта «:tenant» не знайдено (slug активного тенанта або id).',

    'client_erase' => [
        'not_found' => 'Клієнта :client у цьому тенанті немає.',
        'merged' => 'Клієнта об\'єднано з :into — стирайте його (разом з ним стираються всі об\'єднані клієнти).',
        'done' => 'Персональні дані стерто: клієнтів — :clients, знеособлено записів — :appointments.',
    ],

    'demo_seed' => [
        'production_forbidden' => 'Демо-тенант не створюється в production.',
        'exists' => 'Демо-тенант «:slug» уже існує — нічого не змінено.',
        'created' => 'Демо-тенант «:slug» створено: :services послуги, розклад пн–пт 09:00–18:00.',
        'studio_created' => 'Демо-студію «:slug» створено: два майстри (пн–пт 09:00–18:00), :services послуг із комбо й додатковими, «будь-який вільний майстер», клієнт у чорному списку.',
        'appointments_created' => 'Додано демо-записів на найближчі робочі дні: :count.',
        'appointments_kept' => 'Майбутні записи вже є — нових демо-записів не додано.',
    ],

];
