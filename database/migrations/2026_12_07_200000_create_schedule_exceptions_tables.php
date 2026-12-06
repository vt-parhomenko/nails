<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Винятки розкладу (арх. 4.4, задача 1.2.2): зміни робочого часу майстра на дату чи період поверх тижневого шаблону.
 *
 * - mode: day_off — вихідний; replace — інтервали винятку замість шаблону (день тижня без інтервалів — вихідний);
 *   add_work — додатковий робочий час; add_break — разова перерва чи зайнятість. Окремої таблиці блоків часу немає.
 * - Кілька винятків на ту саму дату дозволено: пізніший (created_at, далі uuidv7 id) має пріоритет (арх. 6.2).
 * - Інтервали — локальний час тенанта без змін через опівніч; weekday NULL — кожен день періоду. Які інтервали
 *   допустимі для якого режиму (add_work — лише work, add_break — лише break, day_off — без інтервалів), перевіряє
 *   Action: CHECK не бачить рядка винятку.
 * - created_by_type — актор (той самий перелік, що й action_log.actor_type, App\Platform\Audit\ActorKind);
 *   source — manual (застосунок) чи agent (план агента). plan_item_id додасть AI-віха разом із action_items.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Актори журналу (глосарій, арх. 1.4); той самий перелік — App\Platform\Audit\ActorKind (тест звіряє їх).
        $actors = ['staff', 'master_agent', 'client_agent', 'client_web', 'client_tg_app', 'system', 'ops'];

        Schema::create('schedule_exceptions', function (Blueprint $table) use ($actors) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('staff_id');
            $table->date('date_from');
            $table->date('date_to');
            // Той самий перелік — App\Modules\Scheduling\Enums\ExceptionMode.
            $table->enum('mode', ['day_off', 'replace', 'add_work', 'add_break']);
            $table->text('note')->nullable();
            // Той самий перелік — App\Modules\Scheduling\Enums\ExceptionSource.
            $table->enum('source', ['manual', 'agent'])->default('manual');
            $table->enum('created_by_type', $actors);
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users');
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table schedule_exceptions
              add constraint schedule_exceptions_range check (date_to >= date_from),
              add constraint schedule_exceptions_note_length check (note is null or char_length(note) <= 200)
            SQL);

        // Винятки майстра, що зачіпають період (рушій вікон, календар): перетин daterange (арх. 4.4).
        DB::statement(<<<'SQL'
            create index schedule_exceptions_period on schedule_exceptions
              using gist (tenant_id, staff_id, daterange(date_from, date_to, '[]'))
            SQL);

        Schema::create('schedule_exception_intervals', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('exception_id');
            $table->smallInteger('weekday')->nullable();
            $table->time('start_time');
            $table->time('end_time');
            // Той самий перелік — App\Modules\Scheduling\Enums\IntervalKind.
            $table->enum('kind', ['work', 'break'])->default('work');

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'exception_id']);
            $table->tenantForeign('exception_id', 'schedule_exceptions')->cascadeOnDelete();
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table schedule_exception_intervals
              add constraint schedule_exception_intervals_weekday check (weekday between 1 and 7),
              add constraint schedule_exception_intervals_order check (end_time > start_time)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_exception_intervals');
        Schema::dropIfExists('schedule_exceptions');
    }
};
