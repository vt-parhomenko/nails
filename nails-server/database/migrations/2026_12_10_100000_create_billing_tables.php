<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Облік витрат у кредитах (задача 1.5.1; арх. 4.1, 4.9, 5.3, 8.9). Лише розширення схеми (expand).
 *
 * Глобальні таблиці (без RLS, у allowlist RlsCatalog) — їх пише планувальник під nails_app без контексту тенанта:
 * - ai_models — каталог моделей OpenRouter (openrouter:sync-models): ціни в доларах за одиницю (токен, секунда аудіо,
 *   запит) як точні numeric-рядки з API, supported_parameters моделі й ZDR-ендпоінти. Рядки не видаляються: модель, що
 *   зникла з каталогу, отримує listed = false (usage_events посилаються на model_id текстом).
 * - fx_rates — офіційний курс НБУ на дату (fx:sync-nbu); не видаляється.
 * - provider_prices — тарифи провайдерів для оцінки до фактичної ціни (SMS, етап 2): лише додаються новою valid_from.
 * - system_costs — витрати, що не належать тенанту (OTP, ключі nonprod і bench): лише додаються; cost_micros — чиста
 *   собівартість (націнки немає), а не кредити.
 *
 * Тенантні таблиці (RLS, складені FK):
 * - credit_allowances — історія лімітів тенанта (credits:set-allowance): кожна зміна — новий рядок, тож append-only.
 *   monthly_credits і daily_ai_cap — у кредитах, run_budgets — собівартість одного ходу в мікродоларах.
 * - credit_balances — баланс поточного періоду (рядок на тенант): granted/spent у кредитах, пороги вже надісланих
 *   сповіщень (staff_alert_percent — залишок, owner_alert_percent — використання). Ліміт перевіряється під FOR UPDATE.
 * - credit_daily_usage — витрати доби за Києвом за видами (денний ліміт AI, частка клієнтського агента).
 * - usage_events — сирий запис кожного платного виклику; UNIQUE (tenant_id, provider, external_id) — повтор не спише
 *   двічі. cost_micros — собівартість; оцінку один раз переводять у фактичну вартість (cost_status), тож UPDATE є.
 * - credit_ledger — незмінний журнал кредитів (append-only: UPDATE і DELETE відкликано, арх. 5.1);
 *   UNIQUE (tenant_id, idempotency_key).
 *
 * SECURITY DEFINER-функції планувальника (арх. 5.3): tenants_for_period_rollover(period) — тенанти, баланс яких ще в
 * минулому періоді (credits:rollover); tenants_for_usage_report() — активні тенанти з балансом (reports:usage-staff).
 * Повертають лише tenant_id. Функції змінюються лише create or replace з тим самим типом результату (арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createGlobalTables();
        $this->createTenantTables();
        $this->createFunctions();
    }

    public function down(): void
    {
        DB::statement('drop function if exists tenants_for_usage_report()');
        DB::statement('drop function if exists tenants_for_period_rollover(date)');

        foreach (['credit_ledger', 'usage_events', 'credit_daily_usage', 'credit_balances', 'credit_allowances', 'system_costs', 'provider_prices', 'fx_rates', 'ai_models'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createGlobalTables(): void
    {
        Schema::create('ai_models', function (Blueprint $table) {
            $table->text('model_id')->primary();
            $table->enum('kind', ['llm', 'stt']);
            $table->text('name');
            $table->jsonb('pricing')->default(new Expression("'{}'::jsonb"));
            $table->integer('context_length')->nullable();
            $table->boolean('zdr')->default(false);
            $table->jsonb('zdr_endpoints')->default(new Expression("'[]'::jsonb"));
            $table->boolean('listed')->default(true);
            $table->timestampTz('synced_at');

            $table->index(['kind', 'listed']);
            $table->revokeFromApp('DELETE');
        });

        // Ціни — numeric без масштабу: OpenRouter віддає до 22 знаків після коми, округлення спотворило б оцінку.
        DB::statement(<<<'SQL'
            alter table ai_models
              add column price_prompt numeric,
              add column price_completion numeric,
              add column price_request numeric,
              add column price_cache_read numeric,
              add column price_audio_second numeric,
              add column supported_parameters text[] not null default '{}',
              add constraint ai_models_model_id_format check (char_length(model_id) between 3 and 200 and model_id = btrim(model_id)),
              add constraint ai_models_prices_non_negative check (
                coalesce(price_prompt, 0) >= 0 and coalesce(price_completion, 0) >= 0 and coalesce(price_request, 0) >= 0
                and coalesce(price_cache_read, 0) >= 0 and coalesce(price_audio_second, 0) >= 0),
              add constraint ai_models_pricing_object check (jsonb_typeof(pricing) = 'object'),
              add constraint ai_models_zdr_endpoints_array check (jsonb_typeof(zdr_endpoints) = 'array'),
              add constraint ai_models_supported_parameters_no_nulls check (array_position(supported_parameters, null) is null)
            SQL);

        Schema::create('fx_rates', function (Blueprint $table) {
            $table->date('date');
            $table->text('pair');
            $table->decimal('rate', 14, 6);
            $table->enum('source', ['nbu']);
            $table->timestampTz('fetched_at')->useCurrent();

            $table->primary(['pair', 'date']);
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table fx_rates
              add constraint fx_rates_pair_format check (pair ~ '^[A-Z]{3}/[A-Z]{3}$'),
              add constraint fx_rates_rate_positive check (rate > 0)
            SQL);

        Schema::create('provider_prices', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('provider');
            $table->enum('unit', ['sms_segment']);
            $table->decimal('price', 14, 6);
            $table->char('currency', 3);
            $table->timestampTz('valid_from');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['provider', 'unit', 'valid_from']);
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table provider_prices
              add constraint provider_prices_provider_format check (provider ~ '^[a-z0-9_]{2,40}$'),
              add constraint provider_prices_price_non_negative check (price >= 0),
              add constraint provider_prices_currency_format check (currency ~ '^[A-Z]{3}$')
            SQL);

        Schema::create('system_costs', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->enum('kind', ['otp_sms', 'nonprod', 'stt_bench', 'other']);
            $table->bigInteger('cost_micros');
            $table->text('source_id')->nullable();
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('created_at');
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement('alter table system_costs add constraint system_costs_cost_non_negative check (cost_micros >= 0)');
        // Щоденна дельта ключа чи id SMS — не більше одного рядка (повтор задачі не задвоїть витрату).
        DB::statement('create unique index system_costs_kind_source_unique on system_costs (kind, source_id) where source_id is not null');
    }

    private function createTenantTables(): void
    {
        Schema::create('credit_allowances', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->timestampTz('effective_from')->useCurrent();
            $table->bigInteger('monthly_credits');
            $table->decimal('markup', 6, 3)->default('1.000');
            $table->bigInteger('daily_ai_cap');
            $table->decimal('client_agent_share', 4, 3)->default('0.600');
            $table->jsonb('run_budgets');
            $table->boolean('sms_enabled')->default(true);
            $table->text('note')->nullable();
            $table->text('set_by');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'effective_from']);
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table credit_allowances
              add constraint credit_allowances_amounts check (monthly_credits >= 0 and daily_ai_cap >= 0),
              add constraint credit_allowances_markup_range check (markup between 1 and 10),
              add constraint credit_allowances_share_range check (client_agent_share between 0 and 1),
              add constraint credit_allowances_run_budgets_object check (jsonb_typeof(run_budgets) = 'object'),
              add constraint credit_allowances_set_by_format check (char_length(set_by) between 1 and 100),
              add constraint credit_allowances_note_length check (note is null or char_length(note) <= 500)
            SQL);

        Schema::create('credit_balances', function (Blueprint $table) {
            $table->tenantId()->primary()->constrained('tenants');
            $table->date('period');
            $table->bigInteger('granted')->default(0);
            $table->bigInteger('spent')->default(0);
            $table->smallInteger('staff_alert_percent')->nullable();
            $table->smallInteger('owner_alert_percent')->nullable();
            $table->timestampTz('updated_at')->useCurrent();

            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table credit_balances
              add constraint credit_balances_period_month check (extract(day from period) = 1),
              add constraint credit_balances_granted_non_negative check (granted >= 0),
              add constraint credit_balances_alert_range check (
                coalesce(staff_alert_percent, 0) between 0 and 100 and coalesce(owner_alert_percent, 0) between 0 and 100)
            SQL);

        Schema::create('credit_daily_usage', function (Blueprint $table) {
            $table->tenantId()->constrained('tenants');
            $table->date('day');
            $table->bigInteger('ai_spent')->default(0);
            $table->bigInteger('client_agent_spent')->default(0);
            $table->bigInteger('sms_spent')->default(0);
            $table->bigInteger('other_spent')->default(0);
            $table->boolean('ai_limit_alerted')->default(false);

            $table->primary(['tenant_id', 'day']);
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        // Видів витрат — ті самі, що App\Modules\Billing\Enums\UsageKind / UsagePurpose (тест звіряє CHECK з enum).
        $kinds = ['llm', 'stt', 'sms', 'other'];
        $purposes = ['master_agent', 'client_agent', 'guard', 'stt', 'draft', 'reminder', 'broadcast', 'notification', 'staff_reply', 'other'];

        Schema::create('usage_events', function (Blueprint $table) use ($kinds, $purposes) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->enum('kind', $kinds);
            $table->enum('purpose', $purposes);
            // FK на agent_turns і outbound_messages додадуть задачі, що створять ці таблиці (1.5.5, етап 2).
            $table->uuid('turn_id')->nullable();
            $table->uuid('outbound_message_id')->nullable();
            $table->text('provider');
            $table->text('model')->nullable();
            $table->text('external_id');
            $table->integer('prompt_tokens')->nullable();
            $table->integer('completion_tokens')->nullable();
            $table->integer('cached_tokens')->nullable();
            $table->integer('reasoning_tokens')->nullable();
            $table->decimal('audio_seconds', 10, 3)->nullable();
            $table->integer('sms_segments')->nullable();
            $table->decimal('cost_native', 20, 9)->nullable();
            $table->char('currency', 3)->nullable();
            $table->bigInteger('cost_micros');
            $table->enum('cost_status', ['estimated', 'final']);
            $table->integer('latency_ms')->nullable();
            $table->enum('status', ['ok', 'error', 'refunded'])->default('ok');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'provider', 'external_id']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'turn_id']);
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table usage_events
              add constraint usage_events_provider_format check (provider ~ '^[a-z0-9_]{2,40}$'),
              add constraint usage_events_external_id_format check (char_length(external_id) between 1 and 200),
              add constraint usage_events_cost_non_negative check (cost_micros >= 0),
              add constraint usage_events_native_currency check ((cost_native is null) = (currency is null)),
              add constraint usage_events_currency_format check (currency is null or currency ~ '^[A-Z]{3}$'),
              add constraint usage_events_counters_non_negative check (
                coalesce(prompt_tokens, 0) >= 0 and coalesce(completion_tokens, 0) >= 0 and coalesce(cached_tokens, 0) >= 0
                and coalesce(reasoning_tokens, 0) >= 0 and coalesce(audio_seconds, 0) >= 0 and coalesce(sms_segments, 0) >= 0
                and coalesce(latency_ms, 0) >= 0)
            SQL);

        Schema::create('credit_ledger', function (Blueprint $table) use ($kinds) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->date('period');
            $table->enum('entry_type', ['grant', 'usage', 'adjustment', 'expiry', 'refund']);
            $table->enum('usage_kind', $kinds)->nullable();
            $table->bigInteger('credits');
            $table->uuid('usage_event_id')->nullable();
            $table->text('idempotency_key');
            $table->text('created_by');
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'period']);
            $table->tenantForeign('usage_event_id', 'usage_events');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        // Знак суми за видом запису: списання й згоряння від'ємні, нарахування й повернення додатні; корекція — будь-яка.
        DB::statement(<<<'SQL'
            alter table credit_ledger
              add constraint credit_ledger_period_month check (extract(day from period) = 1),
              add constraint credit_ledger_sign check (
                (entry_type in ('grant', 'refund') and credits >= 0)
                or (entry_type in ('usage', 'expiry') and credits <= 0)
                or entry_type = 'adjustment'),
              add constraint credit_ledger_usage_has_event check (
                entry_type not in ('usage', 'refund') or (usage_event_id is not null and usage_kind is not null)),
              add constraint credit_ledger_key_format check (char_length(idempotency_key) between 1 and 300),
              add constraint credit_ledger_created_by_format check (char_length(created_by) between 1 and 100),
              add constraint credit_ledger_note_length check (note is null or char_length(note) <= 500)
            SQL);
    }

    private function createFunctions(): void
    {
        // credits:rollover (щодня 00:05 за Києвом): тенанти, чий баланс ще в минулому періоді.
        DB::statement(<<<'SQL'
            create or replace function tenants_for_period_rollover(p_period date)
              returns table (tenant_id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select b.tenant_id from public.credit_balances b where b.period < p_period order by b.tenant_id
            $$
            SQL);

        // reports:usage-staff (щопонеділка й 1 числа о 09:00): активні тенанти з балансом кредитів.
        DB::statement(<<<'SQL'
            create or replace function tenants_for_usage_report()
              returns table (tenant_id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select b.tenant_id
                from public.credit_balances b
                join public.tenants t on t.id = b.tenant_id
               where t.status = 'active'
               order by b.tenant_id
            $$
            SQL);

        foreach (['tenants_for_period_rollover(date)', 'tenants_for_usage_report()'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to nails_app");
        }
    }
};
