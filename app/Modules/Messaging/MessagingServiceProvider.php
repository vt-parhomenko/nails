<?php

namespace App\Modules\Messaging;

use App\Modules\Messaging\Support\DatabaseChannelAccountResolver;
use App\Platform\Security\ChannelSecretsKeyCheck;
use App\Platform\Tenancy\Contracts\ChannelAccountResolver;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Messaging (арх. 3.2, 13): канали, вебхуки, вхідний конвеєр, розмови й повідомлення (задача 2.1.1).
 *
 * - Акаунт каналу за uuid з адреси вебхука — channel_account_route() замість закритої заглушки ядра (tenant.channel_account).
 * - Без ключа секретів каналів застосунок не стартує (ChannelSecretsKeyCheck, арх. 13.2.1): перевіряються HTTP-воркери,
 *   Octane, Horizon, черги, планувальник і optimize/config:cache.
 */
final class MessagingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Без стану (SECURITY DEFINER-функція поза транзакцією тенанта), тож звичайне зв'язування.
        $this->app->bind(ChannelAccountResolver::class, DatabaseChannelAccountResolver::class);
    }

    public function boot(): void
    {
        $app = $this->app;

        if ($app instanceof Application) {
            ChannelSecretsKeyCheck::enforce($app, $app->make('config'));
        }
    }
}
