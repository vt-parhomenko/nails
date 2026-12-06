<?php

use App\Platform\Tenancy\Database\DbRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Стандартний довідник послуг (арх. 4.1, 4.3.1): глобальний, спільний для всіх тенантів, без RLS.
 *
 * - nails_app лише читає: INSERT, UPDATE, DELETE відкликано (арх. 5.1). Наповнює catalog:seed через pgsql_ops.
 * - code незмінний (тригер) і не використовується повторно; рядки не видаляються: прибрана позиція
 *   отримує is_active = false. DELETE відкликано й у nails_ops, а FK зі services — ON DELETE RESTRICT.
 * - synonyms — розмовні, суржикові й російські форми для агента і словника STT (нижній регістр, без NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_categories', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('code')->unique();
            $table->text('name_uk');
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->revokeFromApp('INSERT', 'UPDATE', 'DELETE');
        });

        Schema::create('catalog_services', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('category_id')->constrained('catalog_categories')->restrictOnDelete();
            $table->text('code')->unique();
            $table->text('name_uk');
            $table->enum('default_kind', ['main', 'addon']);
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index(['category_id', 'position']);
            $table->revokeFromApp('INSERT', 'UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table catalog_services
              add column synonyms text[] not null default '{}',
              add constraint catalog_services_code_format check (code ~ '^[a-z][a-z0-9_]{1,63}$'),
              add constraint catalog_services_synonyms_no_nulls check (array_position(synonyms, null) is null)
            SQL);

        DB::statement(<<<'SQL'
            alter table catalog_categories
              add constraint catalog_categories_code_format check (code ~ '^[a-z][a-z0-9_]{1,63}$')
            SQL);

        DB::statement(<<<'SQL'
            create or replace function catalog_code_immutable() returns trigger language plpgsql as $$
            begin
              if new.code is distinct from old.code then
                raise exception 'catalog code "%" is immutable', old.code using errcode = 'check_violation';
              end if;
              return new;
            end $$
            SQL);

        foreach (['catalog_categories', 'catalog_services'] as $table) {
            DB::statement("create trigger {$table}_code_immutable before update of code on {$table}
                for each row execute function catalog_code_immutable()");
        }

        DB::statement('revoke delete on table catalog_categories, catalog_services from '.DbRoles::OPS);
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_services');
        Schema::dropIfExists('catalog_categories');
        DB::statement('drop function if exists catalog_code_immutable()');
    }
};
