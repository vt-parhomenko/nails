<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Billing\Contracts\ModelCatalog;

/**
 * Перевірка ai:check-model-params (арх. 8.2, 8.4): кожна роль з config/ai.php і з ai_settings.model_overrides разом
 * зі своїми fallback має доступний ZDR-ендпоінт з усіма параметрами, які ми надсилаємо (RequestParams); моделі STT
 * і кандидати бенчу — доступний ZDR-ендпоінт; кожна модель матриці evals (ai.evals.models) окремо в ролі агента майстра;
 * сімейства охоронця й клієнтського агента не перетинаються ні в конфігу, ні з перевизначеннями тенанта.
 */
final readonly class ModelParamsCheck
{
    public function __construct(private ModelCatalog $catalog) {}

    /**
     * @param  list<array{tenant_id: string, model_overrides: string}>  $overrides
     * @return array{problems: list<string>, plans: list<string>}
     */
    public function run(array $overrides = []): array
    {
        $params = new RequestParams($this->catalog);
        $problems = [];
        $plans = [];

        foreach (AiRole::cases() as $role) {
            $models = ModelChains::configured($role);

            try {
                $plan = $params->plan($role, $models);
                $plans[] = (string) __('ai.check.role', ['role' => $role->value, 'models' => implode(', ', $models), 'parameters' => implode(', ', $plan->parameters)]);
            } catch (ModelChainUnavailable $e) {
                array_push($problems, ...array_map(fn (string $problem): string => "{$role->value}: {$problem}", $e->problems));
            }
        }

        // Матриця evals (задача 1.5.7): кожна модель-кандидат окремо в ролі агента майстра (ai.evals.models).
        foreach ((array) config('ai.evals.models', []) as $model) {
            try {
                $plan = $params->plan(AiRole::MasterAgent, [(string) $model]);
                $plans[] = (string) __('ai.check.role', ['role' => 'evals '.AiRole::MasterAgent->value, 'models' => (string) $model, 'parameters' => implode(', ', $plan->parameters)]);
            } catch (ModelChainUnavailable $e) {
                array_push($problems, ...array_map(fn (string $problem): string => "evals {$model}: {$problem}", $e->problems));
            }
        }

        foreach (CatalogSnapshot::configuredModels() as $model) {
            if (! in_array($model, [...(array) config('ai.stt.models'), ...(array) config('ai.stt.bench_models')], true)) {
                continue;
            }

            try {
                $plans[] = (string) __('ai.check.stt', ['model' => $model, 'parameters' => implode(', ', $params->sttParameters($model))]);
            } catch (ModelChainUnavailable $e) {
                array_push($problems, ...array_map(fn (string $problem): string => "stt: {$problem}", $e->problems));
            }
        }

        array_push($problems, ...self::families(null));

        foreach ($overrides as $override) {
            $prefix = (string) __('ai.params.override', ['tenant' => $override['tenant_id']]);
            $decoded = json_decode($override['model_overrides'], true);

            foreach (is_array($decoded) ? array_keys($decoded) : [] as $roleName) {
                $role = AiRole::tryFrom((string) $roleName);
                $models = $role === null ? null : ModelChains::fromOverrides($override['model_overrides'], $role);

                if ($role === null || $models === null) {
                    $problems[] = "{$prefix}: ".__('ai.params.bad_override', ['role' => (string) $roleName]);

                    continue;
                }

                try {
                    $params->plan($role, $models);
                } catch (ModelChainUnavailable $e) {
                    array_push($problems, ...array_map(fn (string $problem): string => "{$prefix}, {$role->value}: {$problem}", $e->problems));
                }
            }

            array_push($problems, ...array_map(fn (string $problem): string => "{$prefix}: {$problem}", self::families($override['model_overrides'])));
        }

        return ['problems' => $problems, 'plans' => $plans];
    }

    /**
     * Сімейства (вендор до «/») ролей охоронця не перетинаються з клієнтським агентом (арх. 8.4).
     *
     * @return list<string>
     */
    public static function families(?string $overrides): array
    {
        $chain = fn (AiRole $role): array => ModelChains::fromOverrides($overrides, $role) ?? ModelChains::configured($role);
        $client = AiRole::from(config()->string('ai.guard.disjoint_families_with', 'client_agent'));
        $clientModels = $chain($client);
        $guardModels = [];

        foreach ((array) config('ai.guard.roles', []) as $role) {
            array_push($guardModels, ...$chain(AiRole::from((string) $role)));
        }

        $family = fn (string $model): string => strtolower(explode('/', $model, 2)[0]);
        $shared = array_values(array_unique(array_intersect(array_map($family, $guardModels), array_map($family, $clientModels))));

        return $shared === [] ? [] : [(string) __('ai.params.families', [
            'families' => implode(', ', $shared),
            'guard' => implode(', ', array_unique($guardModels)),
            'client' => implode(', ', $clientModels),
        ])];
    }
}
