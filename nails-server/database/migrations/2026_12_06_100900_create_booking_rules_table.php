<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Правила запису (арх. 4.4).
 *
 * - Дефолтний рядок — date_from IS NULL, один на тенант; усі його поля, крім slot_step_minutes, заповнені
 *   (NULL у slot_step_minutes — крок за тривалістю послуги). Значень за замовчуванням у БД немає: їх задає
 *   tenant:create (задача 1.1.4), бо в рядку періоду NULL означає «успадкувати з дефолту».
 * - Періоди (date_from IS NOT NULL) не перетинаються. Поля нагадувань беруться лише з дефолтного рядка.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_rules', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->integer('min_lead_minutes')->nullable();
            $table->integer('horizon_days')->nullable();
            $table->integer('slot_step_minutes')->nullable();
            $table->integer('default_buffer_before_min')->nullable();
            $table->integer('default_buffer_after_min')->nullable();
            $table->boolean('compaction_enabled')->nullable();
            $table->integer('compaction_slots')->nullable();
            $table->enum('confirmation_mode', ['auto', 'manual'])->nullable();
            $table->boolean('reminders_enabled')->nullable();
            $table->time('reminder_time')->nullable();
            $table->boolean('allow_any_staff')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->tenantRls();
        });

        DB::statement('create unique index booking_rules_default_unique on booking_rules (tenant_id) where date_from is null');

        DB::statement(<<<'SQL'
            alter table booking_rules
              add constraint booking_rules_period_range check (
                (date_from is not null or date_to is null) and (date_to is null or date_to >= date_from)
              ),
              add constraint booking_rules_default_complete check (
                date_from is not null or (
                  min_lead_minutes is not null and horizon_days is not null
                  and default_buffer_before_min is not null and default_buffer_after_min is not null
                  and compaction_enabled is not null and compaction_slots is not null
                  and confirmation_mode is not null and reminders_enabled is not null
                  and reminder_time is not null and allow_any_staff is not null
                )
              ),
              add constraint booking_rules_values check (
                min_lead_minutes >= 0 and horizon_days >= 1 and slot_step_minutes > 0
                and default_buffer_before_min >= 0 and default_buffer_after_min >= 0 and compaction_slots >= 1
              ),
              add constraint booking_rules_periods_no_overlap exclude using gist (
                tenant_id with =, daterange(date_from, date_to, '[]') with &&
              ) where (date_from is not null)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_rules');
    }
};
