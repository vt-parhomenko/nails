<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Токени Sanctum (арх. 4.1, 7.3): стандартні колонки + tenant_id, device_id і обов'язковий expires_at.
 *
 * Глобальна таблиця з tenant_id і без RLS: auth:sanctum знаходить токен поза транзакцією тенанта, і вже
 * з токена береться тенант (арх. 5.5). id — uuid (арх. 4.0); він входить у відкритий токен «<id>|<секрет>»,
 * тож модель App\Modules\Identity\Models\PersonalAccessToken перевіряє його формат до запиту в БД.
 * tokenable — User (майстер) або ChannelIdentity (клієнт у Mini App, етап 2); типи — аліаси morph map.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuidMorphs('tokenable');
            $table->tenantId()->constrained('tenants');
            $table->text('device_id')->nullable();
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
