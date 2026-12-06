<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Консольні команди й розклад планувальника (арх. 9.5). Сервіс scheduler запускає
 * `php artisan schedule:work`; задачі розкладу додаються тут разом з їхніми фічами,
 * з onOneServer() і withoutOverlapping().
 */

// Автозавершення записів через 12 год після кінця і нагадування про pending понад 2 год (задача 1.2.5).
Schedule::command('appointments:autocomplete')->hourly()->onOneServer()->withoutOverlapping();
