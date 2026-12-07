<?php

/*
 * Агент майстра (арх. 8.5; задача 1.5.5): тексти подій ходу для застосунку (turn.status, turn.failed), картки відповіді
 * (turn.answer), помилки інструментів для моделі (message_uk) і назви дат. Без ПД, крім імен клієнтів, які вже бачить
 * майстер.
 */

return [

    'weekdays' => [1 => 'понеділок', 2 => 'вівторок', 3 => 'середа', 4 => 'четвер', 5 => "п'ятниця", 6 => 'субота', 7 => 'неділя'],
    'weekdays_short' => [1 => 'пн', 2 => 'вт', 3 => 'ср', 4 => 'чт', 5 => 'пт', 6 => 'сб', 7 => 'нд'],
    'months_genitive' => [
        1 => 'січня', 2 => 'лютого', 3 => 'березня', 4 => 'квітня', 5 => 'травня', 6 => 'червня',
        7 => 'липня', 8 => 'серпня', 9 => 'вересня', 10 => 'жовтня', 11 => 'листопада', 12 => 'грудня',
    ],
    'calendar_labels' => [
        'today' => 'сьогодні',
        'tomorrow' => 'завтра',
        'day_after_tomorrow' => 'післязавтра',
        'this_week' => 'цей тиждень',
        'next_week' => 'наступний тиждень',
    ],
    'parts_of_day' => [
        'morning' => 'зранку',
        'day' => 'вдень',
        'after_lunch' => 'після :time',
        'evening' => 'увечері',
    ],
    'duration' => [
        'minutes' => ':minutes хв',
        'hours' => ':hours год',
        'hours_minutes' => ':hours год :minutes хв',
    ],

    // turn.status: що агент робить зараз (арх. 8.5.1, крок 6).
    'status' => [
        'transcribing' => 'Розпізнаю команду…',
        'thinking' => 'Думаю…',
        'escalated' => 'Перевіряю ще раз уважніше…',
        'get_day' => 'Дивлюся :date…',
        'get_schedule' => 'Дивлюся розклад :from — :to…',
        'find_free_slots' => 'Шукаю вільний час :date…',
        'check_slot' => 'Перевіряю :date о :time…',
        'find_clients' => 'Шукаю клієнток «:query»…',
        'get_client' => 'Дивлюся картку клієнтки…',
        'get_appointments' => 'Дивлюся записи :date…',
        'get_services' => 'Шукаю послуги…',
        'get_booking_rules' => 'Дивлюся правила запису…',
        'get_stats' => 'Рахую статистику…',
    ],

    // turn.failed {code, message}: коди — App\Modules\Ai\Enums\AgentTurnError.
    'failed' => [
        'stt_failed' => 'Не вдалося розпізнати команду. Спробуйте ще раз або введіть текстом.',
        'turn_budget_exceeded' => 'Команда вийшла задовгою — спробуйте розбити на частини.',
        'turn_timeout' => 'Помічник не встиг відповісти. Спробуйте ще раз.',
        'turn_steps_exceeded' => 'Не вдалося розібрати команду. Спробуйте сказати простіше або розбити на частини.',
        'credits_exhausted' => 'Кредити AI вичерпано. Дії можна виконати вручну.',
        'ai_daily_limit' => 'Денний ліміт AI вичерпано, він оновиться о 00:00. Дії можна виконати вручну.',
        'ai_unavailable' => 'Помічник тимчасово недоступний. Спробуйте трохи пізніше.',
        'forbidden' => 'Немає доступу до кабінету.',
        'internal_error' => 'Щось пішло не так. Спробуйте ще раз.',
    ],

    // Помилки інструментів для моделі ({ok: false, error, message_uk}, арх. 8.5.3).
    'tools' => [
        'internal_error' => 'Інструмент зараз не відповів. Спробуй інший спосіб або скажи майстру, що дані недоступні.',
        'invalid_arguments' => 'Некоректні аргументи: :details',
        'unknown_ref' => 'Невідомий ref «:ref». Використовуй лише ref із результатів інструментів чи контексту цієї сесії.',
        'master_not_allowed' => 'Майстер студії бачить лише свій розклад і своїх клієнтів: master_ref тут не дозволено.',
        'range_too_long' => 'Завеликий період: не більше :days днів.',
        'invalid_date' => 'Дата має бути YYYY-MM-DD у межах року від сьогодні.',
        'invalid_time' => 'Час має бути HH:MM (24 год).',
        'service_required' => 'Потрібні service_refs (ref послуги з каталогу) або duration_min.',
        'service_unavailable' => 'Цю послугу майстер не виконує або її вимкнено: :details',
        'not_found' => 'Нічого не знайдено.',
        'unknown_service' => 'Послуги «:query» в каталозі немає.',
    ],

    // Картка відповіді (turn.answer, card_schema 1, арх. 8.5.4): лише детерміновані тексти з даних інструментів.
    'card' => [
        'title_slots' => ':date, :part',
        'title_slots_day' => ':date',
        'slots_label' => ':service (:duration)',
        'slots_label_master' => ':service (:duration) · :master',
        'no_slots' => ':label: вільного часу немає',
        'recommended_mark' => '★',
        'check_free' => ':date, :time — вільно (:service)',
        'check_outside' => ':date, :time — поза графіком (:service)',
        'check_conflict' => ':time не вміщується: :conflicts',
        'conflict' => ':time запис :client',
        'alternatives' => 'Найближчий вільний час',
        'appointments_title' => 'Записи: :period',
        'appointments_empty' => 'Записів немає',
        'appointment_line' => ':time · :client · :services',
        'day_off' => ':date — вихідний',
        'stats_title' => 'Статистика: :period',
        'stats_bookings' => 'Записів: :total (виконано :completed, скасовано :cancelled)',
        'stats_revenue' => 'Виручка: :revenue :currency (виконаних записів :completed)',
        'stats_cancellations' => 'Скасовано: :total (клієнтами :by_client, майстром :by_staff)',
    ],

    // POST /agent/turns: назви полів у помилках валідації й причини, чому аудіо не прийнято (VoiceInputRejected).
    'attributes' => [
        'client_turn_id' => 'ідентифікатор команди',
        'input' => 'спосіб введення',
        'audio' => 'аудіо',
        'audio_duration_ms' => 'тривалість аудіо',
        'text' => 'текст команди',
        'context' => 'контекст екрана',
        'context.screen' => 'екран',
        'context.date' => 'дата екрана',
        'context.appointment_id' => 'запис',
        'context.client_id' => 'клієнт',
        'context.staff_id' => 'майстер',
        'client_now' => 'час пристрою',
        'corrects_turn_id' => 'команда, яку виправлено',
    ],
    'audio_rejected' => [
        'empty' => 'Аудіо порожнє. Запишіть команду ще раз.',
        'too_large' => 'Аудіо завелике: не більше 2 МБ.',
        'too_long' => 'Команда задовга: не більше 60 секунд.',
        'unsupported_type' => 'Формат аудіо не підтримується: потрібен M4A (AAC).',
        'no_audio' => 'Аудіо немає.',
    ],
    'context_unknown' => 'Не знайдено або немає доступу.',

    // Промпт (арх. 8.5.2): ролі й підписи динамічної частини (статична — resources/prompts/master/system.md). Заглушка AI
    // шукає команду за рядком «command» — змінювати разом з App\Modules\Ai\Stub\StubTextGateway::command().
    'prompt' => [
        'context' => 'Контекст команди:',
        'now' => 'Зараз: :now, :weekday (часовий пояс :timezone, UTC:offset).',
        'calendar' => 'Календар:',
        'schedule' => 'Твій розклад на :days днів:',
        'default_date' => 'Дата, якщо її не названо: :date.',
        'default_screen' => ':date (дата відкритого дня)',
        'default_today' => 'сьогодні :today, якщо названий час ще не минув; інакше :next',
        'default_next' => ':next (найближчий робочий день)',
        'screen' => 'Екран застосунку: :screen.',
        'screen_date' => 'Екран застосунку: :screen, дата :date.',
        'open_appointment' => 'Відкрито запис :ref: :start, :client (:client_ref), :services, статус :status.',
        'open_client' => 'Відкрито картку клієнтки :ref: :name.',
        'open_master' => 'Майстер на екрані: :ref (:name).',
        'command' => 'Команда майстра: «:command»',
        'history_card' => '[Картка: :title]',
        'masters' => "Майстри студії (ref · ім'я): :masters. Без master_ref інструменти показують твої дані.",
        'masters_you' => ' (це ти)',
        'master_self' => 'Ти допомагаєш майстру :name.',
        'catalog_empty' => '- (порожній: послуг ще немає)',
        'combo' => 'комбо: :items',
        'addon' => 'додаткова',
        'addons' => 'додаткові: :items',
        'price_from' => 'від ',
        'role_owner_solo' => 'майстер (працює сама, соло)',
        'role_owner_studio' => 'власниця студії: бачить усіх майстрів, може передавати master_ref',
        'role_master' => 'майстер студії: бачить лише свій розклад і своїх клієнтів, master_ref не передає',
        'voice_note' => 'Команду розпізнано з голосу: можливі помилки розпізнавання (Лєна = Лена, тятниця = п\'ятниця, отмєна = відміна).',
        'catalog_too_large' => 'Каталог великий (:count послуг) — шукай послуги інструментом get_services.',
        'day_off' => 'вихідний',
        'breaks' => 'перерва :breaks',
        'appointments' => 'записів :count',
    ],

];
