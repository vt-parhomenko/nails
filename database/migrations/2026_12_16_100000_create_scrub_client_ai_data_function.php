<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Стирання ПД клієнта з AI-таблиць (client:erase, арх. 9.6, 15.2; зауваження приймання віхи 1.5). Лише розширення
 * схеми (expand): SECURITY DEFINER-функція, бо agent_steps, ai_payloads і ai_feedback — без UPDATE/DELETE для
 * nails_app (append-only), а решта AI-таблиць — без DELETE.
 *
 * scrub_client_ai_data(client, marker) — для клієнта тенанта контексту (app_tenant_id(); власник BYPASSRLS, тож тенант
 * фільтрується явно, як у scrub_client_pii()). Викликає EraseClient до знеособлення самого клієнта (ім'я й телефон
 * беруться з його рядка):
 * 1. Що зачеплено: сесії агента, які видали ref цієї клієнтки чи її записів (agent_refs: модель бачила її дані в
 *    результатах інструментів і обмінах сесії); плани, пункти яких згадують id клієнтки чи її записів (параметри, пробний
 *    прогін, варіанти вибору, результат) чи картка яких їх містить; ходи цих сесій і планів, ходи з її id у контексті
 *    екрана, ходи й голосові входи, у тексті яких її повне ім'я, телефон чи розмовна назва, яку майстер для неї обрала.
 * 2. Ходи: команда, стенограма, відповідь моделі, картки відповіді й уточнення, контекст екрана — прибрано; стан,
 *    моделі, витрати й затримки лишаються (облік і статистика). Кроки ходу: виклики інструментів і результати — [].
 *    Сирі запити й відповіді (ai_payloads) цих кроків, розпізнавань і фактів витрат ходу — видалено. Голосові входи:
 *    текст (порожній), слова, ділянки, виправлення — прибрано, позначку датасету знято, аудіо — audio_path = null (шляхи файлів
 *    функція повертає: файли видаляє застосунок після коміту). Підсумок сесії — null. ai_feedback — {"erased": true}.
 * 3. Плани: збережена картка й заголовок — null, попередження про підозрілий текст — null; відкритий план
 *    прострочується (expires_at = now()). Пункти: у JSON параметрів, пробного прогону, варіантів і результату слова
 *    імені клієнтки (від 3 літер; від 4 — й відмінки: основа без останньої літери на початку слова), її телефон і
 *    розмовні назви замінюються позначкою $marker — структура лишається, тож картку можна намалювати.
 *
 * Повертає один рядок: скільки ходів знеособлено і шляхи аудіо, які треба видалити. Повторний виклик безпечний.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Заміна в тексті jsonb: значення лишається валідним JSON, бо шаблони не містять лапок і зворотних скісних.
        DB::statement(<<<'SQL'
            create or replace function scrub_json_text(p_value jsonb, p_patterns text[], p_marker text)
              returns jsonb
              language plpgsql immutable
              set search_path = pg_catalog, public
            as $$
            declare
              v_text text;
              v_pattern text;
            begin
              if p_value is null or p_patterns is null or cardinality(p_patterns) = 0 then
                return p_value;
              end if;

              v_text := p_value::text;

              foreach v_pattern in array p_patterns loop
                v_text := regexp_replace(v_text, v_pattern, p_marker, 'gi');
              end loop;

              return v_text::jsonb;
            end
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function scrub_client_ai_data(p_client_id uuid, p_marker text)
              returns table (turns integer, audio_paths text[])
              language plpgsql volatile security definer
              set search_path = pg_catalog, public
            as $$
            declare
              v_tenant uuid := public.app_tenant_id();
              v_ids text[];
              v_id_likes text[];
              v_text_likes text[];
              v_patterns text[];
              v_sessions uuid[];
              v_plans uuid[];
              v_turns uuid[];
              v_paths text[];
              v_marker text := translate(coalesce(p_marker, ''), '"\', '');
            begin
              if v_tenant is null then
                raise exception 'scrub_client_ai_data() needs a tenant context' using errcode = '42501';
              end if;

              -- id клієнтки та її записів (будь-якого статусу) — так їх згадують ref, пункти планів і контекст екрана.
              v_ids := array(
                select p_client_id::text
                union
                select a.id::text from public.appointments a where a.tenant_id = v_tenant and a.client_id = p_client_id);
              v_id_likes := array(select '%' || x || '%' from unnest(v_ids) x);

              -- Повне ім'я, телефон (останні 9 цифр) і розмовні назви — для пошуку в текстах команд.
              v_text_likes := array(
                select '%' || replace(replace(replace(n, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                  from (
                    select c.display_name as n from public.clients c where c.tenant_id = v_tenant and c.id = p_client_id
                    union
                    select right(regexp_replace(c.phone_e164, '\D', '', 'g'), 9) from public.clients c
                     where c.tenant_id = v_tenant and c.id = p_client_id and c.phone_e164 is not null
                    union
                    select al.alias_normalized from public.client_aliases al where al.tenant_id = v_tenant and al.client_id = p_client_id
                  ) s
                 where char_length(coalesce(n, '')) >= 3);

              -- Шаблони заміни в JSON пунктів: слова імені (від 4 літер — основа, щоб і «Ярославу», «Ярославо»),
              -- телефон, розмовні назви. Усе, крім літер і цифр, екрановано (у регулярних виразах ARE «\x» — сам символ x).
              v_patterns := array(
                select case when char_length(w) >= 4 and w ~ '^[[:alpha:]''’ʼ-]+$'
                            then '\m' || regexp_replace(left(w, -1), '([^[:alnum:]])', '\\\1', 'g') || '[[:alpha:]]*'
                            else regexp_replace(w, '([^[:alnum:]])', '\\\1', 'g') end
                  from (
                    select regexp_split_to_table(c.display_name, '\s+') as w from public.clients c
                     where c.tenant_id = v_tenant and c.id = p_client_id
                    union
                    select c.phone_e164 from public.clients c where c.tenant_id = v_tenant and c.id = p_client_id and c.phone_e164 is not null
                    union
                    select right(regexp_replace(c.phone_e164, '\D', '', 'g'), 9) from public.clients c
                     where c.tenant_id = v_tenant and c.id = p_client_id and c.phone_e164 is not null
                    union
                    select al.alias_normalized from public.client_aliases al where al.tenant_id = v_tenant and al.client_id = p_client_id
                  ) s
                 where char_length(coalesce(w, '')) >= 3 and position('"' in w) = 0 and position('\' in w) = 0);

              v_sessions := array(
                select distinct r.session_id from public.agent_refs r
                 where r.tenant_id = v_tenant and r.session_id is not null and r.entity_id::text = any(v_ids)
                   and r.entity_type in ('client', 'appointment'));

              v_plans := array(
                select distinct i.plan_id from public.action_items i
                 where i.tenant_id = v_tenant
                   and (i.params::text like any(v_id_likes) or i.validation::text like any(v_id_likes)
                     or i.options::text like any(v_id_likes) or coalesce(i.result::text, '') like any(v_id_likes))
                union
                select p.id from public.action_plans p
                 where p.tenant_id = v_tenant and coalesce(p.card::text, '') like any(v_id_likes));

              v_turns := array(
                select t.id from public.agent_turns t
                 where t.tenant_id = v_tenant
                   and (t.session_id = any(v_sessions) or t.plan_id = any(v_plans)
                     or t.id in (select p.turn_id from public.action_plans p where p.tenant_id = v_tenant and p.id = any(v_plans))
                     or t.context::text like any(v_id_likes)
                     or coalesce(t.transcript, '') ilike any(v_text_likes) or coalesce(t.response_text, '') ilike any(v_text_likes)
                     or t.id in (select vi.turn_id from public.voice_inputs vi
                                  where vi.tenant_id = v_tenant and vi.turn_id is not null
                                    and (coalesce(vi.text, '') ilike any(v_text_likes) or coalesce(vi.corrected_text, '') ilike any(v_text_likes)))));

              v_sessions := array(
                select unnest(v_sessions)
                union
                select t.session_id from public.agent_turns t where t.tenant_id = v_tenant and t.id = any(v_turns) and t.session_id is not null);

              v_plans := array(
                select p.id from public.action_plans p
                 where p.tenant_id = v_tenant
                   and (p.id = any(v_plans) or p.turn_id = any(v_turns) or p.session_id = any(v_sessions)));

              update public.agent_turns t
                 set transcript = null, response_text = null, answer = null, clarification = null, context = '{}'::jsonb,
                     updated_at = now()
               where t.tenant_id = v_tenant and t.id = any(v_turns);

              update public.agent_steps s
                 set tool_calls = '[]'::jsonb, tool_results = '[]'::jsonb
               where s.tenant_id = v_tenant and s.turn_id = any(v_turns)
                 and (s.tool_calls <> '[]'::jsonb or s.tool_results <> '[]'::jsonb);

              delete from public.ai_payloads p
               where p.tenant_id = v_tenant
                 and p.usage_event_id in (
                   select u.id from public.usage_events u where u.tenant_id = v_tenant and u.turn_id = any(v_turns)
                   union
                   select s.usage_event_id from public.agent_steps s
                    where s.tenant_id = v_tenant and s.turn_id = any(v_turns) and s.usage_event_id is not null
                   union
                   select vi.usage_event_id from public.voice_inputs vi
                    where vi.tenant_id = v_tenant and vi.usage_event_id is not null
                      and (vi.turn_id = any(v_turns)
                        or coalesce(vi.text, '') ilike any(v_text_likes) or coalesce(vi.corrected_text, '') ilike any(v_text_likes)));

              -- Голосові входи ходів і ті, що без ходу, але з її ім'ям чи телефоном у тексті.
              with scrubbed as (
                select vi.id, vi.audio_path from public.voice_inputs vi
                 where vi.tenant_id = v_tenant
                   and (vi.turn_id = any(v_turns)
                     or coalesce(vi.text, '') ilike any(v_text_likes) or coalesce(vi.corrected_text, '') ilike any(v_text_likes))
                 for update
              ), updated as (
                update public.voice_inputs vi
                   -- Розпізнаний вхід мусить мати текст (voice_inputs_transcribed_text) — порожній.
                   set text = case when vi.text is null then null else '' end, words = '[]'::jsonb,
                       low_confidence_spans = '[]'::jsonb, corrected_text = null,
                       keep_for_dataset = false, audio_path = null,
                       audio_deleted_at = case when vi.audio_path is null then vi.audio_deleted_at else now() end,
                       updated_at = now()
                  from scrubbed
                 where vi.tenant_id = v_tenant and vi.id = scrubbed.id
                returning scrubbed.audio_path
              )
              select coalesce(array_agg(u.audio_path) filter (where u.audio_path is not null), '{}') into v_paths from updated u;

              update public.agent_sessions s set summary = null
               where s.tenant_id = v_tenant and s.id = any(v_sessions) and s.summary is not null;

              update public.ai_feedback f set diff = '{"erased": true}'::jsonb
               where f.tenant_id = v_tenant and (f.turn_id = any(v_turns) or f.plan_id = any(v_plans))
                 and f.diff <> '{"erased": true}'::jsonb;

              update public.action_plans p
                 set card = null, title = null, notices = null,
                     expires_at = case when p.status in ('draft', 'proposed') then least(coalesce(p.expires_at, now()), now()) else p.expires_at end,
                     updated_at = now()
               where p.tenant_id = v_tenant and p.id = any(v_plans);

              update public.action_items i
                 set params = public.scrub_json_text(i.params, v_patterns, v_marker),
                     validation = public.scrub_json_text(i.validation, v_patterns, v_marker),
                     options = public.scrub_json_text(i.options, v_patterns, v_marker),
                     result = public.scrub_json_text(i.result, v_patterns, v_marker),
                     updated_at = now()
               where i.tenant_id = v_tenant and i.plan_id = any(v_plans);

              return query select cardinality(v_turns), v_paths;
            end
            $$
            SQL);

        // Допоміжна — лише для scrub_client_ai_data() (виконується від власника), застосунку не потрібна.
        DB::statement('revoke all on function scrub_json_text(jsonb, text[], text) from public');
        DB::statement('revoke all on function scrub_client_ai_data(uuid, text) from public');
        DB::statement('grant execute on function scrub_client_ai_data(uuid, text) to nails_app');
    }

    public function down(): void
    {
        DB::statement('drop function if exists scrub_client_ai_data(uuid, text)');
        DB::statement('drop function if exists scrub_json_text(jsonb, text[], text)');
    }
};
