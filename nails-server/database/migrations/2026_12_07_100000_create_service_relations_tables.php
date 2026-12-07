<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Зв'язки послуг тенанта (арх. 4.3, задача 1.2.1): склад комбо, додаткові послуги до основної, перевизначення
 * ціни й тривалості для майстра, розмовні назви для агента і STT.
 *
 * - Усі FK складені з tenant_id (арх. 4.0): чужу послугу чи майстра не прив'язати навіть сирим SQL.
 * - Послуги й персонал видаляються м'яко (deleted_at), тож ON DELETE тут на практиці не спрацьовує; рядки зв'язків
 *   видаленої послуги прибирає Action DeleteService.
 * - Типи послуг у зв'язках (комбо — з основних і додаткових; додаткові — лише addon до main/combo) перевіряють
 *   Actions під блокуванням рядків: CHECK не бачить інших рядків.
 * - staff_services — лише перевизначення: немає рядка — майстер виконує послугу за її ціною й тривалістю, тож нова
 *   послуга вмикається всім майстрам без окремих вставок; is_enabled = false — майстер її не виконує.
 * - service_aliases.alias_normalized — нижній регістр, один пробіл, апостроф «'» (Catalog\Support\ServiceAlias).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_combo_items', function (Blueprint $table) {
            $table->tenantId()->constrained('tenants');
            $table->uuid('combo_service_id');
            $table->uuid('item_service_id');
            $table->integer('position')->default(0);

            $table->primary(['tenant_id', 'combo_service_id', 'item_service_id']);
            // В які комбо входить послуга: перевірка перед видаленням.
            $table->index(['tenant_id', 'item_service_id']);
            $table->tenantForeign('combo_service_id', 'services')->cascadeOnDelete();
            $table->tenantForeign('item_service_id', 'services')->restrictOnDelete();
            $table->tenantRls();
        });

        Schema::create('service_addons', function (Blueprint $table) {
            $table->tenantId()->constrained('tenants');
            $table->uuid('service_id');
            $table->uuid('addon_service_id');
            $table->integer('position')->default(0);

            $table->primary(['tenant_id', 'service_id', 'addon_service_id']);
            $table->index(['tenant_id', 'addon_service_id']);
            $table->tenantForeign('service_id', 'services')->cascadeOnDelete();
            $table->tenantForeign('addon_service_id', 'services')->cascadeOnDelete();
            $table->tenantRls();
        });

        Schema::create('staff_services', function (Blueprint $table) {
            $table->tenantId()->constrained('tenants');
            $table->uuid('staff_id');
            $table->uuid('service_id');
            $table->bigInteger('price_amount')->nullable();
            $table->integer('duration_min')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestampsTz();

            $table->primary(['tenant_id', 'staff_id', 'service_id']);
            $table->index(['tenant_id', 'service_id']);
            $table->tenantForeign('staff_id', 'staff')->cascadeOnDelete();
            $table->tenantForeign('service_id', 'services')->cascadeOnDelete();
            $table->tenantRls();
        });

        Schema::create('service_aliases', function (Blueprint $table) {
            $table->tenantId()->constrained('tenants');
            $table->uuid('service_id');
            $table->text('alias_normalized');
            // Як з'явилася назва (той самий перелік — Catalog\Enums\AliasSource): manual — майстер вписав сам,
            // staff_choice — майстер обрав послугу в картці агента на цю фразу (AI-віха).
            $table->enum('source', ['manual', 'staff_choice'])->default('manual');
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['tenant_id', 'service_id', 'alias_normalized']);
            // Пошук послуги за розмовною назвою (агент, словник STT).
            $table->index(['tenant_id', 'alias_normalized']);
            $table->tenantForeign('service_id', 'services')->cascadeOnDelete();
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table service_combo_items
              add constraint service_combo_items_not_self check (combo_service_id <> item_service_id),
              add constraint service_combo_items_position_check check (position >= 0)
            SQL);

        DB::statement(<<<'SQL'
            alter table service_addons
              add constraint service_addons_not_self check (service_id <> addon_service_id),
              add constraint service_addons_position_check check (position >= 0)
            SQL);

        DB::statement(<<<'SQL'
            alter table staff_services
              add constraint staff_services_price_check check (price_amount >= 0),
              add constraint staff_services_duration_check check (duration_min >= 0)
            SQL);

        DB::statement(<<<'SQL'
            alter table service_aliases
              add constraint service_aliases_alias_format check (
                char_length(alias_normalized) between 1 and 60 and alias_normalized = btrim(alias_normalized)
              )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_aliases');
        Schema::dropIfExists('staff_services');
        Schema::dropIfExists('service_addons');
        Schema::dropIfExists('service_combo_items');
    }
};
