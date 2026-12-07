<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Data\StaffServiceOverride;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Послуги майстра (PUT /staff/{id}/services, арх. 4.3, 6.1): чи виконує він кожну послугу й чи має власні ціну
 * й тривалість. Замінює налаштування майстра цілком: послуга, якої немає в списку, повертається до типового —
 * виконує за ціною й тривалістю послуги.
 *
 * - staff_services зберігає лише відмінності від типового: тоді нова послуга вмикається всім майстрам без вставок.
 * - Ексклюзивний key(tenant, staff, 'schedule') (TenantLocks): тривалість майстра змінює його вікна так само, як
 *   розклад, тож зміна серіалізується з повторною перевіркою запису (арх. 6.5).
 * - Послуги — живі послуги тенанта (FOR SHARE); тривалість основної й комбо — щонайменше 1 хв.
 * - Нічого не змінилося — нічого не пишеться. Інакше action_log (staff_services.update зі станом до й після
 *   за послугами), calendar_version++ і ServicesChanged після коміту.
 *
 * Майстра перевіряє викликач (живий запис staff поточного тенанта); тут — лише захист від помилки програміста.
 */
#[Scoped]
final readonly class SetStaffServices
{
    public function __construct(
        private TenantDirectory $tenants,
        private TenantLocks $locks,
        private ServiceSideEffects $effects,
    ) {}

    /**
     * @param  list<StaffServiceOverride>  $settings  по одному на послугу
     *
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, string $staffId, array $settings, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        if ($this->tenants->staffMember($staffId) === null) {
            throw new LogicException('The staff member is not visible in the current tenant.');
        }

        $this->locks->scheduleExclusive($db, $staffId);
        $this->assertServices($db, $tenantId, $settings);

        $before = [];

        foreach ($db->table('staff_services')->where('tenant_id', $tenantId)->where('staff_id', $staffId)->get() as $row) {
            $before[(string) $row->service_id] = self::state((bool) $row->is_enabled, $row->price_amount, $row->duration_min);
        }

        $after = [];

        foreach ($settings as $setting) {
            if (! $setting->isDefault()) {
                $after[$setting->serviceId] = self::state($setting->isEnabled, $setting->priceAmount, $setting->durationMin);
            }
        }

        ksort($before);
        ksort($after);

        if ($before === $after) {
            return;
        }

        $db->table('staff_services')->where('tenant_id', $tenantId)->where('staff_id', $staffId)->delete();
        $db->table('staff_services')->insert(array_map(static fn (string $serviceId, array $state): array => [
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'service_id' => $serviceId,
            'is_enabled' => $state['is_enabled'],
            'price_amount' => $state['price_amount'],
            'duration_min' => $state['duration_min'],
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ], array_keys($after), $after));

        $changed = array_keys(array_filter(
            $before + $after,
            static fn (string $serviceId): bool => ($before[$serviceId] ?? null) !== ($after[$serviceId] ?? null),
            ARRAY_FILTER_USE_KEY,
        ));

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'staff',
            entityId: $staffId,
            operation: 'staff_services.update',
            before: array_intersect_key($before, array_flip($changed)),
            after: array_intersect_key($after, array_flip($changed)),
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, array_map(strval(...), $changed));
    }

    /**
     * @param  list<StaffServiceOverride>  $settings
     *
     * @throws ValidationException
     */
    private function assertServices(Connection $db, string $tenantId, array $settings): void
    {
        if ($settings === []) {
            return;
        }

        $kinds = $db->table('services')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', array_map(static fn (StaffServiceOverride $s): string => $s->serviceId, $settings))
            ->whereNull('deleted_at')
            ->sharedLock()
            ->pluck('kind', 'id');

        $errors = [];

        foreach ($settings as $index => $setting) {
            $kind = $kinds->get($setting->serviceId);

            if (! is_string($kind)) {
                $errors["services.{$index}.service_id"] = (string) __('catalog.linked_service_missing');
            } elseif ($setting->durationMin !== null && $setting->durationMin < ServiceKind::from($kind)->minDurationMin()) {
                $errors["services.{$index}.duration_min"] = (string) __('catalog.duration_positive');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array{is_enabled: bool, price_amount: int|null, duration_min: int|null}
     */
    private static function state(bool $isEnabled, mixed $priceAmount, mixed $durationMin): array
    {
        return [
            'is_enabled' => $isEnabled,
            'price_amount' => is_numeric($priceAmount) ? (int) $priceAmount : null,
            'duration_min' => is_numeric($durationMin) ? (int) $durationMin : null,
        ];
    }
}
