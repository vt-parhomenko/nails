<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Клієнти тенанта (арх. 4.5). Клієнтів не видаляємо, а анонімізуємо (erased_at); склейка — merged_into_id.
 * Телефон унікальний серед живих (не склеєних і не стертих) клієнтів тенанта.
 * Пошук за ім'ям — GIN pg_trgm за lower(display_name).
 *
 * Поза зрізом і додаються разом зі своїми задачами: blocked_by (чорний список, 1.2.6), ідентичності каналів
 * (channel_identities, етап 2), client_aliases і client_merges (1.2.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->text('display_name');
            $table->text('phone_e164')->nullable();
            $table->timestampTz('phone_verified_at')->nullable();
            $table->text('phone_source')->nullable();
            $table->text('notes')->nullable();
            $table->text('first_channel')->nullable();
            $table->uuid('created_by_staff_id')->nullable();
            $table->uuid('preferred_staff_id')->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->text('blocked_reason')->nullable();
            $table->integer('visits_count')->default(0);
            $table->integer('completed_visits_count')->default(0);
            $table->integer('no_show_count')->default(0);
            $table->timestampTz('last_visit_at')->nullable();
            $table->uuid('merged_into_id')->nullable();
            $table->timestampTz('erased_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'last_visit_at']);
            $table->tenantForeign('created_by_staff_id', 'staff');
            $table->tenantForeign('preferred_staff_id', 'staff');
            $table->tenantForeign('merged_into_id', 'clients');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table clients
              add constraint clients_phone_e164_format check (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
              add constraint clients_counters_check check (visits_count >= 0 and completed_visits_count >= 0 and no_show_count >= 0),
              add constraint clients_not_merged_into_self check (merged_into_id <> id)
            SQL);

        DB::statement(<<<'SQL'
            create unique index clients_phone_unique on clients (tenant_id, phone_e164)
             where phone_e164 is not null and merged_into_id is null and erased_at is null
            SQL);

        DB::statement('create index clients_display_name_trgm on clients using gin (lower(display_name) gin_trgm_ops)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
