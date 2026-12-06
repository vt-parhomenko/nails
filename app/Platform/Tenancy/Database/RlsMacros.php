<?php

namespace App\Platform\Tenancy\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignIdColumnDefinition;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Fluent;
use InvalidArgumentException;

/**
 * Макроси міграцій для тенантних таблиць (арх. 4.0, 5.1, 5.2).
 *
 *   Schema::create('appointments', function (Blueprint $table) {
 *       $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
 *       $table->tenantId();                              // uuid tenant_id NOT NULL
 *       $table->uuid('staff_id');
 *       $table->unique(['tenant_id', 'id']);             // ціль складених FK
 *       $table->tenantForeign('staff_id', 'staff');      // (tenant_id, staff_id) → staff(tenant_id, id)
 *       $table->tenantRls();                             // ENABLE + FORCE RLS і політика tenant_isolation
 *   });
 *
 *   $table->tenantRls('id');                             // tenants: ключ — сам id
 *   $table->revokeFromApp('UPDATE', 'DELETE');           // append-only для nails_app
 *
 * Будь-яка нова таблиця має пройти тест каталогу RLS (tests/Feature/Tenancy/RlsCatalogTest.php).
 */
final class RlsMacros
{
    private const array REVOCABLE = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    public static function register(): void
    {
        Blueprint::macro('tenantId', function (): ForeignIdColumnDefinition {
            /** @var Blueprint $this */
            return $this->foreignUuid('tenant_id');
        });

        Blueprint::macro('tenantForeign', function (string $column, string $on, string $references = 'id'): ForeignKeyDefinition {
            /** @var Blueprint $this */
            return $this->foreign(['tenant_id', $column])->references(['tenant_id', $references])->on($on);
        });

        Blueprint::macro('tenantRls', function (string $column = 'tenant_id'): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('tenantRls', ['column' => $column]);
        });

        // Макрос прив'язується до Blueprint, тож self:: усередині вказував би вже на Blueprint.
        $revocable = self::REVOCABLE;

        Blueprint::macro('revokeFromApp', function (string ...$privileges) use ($revocable): Fluent {
            $privileges = array_map(strtoupper(...), $privileges);

            if ($privileges === [] || array_diff($privileges, $revocable) !== []) {
                throw new InvalidArgumentException('Only SELECT, INSERT, UPDATE and DELETE can be revoked from the app role.');
            }

            /** @var Blueprint $this */
            return $this->addCommand('revokeFromApp', ['privileges' => array_values(array_unique($privileges))]);
        });

        PostgresGrammar::macro('compileTenantRls', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $table = $this->wrapTable($blueprint);
            $column = $this->wrap((string) $command->get('column'));
            $predicate = "{$column} = (select app_tenant_id())";

            return [
                "alter table {$table} enable row level security",
                "alter table {$table} force row level security",
                "create policy tenant_isolation on {$table} as permissive for all to ".DbRoles::APP
                    ." using ({$predicate}) with check ({$predicate})",
            ];
        });

        PostgresGrammar::macro('compileRevokeFromApp', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            /** @var list<string> $privileges */
            $privileges = $command->get('privileges');

            return 'revoke '.implode(', ', $privileges).' on table '.$this->wrapTable($blueprint).' from '.DbRoles::APP;
        });
    }
}
