<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\TenantArgument;
use App\Modules\Tenants\Actions\AddStaffMember;
use App\Modules\Tenants\Data\AddedStaffMember;
use App\Modules\Tenants\Exceptions\StaffMemberExists;
use App\Platform\Support\PhoneNumber;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;

/**
 * tenant:staff:add (арх. 14.7, задача 1.2.9): новий майстер студії — користувач за телефоном, запис staff і членство.
 * Тенантна команда: під nails_app у TenantDb::run() тенанта (RLS, арх. 5.5). Соло-тенант стає студією. Графік майстру
 * задають у застосунку (до того вікон немає); вхід — тим самим auth:login-code.
 *
 *   docker compose run --rm ops tenant:staff:add olena-nails --phone=+380501234567 --name="Марія"
 */
final class TenantStaffAddCommand extends OperatorCommand
{
    protected $signature = 'tenant:staff:add
        {tenant : slug або id тенанта}
        {--phone= : Телефон майстра — за ним він входить у застосунок}
        {--name= : Ім\'я майстра, як його бачать клієнти}
        {--role=master : master або owner}';

    protected $description = 'Додати майстра в тенант (студію)';

    protected array $maskedPhoneInputs = ['phone'];

    public function handle(TenantArgument $tenants, TenantDb $tenantDb, AddStaffMember $add): int
    {
        $phone = PhoneNumber::normalizeUaMobile((string) $this->option('phone'));
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $this->option('name')));
        $role = MembershipRole::tryFrom((string) $this->option('role'));
        $errors = [];

        if ($phone === null) {
            $errors[] = __('ops.staff_add.invalid_phone');
        }

        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = __('ops.staff_add.invalid_name');
        }

        if ($role === null) {
            $errors[] = __('ops.staff_add.invalid_role');
        }

        foreach ($errors as $error) {
            $this->components->error($error);
        }

        if ($phone === null || $role === null || $errors !== []) {
            return self::FAILURE;
        }

        $tenantId = $tenants->resolve((string) $this->argument('tenant'));

        if ($tenantId === null) {
            $this->components->error(__('ops.tenant_not_found', ['tenant' => $this->argument('tenant')]));

            return self::FAILURE;
        }

        try {
            /** @var AddedStaffMember $added */
            $added = $tenantDb->run($tenantId, fn (Connection $db): AddedStaffMember => $add->handle($db, $tenantId, $phone, $name, $role));
        } catch (StaffMemberExists $e) {
            $this->components->error(__('ops.staff_add.exists', ['staff' => $e->staffId]));

            return self::FAILURE;
        }

        $this->components->info(__('ops.staff_add.added', ['name' => $name]));
        $this->components->twoColumnDetail('staff_id', $added->staffId);
        $this->components->twoColumnDetail('user_id', $added->userId.' ('.__(
            $added->userCreated ? 'ops.tenant_create.owner_created' : 'ops.tenant_create.owner_existing',
        ).')');
        $this->components->twoColumnDetail('membership_id', $added->membershipId);

        if ($added->switchedToStudio) {
            $this->components->warn(__('ops.staff_add.switched_to_studio'));
        }

        $this->line(__('ops.staff_add.next_steps', ['phone' => $phone]));

        return self::SUCCESS;
    }
}
