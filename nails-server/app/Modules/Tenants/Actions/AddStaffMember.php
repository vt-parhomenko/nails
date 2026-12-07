<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Identity\Actions\FindOrCreateUser;
use App\Modules\Identity\Actions\GrantMembership;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Tenants\Data\AddedStaffMember;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Exceptions\StaffMemberExists;
use App\Modules\Tenants\Exceptions\TenantNotFound;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;

/**
 * Новий майстер тенанта (tenant:staff:add, арх. 14.7): користувач за телефоном (наявний або новий), запис staff
 * останнім за порядком і членство з роллю. Працює під nails_app у TenantDb::run() тенанта (RLS, арх. 5.5).
 *
 * - Користувач уже учасник тенанта — StaffMemberExists (одна людина — одне членство й один живий майстер).
 * - Соло-тенант із другим майстром стає студією (режим «Соло» з кількома майстрами не буває, арх. 7.15): mode,
 *   version++, action_log tenant.profile_update і TenantProfileChanged.
 * - Графіка новий майстер не отримує: доки його не задано, вікон немає (арх. 6.8).
 * - action_log staff.create (актор — оператор), calendar_version++ (склад кандидатів «будь-якого майстра», арх. 6.8)
 *   і StaffChanged після коміту.
 */
final readonly class AddStaffMember
{
    public function __construct(
        private FindOrCreateUser $users,
        private AddStaff $staff,
        private GrantMembership $memberships,
        private BumpCalendarVersion $calendarVersion,
        private Dispatcher $events,
    ) {}

    /**
     * @throws TenantNotFound
     * @throws StaffMemberExists
     */
    public function handle(Connection $db, string $tenantId, string $phoneE164, string $displayName, MembershipRole $role): AddedStaffMember
    {
        // FOR NO KEY UPDATE: режим може змінитися, а FK вставок (staff, членство) береже рядок від видалення.
        $tenant = $db->selectOne('select id, slug, mode, version from tenants where id = ? for no key update', [$tenantId])
            ?? throw new TenantNotFound($tenantId);

        $user = $this->users->handle($db, $phoneE164, $displayName);

        $existing = $db->table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $user['id'])->value('staff_id');

        if (is_string($existing)) {
            throw new StaffMemberExists($existing);
        }

        $position = (int) $db->table('staff')->where('tenant_id', $tenantId)->whereNull('deleted_at')->max('position') + 1;
        $staffId = $this->staff->handle($db, $tenantId, $user['id'], $displayName, $position);
        $membershipId = $this->memberships->handle($db, $tenantId, $user['id'], $staffId, $role);

        $switched = $tenant->mode === TenantMode::Solo->value;

        if ($switched) {
            $db->table('tenants')->where('id', $tenantId)->update([
                'mode' => TenantMode::Studio->value,
                'version' => $db->raw('version + 1'),
                'updated_at' => $db->raw('now()'),
            ]);

            ActionLog::record($db, $tenantId, ActorKind::Ops, null, entityType: 'tenant', entityId: $tenantId, operation: 'tenant.profile_update',
                before: ['mode' => TenantMode::Solo->value], after: ['mode' => TenantMode::Studio->value], versionAfter: (int) $tenant->version + 1);
        }

        ActionLog::record($db, $tenantId, ActorKind::Ops, null, entityType: 'staff', entityId: $staffId, operation: 'staff.create',
            after: ['role' => $role->value, 'membership_id' => $membershipId, 'position' => $position, 'user_created' => $user['created']], versionAfter: 1);

        $this->calendarVersion->handle($db, $tenantId);

        if ($switched) {
            $this->events->dispatch(new TenantProfileChanged($tenantId, (string) $tenant->slug, ['mode']));
        }

        $this->events->dispatch(new StaffChanged($tenantId, (string) $tenant->slug, [$staffId]));

        return new AddedStaffMember($staffId, $user['id'], $user['created'], $membershipId, $switched);
    }
}
