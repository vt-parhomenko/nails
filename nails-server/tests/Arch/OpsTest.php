<?php

use App\Modules\Ops\Console\Commands\CatalogSeedCommand;
use App\Modules\Ops\Console\Commands\CreditsReportCommand;
use App\Modules\Ops\Console\Commands\DemoSeedCommand;
use App\Modules\Ops\Console\Commands\NamesSeedCommand;
use App\Modules\Ops\Console\Commands\TenantCreateCommand;
use App\Modules\Ops\Console\Commands\TenantResumeCommand;
use App\Modules\Ops\Console\Commands\TenantSuspendCommand;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\EvalFixtureBuilder;
use App\Modules\Ops\Support\OpsAuditLog;
use App\Platform\Tenancy\OpsDb;
use Symfony\Component\Finder\Finder;

/*
 * Консоль оператора (арх. 5.5, 14.7, задача 1.1.4).
 *
 * З'єднання pgsql_ops (nails_ops, BYPASSRLS) — лише для міжтенантних операцій з переліку арх. 5.5. Перелік
 * закріплено тут: новий користувач OpsDb додається свідомо, з рев'ю й оновленням арх. 5.5.
 */

arch('only the cross-tenant operator commands and the audit log use pgsql_ops')
    ->expect(OpsDb::class)
    ->toOnlyBeUsedIn([
        TenantCreateCommand::class,
        CatalogSeedCommand::class,
        DemoSeedCommand::class,
        NamesSeedCommand::class,
        TenantSuspendCommand::class,
        TenantResumeCommand::class,
        // Міжтенантний credits:report без --tenant (арх. 5.5); з --tenant — під nails_app.
        CreditsReportCommand::class,
        // Кабінети evals агента майстра (задача 1.5.7, арх. 5.5): новий тенант на кейс, лише в середовищах eval і testing.
        EvalFixtureBuilder::class,
        OpsAuditLog::class,
    ]);

arch('every operator command is audited')
    ->expect('App\Modules\Ops\Console\Commands')
    ->classes()
    ->toExtend(OperatorCommand::class)
    ->toBeFinal();

it('names the pgsql_ops connection only in the config and in OpsDb', function () {
    $root = dirname(__DIR__, 2);
    $found = [];

    $files = Finder::create()->files()->name('*.php')
        ->in(array_map(fn (string $dir) => "{$root}/{$dir}", ['app', 'bootstrap', 'config', 'database', 'routes']))
        ->exclude('cache');

    foreach ($files as $file) {
        foreach (PhpToken::tokenize($file->getContents()) as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && str_contains($token->text, 'pgsql_ops')) {
                $found[] = substr($file->getRealPath(), strlen($root) + 1);
            }
        }
    }

    $found = array_values(array_unique($found));
    sort($found);

    expect($found)->toBe(['app/Platform/Tenancy/OpsDb.php', 'config/database.php']);
});
