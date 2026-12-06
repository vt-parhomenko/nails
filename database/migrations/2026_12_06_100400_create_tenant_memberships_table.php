<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Членство користувача в тенанті (арх. 4.1).
 *
 * Глобальна таблиця з tenant_id і без RLS: членства потрібні до визначення тенанта (вхід, вибір тенанта,
 * арх. 5.5). Запити до неї завжди з фільтром за user_id; у переліку глобальних таблиць тесту каталогу RLS
 * вона стоїть окремо, як таблиця з tenant_id (tests/Support/Tenancy/RlsCatalog.php).
 * FK на тенантну staff складений: (tenant_id, staff_id) → staff(tenant_id, id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->foreignUuid('user_id')->constrained('users');
            $table->enum('role', ['owner', 'master']);
            $table->uuid('staff_id');
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'user_id']);
            $table->index('user_id');
            $table->tenantForeign('staff_id', 'staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_memberships');
    }
};
