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
// Звіт про витрати майстрам: команда сама шле його лише щопонеділка й 1 числа.
Schedule::command('reports:usage-staff')->dailyAt('09:00')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
// Офіційний курс НБУ на сьогодні й завтра (на завтра НБУ встановлює його по обіді).
Schedule::command('fx:sync-nbu')->dailyAt('16:30')->timezone('Europe/Kyiv')->onOneServer()->withoutOverlapping();
