<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Data\TenantProfileChanges;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Events\TenantSlugChanged;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantLocks;
use BackedEnum;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Зміна профілю тенанта (PATCH /tenant, арх. 4.2, 7.4): назва, режим, адреса, координати й публічні контакти — єдине
 * джерело для лендінгу, «Поділитись» і відповіді contact_master — і з 1.3.1 slug (адреса сторінок). show_in_catalog
 * тут змінити не можна.
 *
 * У транзакції викликача під nails_app (RLS пропускає лише рядок поточного тенанта):
 * - рядок tenants блокується (FOR UPDATE), версія має збігатися з If-Match — інакше VersionConflict (412);
 * - contacts зливаються за ключами: null прибирає контакт, відсутній ключ лишає як було;
 * - режим «соло» не можна ввімкнути, поки активних майстрів більше одного (422 errors.mode);
 * - новий slug — під глобальними lock-ами старого й нового (TenantLocks::slugsExclusive): зайнятий іншим тенантом
 *   (поточний чи старий, tenant_slug_taken()) — 422 errors.slug; старий іде в tenant_slug_history (301 на новий),
 *   власний старий, якщо його повертають, звідти прибирається; подія TenantSlugChanged (purge старих адрес);
 * - нічого не змінилося — нічого не пишеться: версія та сама, події й журналу немає;
 * - інакше version++, action_log (tenant.profile_update з before/after змінених полів) і подія TenantProfileChanged
 *   після коміту (purge сторінок тенанта).
 */
final readonly class UpdateTenantProfile
{
    private const array COLUMNS = ['slug', 'name', 'mode', 'city', 'address', 'address_precision', 'lat', 'lng'];

    public function __construct(
        private TenantDirectory $tenants,
        private Dispatcher $events,
        private TenantLocks $locks,
    ) {}

    /**
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        int $expectedVersion,
        TenantProfileChanges $changes,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): TenantProfile {
        $row = $db->table('tenants')->where('id', $tenantId)->lockForUpdate()
            ->first(['version', 'contacts', ...self::COLUMNS])
            ?? throw new LogicException('The tenant row is not visible in the current transaction.');

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('tenant', $expectedVersion, (int) $row->version);
        }

        $before = self::snapshot($row);
        $after = self::apply($before, $changes);
        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return $this->profile($tenantId);
        }

        if (in_array('mode', $changed, true) && $after['mode'] === TenantMode::Solo->value) {
            $this->assertSoloAllowed($db);
        }

        if (in_array('slug', $changed, true)) {
            $this->moveSlug($db, $tenantId, (string) $before['slug'], (string) $after['slug']);
        }

        $update = array_intersect_key($after, array_flip($changed));

        if (isset($update['contacts'])) {
            $update['contacts'] = json_encode((object) $after['contacts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $db->table('tenants')->where('id', $tenantId)->update([
            ...$update,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'tenant',
            entityId: $tenantId,
            operation: 'tenant.profile_update',
            before: array_intersect_key($before, array_flip($changed)),
            after: array_intersect_key($after, array_flip($changed)),
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        $this->events->dispatch(new TenantProfileChanged($tenantId, (string) $after['slug'], $changed));

        if (in_array('slug', $changed, true)) {
            $this->events->dispatch(new TenantSlugChanged($tenantId, (string) $before['slug'], (string) $after['slug']));
        }

        return $this->profile($tenantId);
    }

    /**
     * Поточні значення в тій самій формі, що й зміни: рядки, значення переліків, контакти з відсортованими ключами.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(object $row): array
    {
        $values = [];

        foreach (self::COLUMNS as $column) {
            $value = $row->{$column} ?? null;
            $values[$column] = $value === null ? null : (string) $value;
        }

        $contacts = json_decode(is_string($row->contacts ?? null) ? $row->contacts : '{}', true, flags: JSON_THROW_ON_ERROR);
        $contacts = is_array($contacts) ? $contacts : [];
        ksort($contacts);
        $values['contacts'] = $contacts;

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function apply(array $values, TenantProfileChanges $changes): array
    {
        foreach ($changes->attributes as $column => $value) {
            $values[$column] = $value instanceof BackedEnum ? (string) $value->value : $value;
        }

        $contacts = is_array($values['contacts']) ? $values['contacts'] : [];

        foreach ($changes->contacts as $key => $value) {
            if ($value === null) {
                unset($contacts[$key]);
            } else {
                $contacts[$key] = $value;
            }
        }

        ksort($contacts);
        $values['contacts'] = $contacts;

        return $values;
    }

    /**
     * Старий slug — в історію (301), новий — вільний для цього тенанта (не поточний і не старий в іншого).
     *
     * @throws ValidationException
     */
    private function moveSlug(Connection $db, string $tenantId, string $old, string $new): void
    {
        $this->locks->slugsExclusive($db, [$old, $new]);
        $taken = $db->selectOne('select tenant_slug_taken(?) as taken', [$new]);

        if (! $taken instanceof stdClass || $taken->taken !== false) {
            throw ValidationException::withMessages(['slug' => __('tenants.slug_taken')]);
        }

        $db->table('tenant_slug_history')->where('slug', $new)->delete();
        $db->table('tenant_slug_history')->insert(['tenant_id' => $tenantId, 'slug' => $old, 'replaced_at' => $db->raw('now()')]);
    }

    private function assertSoloAllowed(Connection $db): void
    {
        $active = $db->table('staff')->where('is_active', true)->whereNull('deleted_at')->count();

        if ($active > 1) {
            throw ValidationException::withMessages(['mode' => __('tenants.solo_with_several_staff')]);
        }
    }

    private function profile(string $tenantId): TenantProfile
    {
        return $this->tenants->profile($tenantId) ?? throw new LogicException('The tenant is not visible.');
    }
}
