<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Ідентичність майстра (арх. 4.1). Глобальна: автентифікація відбувається до визначення тенанта.
 * Паролів немає: вхід за телефоном і одноразовим кодом (арх. 7.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('phone_e164')->unique();
            $table->text('name')->nullable();
            $table->text('email')->nullable();
            $table->text('locale')->default('uk');
            $table->timestampTz('last_login_at')->nullable();
            $table->timestampTz('disabled_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement(<<<'SQL'
            alter table users
              add constraint users_phone_e164_format check (phone_e164 ~ '^\+[1-9][0-9]{7,14}$')
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
