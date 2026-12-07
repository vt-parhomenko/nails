<?php

namespace App\Modules\Ai;

use App\Modules\Ai\Console\CatalogSnapshotCommand;
use App\Modules\Ai\Console\CheckModelParamsCommand;
use App\Modules\Ai\Console\MasterTurnCommand;
use App\Modules\Ai\Console\PrunePayloadsCommand;
use App\Modules\Ai\Console\PruneVoiceAudioCommand;
use App\Modules\Ai\Console\ReconcileCostsCommand;
use App\Modules\Ai\Console\SetKeyLimitsCommand;
use App\Modules\Ai\Console\SmokeCommand;
use App\Modules\Ai\Console\SttBenchCommand;
use App\Modules\Ai\Console\StubTranscriptCommand;
use App\Modules\Ai\Console\SyncKeyUsageCommand;
use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Contracts\ClientAgent;
use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Events\ActionPlanChanged;
use App\Modules\Ai\Listeners\PublishPlanChanged;
use App\Modules\Ai\Listeners\ResetVocabulary;
use App\Modules\Ai\OpenRouter\NailsOpenRouterGateway;
use App\Modules\Ai\Stub\StubTextGateway;
use App\Modules\Ai\Stub\StubTranscriptionGateway;
use App\Modules\Ai\Support\OpenRouterAgentGateway;
use App\Modules\Ai\Support\OpenRouterSttGateway;
use App\Modules\Ai\Support\TenantClientAgent;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Clients\Events\ClientsChanged;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\AiManager;
use Laravel\Ai\Providers\OpenRouterProvider;

/**
 * Модуль Ai (арх. 3.2, 8; задача 1.5.2 — шлюз OpenRouter): контракти AgentGateway і SttGateway з laravel/ai 1.5.0 за
 * ними, драйвери SDK nails-openrouter (без власних повторів SDK, таймаут з'єднання) і nails-stub (детермінована
 * заглушка для dev без ключа), команди каталогу, ключів і звірки витрат. Розпізнавання мовлення (1.5.3): словник
 * VocabularyBuilder зі скиданням за подіями клієнтів, послуг і записів, голосові входи voice_inputs з аудіо на диску
 * voice, бенч ai:stt-bench. Агент майстра (1.5.5) і план дій з карткою, підтвердженням і відкатом (1.5.6); клієнтський
 * агент і охоронець — задачі 2.5, 2.6.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Без стану між викликами: новий на кожне отримання (арх. 3.2, правило 6), стан ходу — AgentRun.
        $this->app->bind(AgentGateway::class, OpenRouterAgentGateway::class);
        $this->app->bind(SttGateway::class, OpenRouterSttGateway::class);
        // Налаштування клієнтського агента для скриньки розмов (задача 2.1.3): читає дані тенанта, тож scoped.
        $this->app->scoped(ClientAgent::class, TenantClientAgent::class);
    }

    public function boot(): void
    {
        // Словник розпізнавання мовлення тенанта застаріває після змін клієнтів, послуг і записів (арх. 8.3).
        Event::listen([ClientsChanged::class, ServicesChanged::class, AppointmentChanged::class], ResetVocabulary::class);
        // Правка, відхилення, виконання й відкат плану агента — на інші пристрої майстра (арх. 7.7; задача 1.5.6).
        Event::listen(ActionPlanChanged::class, PublishPlanChanged::class);

        $this->callAfterResolving(AiManager::class, function (AiManager $manager): void {
            $manager->extend('nails-openrouter', function (Application $app, array $config): OpenRouterProvider {
                $events = $app->make(Dispatcher::class);
                $gateway = new NailsOpenRouterGateway($events);
                $provider = new OpenRouterProvider($config, $events);
                $provider->useTextGateway($gateway);
                $provider->useTranscriptionGateway($gateway);

                return $provider;
            });

            $manager->extend('nails-stub', function (Application $app, array $config): OpenRouterProvider {
                $events = $app->make(Dispatcher::class);
                $catalog = $app->make(ModelCatalog::class);

                $provider = new OpenRouterProvider($config, $events);
                $provider->useTextGateway(new StubTextGateway($catalog));
                $provider->useTranscriptionGateway(new StubTranscriptionGateway($catalog));

                return $provider;
            });
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                CheckModelParamsCommand::class,
                CatalogSnapshotCommand::class,
                SyncKeyUsageCommand::class,
                SetKeyLimitsCommand::class,
                ReconcileCostsCommand::class,
                PrunePayloadsCommand::class,
                PruneVoiceAudioCommand::class,
                SmokeCommand::class,
                MasterTurnCommand::class,
                SttBenchCommand::class,
                StubTranscriptCommand::class,
            ]);
        }
    }
}
