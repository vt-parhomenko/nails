<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * tenant_id_by_slug(text) — тенант публічної сторінки за slug (арх. 5.3, 5.5; задача 1.1.6).
 *
 * Публічні маршрути (/{slug}, /api/public/v1/{slug}/…) визначають тенанта ще до транзакції з контекстом,
 * а nails_app без контексту рядків tenants не бачить (RLS). Тому — вузька SECURITY DEFINER-функція за
 * правилами арх. 5.3: власник nails_migrator, фіксований search_path, виконує лише nails_app, повертає лише
 * ідентифікатор. Неактивний (suspended) тенант не знаходиться: його публічні сторінки віддають 404.
 *
 * is_current — заготовка під старі slug (tenant_slug_history і 301, задача 1.3.1): поки історії немає,
 * знайдений slug завжди поточний. Коли 1.3.1 додасть історію, функція змінюється create or replace з тим
 * самим типом результату (migrate:fresh функцій не видаляє, тож лише create or replace, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function tenant_id_by_slug(p_slug text)
              returns table (tenant_id uuid, is_current boolean)
              language sql stable security definer
              set search_path = pg_catalog, public
              rows 1
            as $$
              select t.id, true
                from public.tenants t
               where t.slug = p_slug and t.status = 'active'
               limit 1
            $$
            SQL);

        DB::statement('revoke all on function tenant_id_by_slug(text) from public');
        DB::statement('grant execute on function tenant_id_by_slug(text) to nails_app');
    }

    public function down(): void
    {
        DB::statement('drop function if exists tenant_id_by_slug(text)');
    }
};
