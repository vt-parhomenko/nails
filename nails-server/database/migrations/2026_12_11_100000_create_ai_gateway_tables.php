<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Шлюз OpenRouter (задача 1.5.2; арх. 4.1, 4.8, 5.3, 8.2, 9.6). Лише розширення схеми (expand).
 *
 * Тенантні таблиці (RLS, складені FK):
 * - ai_settings — налаштування AI тенанта (рядок на тенант): перевизначення моделей ролей для A/B (model_overrides,
 *   їх перевіряє ai:check-model-params), поріг вибірки охоронця й інші значення арх. 4.8. Рядка може не бути —
 *   тоді діють типові значення (config/ai.php).
 * - ai_payloads — сирі запит і відповідь кожного кроку LLM для налагодження й evals (арх. 4.8): ключ — факт витрати
 *   (usage_events), строк — expires_at (30 днів, арх. 9.6); прострочені видаляє ai:prune-payloads через
 *   prune_ai_payloads(). Без UPDATE для nails_app: рядок пишеться один раз.
 *
 * Глобальна таблиця (без RLS, allowlist RlsCatalog):
 * - ai_key_usage_snapshots — накопичена витрата ключів OpenRouter (prod, nonprod, bench) з Management API на момент
 *   запиту. З різниці двох знімків openrouter:sync-key-usage пише щоденну витрату nonprod і bench у system_costs, а
 *   ai:reconcile-costs звіряє витрату prod із usage_events. Лише додається.
 *
 * SECURITY DEFINER-функції планувальника (арх. 5.3), усі повертають лише агрегати або id тенантів:
 * - ai_model_overrides() — тенанти з непорожніми model_overrides (ai:check-model-params на живому каталозі);
 * - tenants_daily_ai_cap_total() — сума чинних денних лімітів AI активних тенантів у кредитах (ліміт ключа prod);
 * - openrouter_usage_total(from, to) — собівартість викликів OpenRouter усіх тенантів за проміжок (звірка);
 * - tenants_with_estimated_usage(before) — тенанти з оцінками OpenRouter без факту, старшими за момент (звірка);
 * - prune_ai_payloads(now) — видаляє прострочені ai_payloads усіх тенантів, повертає кількість.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->tenantId()->primary()->constrained('tenants');
            $table->boolean('client_agent_enabled')->default(false);
            $table->jsonb('model_overrides')->default(new Expression("'{}'::jsonb"));
            $table->decimal('guard_sample_rate', 4, 3)->default('0.100');
            $table->jsonb('guard_thresholds')->default(new Expression("'{}'::jsonb"));
            $table->time('after_lunch_starts_at')->default('13:00');
            $table->text('client_faq_text')->nullable();
            $table->smallInteger('agent_silence_minutes')->default(120);
            $table->smallInteger('audio_retention_days')->default(30);
            $table->integer('version')->default(1);
            $table->timestampTz('updated_at')->useCurrent();

            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table ai_settings
              add constraint ai_settings_model_overrides_object check (jsonb_typeof(model_overrides) = 'object'),
              add constraint ai_settings_guard_thresholds_object check (jsonb_typeof(guard_thresholds) = 'object'),
              add constraint ai_settings_guard_sample_rate_range check (guard_sample_rate between 0 and 1),
              add constraint ai_settings_client_faq_length check (client_faq_text is null or char_length(client_faq_text) <= 4000),
              add constraint ai_settings_silence_range check (agent_silence_minutes between 1 and 10080),
              add constraint ai_settings_audio_retention_range check (audio_retention_days between 1 and 365)
            SQL);

        Schema::create('ai_payloads', function (Blueprint $table) {
            $table->uuid('usage_event_id')->primary();
            $table->tenantId()->constrained('tenants');
            $table->jsonb('request');
            $table->jsonb('response');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('expires_at');

            $table->unique(['tenant_id', 'usage_event_id']);
            $table->index('expires_at');
            $table->tenantForeign('usage_event_id', 'usage_events');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table ai_payloads
              add constraint ai_payloads_request_object check (jsonb_typeof(request) = 'object'),
              add constraint ai_payloads_response_object check (jsonb_typeof(response) = 'object'),
              add constraint ai_payloads_expiry_after_creation check (expires_at > created_at)
            SQL);

        // Ключі — ті самі, що App\Modules\Ai\Enums\OpenRouterKey (тест звіряє CHECK з enum).
        Schema::create('ai_key_usage_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->enum('key', ['prod', 'nonprod', 'bench']);
            $table->bigInteger('usage_micros');
            $table->timestampTz('observed_at')->useCurrent();

            $table->index(['key', 'observed_at']);
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement('alter table ai_key_usage_snapshots add constraint ai_key_usage_snapshots_usage_non_negative check (usage_micros >= 0)');

        $this->createFunctions();
    }

    public function down(): void
    {
        foreach (['prune_ai_payloads(timestamptz)', 'tenants_with_estimated_usage(timestamptz)', 'openrouter_usage_total(timestamptz, timestamptz)',
            'tenants_daily_ai_cap_total()', 'ai_model_overrides()'] as $function) {
            DB::statement("drop function if exists {$function}");
        }

        foreach (['ai_key_usage_snapshots', 'ai_payloads', 'ai_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createFunctions(): void
    {
        // ai:check-model-params: перевизначення моделей тенантів (лише непорожні), без інших полів налаштувань.
        DB::statement(<<<'SQL'
            create or replace function ai_model_overrides()
              returns table (tenant_id uuid, model_overrides jsonb)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select s.tenant_id, s.model_overrides
                from public.ai_settings s
               where s.model_overrides <> '{}'::jsonb
               order by s.tenant_id
            $$
            SQL);

        // openrouter:set-key-limits: ліміт ключа prod — від суми денних лімітів AI активних тенантів (арх. 8.2, 8.9).
        DB::statement(<<<'SQL'
            create or replace function tenants_daily_ai_cap_total()
              returns bigint
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select coalesce(sum(a.daily_ai_cap), 0)::bigint
                from public.tenants t
                cross join lateral (
                  select ca.daily_ai_cap
                    from public.credit_allowances ca
                   where ca.tenant_id = t.id and ca.effective_from <= now()
                   order by ca.effective_from desc, ca.id desc
                   limit 1
                ) a
               where t.status = 'active'
            $$
            SQL);

        // ai:reconcile-costs: собівартість викликів OpenRouter усіх тенантів за проміжок [from, to).
        DB::statement(<<<'SQL'
            create or replace function openrouter_usage_total(p_from timestamptz, p_to timestamptz)
              returns bigint
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select coalesce(sum(u.cost_micros), 0)::bigint
                from public.usage_events u
               where u.provider = 'openrouter' and u.created_at >= p_from and u.created_at < p_to
            $$
            SQL);

        // ai:reconcile-costs: тенанти з оцінками OpenRouter (немає usage.cost), які ще не переведено у факт.
        DB::statement(<<<'SQL'
            create or replace function tenants_with_estimated_usage(p_before timestamptz)
              returns table (tenant_id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select distinct u.tenant_id
                from public.usage_events u
               where u.provider = 'openrouter' and u.cost_status = 'estimated' and u.status <> 'refunded'
                 and u.created_at < p_before
               order by u.tenant_id
            $$
            SQL);

        // ai:prune-payloads (арх. 9.6): прострочені сирі запити й відповіді LLM усіх тенантів.
        DB::statement(<<<'SQL'
            create or replace function prune_ai_payloads(p_now timestamptz)
              returns integer
              language plpgsql volatile security definer
              set search_path = pg_catalog, public
            as $$
            declare
              deleted integer;
            begin
              delete from public.ai_payloads where expires_at <= p_now;
              get diagnostics deleted = row_count;
              return deleted;
            end
            $$
            SQL);

        foreach (['ai_model_overrides()', 'tenants_daily_ai_cap_total()', 'openrouter_usage_total(timestamptz, timestamptz)',
            'tenants_with_estimated_usage(timestamptz)', 'prune_ai_payloads(timestamptz)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to nails_app");
        }
    }
};
