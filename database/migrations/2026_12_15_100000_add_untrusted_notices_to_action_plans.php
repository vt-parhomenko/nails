<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Захист агента майстра від непрямого інджекшену (задача 1.5.8; арх. 8.8.7, 8.16). Лише розширення схеми (expand):
 *
 * - action_plans.notices — підозрілий текст від клієнток (коментар до запису, ім'я з веб-форми), який прочитав хід,
 *   що склав план: [{source, label, signals}]. Картка плану показує їх попередженнями над пунктами й після правок
 *   (CardRenderer малює картку наново з рядка плану). NULL — нічого підозрілого. ПД: label містить коротке ім'я клієнтки,
 *   як і card того самого рядка (стирання — разом з іншими AI-таблицями, арх. 19).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table action_plans add column notices jsonb');
        DB::statement("alter table action_plans add constraint action_plans_notices_array check (notices is null or jsonb_typeof(notices) = 'array')");
    }
};
