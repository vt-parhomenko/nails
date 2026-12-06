<?php

use App\Platform\Tenancy\Database\DbRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * app_tenant_id() — тенант поточної транзакції для політик RLS (арх. 5.2).
 * NULL, якщо контекст не задано: тоді політика tenant_isolation не пропускає жодного рядка.
 * Значення ставить лише App\Platform\Tenancy\TenantDb (set_config(..., true) у межах транзакції).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function app_tenant_id() returns uuid
                language sql stable parallel safe
            as $$ select nullif(current_setting('app.tenant_id', true), '')::uuid $$
            SQL);

        DB::statement('revoke all on function app_tenant_id() from public');
        DB::statement('grant execute on function app_tenant_id() to '.DbRoles::APP.', '.DbRoles::OPS);
    }

    public function down(): void
    {
        DB::statement('drop function if exists app_tenant_id()');
    }
};
