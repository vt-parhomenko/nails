<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Згоди (арх. 4.1, 4.5, 15.2).
 *
 * - consent_documents — глобальний шаблон тексту згоди (без RLS). Публікує consent:publish під nails_app;
 *   опублікований текст незмінний (на його sha256 посилаються згоди), тож UPDATE і DELETE для nails_app відкликано.
 * - client_consents — тенантна: хто, коли, з якого джерела й на який текст погодився.
 *   Поки ідентичностей каналів немає (етап 2), згода завжди належить клієнту: client_id NOT NULL. Етап 2 додасть
 *   channel_identity_id і замінить NOT NULL на CHECK «client_id або channel_identity_id» (розширення схеми).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consent_documents', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->enum('kind', ['pd_consent', 'privacy']);
            $table->text('version');
            $table->text('locale')->default('uk');
            $table->text('body_md');
            $table->char('sha256', 64);
            $table->timestampTz('published_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['kind', 'locale', 'version']);
            $table->revokeFromApp('UPDATE', 'DELETE');
        });

        DB::statement(<<<'SQL'
            alter table consent_documents
              add constraint consent_documents_sha256_format check (sha256 ~ '^[0-9a-f]{64}$')
            SQL);

        Schema::create('client_consents', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('client_id');
            $table->foreignUuid('consent_document_id')->constrained('consent_documents')->restrictOnDelete();
            $table->char('rendered_sha256', 64);
            $table->enum('purpose', ['booking_and_reminders'])->default('booking_and_reminders');
            $table->enum('source', ['web', 'tg_mini_app', 'tg_chat', 'viber', 'instagram']);
            $table->timestampTz('granted_at')->useCurrent();
            $table->ipAddress('ip_truncated')->nullable();
            $table->text('user_agent_hash')->nullable();
            $table->jsonb('evidence')->default(new Expression("'{}'::jsonb"));
            $table->timestampTz('withdrawn_at')->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'client_id']);
            $table->tenantForeign('client_id', 'clients');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table client_consents
              add constraint client_consents_rendered_sha256_format check (rendered_sha256 ~ '^[0-9a-f]{64}$'),
              add constraint client_consents_evidence_object check (jsonb_typeof(evidence) = 'object')
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('client_consents');
        Schema::dropIfExists('consent_documents');
    }
};
