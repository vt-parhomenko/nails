<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Послуги тенанта (арх. 4.3). У зрізі використовується лише kind = main; комбо, додаткові й перевизначення
 * на майстра (service_combo_items, service_addons, staff_services) додасть задача 1.2.1.
 *
 * Довідник: catalog_service_id → catalog_services, catalog_category_id → catalog_categories — FK на глобальні
 * таблиці (ON DELETE RESTRICT), тож правило складених FK до них не застосовується. NULL у catalog_service_id —
 * кастомна послуга майстра; для послуги з довідника категорію заповнює сервер, тому вона обов'язкова.
 * buffer_*_min: NULL — береться з правил запису.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->enum('kind', ['main', 'addon', 'combo'])->default('main');
            $table->foreignUuid('catalog_service_id')->nullable()->constrained('catalog_services')->restrictOnDelete();
            $table->foreignUuid('catalog_category_id')->nullable()->constrained('catalog_categories')->restrictOnDelete();
            $table->text('name');
            $table->text('description')->nullable();
            $table->integer('duration_min');
            $table->bigInteger('price_amount')->default(0);
            $table->boolean('price_is_from')->default(false);
            $table->integer('buffer_before_min')->nullable();
            $table->integer('buffer_after_min')->nullable();
            $table->boolean('is_bookable_online')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('position')->default(0);
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'kind', 'is_active', 'position']);
            $table->index(['tenant_id', 'catalog_service_id']);
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table services
              add constraint services_duration_check check (
                (kind = 'addon' and duration_min >= 0) or (kind <> 'addon' and duration_min > 0)
              ),
              add constraint services_price_check check (price_amount >= 0),
              add constraint services_buffers_check check (buffer_before_min >= 0 and buffer_after_min >= 0),
              add constraint services_catalog_category_check check (catalog_service_id is null or catalog_category_id is not null)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
    }
};
