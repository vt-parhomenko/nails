<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Персонал тенанта (арх. 4.2). У режимі соло один запис створює tenant:create.
 * Soft delete: на майстра посилаються записи й членства (арх. 4.0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->text('display_name');
            $table->text('bio')->nullable();
            $table->text('photo_path')->nullable();
            $table->text('color')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_bookable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'position']);
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table staff
              add constraint staff_color_format check (color ~ '^#[0-9a-f]{6}$')
            SQL);

        // Один користувач — щонайбільше один активний майстер у тенанті.
        DB::statement(<<<'SQL'
            create unique index staff_tenant_user_unique on staff (tenant_id, user_id)
             where user_id is not null and deleted_at is null
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff');
    }
};
