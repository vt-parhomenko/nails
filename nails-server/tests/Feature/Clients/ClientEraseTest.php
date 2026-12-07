<?php

use App\Modules\Ai\Actions\RecordVoiceTranscript;
use App\Modules\Ai\Actions\StoreAiPayload;
use App\Modules\Ai\Actions\StoreVoiceInput;
use App\Modules\Ai\Data\NewVoiceInput;
use App\Modules\Ai\Data\Transcript;
use App\Modules\Billing\Actions\RecordUsage;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Clients\Actions\RememberClientAlias;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * client:erase (задача 1.2.6; арх. 5.3, 9.6, 15.2): після стирання ПД клієнта (і склеєного з ним) немає в жодній
 * таблиці схеми — зокрема в append-only журналах (scrub_client_pii), знімках склейок, ідентичностях, згодах і
 * збережених відповідях Idempotency-Key; агреговані записи лишаються.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['slug' => 'erase-test']);
    $this->tenant = $this->owner['tenant'];
    $this->token = MasterApi::token($this->owner['user'], $this->tenant);
    $this->service = Seed::service($this->tenant);
    Seed::bookingRules($this->tenant);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function eraseApi(object $test, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($test->token)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * Таблиці схеми public, рядок яких (як текст) містить будь-який із фрагментів.
 *
 * @param  list<string>  $needles
 * @return array<string, int>
 */
function tablesContaining(array $needles): array
{
    $db = Seed::db();
    $patterns = '{'.implode(',', array_map(fn (string $n) => '"%'.str_replace(['\\', '"'], ['\\\\', '\\"'], $n).'%"', $needles)).'}';
    $found = [];

    foreach ($db->select("select relname from pg_class where relnamespace = 'public'::regnamespace and relkind = 'r' order by relname") as $table) {
        $count = (int) $db->selectOne("select count(*) as c from \"{$table->relname}\" t where t::text ilike any (?::text[])", [$patterns])->c;

        if ($count > 0) {
            $found[$table->relname] = $count;
        }
    }

    return $found;
}

/**
 * Сліди клієнтки в AI-таблицях (1.5.3–1.5.8): голосовий хід майстра «запиши Ярославу…» з ref клієнтки й запису в
 * сесії, кроками LLM з її іменем і телефоном, сирим запитом, аудіо й стенограмою, планом з карткою (повний телефон у
 * contact_action) і пунктом з вибором між нею та склеєною, правкою стенограми; ще хід тієї самої сесії без імені й
 * окремий голосовий вхід без ходу з її телефоном. Поруч — хід про іншу клієнтку в іншій сесії: його стерти не можна.
 *
 * @return array{turns: list<string>, bystander_turn: string, voice: list<string>, audio: list<string>, plan: string}
 */
function aiTracesOf(object $test, string $client, string $merged, string $appointment): array
{
    Storage::fake('voice');
    Credits::allowance($test->tenant);
    $tenant = $test->tenant;
    $owner = $test->owner;
    $db = Seed::db();
    $now = CarbonImmutable::now();
    $session = (string) Str::uuid7();
    $other = (string) Str::uuid7();
    [$turn, $next, $bystander] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $plan = (string) Str::uuid7();

    foreach ([$session => 'Ярослава просила перенести', $other => null] as $id => $summary) {
        $db->table('agent_sessions')->insert(['id' => $id, 'tenant_id' => $tenant, 'user_id' => $owner['user'], 'staff_id' => $owner['staff'], 'summary' => $summary, 'last_activity_at' => $now]);
    }

    foreach ([
        [$turn, $session, 'запиши Ярославу Стиранко на завтра на десяту', 'Пропоную записати Ярославу С. (***76) — перевірте картку.', ['client_id' => $client]],
        [$next, $session, 'а на пізніше?', 'Ярославу можна й на 12:00.', []],
        [$bystander, $other, 'що вільне на завтра для Лишенко?', 'Завтра вільно з 14:00.', []],
    ] as [$id, $in, $transcript, $answer, $context]) {
        $db->table('agent_turns')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'actor' => 'master_agent', 'session_id' => $in, 'user_id' => $owner['user'],
            'staff_id' => $owner['staff'], 'client_turn_id' => (string) Str::uuid7(), 'input_type' => 'voice_server',
            'status' => 'completed', 'transcript' => $transcript, 'response_text' => $answer, 'context' => json_encode((object) $context),
            'answer' => json_encode(['kind' => 'answer', 'title' => $answer, 'blocks' => []]),
        ]);
    }

    foreach (['agent_refs' => [['c1', 'client', $client], ['c2', 'client', $merged], ['a1', 'appointment', $appointment]]] as $table => $refs) {
        foreach ($refs as [$ref, $type, $entity]) {
            $db->table($table)->insert(['tenant_id' => $tenant, 'session_id' => $session, 'ref' => $ref, 'entity_type' => $type, 'entity_id' => $entity, 'expires_at' => $now->addDay()]);
        }
    }

    $usage = app(TenantDb::class)->run($tenant, function (Connection $c) use ($tenant, $turn, $now): array {
        $llm = app(RecordUsage::class)->handle($c, new UsageRecord(
            tenantId: $tenant, kind: UsageKind::Llm, purpose: UsagePurpose::MasterAgent, provider: 'openrouter', externalId: 'gen-erase-1',
            costMicros: 1_000, model: 'anthropic/claude-haiku-5.5', promptTokens: 900, completionTokens: 100, turnId: $turn,
        ), $now);
        app(StoreAiPayload::class)->handle($c, $tenant, $llm->usageEventId, ['messages' => [['role' => 'user', 'content' => 'Команда майстра: «запиши Ярославу Стиранко»']]], ['choices' => [['message' => ['content' => 'Ярослава Стиранко, +380671239876']]]], $now);

        return [$llm->usageEventId];
    });

    $db->table('agent_steps')->insert([
        'tenant_id' => $tenant, 'turn_id' => $turn, 'seq' => 1, 'model' => 'anthropic/claude-haiku-5.5', 'generation_id' => 'gen-erase-1',
        'tool_calls' => json_encode([['name' => 'find_clients', 'arguments' => ['query' => 'Ярослава']]]),
        'tool_results' => json_encode([['result' => ['ok' => true, 'candidates' => [['name' => 'Ярослава Стиранко', 'c_ref' => 'c1', 'phone_tail' => '***76']]]]]),
        'finish_reason' => 'tool_calls', 'latency_ms' => 900, 'usage_event_id' => $usage[0],
    ]);

    // Голосовий вхід ходу (аудіо, стенограма зі словами, виправлення майстра) і вхід без ходу з її номером.
    [$voice, $loose] = app(TenantDb::class)->run($tenant, function (Connection $c) use ($tenant, $turn, $now): array {
        $audio = (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a');
        $ids = [];

        foreach ([[$turn, 'запиши Ярославу Стиранко на завтра'], [null, 'передзвонити 067 123 98 76 — номер 0671239876']] as [$for, $text]) {
            $input = app(StoreVoiceInput::class)->handle($c, new NewVoiceInput($tenant, $audio, 'audio/mp4', turnId: $for), $now);
            app(RecordVoiceTranscript::class)->handle($c, $input->id, new Transcript(
                text: $text, words: [['word' => 'Ярославу', 'start' => 0.4, 'end' => 0.9, 'confidence' => 0.4]], language: 'uk',
                model: 'elevenlabs/scribe-v2', generationId: 'gen-voice-'.Str::random(6), fallbackUsed: false, costMicros: 100, audioSeconds: '2.500',
                latencyMs: 700, usageEventId: null, failedAttempts: [],
            ), $now);
            $ids[] = $input->id;
        }

        return $ids;
    });
    $db->table('voice_inputs')->where('id', $voice)->update(['corrected_text' => 'запиши Ярчик на завтра', 'keep_for_dataset' => true]);
    $audio = $db->table('voice_inputs')->whereIn('id', [$voice, $loose])->pluck('audio_path')->all();

    $db->table('action_plans')->insert([
        'id' => $plan, 'tenant_id' => $tenant, 'origin' => 'master_agent', 'turn_id' => $turn, 'session_id' => $session,
        'created_by_user_id' => $owner['user'], 'staff_id' => $owner['staff'], 'status' => 'proposed', 'title' => 'Новий запис: Ярослава С.',
        'expires_at' => $now->addHour(), 'notices' => json_encode([['source' => 'client_name', 'label' => 'Ярка З.', 'signals' => ['command']]]),
        'card' => json_encode(['kind' => 'plan', 'items' => [['blocks' => [['type' => 'contact_action', 'client_id' => $client, 'label' => 'Ярослава', 'phone' => '+380671239876', 'text' => 'Добрий день, Ярославо!']]]]]),
    ]);
    $db->table('agent_turns')->where('id', $turn)->update(['plan_id' => $plan]);
    $item = (string) Str::uuid7();
    $db->table('action_items')->insert([
        'id' => $item, 'tenant_id' => $tenant, 'plan_id' => $plan, 'seq' => 1, 'group_key' => 'g1', 'type' => 'create_appointment',
        'params' => json_encode(['client' => ['candidates' => [$client, $merged]], 'alias' => 'Ярчик', 'start' => '2026-12-08T10:00:00+02:00']),
        'validation' => json_encode(['preview' => ['client' => null, 'date' => '2026-12-08', 'start' => '10:00', 'services' => 'Манікюр']]),
        'options' => json_encode(['client' => [
            ['value' => $client, 'label' => 'Ярослава Стиранко', 'hint' => '20.11 · манікюр · ***76'],
            ['value' => $merged, 'label' => 'Ярка Злитенко', 'hint' => 'ще не була'],
        ]]),
        'validation_status' => 'needs_input', 'idempotency_key' => (string) Str::uuid7(),
    ]);
    $db->table('ai_feedback')->insert([
        'tenant_id' => $tenant, 'turn_id' => $turn, 'user_id' => $owner['user'], 'kind' => 'transcript_corrected',
        'diff' => json_encode(['before' => 'запиши Ярославу Стиранко', 'after' => 'запиши Ярчик']),
    ]);

    return ['turns' => [$turn, $next], 'bystander_turn' => $bystander, 'voice' => [$voice, $loose], 'audio' => $audio, 'plan' => $plan];
}

