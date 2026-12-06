<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Тенанти (арх. 4.2). Корінь ізоляції: політика RLS за самим id (арх. 5.2).
 *
 * - INSERT і DELETE лише для nails_ops (tenant:create, арх. 5.5): у nails_app ці права відкликано (арх. 5.1).
 * - Профіль і місце (city, address, address_precision, lat/lng) та публічні контакти (contacts) — єдине
 *   джерело для лендінгу, «Поділитись» і contact_master; show_in_catalog — заготовка під майбутній каталог
 *   майстрів (арх. 4.11): за замовчуванням false, API майстра поле не віддає й не змінює.
 * - slug: 3–40 символів [a-z0-9-], без дефіса на краях, не із зарезервованого переліку (арх. 4.2).
 *   Той самий перелік — App\Modules\Tenants\Support\TenantSlug (тест звіряє їх).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('slug')->unique();
            $table->text('name');
            $table->enum('mode', ['solo', 'studio'])->default('solo');
            $table->text('timezone')->default('Europe/Kyiv');
            $table->char('currency', 3)->default('UAH');
            $table->text('locale')->default('uk');
            $table->enum('status', ['active', 'suspended'])->default('active');
            $table->text('legal_name')->nullable();

            // Профіль і місце (арх. 4.2, 4.11).
            $table->string('city', 100)->nullable();
            $table->string('address', 200)->nullable();
            $table->enum('address_precision', ['exact', 'district'])->default('exact');
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lng', 9, 6)->nullable();
            $table->boolean('show_in_catalog')->default(false);

            // Публічні контакти: phone_public (E.164), instagram_username, viber_url (арх. 4.2, 7.4).
            $table->jsonb('contacts')->default(new Expression("'{}'::jsonb"));

            $table->bigInteger('calendar_version')->default(0);
            $table->jsonb('settings')->default(new Expression("'{}'::jsonb"));
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->tenantRls('id');
            $table->revokeFromApp('INSERT', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table tenants
              add constraint tenants_slug_format check (slug ~ '^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$'),
              add constraint tenants_slug_not_reserved check (slug not in (
                'api', 'app', 'admin', 'b', 's', 'tg', 'media', 'build', 'up', 'health', 'horizon', 'login',
                'privacy', 'terms', 'help', 'preview', 'webhooks', 'internal', 'sitemap.xml', 'robots.txt', '.well-known'
              )),
              add constraint tenants_currency_format check (currency ~ '^[A-Z]{3}$'),
              add constraint tenants_coordinates check (
                (lat is null) = (lng is null) and lat between -90 and 90 and lng between -180 and 180
              ),
              add constraint tenants_contacts_object check (jsonb_typeof(contacts) = 'object'),
              add constraint tenants_settings_object check (jsonb_typeof(settings) = 'object'),
              add constraint tenants_calendar_version_check check (calendar_version >= 0)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
