<?php

use App\Modules\Messaging\Data\SendResult;
use App\Modules\Messaging\Enums\SendStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Messaging\Channels;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * API розмов (задача 2.1.3, арх. 4.7, 5.6, 7.4, 8.6.5) на фейковому драйвері telegram: скринька, лічильники, стрічка,
 * відповідь майстра (human_active на 120 хв, доставка з підписом майстра, канал недоступний), пауза AI, прочитано,
 * видимість у студії й realtime conversation.message.
 *
 * Студія: власниця Олена й майстриня Марія. Клієнтки: Ірина — із записом до Марії, Софія — лише до власниці; третя
 * людина пише боту без картки клієнтки.
 */

beforeEach(function () {
    $this->sent = Channels::useFakeDriver();
    $this->published = RecordingRealtimePublisher::bind();
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'inbox-'.Str::lower(Str::random(6))]);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->account = Channels::account($this->tenant);

    $this->irina = Seed::client($this->tenant, '+380671110001');
    $this->sofia = Seed::client($this->tenant, '+380671110002');
    Seed::db()->table('clients')->where('id', $this->sofia)->update(['display_name' => 'Софія']);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->master['staff'], $this->irina, '2026-12-20 08:00:00+00', '2026-12-20 09:00:00+00'));
    Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->owner['staff'], $this->sofia, '2026-12-20 08:00:00+00', '2026-12-20 09:00:00+00'));

    // Ірина й Софія пишуть боту, власниця прив'язує їхні ідентичності; третя людина пише без картки.
    $this->irinaChat = inboxChat($this, 7770101, ['text'], $this->irina);
    $this->sofiaChat = inboxChat($this, 7770102, ['text'], $this->sofia);
    $this->strangerChat = inboxChat($this, 7770103, ['start', 'text']);
});

/**
 * Клієнтка пише боту фікстурами (update_id — унікальні), за потреби власниця прив'язує ідентичність до картки.
 *
 * @param  list<string>  $fixtures
 */
