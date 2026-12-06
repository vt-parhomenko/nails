<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Console\RolloverCreditsCommand;
use App\Modules\Billing\Console\SendUsageReportsCommand;
use App\Modules\Billing\Console\SyncAiModelsCommand;
use App\Modules\Billing\Console\SyncFxRatesCommand;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Contracts\CreditAllowances;
use App\Modules\Billing\Contracts\CreditUsage;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Support\DatabaseCostEstimator;
use App\Modules\Billing\Support\DatabaseCostMeter;
use App\Modules\Billing\Support\DatabaseCreditAllowances;
use App\Modules\Billing\Support\DatabaseCreditUsage;
use App\Modules\Billing\Support\DatabaseModelCatalog;
use App\Modules\Billing\Support\NbuRates;
use App\Modules\Billing\Support\OpenRouterCatalog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Billing (арх. 3.2, 8.9; задача 1.5.1): кредити — ліміти, баланс, незмінний журнал, перевірка лімітів перед
 * платним викликом (CostMeter), ціни моделей OpenRouter, курс НБУ, звіти. Публікує контракти CostMeter (для AI-шлюзу
 * 1.5.2 і SMS етапу 2), CostEstimator, ModelCatalog, CreditUsage (GET /usage, звіт майстру) і CreditAllowances.
 */
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Без стану: новий екземпляр на кожне отримання (арх. 3.2, правило 6: CostMeter — заново на кожну задачу).
        $this->app->bind(CostMeter::class, DatabaseCostMeter::class);
        $this->app->bind(CostEstimator::class, DatabaseCostEstimator::class);
        $this->app->bind(ModelCatalog::class, DatabaseModelCatalog::class);
        // Читає дані поточного тенанта, тож scoped.
        $this->app->scoped(CreditUsage::class, DatabaseCreditUsage::class);
        $this->app->scoped(CreditAllowances::class, DatabaseCreditAllowances::class);

        $this->app->bind(OpenRouterCatalog::class, fn (Application $app): OpenRouterCatalog => new OpenRouterCatalog(
            $app->make(HttpFactory::class),
            config()->string('billing.openrouter.base_url'),
        ));
        $this->app->bind(NbuRates::class, fn (Application $app): NbuRates => new NbuRates(
            $app->make(HttpFactory::class),
            config()->string('billing.nbu.url'),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                RolloverCreditsCommand::class,
                SendUsageReportsCommand::class,
                SyncFxRatesCommand::class,
                SyncAiModelsCommand::class,
            ]);
        }
    }
}
