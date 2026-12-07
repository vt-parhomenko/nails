<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Записи (арх. 4.6, 6.5).
 *
 * - occupied = [starts_at − buffer_before, ends_at + buffer_after) заповнює тригер: згенерована колонка
 *   не підходить, бо timestamptz ± interval — STABLE. Тригер спрацьовує й на пряму зміну occupied,
 *   тож розсинхронізувати її з часом запису не можна.
 * - EXCLUDE за (tenant_id, staff_id, occupied) для pending і confirmed: перетин активних записів одного
 *   майстра відсікається SQLSTATE 23P01 для будь-якого шляху запису (сторінка, майстер, агент).
 * - public_id (v4) і manage_code_hash — глобально унікальні; назовні віддаємо лише їх, не id (арх. 4.0).
 * - appointment_events — append-only: UPDATE і DELETE для nails_app відкликано (арх. 5.1).
 *
 * Поза зрізом (додаються своїми задачами): channel_identity_id (етап 2), plan_item_id (AI, віха 1.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Актори журналу (глосарій, арх. 1.4); той самий перелік — App\Platform\Audit\ActorKind (тест звіряє їх).
        $actors = ['staff', 'master_agent', 'client_agent', 'client_web', 'client_tg_app', 'system', 'ops'];

        Schema::create('appointments', function (Blueprint $table) use ($actors) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('public_id')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->char('manage_code_hash', 64)->nullable()->unique();
            $table->timestampTz('manage_code_expires_at')->nullable();
            $table->uuid('staff_id');
            $table->uuid('client_id');
            $table->enum('status', ['pending', 'confirmed', 'completed', 'cancelled', 'declined', 'no_show']);
            $table->enum('source', ['web', 'telegram_mini_app', 'telegram_chat', 'viber', 'instagram', 'staff_app', 'staff_voice', 'web_admin']);
            $table->enum('referral_src', ['qr', 'ig', 'link', 'tg'])->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->integer('buffer_before_min')->default(0);
            $table->integer('buffer_after_min')->default(0);
            $table->integer('total_duration_min');
            $table->bigInteger('total_price_amount')->default(0);
            $table->bigInteger('final_price_amount')->nullable();
            $table->text('client_name_snapshot');
            $table->text('client_phone_snapshot')->nullable();
            $table->text('client_comment')->nullable();
            $table->text('staff_note')->nullable();
            $table->boolean('outside_hours')->default(false);
            $table->enum('created_by_type', $actors);
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->enum('cancelled_by', $actors)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'staff_id', 'starts_at']);
            $table->index(['tenant_id', 'updated_at']);
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('client_id', 'clients');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table appointments
              add column occupied tstzrange not null,
              add constraint appointments_time_order check (ends_at > starts_at),
              add constraint appointments_buffers_check check (buffer_before_min >= 0 and buffer_after_min >= 0),
              add constraint appointments_totals_check check (
                total_duration_min >= 0 and total_price_amount >= 0 and final_price_amount >= 0
              ),
              add constraint appointments_manage_code_hash_format check (manage_code_hash ~ '^[0-9a-f]{64}$')
            SQL);

        DB::statement(<<<'SQL'
            create or replace function appointments_set_occupied() returns trigger language plpgsql as $$
            begin
              if new.ends_at <= new.starts_at then
                -- Некоректний час відхилить CHECK appointments_time_order (23514), а не побудова діапазону (22000).
                new.occupied := 'empty';
              else
                new.occupied := tstzrange(new.starts_at - make_interval(mins => new.buffer_before_min),
                                          new.ends_at   + make_interval(mins => new.buffer_after_min), '[)');
              end if;
              return new;
            end $$
            SQL);

        DB::statement(<<<'SQL'
            create trigger appointments_occupied
              before insert or update of starts_at, ends_at, buffer_before_min, buffer_after_min, occupied
              on appointments for each row execute function appointments_set_occupied()
            SQL);

        DB::statement(<<<'SQL'
            alter table appointments
              add constraint appointments_no_overlap exclude using gist (
                tenant_id with =, staff_id with =, occupied with &&
              ) where (status in ('pending', 'confirmed'))
            SQL);

        DB::statement('create index appointments_tenant_client_starts_at_index on appointments (tenant_id, client_id, starts_at desc)');
        DB::statement(<<<'SQL'
            create index appointments_tenant_active_starts_at_index on appointments (tenant_id, starts_at)
             where status in ('pending', 'confirmed')
            SQL);

        Schema::create('appointment_items', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('appointment_id');
            $table->uuid('service_id');
            $table->enum('kind', ['main', 'addon', 'combo']);
            $table->text('name_snapshot');
            $table->integer('duration_min');
            $table->bigInteger('price_amount');
            $table->integer('position')->default(0);

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'appointment_id', 'position']);
            $table->tenantForeign('appointment_id', 'appointments')->cascadeOnDelete();
            $table->tenantForeign('service_id', 'services');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table appointment_items
              add constraint appointment_items_values_check check (duration_min >= 0 and price_amount >= 0)
            SQL);

        Schema::create('appointment_events', function (Blueprint $table) use ($actors) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('appointment_id');
            $table->text('event');
            $table->enum('actor_type', $actors);
            $table->uuid('actor_id')->nullable();
            $table->jsonb('data')->default(new Expression("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'appointment_id', 'created_at']);
            $table->tenantForeign('appointment_id', 'appointments');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_events');
        Schema::dropIfExists('appointment_items');
        Schema::dropIfExists('appointments');
        DB::statement('drop function if exists appointments_set_occupied()');
    }
};
