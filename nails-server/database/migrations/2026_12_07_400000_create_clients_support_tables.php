<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Клієнти (задача 1.2.6; арх. 4.1, 4.5, 5.3, 15.2). Лише розширення схеми (expand):
 *
 * - clients.blocked_by — майстер, що заблокував (staff, складений FK); clients.search_name — ім'я для пошуку
 *   (нижній регістр, ё/є → е, без апострофів), згенерована колонка з GIN pg_trgm замість індексу за lower(display_name);
 *   GIN pg_trgm за телефоном — пошук за цифрами номера.
 * - name_variants — глобальний довідник розмовних і російських форм жіночих імен (names:seed під nails_ops): nails_app
 *   лише читає.
 * - client_aliases — «Лена» → Олена П.: вибір майстра запам'ятовується (агент, 1.5); client_merges — склейка
 *   зі знімком для роз'єднання; channel_identities — базова таблиця ідентичностей каналів без самих каналів
 *   (channel_account_id, link_status та інше додасть 2.1.1).
 * - scrub_client_pii(client_id) — SECURITY DEFINER для client:erase: прибирає ПД клієнта з append-only action_log
 *   і appointment_events лише поточного тенанта (арх. 5.3).
 * - Лічильники візитів клієнтів перераховуються з наявних записів (1.2.5 їх не вела).
 *
 * Функції змінюються лише create or replace з тим самим типом результату (migrate:fresh функцій не видаляє, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Актори журналу (глосарій, арх. 1.4); той самий перелік — App\Platform\Audit\ActorKind.
        $actors = ['staff', 'master_agent', 'client_agent', 'client_web', 'client_tg_app', 'system', 'ops'];

        Schema::table('clients', function (Blueprint $table) {
            $table->uuid('blocked_by')->nullable();
            $table->tenantForeign('blocked_by', 'staff');
        });

        // Нормалізація для пошуку (арх. 8.5.5): регістр, ё/є → е, апострофи прибрано. Лише незмінні вбудовані функції,
        // тож колонку можна згенерувати; та сама нормалізація запиту — App\Modules\Clients\Support\NameNormalizer.
        DB::statement(<<<'SQL'
            alter table clients
              add column search_name text generated always as (translate(lower(display_name), 'ёєʼ’''`', 'ее')) stored
            SQL);
        DB::statement('drop index if exists clients_display_name_trgm');
        DB::statement('create index clients_search_name_trgm on clients using gin (search_name gin_trgm_ops)');
        DB::statement('create index clients_phone_trgm on clients using gin (phone_e164 gin_trgm_ops)');
        DB::statement('create index clients_created_by_staff_index on clients (tenant_id, created_by_staff_id)');
        DB::statement(<<<'SQL'
            alter table clients
              add constraint clients_blocked_consistency check (blocked_at is not null or (blocked_reason is null and blocked_by is null))
            SQL);

        Schema::create('name_variants', function (Blueprint $table) {
            $table->text('canonical');
            $table->text('variant');
            $table->primary(['variant', 'canonical']);
            $table->index('canonical');
            $table->revokeFromApp('INSERT', 'UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table name_variants
              add constraint name_variants_normalized check (
                canonical ~ '^[а-яіїґ-]{2,30}$' and variant ~ '^[а-яіїґ-]{2,30}$' and canonical <> variant
              )
            SQL);

        Schema::create('client_aliases', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('client_id');
            $table->text('alias_normalized');
            $table->enum('source', ['staff_choice', 'manual']);
            $table->integer('uses')->default(1);
            $table->timestampTz('last_used_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'client_id', 'alias_normalized']);
            $table->index(['tenant_id', 'alias_normalized']);
            $table->tenantForeign('client_id', 'clients');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table client_aliases
              add constraint client_aliases_alias_format check (char_length(alias_normalized) between 1 and 60 and alias_normalized = btrim(alias_normalized)),
              add constraint client_aliases_uses_positive check (uses >= 1)
            SQL);

        Schema::create('client_merges', function (Blueprint $table) use ($actors) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('from_client_id');
            $table->uuid('into_client_id');
            $table->enum('reason', ['verified_phone', 'manual']);
            $table->jsonb('snapshot');
            $table->enum('performed_by_type', $actors);
            $table->uuid('performed_by_staff_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('reverted_at')->nullable();
            $table->uuid('reverted_by_staff_id')->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'from_client_id']);
            $table->index(['tenant_id', 'into_client_id']);
            $table->tenantForeign('from_client_id', 'clients');
            $table->tenantForeign('into_client_id', 'clients');
            $table->tenantForeign('performed_by_staff_id', 'staff');
            $table->tenantForeign('reverted_by_staff_id', 'staff');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table client_merges
              add constraint client_merges_distinct_clients check (from_client_id <> into_client_id),
              add constraint client_merges_snapshot_object check (jsonb_typeof(snapshot) = 'object')
            SQL);

        Schema::create('channel_identities', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->enum('channel', ['telegram', 'viber', 'instagram', 'sms']);
            // FK на channel_accounts(tenant_id, id) додасть 2.1.1 разом із таблицею акаунтів каналів.
            $table->uuid('channel_account_id')->nullable();
            $table->text('external_user_id');
            $table->uuid('client_id')->nullable();
            $table->jsonb('profile')->default('{}');
            $table->text('phone_e164')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'client_id']);
            $table->tenantForeign('client_id', 'clients');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table channel_identities
              add constraint channel_identities_profile_object check (jsonb_typeof(profile) = 'object'),
              add constraint channel_identities_phone_e164_format check (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
              add constraint channel_identities_external_unique unique nulls not distinct (tenant_id, channel, channel_account_id, external_user_id)
            SQL);

        // ПД клієнта в append-only журналах (арх. 5.3, 15.2): лише рядки поточного тенанта — функцію виконує власник
        // (BYPASSRLS), тож тенант фільтрується явно. Ключі з ПД прибираються з before/after/data цілком.
        DB::statement(<<<'SQL'
            create or replace function scrub_client_pii(p_client_id uuid)
              returns integer
              language plpgsql volatile security definer
              set search_path = pg_catalog, public
            as $$
            declare
              v_tenant uuid := public.app_tenant_id();
              v_keys text[] := array['display_name', 'name', 'phone', 'phone_e164', 'notes', 'blocked_reason', 'reason',
                                     'client_name', 'client_phone', 'client_comment', 'staff_note', 'alias', 'profile'];
              v_total integer := 0;
              v_rows integer;
            begin
              if v_tenant is null then
                raise exception 'scrub_client_pii() needs a tenant context' using errcode = '42501';
              end if;

              update public.action_log l
                 set before = l.before - v_keys, after = l.after - v_keys
               where l.tenant_id = v_tenant
                 and (coalesce(l.before ?| v_keys, false) or coalesce(l.after ?| v_keys, false))
                 and ((l.entity_type = 'client' and l.entity_id = p_client_id)
                   or (l.entity_type = 'appointment' and l.entity_id in (
                         select a.id from public.appointments a where a.tenant_id = v_tenant and a.client_id = p_client_id)));
              get diagnostics v_rows = row_count;
              v_total := v_total + v_rows;

              update public.appointment_events e
                 set data = e.data - v_keys
               where e.tenant_id = v_tenant
                 and e.data ?| v_keys
                 and e.appointment_id in (
                       select a.id from public.appointments a where a.tenant_id = v_tenant and a.client_id = p_client_id);
              get diagnostics v_rows = row_count;

              return v_total + v_rows;
            end
            $$
            SQL);

        DB::statement('revoke all on function scrub_client_pii(uuid) from public');
        DB::statement('grant execute on function scrub_client_pii(uuid) to nails_app');

        // Лічильники візитів (арх. 4.5, 7.20): з цієї задачі їх веде кожна зміна запису; тут — для наявних записів.
        DB::statement(<<<'SQL'
            update clients c
               set visits_count = s.visits, completed_visits_count = s.completed, no_show_count = s.no_show,
                   last_visit_at = s.last_visit_at
              from (
                select tenant_id, client_id,
                       count(*) filter (where status in ('pending', 'confirmed', 'completed', 'no_show')) as visits,
                       count(*) filter (where status = 'completed') as completed,
                       count(*) filter (where status = 'no_show') as no_show,
                       max(starts_at) filter (where status = 'completed') as last_visit_at
                  from appointments
                 group by tenant_id, client_id
              ) s
             where c.tenant_id = s.tenant_id and c.id = s.client_id
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists scrub_client_pii(uuid)');
        Schema::dropIfExists('channel_identities');
        Schema::dropIfExists('client_merges');
        Schema::dropIfExists('client_aliases');
        Schema::dropIfExists('name_variants');
        DB::statement('alter table clients drop constraint if exists clients_blocked_consistency');
        DB::statement('drop index if exists clients_created_by_staff_index');
        DB::statement('drop index if exists clients_phone_trgm');
        DB::statement('drop index if exists clients_search_name_trgm');
        DB::statement('alter table clients drop column if exists search_name');
        DB::statement('create index if not exists clients_display_name_trgm on clients using gin (lower(display_name) gin_trgm_ops)');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'blocked_by']);
            $table->dropColumn('blocked_by');
        });
    }
};
