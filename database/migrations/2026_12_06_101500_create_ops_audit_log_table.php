<?php

use App\Platform\Tenancy\Database\DbRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Журнал консолі оператора (арх. 4.1, 14.7): кожен виклик команди оператора — один рядок.
 *
 * - Глобальна таблиця без RLS і без tenant_id (тенант, якщо є, лежить в args).
 * - Пише лише nails_ops (pgsql_ops) через App\Modules\Ops\Support\OpsAuditLog: рядок вставляється до виконання
 *   команди й комітиться одразу, тож переживає її падіння; після завершення оновлюються лише exit_code
 *   і finished_at. Інші колонки змінити не можна, видаляти рядки — теж (column-level UPDATE, без DELETE).
 * - nails_app до журналу доступу не має: рантайм застосунку його не читає й не пише.
 * - args — аргументи й опції команди; телефони в них замасковано, коди й секрети туди не потрапляють.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_audit_log', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('command');
            $table->jsonb('args')->default(new Expression("'{}'::jsonb"));
            $table->text('operator');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('finished_at')->nullable();
            $table->smallInteger('exit_code')->nullable();

            $table->index('created_at');
            $table->revokeFromApp('SELECT', 'INSERT', 'UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table ops_audit_log
              add constraint ops_audit_log_args_object check (jsonb_typeof(args) = 'object')
            SQL);

        DB::statement('revoke update, delete on table ops_audit_log from '.DbRoles::OPS);
        DB::statement('grant update (finished_at, exit_code) on table ops_audit_log to '.DbRoles::OPS);
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_audit_log');
    }
};
