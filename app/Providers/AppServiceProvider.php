<?php

namespace App\Providers;

use App\Platform\EdgeCache\CloudflareEdgeCache;
use App\Platform\EdgeCache\EdgeCache;
use App\Platform\EdgeCache\NullEdgeCache;
use App\Platform\Http\RateLimits;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Purge HTML публічних сторінок (арх. 11.3): Cloudflare, коли замовник дав зону й токен, інакше лише журнал.
        $this->app->bind(EdgeCache::class, function (Application $app): EdgeCache {
            $zone = config('services.cloudflare.zone_id');
            $token = config('services.cloudflare.api_token');

            return is_string($zone) && $zone !== '' && is_string($token) && $token !== ''
                ? new CloudflareEdgeCache($app->make(HttpFactory::class), $zone, $token)
                : $app->make(NullEdgeCache::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Поліморфні зв'язки (tokenable токенів) зберігають лише аліаси з morph map, які реєструють модулі:
        // ім'я класу в БД зламалося б при перейменуванні, а незареєстрована модель — помилка, а не тихий запис.
        Relation::requireMorphMap();

        // Ліміти публічного API (арх. 7.10).
        RateLimits::register();
    }
}
