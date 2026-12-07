<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Плани дій агента (задача 1.5.6; арх. 4.8, 8.5.4, 8.5.6). Лише розширення схеми (expand). Тенантні таблиці з RLS і
 * складеними FK, без DELETE для nails_app (строк зберігання — окремою задачею retention, 9.6).
 *
 * - action_plans — план дій: чернетка, поки агент працює (draft), пропозиція з карткою (proposed), виконаний,
 *   частково виконаний, відхилений, прострочений (expired — рахується від expires_at, рядок може лишатися proposed),
 *   замінений новою версією (superseded), відкочений (reverted) і відкинута чернетка ходу, що не дав плану (discarded —
 *   відмінність від арх. 4.8: хід скасовано, упав чи повторюється ескалацією). version — версія картки: кожна правка
 *   майстра (PATCH) і повторна перевірка дають нову. preconditions_hash — стан зачеплених записів і розкладу на час
 *   картки; confirm порівнює його з перерахованим під lock-ами. idempotency_key — Idempotency-Key підтвердження.
 *   Відмінності від 4.8: ще staff_id (майстер учасника, від чийого імені план), title, updated_at; card — остання
 *   картка (з іменами й телефонами клієнток — client:erase їх поки не чистить, арх. 19).
 * - action_items — пункти плану: тип, параметри для Action, результат пробного прогону (validation_status,
 *   validation, options), вибір майстра (selected_option), увімкнено, стан виконання й результат. removed — пункт
 *   прибрано уточненням («ні, Надю не треба», remove_plan_item), відмінність від 4.8.
 * - ai_feedback — правки майстра (edited), відхилені плани (rejected) і виправлені стенограми (transcript_corrected) —
 *   джерело датасетів (арх. 8.10). turn_id може бути порожнім (план відкату зі snackbar ходу не має). Append-only.
 * - action_log отримує поля планів і відкату (арх. 4.8, 4.12): plan_id, item_id, inverse (зворотна операція для
 *   відкату), reversible, undoes_log_id. Журнал лишається append-only: поля заповнюються вже під час вставки
 *   (Platform\Audit\ActionLogScope).
 * - agent_turns.plan_id і agent_sessions.open_plan_id отримують FK (у 1.5.5 їх не було — таблиці планів ще не існувало);
 *   agent_turns.clarification — уточнювальне питання ходу (turn.clarification), щоб GET /agent/turns/{id} відновив і його.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_plans', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            // Ті самі переліки — App\Modules\Ai\Enums\PlanOrigin, PlanStatus, PlanConfirmedVia (SliceSchemaTest).
            $table->enum('origin', ['master_agent', 'client_agent', 'manual', 'undo']);
            $table->uuid('turn_id')->nullable();
            $table->uuid('session_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->uuid('channel_identity_id')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users');
            $table->uuid('staff_id')->nullable();
            $table->enum('status', ['draft', 'proposed', 'confirmed', 'executing', 'executed', 'partially_executed', 'rejected', 'expired', 'superseded', 'reverted', 'discarded'])->default('draft');
            $table->integer('version')->default(1);
            $table->text('title')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->text('preconditions_hash')->nullable();
            $table->jsonb('card')->nullable();
            $table->text('idempotency_key')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users');
            $table->enum('confirmed_via', ['app', 'web', 'button', 'text_yes', 'snackbar'])->nullable();
            $table->timestampTz('executed_at')->nullable();
            $table->uuid('undoes_plan_id')->nullable();
            $table->uuid('reverted_by_plan_id')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'session_id', 'status']);
            $table->index(['tenant_id', 'created_by_user_id', 'executed_at']);
            $table->tenantForeign('turn_id', 'agent_turns');
            $table->tenantForeign('session_id', 'agent_sessions');
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        Schema::table('action_plans', function (Blueprint $table) {
            $table->tenantForeign('undoes_plan_id', 'action_plans');
            $table->tenantForeign('reverted_by_plan_id', 'action_plans');
        });

        DB::statement(<<<'SQL'
            alter table action_plans
              add constraint action_plans_version_positive check (version >= 1),
              add constraint action_plans_card_object check (card is null or jsonb_typeof(card) = 'object'),
              add constraint action_plans_title_length check (char_length(coalesce(title, '')) <= 300),
              add constraint action_plans_undo_origin check ((origin = 'undo') = (undoes_plan_id is not null)),
              add constraint action_plans_confirmed check (status not in ('executed', 'partially_executed', 'reverted') or confirmed_at is not null)
            SQL);

        Schema::create('action_items', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('plan_id');
            $table->smallInteger('seq');
            $table->text('group_key');
            // Ті самі переліки — App\Modules\Ai\Enums\PlanItemType, ItemValidation, ItemExecStatus (SliceSchemaTest).
            $table->enum('type', ['create_appointment', 'cancel_appointment', 'reschedule_appointment', 'set_schedule_override', 'set_weekly_template', 'set_day_off', 'block_time', 'create_client', 'block_client', 'send_broadcast', 'undo']);
            $table->jsonb('params')->default(new Expression("'{}'::jsonb"));
            $table->enum('validation_status', ['ok', 'warning', 'needs_input', 'conflict'])->default('ok');
            $table->jsonb('validation')->default(new Expression("'{}'::jsonb"));
            $table->jsonb('options')->default(new Expression("'{}'::jsonb"));
            $table->text('selected_option')->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('removed')->default(false);
            $table->enum('exec_status', ['pending', 'executed', 'failed', 'skipped'])->default('pending');
            $table->jsonb('result')->nullable();
            $table->text('idempotency_key');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'plan_id', 'seq']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->tenantForeign('plan_id', 'action_plans');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table action_items
              add constraint action_items_seq_positive check (seq between 1 and 200),
              add constraint action_items_group_key_format check (group_key ~ '^[a-z0-9_]{1,40}$'),
              add constraint action_items_params_object check (jsonb_typeof(params) = 'object'),
              add constraint action_items_validation_object check (jsonb_typeof(validation) = 'object'),
              add constraint action_items_options_object check (jsonb_typeof(options) = 'object'),
              add constraint action_items_result_object check (result is null or jsonb_typeof(result) = 'object')
            SQL);

        Schema::create('ai_feedback', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('turn_id')->nullable();
            $table->uuid('plan_id')->nullable();
            $table->uuid('item_id')->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            // Той самий перелік — App\Modules\Ai\Enums\AiFeedbackKind (SliceSchemaTest).
            $table->enum('kind', ['edited', 'rejected', 'transcript_corrected']);
            $table->jsonb('diff')->default(new Expression("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
            $table->tenantForeign('turn_id', 'agent_turns');
            $table->tenantForeign('plan_id', 'action_plans');
            $table->tenantForeign('item_id', 'action_items');
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement("alter table ai_feedback add constraint ai_feedback_diff_object check (jsonb_typeof(diff) = 'object')");

        Schema::table('action_log', function (Blueprint $table) {
            $table->uuid('plan_id')->nullable();
            $table->uuid('item_id')->nullable();
            $table->jsonb('inverse')->nullable();
            $table->boolean('reversible')->default(false);
            $table->uuid('undoes_log_id')->nullable();

            $table->index(['tenant_id', 'plan_id']);
            $table->tenantForeign('plan_id', 'action_plans');
            $table->tenantForeign('item_id', 'action_items');
            $table->tenantForeign('undoes_log_id', 'action_log');
        });

        DB::statement(<<<'SQL'
            alter table action_log
              add constraint action_log_inverse_object check (inverse is null or jsonb_typeof(inverse) = 'object'),
              add constraint action_log_reversible_inverse check (not reversible or inverse is not null)
            SQL);

        Schema::table('agent_turns', function (Blueprint $table) {
            $table->jsonb('clarification')->nullable();
            $table->tenantForeign('plan_id', 'action_plans');
        });

        DB::statement("alter table agent_turns add constraint agent_turns_clarification_object check (clarification is null or jsonb_typeof(clarification) = 'object')");

        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->tenantForeign('open_plan_id', 'action_plans');
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'open_plan_id']);
        });

        Schema::table('agent_turns', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'plan_id']);
            $table->dropColumn('clarification');
        });

        Schema::table('action_log', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'plan_id']);
            $table->dropForeign(['tenant_id', 'item_id']);
            $table->dropForeign(['tenant_id', 'undoes_log_id']);
            $table->dropColumn(['plan_id', 'item_id', 'inverse', 'reversible', 'undoes_log_id']);
        });

        Schema::dropIfExists('ai_feedback');
        Schema::dropIfExists('action_items');
        Schema::dropIfExists('action_plans');
    }
};
