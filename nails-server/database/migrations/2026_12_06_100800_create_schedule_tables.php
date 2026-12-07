<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Тижневий шаблон розкладу (арх. 4.4). Нова версія шаблону — новий рядок, valid_to попередньої закривається;
 * версії одного майстра не перетинаються (EXCLUDE). Винятки (schedule_exceptions) додасть задача 1.2.2.
 * Інтервали — локальний час тенанта, без змін через опівніч.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_templates', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('staff_id');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table schedule_templates
              add constraint schedule_templates_valid_range check (valid_to is null or valid_to >= valid_from),
              add constraint schedule_templates_no_overlap exclude using gist (
                tenant_id with =, staff_id with =, daterange(valid_from, valid_to, '[]') with &&
              )
            SQL);

        Schema::create('schedule_template_intervals', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('template_id');
            $table->smallInteger('weekday');
            $table->time('start_time');
            $table->time('end_time');
            $table->enum('kind', ['work', 'break'])->default('work');

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'template_id', 'weekday']);
            $table->tenantForeign('template_id', 'schedule_templates')->cascadeOnDelete();
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table schedule_template_intervals
              add constraint schedule_template_intervals_weekday check (weekday between 1 and 7),
              add constraint schedule_template_intervals_order check (end_time > start_time)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_template_intervals');
        Schema::dropIfExists('schedule_templates');
    }
};
