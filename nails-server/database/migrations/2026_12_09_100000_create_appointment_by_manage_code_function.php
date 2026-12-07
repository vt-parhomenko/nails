<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * appointment_by_manage_code(text, timestamptz) — запис за кодом посилання керування /b/{code} (арх. 5.3, 11.5;
 * задача 1.3.3).
 *
 * Сторінка й API керування записом не мають slug: тенанта визначає сам код ще до транзакції з контекстом, а nails_app
 * без контексту рядків appointments не бачить (RLS). Тому — вузька SECURITY DEFINER-функція за правилами арх. 5.3:
 * власник nails_migrator, фіксований search_path, виконує лише nails_app, повертає лише ідентифікатори.
 *
 * - Пошук — за SHA-256 коду (appointments.manage_code_hash, унікальний індекс): відкритого коду в БД немає.
 * - Прострочений код (manage_code_expires_at <= p_now: кінець візиту + 7 днів) і тенант не active (suspended) —
 *   не знаходяться, сторінка віддає 404.
 * - «Зараз» — параметром, а не now(): його задає годинник застосунку (і тести), як в appointments_to_autocomplete().
 *
 * Функція змінюється лише create or replace з тим самим типом результату (migrate:fresh функцій не видаляє, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function appointment_by_manage_code(p_code_hash text, p_now timestamptz)
              returns table (tenant_id uuid, appointment_id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
              rows 1
            as $$
              select a.tenant_id, a.id
                from public.appointments a
                join public.tenants t on t.id = a.tenant_id
               where a.manage_code_hash = p_code_hash
                 and a.manage_code_expires_at > p_now
                 and t.status = 'active'
               limit 1
            $$
            SQL);

        DB::statement('revoke all on function appointment_by_manage_code(text, timestamptz) from public');
        DB::statement('grant execute on function appointment_by_manage_code(text, timestamptz) to nails_app');
    }

    public function down(): void
    {
        DB::statement('drop function if exists appointment_by_manage_code(text, timestamptz)');
    }
};
