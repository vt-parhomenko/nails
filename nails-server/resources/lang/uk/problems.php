<?php

/*
 * Заголовки (title) відповідей application/problem+json за машинним кодом (арх. 7.1, 7.11).
 * Клієнти розрізняють помилки за code; заголовок — лише короткий текст для людини.
 */

return [

    // Загальні HTTP-помилки (App\Platform\Http\ProblemRenderer).
    'bad_request' => 'Некоректний запит.',
    'unauthenticated' => 'Потрібно увійти.',
    'forbidden' => 'Недостатньо прав.',
    'not_found' => 'Не знайдено.',
    'method_not_allowed' => 'Метод не підтримується.',
    'not_acceptable' => 'Формат відповіді не підтримується.',
    'conflict' => 'Конфлікт даних.',
    'payload_too_large' => 'Запит завеликий.',
    'unsupported_media_type' => 'Формат даних не підтримується.',
    'session_expired' => 'Сесія застаріла. Оновіть сторінку.',
    'unprocessable' => 'Запит не можна виконати.',
    'too_many_requests' => 'Забагато запитів. Спробуйте пізніше.',
    'service_unavailable' => 'Сервіс тимчасово недоступний.',
    'server_error' => 'Внутрішня помилка сервера.',
    'http_error' => 'Помилка запиту.',
    'validation_failed' => 'Перевірте введені дані.',

    // Каталог арх. 7.11.
    'app_update_required' => 'Ця версія застосунку застаріла. Оновіть застосунок.',
    'login_code_invalid' => 'Неправильний номер телефону або код.',
    'no_active_membership' => 'Немає доступу до жодного кабінету.',
    'tenant_suspended' => 'Кабінет призупинено. Зверніться до підтримки.',
    'slot_taken' => 'Цей час уже зайнято.',
    'slot_not_offered' => 'На цей час онлайн-запис недоступний.',
    'contact_master' => 'Запис онлайн недоступний. Зв\'яжіться з майстром.',
    'idempotency_key_reuse' => 'Цей ключ Idempotency-Key уже використано з іншим запитом.',
    'version_mismatch' => 'Дані вже змінилися. Оновіть екран і спробуйте ще раз.',
    'precondition_required' => 'Потрібна версія ресурсу.',
    'service_in_use' => 'Послуга входить до комбо.',
    'outside_hours_confirmation_required' => 'Запис поза графіком потребує підтвердження.',
    'invalid_status_transition' => 'Дію не можна виконати із записом у цьому статусі.',
    'credits_exhausted' => 'Кредити AI вичерпано.',
    'ai_daily_limit' => 'Денний ліміт AI вичерпано.',
    'plan_stale' => 'План уже змінився.',
    'plan_expired' => 'Строк плану минув.',
    'undo_conflict' => 'Відкотити не вдалося.',
    'channel_unavailable' => 'Цим каналом зараз не можна написати клієнтці.',
    // Evals агента майстра (лише APP_ENV=eval, задача 1.5.7).
    'ai_eval_budget_exhausted' => 'Бюджет прогону evals вичерпано.',
    'ai_eval_not_allowed' => 'Середовище evals не на ключі nonprod.',

    // Тексти detail (не коди).
    'details' => [
        'if_match_required' => 'Додайте заголовок :header з версією ресурсу (поле version останньої відповіді).',
    ],

];