it('leaves no personal data of the client in any table', function () {
    $userAgentHash = hash('sha256', 'Mozilla/5.0 (Linux; Android 14; ПД-UA)');
    $client = eraseApi($this, 'POST', 'clients', ['display_name' => 'Ярослава Стиранко', 'phone' => '0671239876', 'notes' => 'Нотатка ПД-777'])
        ->assertCreated()->json('data.id');
    $merged = eraseApi($this, 'POST', 'clients', ['display_name' => 'Ярка Злитенко', 'phone' => '0501239876', 'notes' => 'Нотатка ПД-555'])
        ->assertCreated()->json('data.id');
    $bystander = eraseApi($this, 'POST', 'clients', ['display_name' => 'Сусідка Лишенко', 'phone' => '0931112233'])->assertCreated()->json('data.id');

    $appointment = eraseApi($this, 'POST', 'appointments', [
        'client_id' => $merged, 'service_id' => $this->service, 'start' => '2026-12-08T10:00:00+02:00', 'outside_hours' => true,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    eraseApi($this, 'PATCH', "appointments/{$appointment}", ['staff_note' => 'Нотатка майстра ПД-888'], ['If-Match' => '1'])->assertOk();
    Seed::db()->table('appointments')->where('id', $appointment)->update(['client_comment' => 'Коментар ПД-999', 'client_phone_snapshot' => '+380501239876']);
    eraseApi($this, 'POST', "clients/{$merged}/block", ['reason' => 'Причина ПД-444'])->assertOk();
    eraseApi($this, 'POST', 'clients/merge', ['from_client_id' => $merged, 'into_client_id' => $client])->assertCreated();

    $document = Seed::db()->table('consent_documents')->insertGetId([
        'id' => (string) Str::uuid7(), 'kind' => 'pd_consent', 'version' => 'v-erase', 'locale' => 'uk', 'body_md' => 'x', 'sha256' => str_repeat('a', 64),
    ]);
    Seed::db()->table('client_consents')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'client_id' => $client, 'consent_document_id' => $document,
        'rendered_sha256' => str_repeat('b', 64), 'purpose' => 'booking_and_reminders', 'source' => 'web',
        'ip_truncated' => '203.0.113.0', 'user_agent_hash' => $userAgentHash, 'evidence' => json_encode(['appointment_id' => $appointment]),
    ]);
    // Telegram (задача 2.1.1): клієнтка пише боту й ділиться своїм контактом — ідентичність, розмова, повідомлення й сирі
    // вхідні події з її іменем, username, телефоном і текстом; сповіщення майстру inbox.attention з її іменем (2.1.3).
    Channels::useFakeDriver();
    $account = Channels::account($this->tenant);
    $profile = ['id' => 987650123, 'first_name' => 'Ярослава', 'last_name' => 'Стиранко', 'username' => 'yaroslava_pd'];
    Channels::deliver($this, $account, Channels::from(987650123, 'text', 1, ['message' => ['from' => $profile, 'text' => 'Добрий день, це Ярослава, ПД-321']]))->assertOk();
    Channels::deliver($this, $account, Channels::from(987650123, 'contact_own', 2, ['message' => ['from' => $profile, 'contact' => ['phone_number' => '380671239876', 'first_name' => 'Ярослава']]]))->assertOk();
    expect(Seed::db()->table('channel_identities')->where('external_user_id', '987650123')->value('client_id'))->toBe($client);
    // Відповідь майстра в розмові (2.1.3): текст у стрічці й у збереженій відповіді для повтору за Idempotency-Key.
    $conversation = Seed::db()->table('conversations')->where('tenant_id', $this->tenant)->value('id');
    eraseApi($this, 'POST', "conversations/{$conversation}/messages", ['text' => 'Ярославо, чекаю вас о 12:00'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    app(TenantDb::class)->run($this->tenant, fn ($db) => app(RememberClientAlias::class)->handle($db, $this->tenant, $client, 'Ярчик'));
    // ПД, які могли б потрапити в append-only журнали: їх прибирає scrub_client_pii().
    Seed::db()->table('action_log')->insert([
        'tenant_id' => $this->tenant, 'actor_type' => 'staff', 'entity_type' => 'client', 'entity_id' => $client,
        'operation' => 'client.legacy', 'after' => json_encode(['display_name' => 'Ярослава Стиранко', 'phone' => '+380671239876', 'kept' => 1]),
    ]);
    Seed::db()->table('appointment_events')->insert([
        'tenant_id' => $this->tenant, 'appointment_id' => $appointment, 'event' => 'updated', 'actor_type' => 'staff',
        'data' => json_encode(['client_name' => 'Ярка Злитенко', 'kept' => 1]),
    ]);

    $ai = aiTracesOf($this, $client, $merged, $appointment);

    // «Ярослав» — і відмінки в командах майстра («запиши Ярославу»), «Ярославо» — у тексті розсилки.
    $needles = ['Ярослав', 'Стиранко', 'Ярка', 'Злитенко', '671239876', '501239876', 'ПД-777', 'ПД-555', 'ПД-888', 'ПД-999', 'ПД-444',
        'ярчик', 'yaroslava_pd', '987650123', 'ПД-321', '203.0.113', $userAgentHash];

    // Журнал дій застосунку (GET /action-log, задача 1.6.6) показує видиму клієнтку коротким ім'ям — до стирання.
    $journal = fn (): string => (string) json_encode(eraseApi($this, 'GET', 'action-log?per_page=100')->assertOk()->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect($journal())->toContain('Ярослава С.');

    expect(array_keys(tablesContaining($needles)))->toEqualCanonicalizing([
        'action_log', 'appointment_events', 'appointments', 'channel_identities', 'client_aliases', 'client_consents', 'client_merges',
        'clients', 'idempotency_keys', 'messages', 'inbound_events', 'staff_notifications',
        'agent_sessions', 'agent_turns', 'agent_steps', 'ai_payloads', 'voice_inputs', 'action_plans', 'action_items', 'ai_feedback',
    ])
        ->and(Storage::disk('voice')->allFiles())->toHaveCount(2);

    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => $client])
        ->expectsOutputToContain('клієнтів — 2, знеособлено записів — 1')
        ->assertSuccessful();

    expect(tablesContaining($needles))->toBe([]);

    // …і жодної ПД після: імена — живі дані, а стерта клієнтка вже знеособлена; стан до й після зміни журнал не віддає.
    $after = $journal();
    expect(array_values(array_filter($needles, fn (string $needle): bool => mb_stripos($after, $needle) !== false)))->toBe([])
        ->and($after)->toContain('Дані клієнтки стерто на її прохання')
        ->and($after)->toContain('Зміна в кабінеті');

    $erased = Seed::db()->table('clients')->whereIn('id', [$client, $merged])->get();
    expect($erased->pluck('display_name')->unique()->all())->toBe([__('clients.erased_name')])
        ->and($erased->whereNull('erased_at')->count())->toBe(0)
        ->and(Seed::db()->table('clients')->where('id', $bystander)->value('display_name'))->toBe('Сусідка Лишенко')
        ->and(Seed::db()->table('appointments')->where('id', $appointment)->first())->toMatchObject([
            'status' => 'confirmed', 'total_price_amount' => 50000, 'client_name_snapshot' => __('clients.erased_name'), 'client_id' => $client,
        ])
        ->and(json_decode((string) Seed::db()->table('action_log')->where('operation', 'client.legacy')->value('after'), true))->toBe(['kept' => 1])
        ->and(Seed::db()->table('client_consents')->where('client_id', $client)->count())->toBe(1)
        ->and(Seed::db()->table('action_log')->where('operation', 'client.erase')->value('actor_type'))->toBe('ops');

    // AI: ходи сесії, де модель бачила клієнтку, — без команд і відповідей; кроки й сирі запити — без викликів; аудіо
    // видалено; план прострочено, а пункт можна намалювати (ім'я в ньому — позначка). Облік лишився.
    $turns = Seed::db()->table('agent_turns')->whereIn('id', $ai['turns'])->get();
    expect($turns->pluck('transcript')->filter()->all())->toBe([])
        ->and($turns->pluck('status')->unique()->all())->toBe(['completed'])
        ->and(Seed::db()->table('agent_turns')->where('id', $ai['bystander_turn'])->value('transcript'))->toBe('що вільне на завтра для Лишенко?')
        ->and(Seed::db()->table('agent_steps')->where('turn_id', $ai['turns'][0])->value('tool_calls'))->toBe('[]')
        ->and(Seed::db()->table('ai_payloads')->count())->toBe(0)
        ->and(Seed::db()->table('usage_events')->where('turn_id', $ai['turns'][0])->count())->toBe(1)
        ->and(Seed::db()->table('voice_inputs')->whereIn('id', $ai['voice'])->whereNull('audio_path')->whereNotNull('audio_deleted_at')->where('keep_for_dataset', false)->count())->toBe(2)
        ->and(Storage::disk('voice')->allFiles())->toBe([])
        // Відкритий план прострочено моментом БД (now() у SQL не підкоряється годиннику тесту).
        ->and(Seed::db()->selectOne('select expires_at <= now() as expired from action_plans where id = ?', [$ai['plan']])->expired)->toBeTrue()
        ->and(json_decode((string) Seed::db()->table('action_items')->where('plan_id', $ai['plan'])->value('options'), true)['client'][0]['label'])
        ->toBe(__('clients.erased_name').' '.__('clients.erased_name'))
        ->and(json_decode((string) Seed::db()->table('ai_feedback')->where('turn_id', $ai['turns'][0])->value('diff'), true))->toBe(['erased' => true]);

    eraseApi($this, 'GET', "clients/{$client}")->assertNotFound();
    eraseApi($this, 'GET', 'clients')->assertOk()->assertJsonPath('data.*.id', [$bystander]);

    // Повторний запуск безпечний.
    $this->artisan('client:erase', ['tenant' => $this->tenant, 'client' => $client])->assertSuccessful();
});

it('refuses to erase a merged client directly and an unknown one', function () {
    $into = eraseApi($this, 'POST', 'clients', ['display_name' => 'Олена'])->assertCreated()->json('data.id');
    $from = eraseApi($this, 'POST', 'clients', ['display_name' => 'Лена'])->assertCreated()->json('data.id');
    eraseApi($this, 'POST', 'clients/merge', ['from_client_id' => $from, 'into_client_id' => $into])->assertCreated();

    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => $from])->expectsOutputToContain($into)->assertFailed();
    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => (string) Str::uuid7()])->assertFailed();
    $this->artisan('client:erase', ['tenant' => 'no-such-tenant', 'client' => $into])->assertFailed();
    $this->artisan('client:erase', ['tenant' => Seed::tenant(), 'client' => $into])->assertFailed();

    expect(Seed::db()->table('clients')->whereNotNull('erased_at')->count())->toBe(0);
});
