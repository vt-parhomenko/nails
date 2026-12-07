<?php

namespace App\Modules\Ops;

use App\Modules\Ops\Console\Commands\CatalogSeedCommand;
use App\Modules\Ops\Console\Commands\ChannelsReencryptSecretsCommand;
use App\Modules\Ops\Console\Commands\ClientEraseCommand;
use App\Modules\Ops\Console\Commands\ConsentPublishCommand;
use App\Modules\Ops\Console\Commands\CreditsGrantCommand;
use App\Modules\Ops\Console\Commands\CreditsReportCommand;
use App\Modules\Ops\Console\Commands\CreditsSetAllowanceCommand;
use App\Modules\Ops\Console\Commands\DemoSeedCommand;
use App\Modules\Ops\Console\Commands\LoginCodeCommand;
use App\Modules\Ops\Console\Commands\NamesSeedCommand;
use App\Modules\Ops\Console\Commands\TenantCreateCommand;
use App\Modules\Ops\Console\Commands\TenantResumeCommand;
use App\Modules\Ops\Console\Commands\TenantStaffAddCommand;
use App\Modules\Ops\Console\Commands\TenantSuspendCommand;
use App\Modules\Ops\Contracts\EvalFixtures;
use App\Modules\Ops\Support\EvalFixtureBuilder;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Ops (арх. 3.2): консоль оператора замість супер-адмінки (арх. 14.7). Кожна команда — OperatorCommand,
 * тож її виклик пишеться в ops_audit_log; бізнес-логіку виконують Actions відповідних модулів.
 */
final class OpsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Кабінети evals агента майстра (задача 1.5.7): лише середовища eval і testing (перевіряє сам будівник).
        $this->app->scoped(EvalFixtures::class, EvalFixtureBuilder::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                TenantCreateCommand::class,
                LoginCodeCommand::class,
                ConsentPublishCommand::class,
                CatalogSeedCommand::class,
                DemoSeedCommand::class,
                NamesSeedCommand::class,
                ClientEraseCommand::class,
                ChannelsReencryptSecretsCommand::class,
                TenantStaffAddCommand::class,
                TenantSuspendCommand::class,
                TenantResumeCommand::class,
                CreditsSetAllowanceCommand::class,
                CreditsGrantCommand::class,
                CreditsReportCommand::class,
            ]);
        }
    }
}
