<?php

use Illuminate\Database\Schema\Blueprint;
use Tests\Support\Tenancy\Probe;

/*
 * Макроси міграцій (арх. 5.2): SQL, який вони генерують. Що він дає в каталозі — RlsCatalogTest.
 */

function blueprintSql(Closure $definition): array
{
    $blueprint = new Blueprint(Probe::migrator(), 'rls_macro_probe');
    $definition($blueprint);

    return $blueprint->toSql();
}

it('enables and forces RLS with the tenant_isolation policy', function () {
    expect(blueprintSql(fn (Blueprint $t) => $t->tenantRls()))->toBe([
        'alter table "rls_macro_probe" enable row level security',
        'alter table "rls_macro_probe" force row level security',
        'create policy tenant_isolation on "rls_macro_probe" as permissive for all to nails_app'
            .' using ("tenant_id" = (select app_tenant_id())) with check ("tenant_id" = (select app_tenant_id()))',
    ]);
});

it('keys the tenants table by its own id', function () {
    expect(blueprintSql(fn (Blueprint $t) => $t->tenantRls('id'))[2])
        ->toContain('using ("id" = (select app_tenant_id())) with check ("id" = (select app_tenant_id()))');
});

it('builds composite foreign keys and revokes privileges from the app role only', function () {
    $sql = blueprintSql(function (Blueprint $t) {
        $t->tenantForeign('staff_id', 'staff');
        $t->revokeFromApp('update', 'DELETE');
    });

    expect($sql)->toContain(
        'alter table "rls_macro_probe" add constraint "rls_macro_probe_tenant_id_staff_id_foreign" foreign key ("tenant_id", "staff_id") references "staff" ("tenant_id", "id")',
        'revoke UPDATE, DELETE on table "rls_macro_probe" from nails_app',
    );
});

it('refuses privileges other than DML', function (array $privileges) {
    expect(fn () => blueprintSql(fn (Blueprint $t) => $t->revokeFromApp(...$privileges)))->toThrow(InvalidArgumentException::class);
})->with([
    'nothing' => [[]],
    'truncate' => [['TRUNCATE']],
    'injection' => [['DELETE; drop table x']],
]);
