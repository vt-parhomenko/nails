<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Enums\AiRole;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;

/**
 * Ланцюжок моделей ролі (арх. 8.4): config ai.roles.{role}.models, для тенанта — ai_settings.model_overrides (A/B).
 * Перевизначення — {"роль": ["основна", "запасна", …]}; некоректне значення ігнорується (його ловить ai:check-model-params).
 */
final readonly class ModelChains
{
    public function __construct(private TenantDb $tenantDb) {}

    /**
     * @return list<string>
     */
    public static function configured(AiRole $role): array
    {
        return self::models(config("ai.roles.{$role->value}.models")) ?? [];
    }

    /**
     * @return list<string>
     */
    public function forTenant(string $tenantId, AiRole $role): array
    {
        $overrides = $this->tenantDb->run($tenantId, fn (Connection $db): mixed => $db->table('ai_settings')->where('tenant_id', $tenantId)->value('model_overrides'));

        return self::fromOverrides(is_string($overrides) ? $overrides : null, $role) ?? self::configured($role);
    }

    /**
     * Ланцюжок ролі з JSON перевизначень (null — перевизначення немає чи воно некоректне).
     *
     * @return list<string>|null
     */
    public static function fromOverrides(?string $json, AiRole $role): ?array
    {
        $overrides = $json === null ? null : json_decode($json, true);

        return is_array($overrides) ? self::models($overrides[$role->value] ?? null) : null;
    }

    /**
     * @return list<string>|null
     */
    private static function models(mixed $value): ?array
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return null;
        }

        foreach ($value as $model) {
            if (! is_string($model) || $model === '') {
                return null;
            }
        }

        return array_values(array_unique($value));
    }
}