function inboxChat(object $test, int $telegramUser, array $fixtures, ?string $clientId = null): string
{
    foreach ($fixtures as $fixture) {
        Channels::deliver($test, $test->account, Channels::from($telegramUser, $fixture, random_int(100_000, 999_999_999), [
            'message' => ['message_id' => random_int(1, 999_999), 'from' => ['first_name' => "Гостя{$telegramUser}", 'last_name' => null, 'username' => "guest{$telegramUser}"]],
        ]))->assertOk();
    }

    $identity = (string) Seed::db()->table('channel_identities')->where('tenant_id', $test->tenant)->where('external_user_id', (string) $telegramUser)->value('id');

    if ($clientId !== null) {
        inboxApi($test, $test->ownerToken, 'POST', "channel-identities/{$identity}/link", ['client_id' => $clientId])->assertOk();
    }

    return (string) Seed::db()->table('conversations')->where('tenant_id', $test->tenant)->where('channel_identity_id', $identity)->value('id');
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function inboxApi(object $test, string $token, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

function inboxReply(object $test, string $conversation, string $text, ?string $token = null, array $extra = [], ?string $key = null): TestResponse
{
    return inboxApi($test, $token ?? $test->ownerToken, 'POST', "conversations/{$conversation}/messages", ['text' => $text] + $extra, [
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ]);
}

function inboxRow(string $conversation): stdClass
{
    return Seed::db()->table('conversations')->where('id', $conversation)->first();
}

it('lists the conversations newest first with the last message, unread and why they wait for the master', function () {
    $response = inboxApi($this, $this->ownerToken, 'GET', 'conversations')->assertOk();

    expect($response->json('data.*.id'))->toBe([$this->strangerChat, $this->sofiaChat, $this->irinaChat])
        ->and($response->json('meta.next_cursor'))->toBeNull();

    $stranger = $response->json('data.0');
    expect($stranger)->toMatchArray([
        'channel' => 'telegram',
        'display_name' => 'Гостя7770103',
        'client' => null,
        'ai_state' => 'ai_active',
        'ai_resume_at' => null,
        'pin_human' => false,
        // Клієнтського агента ще немає (2.5.1): відповідати має майстер.
        'needs_attention' => true,
        'handoff_reason' => 'client_agent_off',
        'unread' => 2,
    ])
        ->and($stranger['identity'])->toMatchArray(['link_status' => 'unlinked', 'username' => 'guest7770103', 'bot_blocked' => false])
        ->and($stranger['last_message'])->toMatchArray(['direction' => 'in', 'author' => 'client', 'kind' => 'text', 'delivery_status' => null])
        ->and($stranger['reply_channels'])->toBe([
            ['channel' => 'telegram', 'available' => true, 'reason' => null],
            ['channel' => 'sms', 'available' => false, 'reason' => 'not_connected'],
        ])
        ->and($response->json('data.1.client'))->toBe(['id' => $this->sofia, 'display_name' => 'Софія', 'blocked' => false])
        ->and($response->json('data.1.display_name'))->toBe('Софія');

    inboxApi($this, $this->ownerToken, 'GET', 'conversations/summary')->assertOk()->assertExactJson(['data' => ['attention' => 3, 'unread' => 3]]);

    // Сторінками й лише ті, що чекають на майстра.
    $first = inboxApi($this, $this->ownerToken, 'GET', 'conversations?per_page=2')->assertOk();
    expect($first->json('data.*.id'))->toBe([$this->strangerChat, $this->sofiaChat]);
    inboxApi($this, $this->ownerToken, 'GET', 'conversations?per_page=2&cursor='.$first->json('meta.next_cursor'))
        ->assertOk()->assertJsonPath('data.*.id', [$this->irinaChat])->assertJsonPath('meta.next_cursor', null);

    inboxReply($this, $this->sofiaChat, 'Добрий день!')->assertCreated();
    inboxApi($this, $this->ownerToken, 'GET', 'conversations?filter=attention')->assertOk()->assertJsonPath('data.*.id', [$this->strangerChat, $this->irinaChat]);
    inboxApi($this, $this->ownerToken, 'GET', 'conversations/summary')->assertOk()->assertExactJson(['data' => ['attention' => 2, 'unread' => 2]]);

    inboxApi($this, $this->ownerToken, 'GET', 'conversations?cursor=bm90LWEtY3Vyc29y')->assertStatus(422)->assertJsonValidationErrors('cursor');
});

it('shows a studio master only the conversations of her own clients', function () {
    $master = fn (string $method, string $uri, array $body = []): TestResponse => inboxApi($this, $this->masterToken, $method, $uri, $body);

    $master('GET', 'conversations')->assertOk()->assertJsonPath('data.*.id', [$this->irinaChat]);
    $master('GET', 'conversations/summary')->assertOk()->assertExactJson(['data' => ['attention' => 1, 'unread' => 1]]);
    $master('GET', "conversations/{$this->irinaChat}")->assertOk()->assertJsonPath('data.client.id', $this->irina);

    // Розмова клієнтки власниці й розмова без картки — як неіснуючі.
    foreach ([$this->sofiaChat, $this->strangerChat] as $foreign) {
        $master('GET', "conversations/{$foreign}")->assertNotFound();
        $master('GET', "conversations/{$foreign}/messages")->assertNotFound();
        $master('PUT', "conversations/{$foreign}/ai-state", ['state' => 'ai_active'])->assertNotFound();
        $master('POST', "conversations/{$foreign}/read")->assertNotFound();
        inboxReply($this, $foreign, 'Привіт', $this->masterToken)->assertNotFound();
    }

    expect($this->sent->sent)->toBe([])
        ->and(Seed::db()->table('messages')->where('tenant_id', $this->tenant)->where('direction', 'out')->count())->toBe(0);

    // Фільтр за майстром: майстрині — лише свій, власниці — будь-який; невідомий — 422.
    $master('GET', "conversations?staff={$this->owner['staff']}")->assertForbidden();
    $master('GET', "conversations?staff={$this->master['staff']}")->assertOk()->assertJsonPath('data.*.id', [$this->irinaChat]);
    inboxApi($this, $this->ownerToken, 'GET', "conversations?staff={$this->master['staff']}")->assertOk()->assertJsonPath('data.*.id', [$this->irinaChat]);
    inboxApi($this, $this->ownerToken, 'GET', "conversations?staff={$this->owner['staff']}")->assertOk()->assertJsonPath('data.*.id', [$this->sofiaChat]);
    inboxApi($this, $this->ownerToken, 'GET', 'conversations?staff='.Str::uuid7())->assertStatus(422)->assertJsonValidationErrors('staff');

    // Майстриня відповідає своїй клієнтці.
    inboxReply($this, $this->irinaChat, 'Добрий день, Ірино!', $this->masterToken)->assertCreated()
        ->assertJsonPath('data.author_name', 'Марія')
        ->assertJsonPath('data.is_mine', true);
});

it('puts the conversation into human_active for 120 minutes after the master replies and delivers it with her name', function () {
    $publishedBefore = count($this->published->published);
    $response = inboxReply($this, $this->irinaChat, '  Добрий день! Є вікно в п\'ятницю о 12:00.  ')
        ->assertCreated()
        ->assertJsonPath('data.direction', 'out')
        ->assertJsonPath('data.author', 'staff')
        ->assertJsonPath('data.author_name', 'Олена')
        ->assertJsonPath('data.is_mine', true)
        ->assertJsonPath('data.kind', 'text')
        ->assertJsonPath('data.body', 'Добрий день! Є вікно в п\'ятницю о 12:00.')
        // У відповіді — стан на коміт запиту: доставка йде задачею після нього.
        ->assertJsonPath('data.delivery_status', 'pending');

    $id = $response->json('data.id');
    $row = inboxRow($this->irinaChat);
    $message = Seed::db()->table('messages')->where('id', $id)->first();

    expect($row->ai_state)->toBe('human_active')
        ->and($row->handoff_reason)->toBe('master_replying')
        ->and($row->needs_attention)->toBeFalse()
        ->and($row->unread_for_staff)->toBe(0)
        ->and(CarbonImmutable::parse($row->last_staff_reply_at)->diffInMinutes(CarbonImmutable::parse($row->ai_resume_at)))->toEqual(120.0)
        ->and($row->last_message_at)->toBe($row->last_staff_reply_at)
        ->and($message->delivery_status)->toBe('sent')
        ->and($message->external_message_id)->toBe("fake-{$id}")
        ->and($message->author_user_id)->toBe($this->owner['user'])
        ->and(json_decode($message->payload, true))->toBe(['staff_id' => $this->owner['staff']])
        // Клієнтка бачить, що пише людина, а не AI-помічник того самого бота (арх. 8.6.4).
        ->and($this->sent->texts())->toBe(['Олена (майстер): Добрий день! Є вікно в п\'ятницю о 12:00.'])
        ->and($this->sent->sent[0]['to']->id)->toBe(Seed::db()->table('conversations')->where('id', $this->irinaChat)->value('channel_identity_id'));

    // Кожна відповідь продовжує тишу; тиша тенанта — з налаштувань AI.
    Seed::db()->table('ai_settings')->insert(['tenant_id' => $this->tenant, 'agent_silence_minutes' => 30]);
    inboxReply($this, $this->irinaChat, 'Чекаю на вас!')->assertCreated();
    $row = inboxRow($this->irinaChat);
    expect(CarbonImmutable::parse($row->last_staff_reply_at)->diffInMinutes(CarbonImmutable::parse($row->ai_resume_at)))->toEqual(30.0);

    inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->irinaChat}")->assertOk()
        ->assertJsonPath('data.ai_state', 'human_active')
        ->assertJsonPath('data.needs_attention', false)
        ->assertJsonPath('data.last_message.body', 'Чекаю на вас!')
        ->assertJsonPath('data.last_message.delivery_status', 'sent');

    // Realtime: розмова Ірини — у топіки власниці й Марії (одна публікація на зміну: відповідь, доставка, …).
    $irina = array_values(array_filter(array_slice($this->published->summary(), $publishedBefore), fn (array $u) => $u['type'] === 'conversation.message' && $u['data'] === ['conversation_id' => $this->irinaChat]));
    expect($irina)->not->toBe([])
        ->and(collect($irina)->pluck('topics')->unique(fn ($t) => json_encode($t))->values()->all())->toBe([[
            "https://example.ua/rt/t/{$this->tenant}/s/{$this->owner['staff']}",
            "https://example.ua/rt/t/{$this->tenant}/s/{$this->master['staff']}",
        ]]);
});

it('keeps the AI off without a deadline after a reply with «do not return automatically» and never lifts the guard block', function () {
    inboxApi($this, $this->ownerToken, 'PUT', "conversations/{$this->irinaChat}/ai-state", ['state' => 'human_active', 'pin_human' => true])->assertOk()
        ->assertJsonPath('data.ai_state', 'human_active')
        ->assertJsonPath('data.pin_human', true)
        ->assertJsonPath('data.ai_resume_at', null);

    inboxReply($this, $this->irinaChat, 'Добрий день!')->assertCreated();
    expect(inboxRow($this->irinaChat))->ai_state->toBe('human_active')->pin_human->toBeTrue()->ai_resume_at->toBeNull();

    Seed::db()->table('conversations')->where('id', $this->sofiaChat)->update(['ai_state' => 'ai_blocked', 'handoff_reason' => 'ai_blocked']);
    inboxReply($this, $this->sofiaChat, 'Добрий день!')->assertCreated();
    expect(inboxRow($this->sofiaChat))->ai_state->toBe('ai_blocked')->ai_resume_at->toBeNull()->handoff_reason->toBe('ai_blocked');

    inboxApi($this, $this->ownerToken, 'PUT', "conversations/{$this->sofiaChat}/ai-state", ['state' => 'ai_active'])
        ->assertStatus(422)->assertJsonValidationErrors('state');
    expect(inboxRow($this->sofiaChat)->ai_state)->toBe('ai_blocked');
});

it('returns the AI, pauses it and logs both without personal data', function () {
    inboxReply($this, $this->irinaChat, 'Добрий день!')->assertCreated();

    inboxApi($this, $this->ownerToken, 'PUT', "conversations/{$this->irinaChat}/ai-state", ['state' => 'ai_active'])->assertOk()
        ->assertJsonPath('data.ai_state', 'ai_active')
        ->assertJsonPath('data.ai_resume_at', null)
        ->assertJsonPath('data.pin_human', false)
        ->assertJsonPath('data.handoff_reason', null);
    // Повтор нічого не змінює й у журнал не пишеться.
    inboxApi($this, $this->ownerToken, 'PUT', "conversations/{$this->irinaChat}/ai-state", ['state' => 'ai_active'])->assertOk();

    $paused = inboxApi($this, $this->masterToken, 'PUT', "conversations/{$this->irinaChat}/ai-state", ['state' => 'human_active'])->assertOk()
        ->assertJsonPath('data.ai_state', 'human_active')
        ->assertJsonPath('data.pin_human', false)
        ->assertJsonPath('data.handoff_reason', 'master_replying');
    expect(CarbonImmutable::parse($paused->json('data.ai_resume_at'))->greaterThan(CarbonImmutable::now()->addMinutes(110)))->toBeTrue();

    inboxApi($this, $this->ownerToken, 'PUT', "conversations/{$this->irinaChat}/ai-state", ['state' => 'ai_blocked'])->assertStatus(422)->assertJsonValidationErrors('state');

    $log = Seed::db()->table('action_log')->where('tenant_id', $this->tenant)->where('operation', 'conversation.ai_state')->orderBy('id')->get();
    expect($log->map(fn ($r) => [$r->actor_type, $r->actor_id, $r->entity_type, $r->entity_id, json_decode($r->after, true)])->all())->toBe([
        ['staff', $this->owner['staff'], 'conversation', $this->irinaChat, ['ai_state' => 'ai_active', 'pin_human' => false]],
        ['staff', $this->master['staff'], 'conversation', $this->irinaChat, ['ai_state' => 'human_active', 'pin_human' => false]],
    ]);

    // Журнал дій застосунку показує зміну людськими словами.
    $titles = collect(inboxApi($this, $this->ownerToken, 'GET', 'action-log')->assertOk()->json('data'))
        ->where('operation', 'conversation.ai_state')->pluck('title')->all();
    expect($titles)->toBe(['Помічника в розмові поставлено на паузу', 'Помічнику повернуто розмову з клієнткою']);
});

it('replays a reply with the same Idempotency-Key instead of sending it twice', function () {
    $key = (string) Str::uuid();
    $first = inboxReply($this, $this->irinaChat, 'Добрий день!', key: $key)->assertCreated();
    $again = inboxReply($this, $this->irinaChat, 'Добрий день!', key: $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(Seed::db()->table('messages')->where('conversation_id', $this->irinaChat)->where('direction', 'out')->count())->toBe(1)
        ->and($this->sent->sent)->toHaveCount(1);

    inboxReply($this, $this->irinaChat, 'Інший текст', key: $key)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reuse');
    inboxReply($this, $this->irinaChat, '   ')->assertStatus(422)->assertJsonValidationErrors('text');
    inboxReply($this, $this->irinaChat, str_repeat('я', 4001))->assertStatus(422)->assertJsonValidationErrors('text');
});

it('refuses a reply through an unavailable channel and writes nothing', function () {
    // Ірина заблокувала бота.
    Channels::deliver($this, $this->account, Channels::from(7770101, 'blocked', 990_000_001))->assertOk();

    inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->irinaChat}")->assertOk()
        ->assertJsonPath('data.identity.bot_blocked', true)
        ->assertJsonPath('data.reply_channels.0', ['channel' => 'telegram', 'available' => false, 'reason' => 'bot_blocked']);

    inboxReply($this, $this->irinaChat, 'Добрий день!')
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'channel_unavailable')
        ->assertJsonPath('channel', 'telegram')
        ->assertJsonPath('reason', 'bot_blocked')
        ->assertJsonPath('detail', 'Клієнтка заблокувала бота — повідомлення в Telegram не дійде.');

    // SMS — лише явним вибором і поки недоступне (2.1.2, 2.2.1); інший месенджер — теж.
    inboxReply($this, $this->sofiaChat, 'Добрий день!', extra: ['channel' => 'sms'])->assertStatus(422)->assertJsonPath('reason', 'not_connected');
    inboxReply($this, $this->sofiaChat, 'Добрий день!', extra: ['channel' => 'viber'])->assertStatus(422)->assertJsonPath('reason', 'not_connected');
    inboxReply($this, $this->sofiaChat, 'Добрий день!', extra: ['channel' => 'pigeon'])->assertStatus(422)->assertJsonValidationErrors('channel');

    // Бота відключено.
    Seed::db()->table('channel_accounts')->where('id', $this->account)->update(['status' => 'disabled', 'credentials' => null, 'credentials_fingerprint' => null]);
    inboxReply($this, $this->sofiaChat, 'Добрий день!')->assertStatus(422)->assertJsonPath('reason', 'account_unavailable');

    expect(Seed::db()->table('messages')->where('tenant_id', $this->tenant)->where('direction', 'out')->count())->toBe(0)
        ->and($this->sent->sent)->toBe([])
        ->and(inboxRow($this->irinaChat)->ai_state)->toBe('ai_active');
});

