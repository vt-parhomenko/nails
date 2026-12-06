<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Тестові таблиці для перевірок ізоляції (арх. 5.7) — існують лише в тестових БД
 * (tests/Support/RefreshTestDatabase.php додає цей каталог до міграцій). Побудовані тими самими
 * макросами, що й справжні тенантні таблиці (App\Platform\Tenancy\Database\RlsMacros).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Звичайна тенантна таблиця.
        Schema::create('rls_probe_notes', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId();
            $table->text('body');
            $table->unique(['tenant_id', 'id']);
            $table->tenantRls();
        });

        // Дочірня таблиця зі складеним FK (tenant_id, note_id) → rls_probe_notes(tenant_id, id).
        Schema::create('rls_probe_comments', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId();
            $table->uuid('note_id');
            $table->text('body');
            $table->unique(['tenant_id', 'id']);
            $table->tenantForeign('note_id', 'rls_probe_notes')->cascadeOnDelete();
            $table->tenantRls();
        });

        // Append-only, як action_log і credit_ledger: nails_app не може UPDATE і DELETE.
        Schema::create('rls_probe_events', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId();
            $table->text('payload');
            $table->unique(['tenant_id', 'id']);
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        // Глобальний довідник без RLS, як catalog_services: nails_app лише читає.
        Schema::create('rls_probe_dictionary', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('code')->unique();
            $table->revokeFromApp('INSERT', 'UPDATE', 'DELETE');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rls_probe_dictionary');
        Schema::dropIfExists('rls_probe_events');
        Schema::dropIfExists('rls_probe_comments');
        Schema::dropIfExists('rls_probe_notes');
    }
};
