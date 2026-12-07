<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Розширення PostgreSQL (арх. 4.0):
 * - btree_gist — exclusion constraints з uuid і діапазонами (записи, версії шаблонів, періоди правил);
 * - pg_trgm — нечіткий пошук імен клієнтів.
 *
 * Обидва довірені (trusted), тож їх створює власник БД nails_migrator без суперкористувача.
 * migrate:fresh розширень не видаляє, тому IF NOT EXISTS.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists btree_gist');
        DB::statement('create extension if not exists pg_trgm');
    }

    public function down(): void
    {
        DB::statement('drop extension if exists pg_trgm');
        DB::statement('drop extension if exists btree_gist');
    }
};
