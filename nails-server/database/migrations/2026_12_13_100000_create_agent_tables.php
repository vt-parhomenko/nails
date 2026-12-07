<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Ходи агента майстра (задача 1.5.5; арх. 4.8, 8.5). Лише розширення схеми (expand). Усі таблиці тенантні (RLS,
 * складені FK), без DELETE для nails_app (строк зберігання — 180 днів [П], видалення — окремою задачею retention).
 *
 * - agent_sessions — команди одного користувача з паузами менше 10 хв [П] (ai.master.session_minutes): у межах сесії
 *   модель бачить останні обміни, а короткі ref (agent_refs) лишаються тими самими. open_plan_id — план 1.5.6 (без FK,
 *   таблиці планів ще немає).
 * - agent_turns — один хід (команда майстра): вхід (голос на сервері, текст вбудованого розпізнавання чи набраний текст),
 *   контекст екрана, розпізнаний текст, відповідь, стан, моделі, витрати й затримки етапів. Відмінності від арх. 4.8:
 *   answer — інформаційна картка відповіді (turn.answer), щоб GET /agent/turns/{id} відновив результат після
 *   перепідключення; started_at/finished_at, updated_at. client_turn_id — ключ ідемпотентності POST /agent/turns
 *   (UNIQUE з тенантом і користувачем); один активний хід на користувача — частковий UNIQUE. conversation_id
 *   (клієнтський агент) і plan_id (1.5.6) — поки без FK.
 * - agent_steps — кроки LLM ходу: фактична модель і провайдер, id генерації, виклики інструментів і їхні результати
 *   (телефони й токени замасковано), факт витрати (usage_events). Пишуться один раз — без UPDATE.
 * - agent_refs — короткі ref сесії (c3, a7, s2, m1) ↔ uuid: модель оперує лише ними (ToolRefGuard, арх. 8.0 п. 2).
 *   Без UPDATE: ref, раз виданий, у сесії не змінюється.
 *
 * Ще: voice_inputs.turn_id отримує складений FK на agent_turns (у 1.5.3 його не було — таблиці ходів ще не існувало);
 * рядки з turn_id без ходу (могли лишитися з dev) спершу отримують NULL. usage_events.turn_id лишається без FK:
 * факт витрати — незмінний журнал обліку, а ходи мають строк зберігання.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->foreignUuid('user_id')->constrained('users');
            $table->uuid('staff_id');
            // Той самий перелік — App\Modules\Ai\Enums\AgentSurface (SliceSchemaTest).
            $table->enum('surface', ['app', 'web'])->default('app');
            $table->uuid('open_plan_id')->nullable();
            $table->text('summary')->nullable();
            $table->timestampTz('last_activity_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'last_activity_at']);
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        Schema::create('agent_turns', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            // Ті самі переліки — App\Modules\Ai\Enums\AgentActor, AgentTurnInput, AgentTurnStatus (SliceSchemaTest).
            $table->enum('actor', ['master_agent', 'client_agent']);
            $table->uuid('session_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->uuid('staff_id')->nullable();
            $table->uuid('client_turn_id')->nullable();
            $table->enum('input_type', ['voice_server', 'voice_device', 'text'])->nullable();
            $table->jsonb('context')->default(new Expression("'{}'::jsonb"));
            $table->text('transcript')->nullable();
            $table->text('response_text')->nullable();
            $table->jsonb('answer')->nullable();
            $table->enum('status', ['queued', 'transcribing', 'running', 'completed', 'failed', 'cancelled'])->default('queued');
            $table->uuid('plan_id')->nullable();
            $table->text('model')->nullable();
            $table->boolean('escalated')->default(false);
            $table->text('prompt_version')->nullable();
            $table->text('tools_version')->nullable();
            $table->bigInteger('cost_micros')->default(0);
            $table->integer('latency_ms')->nullable();
            $table->jsonb('stage_latencies')->default(new Expression("'{}'::jsonb"));
            $table->text('error_code')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'user_id', 'client_turn_id']);
            $table->index(['tenant_id', 'session_id', 'created_at']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->tenantForeign('session_id', 'agent_sessions');
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table agent_turns
              add constraint agent_turns_master_fields check (
                actor <> 'master_agent'
                or (session_id is not null and user_id is not null and staff_id is not null and client_turn_id is not null and input_type is not null)
              ),
              add constraint agent_turns_failed_code check (status <> 'failed' or error_code is not null),
              add constraint agent_turns_error_code_format check (error_code is null or error_code ~ '^[a-z_]{1,40}$'),
              add constraint agent_turns_context_object check (jsonb_typeof(context) = 'object'),
              add constraint agent_turns_stage_latencies_object check (jsonb_typeof(stage_latencies) = 'object'),
              add constraint agent_turns_answer_object check (answer is null or jsonb_typeof(answer) = 'object'),
              add constraint agent_turns_text_length check (
                char_length(coalesce(transcript, '')) <= 5000 and char_length(coalesce(response_text, '')) <= 2000),
              add constraint agent_turns_cost_non_negative check (cost_micros >= 0)
            SQL);

        // Один активний хід на користувача (арх. 8.5.1, «Одночасність»): нова команда спершу скасовує попередню.
        DB::statement(<<<'SQL'
            create unique index agent_turns_one_active_per_user on agent_turns (tenant_id, user_id)
             where actor = 'master_agent' and status in ('queued', 'transcribing', 'running')
            SQL);

        Schema::create('agent_steps', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('turn_id');
            $table->smallInteger('seq');
            $table->boolean('escalated')->default(false);
            $table->text('model');
            $table->text('provider')->nullable();
            $table->text('generation_id');
            $table->jsonb('tool_calls')->default(new Expression("'[]'::jsonb"));
            $table->jsonb('tool_results')->default(new Expression("'[]'::jsonb"));
            $table->text('finish_reason');
            $table->integer('latency_ms');
            $table->uuid('usage_event_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'turn_id', 'seq']);
            $table->tenantForeign('turn_id', 'agent_turns');
            $table->tenantForeign('usage_event_id', 'usage_events');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table agent_steps
              add constraint agent_steps_seq_positive check (seq between 1 and 100),
              add constraint agent_steps_tool_calls_array check (jsonb_typeof(tool_calls) = 'array'),
              add constraint agent_steps_tool_results_array check (jsonb_typeof(tool_results) = 'array'),
              add constraint agent_steps_latency_non_negative check (latency_ms >= 0)
            SQL);

        Schema::create('agent_refs', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('session_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->text('ref');
            // Той самий перелік — App\Modules\Ai\Enums\AgentRefType (SliceSchemaTest).
            $table->enum('entity_type', ['client', 'appointment', 'service', 'staff']);
            $table->uuid('entity_id');
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'session_id', 'ref']);
            $table->unique(['tenant_id', 'session_id', 'entity_type', 'entity_id']);
            $table->tenantForeign('session_id', 'agent_sessions');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table agent_refs
              add constraint agent_refs_owner check (num_nonnulls(session_id, conversation_id) = 1),
              add constraint agent_refs_ref_format check (ref ~ '^[a-z][0-9]{1,5}$')
            SQL);

        DB::statement(<<<'SQL'
            update voice_inputs v set turn_id = null
             where v.turn_id is not null
               and not exists (select 1 from agent_turns t where t.tenant_id = v.tenant_id and t.id = v.turn_id)
            SQL);

        Schema::table('voice_inputs', function (Blueprint $table) {
            $table->tenantForeign('turn_id', 'agent_turns');
        });
    }

    public function down(): void
    {
        Schema::table('voice_inputs', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'turn_id']);
        });

        Schema::dropIfExists('agent_refs');
        Schema::dropIfExists('agent_steps');
        Schema::dropIfExists('agent_turns');
        Schema::dropIfExists('agent_sessions');
    }
};
