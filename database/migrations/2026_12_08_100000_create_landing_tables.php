<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Лендінг майстра (задача 1.3.1; арх. 4.2, 5.3, 11.3, 11.7). Лише розширення схеми (expand):
 *
 * - tenant_landing — чернетка й опублікована версія блоків лендінгу (jsonb, форма — Tenants\Data\LandingContent);
 *   рядок створюється з першою зміною. version — для чернетки, cache_rev зростає з кожною публікацією.
 * - portfolio_items — до 30 фото портфоліо (ліміт тримає Action під блокуванням рядка tenant_landing). image_id —
 *   випадковий токен у публічних адресах варіантів (/media/l/{image_id}-{w}.webp): uuidv7 рядка розкрив би час
 *   (арх. 4.0). Варіанти з'являються після обробки в черзі media (status processing → ready | failed).
 * - tenant_slug_history — старі slug тенанта для 301 (арх. 4.1, 11.3). Відхилення від арх. 4.1: таблиця має
 *   tenant_id, тож вона тенантна з RLS, а не глобальна (правило 4.12); за slug її читають лише SECURITY DEFINER-функції.
 * - tenant_id_by_slug() змінюється create or replace з тим самим типом результату: старий slug знаходиться з
 *   is_current = false (арх. 5.3). tenant_current_slug() — поточний slug для 301, published_tenant_slugs() —
 *   /sitemap.xml, tenant_slug_taken() — чи зайнятий slug іншим тенантом (поточний або в історії).
 *
 * Функції змінюються лише create or replace з тим самим типом результату (migrate:fresh функцій не видаляє, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_landing', function (Blueprint $table) {
            $table->tenantId()->primary()->constrained('tenants');
            $table->jsonb('draft')->default(new Expression("'{}'::jsonb"));
            $table->jsonb('published')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->integer('cache_rev')->default(0);
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table tenant_landing
              add constraint tenant_landing_draft_object check (jsonb_typeof(draft) = 'object'),
              add constraint tenant_landing_published_object check (published is null or jsonb_typeof(published) = 'object'),
              add constraint tenant_landing_published_consistency check ((published is null) = (published_at is null)),
              add constraint tenant_landing_counters check (cache_rev >= 0 and version >= 1)
            SQL);

        Schema::create('portfolio_items', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('staff_id')->nullable();
            $table->uuid('service_id')->nullable();
            $table->text('image_id')->unique();
            $table->text('original_path');
            $table->enum('status', ['processing', 'ready', 'failed'])->default('processing');
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->jsonb('variants')->default(new Expression("'[]'::jsonb"));
            $table->string('caption', 200)->nullable();
            $table->integer('position');
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'position']);
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('service_id', 'services');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table portfolio_items
              add constraint portfolio_items_image_id_format check (image_id ~ '^[A-Za-z0-9]{24}$'),
              add constraint portfolio_items_variants_array check (jsonb_typeof(variants) = 'array'),
              add constraint portfolio_items_size check ((width is null) = (height is null) and coalesce(width, 1) > 0 and coalesce(height, 1) > 0),
              add constraint portfolio_items_ready_has_size check (status <> 'ready' or width is not null),
              add constraint portfolio_items_position check (position >= 0),
              add constraint portfolio_items_caption_format check (caption is null or (char_length(caption) between 1 and 200 and caption = btrim(caption)))
            SQL);

        Schema::create('tenant_slug_history', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->text('slug')->unique();
            $table->timestampTz('replaced_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'replaced_at']);
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table tenant_slug_history
              add constraint tenant_slug_history_slug_format check (slug ~ '^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$')
            SQL);

        // Старий slug — той самий тенант з is_current = false (301 на поточний). Поточний має пріоритет: slug не
        // буває водночас поточним в одного тенанта й старим в іншого (tenant_slug_taken і lock-и зміни slug).
        DB::statement(<<<'SQL'
            create or replace function tenant_id_by_slug(p_slug text)
              returns table (tenant_id uuid, is_current boolean)
              language sql stable security definer
              set search_path = pg_catalog, public
              rows 1
            as $$
              select r.tenant_id, r.is_current
                from (
                  select t.id as tenant_id, true as is_current
                    from public.tenants t
                   where t.slug = p_slug and t.status = 'active'
                  union all
                  select t.id, false
                    from public.tenant_slug_history h
                    join public.tenants t on t.id = h.tenant_id
                   where h.slug = p_slug and t.status = 'active'
                ) r
               order by r.is_current desc
               limit 1
            $$
            SQL);

        // Поточний slug активного тенанта, якому належить p_slug (поточний чи старий) — для 301 зі старого slug.
        DB::statement(<<<'SQL'
            create or replace function tenant_current_slug(p_slug text)
              returns text
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select t.slug
                from public.tenants t
               where t.status = 'active'
                 and (t.slug = p_slug
                      or t.id = (select h.tenant_id from public.tenant_slug_history h where h.slug = p_slug))
               order by (t.slug = p_slug) desc
               limit 1
            $$
            SQL);

        // /sitemap.xml: лише опубліковані лендінги, які дозволено індексувати, активних тенантів.
        DB::statement(<<<'SQL'
            create or replace function published_tenant_slugs()
              returns table (slug text, published_at timestamptz)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select t.slug, l.published_at
                from public.tenant_landing l
                join public.tenants t on t.id = l.tenant_id
               where t.status = 'active'
                 and l.published is not null
                 and coalesce((l.published ->> 'indexable')::boolean, true)
               order by t.slug
            $$
            SQL);

        // Чи зайнятий slug іншим тенантом — поточним slug чи в історії (будь-який статус: призупинений тенант
        // повернеться зі своїми адресами). Свій старий slug вільний: його можна повернути.
        DB::statement(<<<'SQL'
            create or replace function tenant_slug_taken(p_slug text)
              returns boolean
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select exists (select from public.tenants t where t.slug = p_slug and t.id is distinct from public.app_tenant_id())
                  or exists (select from public.tenant_slug_history h where h.slug = p_slug and h.tenant_id is distinct from public.app_tenant_id())
            $$
            SQL);

        foreach (['tenant_current_slug(text)', 'published_tenant_slugs()', 'tenant_slug_taken(text)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to nails_app");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists tenant_slug_taken(text)');
        DB::statement('drop function if exists published_tenant_slugs()');
        DB::statement('drop function if exists tenant_current_slug(text)');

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

        Schema::dropIfExists('tenant_slug_history');
        Schema::dropIfExists('portfolio_items');
        Schema::dropIfExists('tenant_landing');
    }
};
