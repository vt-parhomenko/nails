<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Поліморфні зв'язки (tokenable токенів) зберігають лише аліаси з morph map, які реєструють модулі:
        // ім'я класу в БД зламалося б при перейменуванні, а незареєстрована модель — помилка, а не тихий запис.
        Relation::requireMorphMap();
    }
}
