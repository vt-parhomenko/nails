<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Консольні команди й розклад планувальника (арх. 9.5). Сервіс scheduler запускає
 * `php artisan schedule:work`; задачі розкладу додаються тут разом з їхніми фічами,
 * з onOneServer() і withoutOverlapping().
 */

// Автозавершення записів через 12 год після кінця і нагадування про pending понад 2 год (задача 1.2.5).
Schedule::command('appointments:autocomplete')->hourly()->onOneServer()->withoutOverlapping();

// Облік витрат (задача 1.5.1, арх. 8.9, 9.5): час — за Києвом, як період і доба кредитів.
// Перехід періоду: 1 числа expiry залишку й grant нового обсягу (щодня — на випадок пропущеного запуску).
Schedule::command('credits:rollover')->dailyAt('00:05')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Каталог OpenRouter → ai_models (ціни, параметри, ZDR-ендпоінти).
Schedule::command('openrouter:sync-models')->dailyAt('04:00')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();

// Шлюз OpenRouter (задача 1.5.2, арх. 8.2, 8.9, 9.5), за Києвом.
// Ланцюжки ролей на живому каталозі після синхронізації: розбіжність — алерт власнику системи.
Schedule::command('ai:check-model-params --alert')->dailyAt('04:10')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Щоденні ліміти ключів prod (від денних лімітів AI тенантів), nonprod і bench через Management API.
Schedule::command('openrouter:set-key-limits')->dailyAt('00:15')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Прострочені сирі запити й відповіді LLM (ai_payloads, 30 днів).
Schedule::command('ai:prune-payloads')->dailyAt('00:20')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Аудіо голосових команд зі строком, що минув (voice_inputs.retention_until, 30 днів; задача 1.5.3, арх. 9.6).
Schedule::command('ai:prune-voice-audio')->dailyAt('00:25')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Оцінки без usage.cost → факт з /generation; витрата ключа prod проти usage_events.
Schedule::command('ai:reconcile-costs')->dailyAt('03:00')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Витрати ключів nonprod і bench за добу → system_costs (до щоденного звіту власнику, 1.7.3).
Schedule::command('openrouter:sync-key-usage')->dailyAt('09:00')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Звіт про витрати майстрам: команда сама шле його лише щопонеділка й 1 числа.
Schedule::command('reports:usage-staff')->dailyAt('09:00')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Офіційний курс НБУ на сьогодні й завтра (на завтра НБУ встановлює його по обіді).
Schedule::command('fx:sync-nbu')->dailyAt('16:30')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
