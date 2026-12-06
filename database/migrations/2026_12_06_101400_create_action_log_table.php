<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Журнал змін будь-якого актора (арх. 4.8). Append-only: UPDATE і DELETE для nails_app відкликано (арх. 5.1);
 * ПД у ньому маскуватиме scrub_client_pii(), а retention — pgsql_ops (арх. 5.3, 5.5).
 *
 * Мінімальний набір полів для зрізу. Поля відкату й планів агента (plan_id, item_id, inverse, reversible,
 * undoes_log_id) додасть AI-віха разом з action_plans і action_items (розширення схеми).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Актори журналу (глосарій, арх. 1.4); той самий перелік — App\Platform\Audit\ActorKind.
        $actors = ['staff', 'master_agent', 'client_agent', 'client_web', 'client_tg_app', 'system', 'ops'];

        Schema::create('action_log', function (Blueprint $table) use ($actors) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->timestampTz('occurred_at')->useCurrent();
            $table->enum('actor_type', $actors);
            $table->uuid('actor_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->text('entity_type');
            $table->uuid('entity_id');
            $table->text('operation');
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->integer('version_after')->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'entity_type', 'entity_id', 'occurred_at']);
            $table->tenantRls();
            $table->revokeFromApp('UPDATE', 'DELETE');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_log');
    }
};
