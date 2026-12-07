<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Events\ModelParamsMismatched;
use App\Modules\Ai\Support\CatalogSnapshot;
use App\Modules\Ai\Support\ModelParamsCheck;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * ai:check-model-params (арх. 8.2): чи кожну роль з config/ai.php і ai_settings.model_overrides можна надіслати з
 * require_parameters: true — кожна модель ланцюжка має доступний ZDR-ендпоінт з усіма параметрами, що ми надсилаємо;
 * моделі STT мають ZDR-ендпоінт; сімейства охоронця й клієнтського агента не перетинаються.
 *
 * У CI — на знімку каталогу без БД (--snapshot, валить збірку); на старті scheduler і після openrouter:sync-models —
 * на живому каталозі ai_models з --alert (алерт власнику системи).
 */
final class CheckModelParamsCommand extends Command
{
    protected $signature = 'ai:check-model-params
        {--snapshot= : Файл знімка каталогу замість ai_models (без БД; без значення — config ai.catalog_snapshot)}
        {--alert : Надіслати алерт власнику системи, якщо є проблеми}';

    protected $description = 'Check that every AI role model chain has a routable ZDR endpoint with all parameters we send';

    public function handle(ModelCatalog $catalog, DatabaseManager $db, Dispatcher $events): int
    {
        $overrides = [];

        if ($this->input->hasParameterOption('--snapshot')) {
            $option = $this->option('snapshot');
            $path = is_string($option) && $option !== '' ? $option : config()->string('ai.catalog_snapshot');

            try {
                $catalog = CatalogSnapshot::read($path);
            } catch (InvalidArgumentException) {
                $this->error((string) __('ai.check.snapshot_missing', ['path' => $path]));

                return self::FAILURE;
            }
        } else {
            foreach ($db->connection(TenantDb::CONNECTION)->select('select tenant_id, model_overrides from ai_model_overrides()') as $row) {
                $row = (array) $row;
                $overrides[] = ['tenant_id' => (string) $row['tenant_id'], 'model_overrides' => (string) $row['model_overrides']];
            }
        }

        $result = (new ModelParamsCheck($catalog))->run($overrides);

        foreach ($result['plans'] as $plan) {
            $this->line($plan);
        }

        if ($result['problems'] === []) {
            $this->info((string) __('ai.check.ok', ['roles' => count(config()->array('ai.roles')), 'stt' => count((array) config('ai.stt.models'))]));

            return self::SUCCESS;
        }

        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        $this->error((string) __('ai.check.failed', ['count' => count($result['problems'])]));

        if ($this->option('alert')) {
            $events->dispatch(new ModelParamsMismatched($result['problems']));
        }

        return self::FAILURE;
    }
}
