<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Голосові входи (задача 1.5.3; арх. 4.8, 8.3, 9.6). Лише розширення схеми (expand).
 *
 * voice_inputs — тенантна таблиця (RLS, складені FK): аудіо голосової команди в приватному сховищі (диск voice,
 * audio_path) і що з нього розпізнано: модель, чи спрацювала запасна, текст, слова з часом і впевненістю, ділянки з
 * низькою впевненістю (підсвітити в застосунку), факт витрати (usage_events), виправлення майстра (corrected_text) і
 * позначка для датасету. stt_mode: server — розпізнав сервер (SttGateway), device — вбудоване розпізнавання Android
 * (аудіо немає, лише текст). Відмінності від арх. 4.8: status (stored → transcribed | failed), error_code, stt_attempts
 * (невдалі спроби моделей), audio_bytes, language, latency_ms, usage_event_id, audio_deleted_at, created_at, updated_at.
 *
 * - turn_id — FK на agent_turns додасть 1.5.5 разом із таблицею ходів; message_id (голосові клієнтів) — етап 2.
 * - retention_until — до коли зберігається аудіо (ai_settings.audio_retention_days тенанта, типово 30 днів, арх. 9.6);
 *   з keep_for_dataset — доки згоду не відкликано. Прострочене аудіо видаляє ai:prune-voice-audio: файл, потім
 *   audio_path = null і audio_deleted_at (кандидатів усіх тенантів дає voice_audio_due()). Текст лишається з ходом.
 * - Без DELETE для nails_app: рядки зберігаються разом із ходами (строк agent_turns — 1.5.5).
 *
 * Функції змінюються лише create or replace з тим самим типом результату (арх. 4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_inputs', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->uuid('turn_id')->nullable();
            $table->uuid('message_id')->nullable();
            // Ті самі переліки — App\Modules\Ai\Enums\VoiceSttMode і VoiceInputStatus (SliceSchemaTest).
            $table->enum('stt_mode', ['server', 'device']);
            $table->enum('status', ['stored', 'transcribed', 'failed']);
            $table->text('audio_path')->nullable();
            $table->integer('audio_bytes')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->text('mime')->nullable();
            $table->text('stt_model')->nullable();
            $table->boolean('fallback_used')->default(false);
            $table->text('language')->nullable();
            $table->text('text')->nullable();
            $table->jsonb('words')->default(new Expression("'[]'::jsonb"));
            $table->jsonb('low_confidence_spans')->default(new Expression("'[]'::jsonb"));
            $table->jsonb('stt_attempts')->default(new Expression("'[]'::jsonb"));
            $table->text('error_code')->nullable();
            $table->integer('latency_ms')->nullable();
            $table->uuid('usage_event_id')->nullable();
            $table->text('corrected_text')->nullable();
            $table->boolean('keep_for_dataset')->default(false);
            $table->timestampTz('retention_until');
            $table->timestampTz('audio_deleted_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'turn_id']);
            $table->tenantForeign('usage_event_id', 'usage_events');
            $table->tenantRls();
            $table->revokeFromApp('DELETE');
        });

        DB::statement(<<<'SQL'
            alter table voice_inputs
              add constraint voice_inputs_server_audio check (
                stt_mode = 'device' or (duration_ms is not null and mime is not null and (audio_path is not null or audio_deleted_at is not null))
              ),
              add constraint voice_inputs_device_without_audio check (stt_mode = 'server' or (audio_path is null and audio_bytes is null)),
              add constraint voice_inputs_audio_deleted check (audio_deleted_at is null or audio_path is null),
              add constraint voice_inputs_audio_bytes_range check (audio_bytes is null or audio_bytes between 1 and 2097152),
              add constraint voice_inputs_duration_range check (duration_ms is null or duration_ms between 1 and 60000),
              add constraint voice_inputs_transcribed_text check (status <> 'transcribed' or text is not null),
              add constraint voice_inputs_failed_code check (status <> 'failed' or error_code is not null),
              add constraint voice_inputs_error_code_format check (error_code is null or error_code ~ '^[a-z_]{1,40}$'),
              add constraint voice_inputs_text_length check (char_length(coalesce(text, '')) <= 5000 and char_length(coalesce(corrected_text, '')) <= 5000),
              add constraint voice_inputs_words_array check (jsonb_typeof(words) = 'array'),
              add constraint voice_inputs_spans_array check (jsonb_typeof(low_confidence_spans) = 'array'),
              add constraint voice_inputs_attempts_array check (jsonb_typeof(stt_attempts) = 'array')
            SQL);

        // ai:prune-voice-audio: кандидати — прострочене аудіо без позначки для датасету.
        DB::statement(<<<'SQL'
            create index voice_inputs_audio_due on voice_inputs (retention_until)
             where audio_path is not null and not keep_for_dataset
            SQL);

        // ai:prune-voice-audio (арх. 9.6): прострочене аудіо всіх тенантів — лише ключі й шлях до файлу, без тексту.
        DB::statement(<<<'SQL'
            create or replace function voice_audio_due(p_now timestamptz, p_limit integer)
              returns table (tenant_id uuid, id uuid, audio_path text)
              language sql stable security definer
              set search_path = pg_catalog, public
            as $$
              select v.tenant_id, v.id, v.audio_path
                from public.voice_inputs v
               where v.audio_path is not null and not v.keep_for_dataset and v.retention_until <= p_now
               order by v.retention_until, v.id
               limit greatest(p_limit, 0)
            $$
            SQL);

        DB::statement('revoke all on function voice_audio_due(timestamptz, integer) from public');
        DB::statement('grant execute on function voice_audio_due(timestamptz, integer) to nails_app');
    }

    public function down(): void
    {
        DB::statement('drop function if exists voice_audio_due(timestamptz, integer)');
        Schema::dropIfExists('voice_inputs');
    }
};
