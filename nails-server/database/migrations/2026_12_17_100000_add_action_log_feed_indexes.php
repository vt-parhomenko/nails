<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Журнал дій для застосунку майстра (GET /api/v1/action-log, задача 1.6.6; арх. 4.8, 8.18). Лише розширення схеми
 * (expand) — індекси під вибірки журналу; порядок сторінок — id (UUIDv7) від найновішого:
 *
 * - action_log_user_feed — майстер студії бачить лише свої дії (user_id), сторінками за id;
 * - action_log_plan — зміни одного плану помічника (фільтр plan, відкат PlanUndo, ознака «є зворотні зміни»).
 *
 * Стрічка власниці (уся студія) іде унікальним індексом (tenant_id, id).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists action_log_user_feed on action_log (tenant_id, user_id, id) where user_id is not null');
        DB::statement('create index if not exists action_log_plan on action_log (tenant_id, plan_id) where plan_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists action_log_plan');
        DB::statement('drop index if exists action_log_user_feed');
    }
};
