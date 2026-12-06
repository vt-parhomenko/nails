<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Дії із записами й планувальник (задача 1.2.5; арх. 4.6, 5.3, 9.5). Лише розширення схеми (expand):
 *
 * - CHECK причини скасування (appointments.cancel_reason) — той самий перелік, що App\Modules\Booking\Enums\CancelReason
 *   (тест звіряє їх). Досі скасувань не було, тож наявні рядки мають NULL.
 * - appointments_to_autocomplete(before, limit) і pending_appointments_overdue(created_before, limit) — вузькі
 *   SECURITY DEFINER-функції для appointments:autocomplete: планувальник працює без контексту тенанта, а nails_app
 *   без нього рядків не бачить (RLS). Правила арх. 5.3: власник nails_migrator, фіксований search_path, виконує лише
 *   nails_app, повертають лише (tenant_id, id). Межі часу — параметром, а не now(): так їх задає годинник
 *   застосунку (і тести). «Вже нагадали» — подія pending_overdue в історії запису.
 * - Часткові індекси під ці функції: confirmed за ends_at і pending за created_at (міжтенантний перебір).
 *
 * Функції змінюються лише create or replace з тим самим типом результату (migrate:fresh функцій не видаляє, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table appointments
              add constraint appointments_cancel_reason_check
              check (cancel_reason in ('client_cancelled', 'master_unavailable', 'other', 'undo'))
            SQL);

        DB::statement("create index appointments_confirmed_ends_at_index on appointments (ends_at) where status = 'confirmed'");
        DB::statement("create index appointments_pending_created_at_index on appointments (created_at) where status = 'pending'");

        DB::statement(<<<'SQL'
            create or replace function appointments_to_autocomplete(p_before timestamptz, p_limit integer)
              returns table (tenant_id uuid, id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select a.tenant_id, a.id
                from public.appointments a
               where a.status = 'confirmed' and a.ends_at <= p_before
               order by a.ends_at, a.id
               limit greatest(p_limit, 0)
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function pending_appointments_overdue(p_created_before timestamptz, p_limit integer)
              returns table (tenant_id uuid, id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select a.tenant_id, a.id
                from public.appointments a
               where a.status = 'pending' and a.created_at <= p_created_before
                 and not exists (
                   select 1 from public.appointment_events e
                    where e.tenant_id = a.tenant_id and e.appointment_id = a.id and e.event = 'pending_overdue'
                 )
               order by a.created_at, a.id
               limit greatest(p_limit, 0)
            $$
            SQL);

        foreach (['appointments_to_autocomplete(timestamptz, integer)', 'pending_appointments_overdue(timestamptz, integer)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to nails_app");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists pending_appointments_overdue(timestamptz, integer)');
        DB::statement('drop function if exists appointments_to_autocomplete(timestamptz, integer)');
        DB::statement('drop index if exists appointments_pending_created_at_index');
        DB::statement('drop index if exists appointments_confirmed_ends_at_index');
        DB::statement('alter table appointments drop constraint if exists appointments_cancel_reason_check');
    }
};