it('marks the reply failed when the channel refuses it and retries a temporary failure twice', function () {
    $this->sent->then(new SendResult(SendStatus::Blocked, errorCode: 'forbidden'));
    $blocked = inboxReply($this, $this->irinaChat, 'Перше')->assertCreated()->json('data.id');

    $this->sent->always(new SendResult(SendStatus::RetryLater, retryAfterSeconds: 3));
    $retried = inboxReply($this, $this->irinaChat, 'Друге')->assertCreated()->json('data.id');

    $this->sent->always(new SendResult(SendStatus::Failed, errorCode: 'Bad Request: chat not found'));
    $failed = inboxReply($this, $this->irinaChat, 'Третє')->assertCreated()->json('data.id');

    $statuses = Seed::db()->table('messages')->whereIn('id', [$blocked, $retried, $failed])->orderBy('id')->get(['delivery_status', 'error'])
        ->map(fn ($m) => [$m->delivery_status, $m->error])->all();

    // Синхронна черга виконує відкладені спроби одразу: 1 + 3 + 1 виклики драйвера.
    expect($statuses)->toBe([['failed', 'bot_blocked'], ['failed', 'send_retry_exhausted'], ['failed', 'send_failed']])
        ->and($this->sent->sent)->toHaveCount(5);

    inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->irinaChat}/messages?per_page=1")->assertOk()
        ->assertJsonPath('data.0.delivery_status', 'failed')
        ->assertJsonPath('data.0.error', 'send_failed');
});

