<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Модель каналів і вхідний конвеєр (задача 2.1.1; арх. 4.5, 4.7, 5.3, 13.1, 13.2.1). Лише розширення схеми (expand).
 *
 * - channel_accounts — підключений канал тенанта (бот Telegram; Viber та Instagram — пізніше; SMS акаунта не має).
 *   credentials — лише шифротекст ChannelSecretsEncrypter (окремий ключ, прив'язаний до id рядка; id генерує
 *   застосунок), credentials_fingerprint — SHA-256 токена, webhook_secret_hash — SHA-256 секрету вебхука; поля стану
 *   за 4.7 і 13.2.2. Бот не може належати двом тенантам (глобальний частковий UNIQUE), у тенанта — один живий бот.
 *   Відключений акаунт (disabled) лишається для історії розмов, але без шифротексту (CHECK).
 * - channel_identities (базова з 1.2.6) отримує FK на акаунт (разом із каналом: ідентичність Telegram належить боту
 *   Telegram; акаунта немає лише в SMS), link_status, джерело й підтвердження телефону, can_message, моменти Start, дозволу писати, блокування
 *   бота, останнього вхідного й візиту. Наявні рядки з клієнтом стають candidate (найменша довіра), без — unlinked.
 * - inbound_events — сирі вхідні події вебхуків (30 днів); UNIQUE (tenant, source, account, external_event_id) з NULLS
 *   NOT DISTINCT — дедуплікація повторних доставок (ON CONFLICT DO NOTHING). channel_identity_id — чия подія (для
 *   client:erase: payload містить ім'я, username і телефон).
 * - channel_link_tokens — короткі випадкові токени deep link і callback-кнопок (у БД лише SHA-256).
 * - conversations — одна розмова на ідентичність; client_id повторює channel_identities.client_id (тригер нижче).
 * - messages — стрічка розмови (UUIDv7); вхідні дедуплікуються за external_message_id; без DELETE для nails_app
 *   (client:erase знеособлює). outbound_message_id — без FK до outbox (outbound_messages — задача 2.1.2).
 * - appointments.channel_identity_id — запис, створений ідентичністю каналу (Mini App, клієнтський агент):
 *   candidate/unlinked бачать лише такі записи (арх. 4.5, 7.5).
 * - FK заготовок попередніх задач: voice_inputs.message_id, agent_turns/agent_refs/action_plans.conversation_id,
 *   action_plans.channel_identity_id.
 * - SECURITY DEFINER: channel_account_route(uuid) — вебхук (тенант, канал, хеш секрету, статус акаунта) до контексту
 *   тенанта; active_channel_accounts(text) — акаунти каналу, крім відключених, активних тенантів (health-check 13.2.2);
 *   channel_secret_accounts() — усі акаунти із шифротекстом (channels:reencrypt-secrets, зокрема призупинених тенантів).
 *   outbound_by_provider_id() — разом з outbound_messages у задачі 2.1.2 (таблиці ще немає).
 *
 * Функції змінюються лише create or replace з тим самим типом результату (migrate:fresh функцій не видаляє, арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        $empty = new Expression("'{}'::jsonb");

        Schema::create('channel_accounts', function (Blueprint $table) use ($empty) {
            // id генерує застосунок до шифрування credentials (шифротекст прив'язано до нього); DEFAULT — запасний.
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            // Ті самі переліки — App\Modules\Messaging\Enums\ChannelKind, ChannelAccountStatus (SliceSchemaTest); акаунта
            // SMS не буває (CHECK нижче): TurboSMS — системний акаунт (арх. 4.7).
            $table->enum('channel', ['telegram', 'viber', 'instagram', 'sms']);
            $table->text('external_account_id');
            $table->text('username')->nullable();
            $table->text('display_name')->nullable();
            $table->text('credentials')->nullable();
            $table->char('credentials_fingerprint', 64)->nullable();
            $table->timestampTz('credentials_rotated_at')->nullable();
            $table->char('webhook_secret_hash', 64)->nullable();
            $table->enum('status', ['connecting', 'active', 'token_invalid', 'webhook_mismatch', 'disabled'])->default('connecting');
            $table->timestampTz('status_changed_at')->useCurrent();
            $table->jsonb('health')->default($empty);
            $table->jsonb('meta')->default($empty);
            $table->timestampTz('last_health_check_at')->nullable();
            $table->text('last_error_code')->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestampTz('problem_notified_at')->nullable();
            $table->timestampTz('connected_at')->nullable();
            $table->timestampTz('disconnected_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            // Ціль складеного FK ідентичностей разом із каналом.
            $table->unique(['tenant_id', 'id', 'channel']);
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table channel_accounts
              add constraint channel_accounts_not_sms check (channel <> 'sms'),
              add constraint channel_accounts_external_id_format check (char_length(external_account_id) between 1 and 64),
              add constraint channel_accounts_credentials_fingerprint_format check (credentials_fingerprint ~ '^[0-9a-f]{64}$'),
              add constraint channel_accounts_webhook_secret_hash_format check (webhook_secret_hash ~ '^[0-9a-f]{64}$'),
              add constraint channel_accounts_credentials_consistency check (credentials is null or credentials_fingerprint is not null),
              add constraint channel_accounts_disabled_without_credentials check (status <> 'disabled' or credentials is null),
              add constraint channel_accounts_health_object check (jsonb_typeof(health) = 'object'),
              add constraint channel_accounts_meta_object check (jsonb_typeof(meta) = 'object'),
              add constraint channel_accounts_error_code_format check (last_error_code ~ '^[a-z0-9_]{1,40}$'),
              add constraint channel_accounts_error_message_length check (char_length(last_error_message) <= 500),
              add constraint channel_accounts_names_length check (char_length(username) <= 64 and char_length(display_name) <= 128)
            SQL);

        // Бот не може належати двом тенантам одночасно (арх. 4.7): глобально, без tenant_id; у тенанта — один живий бот.
        DB::statement(<<<'SQL'
            create unique index channel_accounts_external_live on channel_accounts (channel, external_account_id)
             where status <> 'disabled'
            SQL);
        DB::statement(<<<'SQL'
            create unique index channel_accounts_one_telegram_bot on channel_accounts (tenant_id, channel)
             where channel = 'telegram' and status <> 'disabled'
            SQL);

        Schema::table('channel_identities', function (Blueprint $table) {
            // Ті самі переліки — App\Modules\Clients\Enums\IdentityLinkStatus, IdentityPhoneSource (SliceSchemaTest).
            $table->enum('link_status', ['verified', 'by_staff', 'candidate', 'unlinked'])->default('unlinked');
            $table->enum('phone_source', ['telegram_contact', 'typed', 'staff', 'web_link'])->nullable();
            $table->timestampTz('phone_verified_at')->nullable();
            $table->boolean('can_message')->default(false);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('write_access_at')->nullable();
            $table->timestampTz('blocked_bot_at')->nullable();
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
        });

        DB::statement("update channel_identities set link_status = 'candidate' where client_id is not null");

        // Розмови й записи посилаються на ідентичність разом із каналом.
        DB::statement('alter table channel_identities add constraint channel_identities_tenant_id_id_channel_unique unique (tenant_id, id, channel)');
        DB::statement(<<<'SQL'
            alter table channel_identities
              add constraint channel_identities_account_foreign foreign key (tenant_id, channel_account_id, channel)
                references channel_accounts (tenant_id, id, channel),
              add constraint channel_identities_account_by_channel check ((channel = 'sms') = (channel_account_id is null)),
              add constraint channel_identities_link_consistency check ((link_status = 'unlinked') = (client_id is null)),
              add constraint channel_identities_phone_consistency check (
                phone_e164 is not null or (phone_source is null and phone_verified_at is null)),
              add constraint channel_identities_external_user_id_length check (char_length(external_user_id) between 1 and 128)
            SQL);
        DB::statement('create index channel_identities_account_index on channel_identities (tenant_id, channel_account_id)');
        DB::statement('create index channel_identities_phone_index on channel_identities (tenant_id, phone_e164) where phone_e164 is not null');

        Schema::create('inbound_events', function (Blueprint $table) use ($empty) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            // Той самий перелік — App\Modules\Messaging\Enums\InboundSource (SliceSchemaTest).
            $table->enum('source', ['telegram', 'viber', 'meta', 'turbosms']);
            $table->uuid('channel_account_id')->nullable();
            $table->text('external_event_id');
            $table->text('type');
            $table->jsonb('payload')->default($empty);
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->uuid('channel_identity_id')->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'received_at']);
            $table->tenantForeign('channel_account_id', 'channel_accounts');
            $table->tenantForeign('channel_identity_id', 'channel_identities');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table inbound_events
              add constraint inbound_events_dedupe unique nulls not distinct (tenant_id, source, channel_account_id, external_event_id),
              add constraint inbound_events_external_id_length check (char_length(external_event_id) between 1 and 200),
              add constraint inbound_events_type_format check (type ~ '^[a-z_]{1,40}$'),
              add constraint inbound_events_payload_object check (jsonb_typeof(payload) = 'object'),
              add constraint inbound_events_error_format check (error ~ '^[a-z0-9_]{1,40}$')
            SQL);
        DB::statement('create index inbound_events_identity_index on inbound_events (tenant_id, channel_identity_id) where channel_identity_id is not null');

        Schema::create('channel_link_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->char('token_hash', 64);
            // Той самий перелік — App\Modules\Messaging\Enums\LinkTokenPurpose (SliceSchemaTest).
            $table->enum('purpose', ['client_link', 'button']);
            $table->uuid('client_id')->nullable();
            $table->uuid('appointment_id')->nullable();
            $table->uuid('plan_id')->nullable();
            $table->uuid('channel_identity_id')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'token_hash']);
            $table->index(['tenant_id', 'expires_at']);
            $table->tenantForeign('client_id', 'clients');
            $table->tenantForeign('appointment_id', 'appointments');
            $table->tenantForeign('plan_id', 'action_plans');
            $table->tenantForeign('channel_identity_id', 'channel_identities');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table channel_link_tokens
              add constraint channel_link_tokens_hash_format check (token_hash ~ '^[0-9a-f]{64}$'),
              add constraint channel_link_tokens_expiry check (expires_at > created_at),
              add constraint channel_link_tokens_target check (num_nonnulls(client_id, appointment_id, plan_id) >= 1)
            SQL);

        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            // Ті самі переліки — App\Modules\Messaging\Enums\ChannelKind, ConversationAiState (SliceSchemaTest).
            $table->enum('channel', ['telegram', 'viber', 'instagram', 'sms']);
            $table->uuid('channel_account_id')->nullable();
            $table->uuid('channel_identity_id');
            $table->uuid('client_id')->nullable();
            $table->enum('ai_state', ['ai_active', 'human_active', 'ai_blocked', 'template_only'])->default('ai_active');
            $table->timestampTz('ai_resume_at')->nullable();
            $table->boolean('pin_human')->default(false);
            $table->text('handoff_reason')->nullable();
            $table->boolean('needs_attention')->default(false);
            $table->uuid('assigned_staff_id')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampTz('last_staff_reply_at')->nullable();
            $table->integer('unread_for_staff')->default(0);
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'channel_identity_id']);
            $table->index(['tenant_id', 'client_id']);
            $table->foreign(['tenant_id', 'channel_identity_id', 'channel'])->references(['tenant_id', 'id', 'channel'])->on('channel_identities');
            $table->tenantForeign('channel_account_id', 'channel_accounts');
            $table->tenantForeign('client_id', 'clients');
            $table->tenantForeign('assigned_staff_id', 'staff');
            $table->tenantRls();
        });

        DB::statement('create index conversations_recent on conversations (tenant_id, last_message_at desc nulls last, id desc)');
        DB::statement(<<<'SQL'
            alter table conversations
              add constraint conversations_unread_non_negative check (unread_for_staff >= 0),
              add constraint conversations_resume_only_when_human check (ai_resume_at is null or ai_state = 'human_active'),
              add constraint conversations_handoff_reason_format check (handoff_reason ~ '^[a-z_]{1,40}$')
            SQL);

        Schema::create('messages', function (Blueprint $table) use ($empty) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('conversation_id');
            // Ті самі переліки — App\Modules\Messaging\Enums\MessageDirection, MessageAuthor, MessageDeliveryStatus,
            // MessageGuardStatus (SliceSchemaTest).
            $table->enum('direction', ['in', 'out']);
            $table->enum('author_type', ['client', 'agent', 'staff', 'system']);
            $table->foreignUuid('author_user_id')->nullable()->constrained('users');
            $table->text('body')->nullable();
            $table->jsonb('payload')->default($empty);
            $table->text('transcript')->nullable();
            $table->text('external_message_id')->nullable();
            $table->enum('delivery_status', ['pending', 'sent', 'delivered', 'failed'])->nullable();
            $table->text('error')->nullable();
            $table->uuid('turn_id')->nullable();
            // FK на outbound_messages — разом із таблицею outbox (задача 2.1.2).
            $table->uuid('outbound_message_id')->nullable();
            $table->enum('guard_status', ['unchecked', 'pending', 'benign', 'suspicious', 'injection'])->default('unchecked');
            $table->boolean('filtered')->default(false);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->tenantForeign('conversation_id', 'conversations');
            $table->tenantForeign('turn_id', 'agent_turns');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement('create index messages_feed on messages (tenant_id, conversation_id, created_at desc, id desc)');
        DB::statement(<<<'SQL'
            create unique index messages_inbound_external_unique on messages (tenant_id, conversation_id, external_message_id)
             where direction = 'in'
            SQL);
        DB::statement(<<<'SQL'
            alter table messages
              add constraint messages_payload_object check (jsonb_typeof(payload) = 'object'),
              add constraint messages_inbound_from_client check (direction = 'out' or (author_type = 'client' and delivery_status is null)),
              add constraint messages_outbound_not_from_client check (direction = 'in' or author_type <> 'client'),
              add constraint messages_text_length check (char_length(body) <= 10000 and char_length(transcript) <= 10000),
              add constraint messages_external_id_length check (char_length(external_message_id) between 1 and 200),
              add constraint messages_error_format check (error ~ '^[a-z0-9_]{1,40}$')
            SQL);

        Schema::table('appointments', function (Blueprint $table) {
            $table->uuid('channel_identity_id')->nullable();
            $table->tenantForeign('channel_identity_id', 'channel_identities');
        });
        DB::statement('create index appointments_identity_index on appointments (tenant_id, channel_identity_id) where channel_identity_id is not null');

        // Заготовки попередніх задач: тепер є таблиці, на які вони посилаються.
        Schema::table('voice_inputs', fn (Blueprint $table) => $table->tenantForeign('message_id', 'messages'));
        Schema::table('agent_turns', fn (Blueprint $table) => $table->tenantForeign('conversation_id', 'conversations'));
        Schema::table('agent_refs', fn (Blueprint $table) => $table->tenantForeign('conversation_id', 'conversations'));
        Schema::table('action_plans', function (Blueprint $table) {
            $table->tenantForeign('conversation_id', 'conversations');
            $table->tenantForeign('channel_identity_id', 'channel_identities');
        });

        // conversations.client_id повторює клієнта ідентичності: прив'язка, роз'єднання, склейка, роз'єднання склейки
        // й стирання змінюють лише channel_identities, розмови йдуть слідом у тій самій транзакції (під тим самим RLS).
        DB::statement(<<<'SQL'
            create or replace function channel_identities_sync_conversations() returns trigger
              language plpgsql
              set search_path = pg_catalog, public
            as $$
            begin
              update public.conversations c
                 set client_id = new.client_id, updated_at = now()
               where c.tenant_id = new.tenant_id and c.channel_identity_id = new.id
                 and c.client_id is distinct from new.client_id;
              return new;
            end
            $$
            SQL);
        DB::statement(<<<'SQL'
            create trigger channel_identities_conversations after update of client_id on channel_identities
              for each row when (old.client_id is distinct from new.client_id)
              execute function channel_identities_sync_conversations()
            SQL);

        // Вебхук Telegram / Viber (арх. 5.3, 5.5): тенант за uuid акаунта в адресі до контексту тенанта. Призупинений
        // тенант не знаходиться (як tenant_id_by_slug); статус акаунта повертається — відключений вебхук відхиляє сам.
        DB::statement(<<<'SQL'
            create or replace function channel_account_route(p_account_id uuid)
              returns table (tenant_id uuid, channel text, webhook_secret_hash text, status text)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select a.tenant_id, a.channel::text, a.webhook_secret_hash::text, a.status::text
                from public.channel_accounts a
                join public.tenants t on t.id = a.tenant_id
               where a.id = p_account_id and t.status = 'active'
            $$
            SQL);
        DB::statement('revoke all on function channel_account_route(uuid) from public');
        DB::statement('grant execute on function channel_account_route(uuid) to nails_app');

        // Щогодинний health-check ботів (арх. 13.2.2): усі акаунти каналу, крім відключених
        // (зокрема token_invalid і webhook_mismatch — щоб помітити відновлення), активних тенантів.
        DB::statement(<<<'SQL'
            create or replace function active_channel_accounts(p_channel text)
              returns table (tenant_id uuid, id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select a.tenant_id, a.id
                from public.channel_accounts a
                join public.tenants t on t.id = a.tenant_id
               where a.channel = p_channel and a.status <> 'disabled' and t.status = 'active'
               order by a.tenant_id, a.id
            $$
            SQL);
        DB::statement('revoke all on function active_channel_accounts(text) from public');
        DB::statement('grant execute on function active_channel_accounts(text) to nails_app');

        // channels:reencrypt-secrets (арх. 13.2.1): усі акаунти з шифротекстом, зокрема призупинених тенантів — інакше
        // після прибирання старого ключа їхні токени вже не прочитати.
        DB::statement(<<<'SQL'
            create or replace function channel_secret_accounts()
              returns table (tenant_id uuid, id uuid)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select a.tenant_id, a.id from public.channel_accounts a where a.credentials is not null order by a.tenant_id, a.id
            $$
            SQL);
        DB::statement('revoke all on function channel_secret_accounts() from public');
        DB::statement('grant execute on function channel_secret_accounts() to nails_app');
    }

    public function down(): void
    {
        DB::statement('drop function if exists channel_secret_accounts()');
        DB::statement('drop function if exists active_channel_accounts(text)');
        DB::statement('drop function if exists channel_account_route(uuid)');
        DB::statement('drop trigger if exists channel_identities_conversations on channel_identities');
        DB::statement('drop function if exists channel_identities_sync_conversations()');
        Schema::table('action_plans', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'conversation_id']);
            $table->dropForeign(['tenant_id', 'channel_identity_id']);
        });
        Schema::table('agent_refs', fn (Blueprint $table) => $table->dropForeign(['tenant_id', 'conversation_id']));
        Schema::table('agent_turns', fn (Blueprint $table) => $table->dropForeign(['tenant_id', 'conversation_id']));
        Schema::table('voice_inputs', fn (Blueprint $table) => $table->dropForeign(['tenant_id', 'message_id']));
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'channel_identity_id']);
            $table->dropIndex('appointments_identity_index');
            $table->dropColumn('channel_identity_id');
        });
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('channel_link_tokens');
        Schema::dropIfExists('inbound_events');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_account_foreign');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_tenant_id_id_channel_unique');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_account_by_channel');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_link_consistency');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_phone_consistency');
        DB::statement('alter table channel_identities drop constraint if exists channel_identities_external_user_id_length');
        DB::statement('drop index if exists channel_identities_account_index');
        DB::statement('drop index if exists channel_identities_phone_index');
        Schema::table('channel_identities', function (Blueprint $table) {
            $table->dropColumn(['link_status', 'phone_source', 'phone_verified_at', 'can_message', 'started_at', 'write_access_at',
                'blocked_bot_at', 'last_inbound_at', 'last_seen_at']);
        });
        Schema::dropIfExists('channel_accounts');
    }
};