it('pages the feed of a conversation newest first with authors, kinds and voice durations', function () {
    // Моменти — з фікстур Bot API: текст 06:01, контакт 06:02, голосове 06:04; відповідь майстра — зараз.
    Channels::deliver($this, $this->account, Channels::from(7770103, 'voice', 990_000_011, ['message' => ['message_id' => 90011]]))->assertOk();
    Channels::deliver($this, $this->account, Channels::from(7770103, 'contact_own', 990_000_012, ['message' => [
        'message_id' => 90012, 'contact' => ['phone_number' => '380679998877'],
    ]]))->assertOk();
    inboxReply($this, $this->strangerChat, 'Дякую, записала вас.')->assertCreated();

    $all = inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->strangerChat}/messages")->assertOk();
    expect($all->json('data.*.kind'))->toBe(['text', 'voice', 'contact', 'text', 'start'])
        ->and($all->json('data.*.author'))->toBe(['staff', 'client', 'client', 'client', 'client'])
        ->and($all->json('data.1.attachments'))->toBe([['kind' => 'voice', 'duration_s' => 7]])
        ->and($all->json('data.1.body'))->toBeNull()
        ->and($all->json('data.1.transcript'))->toBeNull()
        ->and($all->json('data.2.contact'))->toBe(['phone' => '+380679998877', 'own' => true])
        ->and($all->json('data.0.delivery_status'))->toBe('sent')
        ->and(json_encode($all->json()))->not->toContain('AwACAgIAAxkBAAIFake');

    $ids = [];
    $cursor = null;
    do {
        $page = inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->strangerChat}/messages?per_page=2".($cursor === null ? '' : "&cursor={$cursor}"))->assertOk();
        array_push($ids, ...$page->json('data.*.id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($ids)->toBe($all->json('data.*.id'));
    inboxApi($this, $this->ownerToken, 'GET', "conversations/{$this->strangerChat}/messages?cursor=x")->assertStatus(422)->assertJsonValidationErrors('cursor');
});

it('marks a conversation read for the whole studio without taking it off the attention list', function () {
    inboxApi($this, $this->masterToken, 'POST', "conversations/{$this->irinaChat}/read")->assertOk()
        ->assertJsonPath('data.unread', 0)
        ->assertJsonPath('data.needs_attention', true);

    inboxApi($this, $this->ownerToken, 'GET', 'conversations/summary')->assertOk()->assertExactJson(['data' => ['attention' => 3, 'unread' => 2]]);
    // Повтор — без змін і без нової події.
    $published = count($this->published->published);
    inboxApi($this, $this->masterToken, 'POST', "conversations/{$this->irinaChat}/read")->assertOk();
    expect($this->published->published)->toHaveCount($published);
});
