<?php

use App\Modules\Ai\Contracts\ClientAgent;
use App\Modules\Notifications\Contracts\StaffPush;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\FakeStaffPush;
use Tests\Support\Messaging\Channels;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * Хто відповідає на повідомлення клієнтки і коли сповіщати майстра (задача 2.1.3, арх. 8.6.5, 9.3, 13.1 крок 5):
 * inbox.attention у стрічці staff_notifications тим, хто бачить розмову, realtime notification.created і
 * conversation.message, push — лише за прапорцем notifications.push.enabled. Клієнтського агента ще немає (2.5.1),
 * тож без нього розмова чекає на майстра.
 *
 * Студія: власниця Олена й майстриня Марія; клієнтка Ірина із записом до Марії пише боту (ідентичність прив'язано).
 */

beforeEach(function () {
    Channels::useFakeDriver();
    $this->published = RecordingRealtimePublisher::bind();
    $this->push = new FakeStaffPush;
    $this->app->instance(StaffPush::class, $this->push);
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'attention-'.Str::lower(Str::random(6))]);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->account = Channels::account($this->tenant);
    $this->irina = Seed::client($this->tenant, '+380671110001');
    Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->master['staff'], $this->irina, '2026-12-20 08:00:00+00', '2026-12-20 09:00:00+00'));
    $this->update = 990_100_000;
});

/** Ірина пише боту (фікстура Bot API з новим update_id і message_id). */
function attentionWrite(object $test, string $fixture = 'text', array $message = []): void
{
    $test->update++;
    Channels::deliver($test, $test->account, Channels::from(7770201, $fixture, $test->update, ['message' => ['message_id' => $test->update] + $message]))->assertOk();
}

function attentionApi(object $test, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($test->ownerToken)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/** Розмова Ірини з ідентичністю, прив'язаною до її картки. */
function attentionLinkedChat(object $test): string
{
    attentionWrite($test, 'start');
    $identity = (string) Seed::db()->table('channel_identities')->where('tenant_id', $test->tenant)->where('external_user_id', '7770201')->value('id');
    attentionApi($test, 'POST', "channel-identities/{$identity}/link", ['client_id' => $test->irina])->assertOk();

    return (string) Seed::db()->table('conversations')->where('tenant_id', $test->tenant)->value('id');
}

/** @return list<array{user: string, title: string, body: string, data: array<string, mixed>}> */
function attentionNotices(string $tenant): array
{
    return Seed::db()->table('staff_notifications')->where('tenant_id', $tenant)->where('type', 'inbox.attention')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn ($n) => ['user' => $n->user_id, 'title' => $n->title, 'body' => $n->body, 'data' => json_decode($n->data, true)])->all();
}

it('notifies everyone who sees the conversation while no assistant answers clients', function () {
    $chat = attentionLinkedChat($this);
    // Натиск Start — не запитання: вітання бота (2.3.4), майстра не кличемо.
    expect(Seed::db()->table('conversations')->where('id', $chat)->value('needs_attention'))->toBeFalse()
        ->and(attentionNotices($this->tenant))->toBe([]);

    attentionWrite($this);

    $conversation = Seed::db()->table('conversations')->where('id', $chat)->first();
    $notices = attentionNotices($this->tenant);

    expect($conversation->needs_attention)->toBeTrue()
        ->and($conversation->handoff_reason)->toBe('client_agent_off')
        // Власниця й Марія (Ірина записана до неї) — без тексту листування й телефону.
        ->and(array_column($notices, 'user'))->toEqualCanonicalizing([$this->owner['user'], $this->master['user']])
        ->and($notices[0]['title'])->toBe('Ірина чекає на відповідь')
        ->and($notices[0]['body'])->toBe('Нове повідомлення в Telegram. Помічник поки не відповідає клієнтам — відповідайте самі.')
        // jsonb переставляє ключі — порівнюємо за змістом.
        ->and($notices[0]['data'])->toEqual(['conversation_id' => $chat, 'client_id' => $this->irina, 'reason' => 'client_agent_off'])
        ->and(json_encode($notices, JSON_UNESCAPED_UNICODE))->not->toContain('п\'ятницю')->not->toContain('671110001')
        // Push вимкнено прапорцем: FCM ще немає (1.4.6).
        ->and($this->push->sent)->toBe([]);

    $created = array_values(array_filter($this->published->summary(), fn (array $u) => $u['type'] === 'notification.created'));
    expect(array_map(fn (array $u) => $u['topics'], $created))->toEqualCanonicalizing([
        ["https://example.ua/rt/t/{$this->tenant}/u/{$this->owner['user']}"],
        ["https://example.ua/rt/t/{$this->tenant}/u/{$this->master['user']}"],
    ])
        ->and($created[0]['data']['type'])->toBe('inbox.attention')
        ->and(collect($this->published->summary())->where('type', 'conversation.message')->last())->toBe([
            'topics' => ["https://example.ua/rt/t/{$this->tenant}/s/{$this->owner['staff']}", "https://example.ua/rt/t/{$this->tenant}/s/{$this->master['staff']}"],
            'type' => 'conversation.message',
            'data' => ['conversation_id' => $chat],
        ]);
});

it('sends one notification for a series of messages and a new one after the master read or replied', function () {
    config(['notifications.push.enabled' => true]);
    $chat = attentionLinkedChat($this);

    attentionWrite($this);
    attentionWrite($this);
    attentionWrite($this);
    expect(attentionNotices($this->tenant))->toHaveCount(2)
        ->and($this->push->sent)->toHaveCount(2)
        ->and($this->push->sent[0]->type->value)->toBe('inbox.attention')
        ->and($this->push->sent[0]->data)->toBe(['conversation_id' => $chat, 'client_id' => $this->irina, 'reason' => 'client_agent_off']);

    // Майстер прочитала, але не відповіла: нове повідомлення — нове сповіщення.
    attentionApi($this, 'POST', "conversations/{$chat}/read")->assertOk();
    attentionWrite($this);
    expect(attentionNotices($this->tenant))->toHaveCount(4);

    // Майстер відповіла: розмова в неї (human_active), наступне повідомлення — знову сповіщення.
    attentionApi($this, 'POST', "conversations/{$chat}/messages", ['text' => 'Добрий день!'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    attentionWrite($this);
    $last = Seed::db()->table('conversations')->where('id', $chat)->first();

    expect(attentionNotices($this->tenant))->toHaveCount(6)
        ->and($last->needs_attention)->toBeTrue()
        ->and($last->handoff_reason)->toBe('master_replying')
        ->and(attentionNotices($this->tenant)[5]['body'])->toBe('Нове повідомлення в Telegram. Ви ведете цю розмову — помічник мовчить.');
});

it('returns the AI on the next client message after the silence unless the master pinned the conversation', function () {
    $chat = attentionLinkedChat($this);
    attentionApi($this, 'POST', "conversations/{$chat}/messages", ['text' => 'Добрий день!'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    // Тиша минула.
    Seed::db()->table('conversations')->where('id', $chat)->update(['ai_resume_at' => now()->subMinute()]);
    attentionWrite($this);
    $conversation = Seed::db()->table('conversations')->where('id', $chat)->first();

    // AI відновився (першим не пише); агента ще немає — тож знову до майстра, але вже з цієї причини.
    expect($conversation->ai_state)->toBe('ai_active')
        ->and($conversation->ai_resume_at)->toBeNull()
        ->and($conversation->handoff_reason)->toBe('client_agent_off');

    attentionApi($this, 'PUT', "conversations/{$chat}/ai-state", ['state' => 'human_active', 'pin_human' => true])->assertOk();
    Seed::db()->table('conversations')->where('id', $chat)->update(['ai_resume_at' => null]);
    attentionWrite($this);
    expect(Seed::db()->table('conversations')->where('id', $chat)->first())->ai_state->toBe('human_active')->handoff_reason->toBe('master_replying');
});

it('lets the client agent answer without a notification when it is available', function () {
    $this->app->instance(ClientAgent::class, new class implements ClientAgent
    {
        public function available(string $tenantId): bool
        {
            return true;
        }

        public function silenceMinutes(string $tenantId): int
        {
            return 120;
        }
    });
    $chat = attentionLinkedChat($this);

    attentionWrite($this);

    expect(Seed::db()->table('conversations')->where('id', $chat)->first())->needs_attention->toBeFalse()->handoff_reason->toBeNull()
        ->and(attentionNotices($this->tenant))->toBe([])
        ->and(collect($this->published->summary())->where('type', 'conversation.message')->pluck('data')->last())->toBe(['conversation_id' => $chat]);
});

it('keeps blacklisted clients and guard-blocked conversations with the master', function () {
    $chat = attentionLinkedChat($this);
    Seed::db()->table('clients')->where('id', $this->irina)->update(['blocked_at' => now(), 'blocked_by' => $this->owner['staff']]);

    attentionWrite($this);
    // Чорний список (арх. 8.6.6, 13.1): позначка в скриньці без сповіщення.
    expect(Seed::db()->table('conversations')->where('id', $chat)->first())->needs_attention->toBeTrue()->handoff_reason->toBe('blacklisted')
        ->and(attentionNotices($this->tenant))->toBe([]);
    attentionApi($this, 'GET', "conversations/{$chat}")->assertOk()->assertJsonPath('data.client.blocked', true);

    Seed::db()->table('clients')->where('id', $this->irina)->update(['blocked_at' => null, 'blocked_by' => null]);
    Seed::db()->table('conversations')->where('id', $chat)->update(['ai_state' => 'ai_blocked', 'needs_attention' => false]);
    attentionWrite($this);
    expect(Seed::db()->table('conversations')->where('id', $chat)->value('handoff_reason'))->toBe('ai_blocked')
        ->and(array_column(attentionNotices($this->tenant), 'body'))->toContain('Нове повідомлення в Telegram. Помічника для цієї клієнтки вимкнено захистом.');
});

it('notifies only the owner about a conversation without a client card', function () {
    attentionWrite($this, 'start');
    attentionWrite($this);

    $notices = attentionNotices($this->tenant);
    expect(array_column($notices, 'user'))->toBe([$this->owner['user']])
        // Ім'я — з профілю Telegram.
        ->and($notices[0]['title'])->toBe('Олена Фікстурна чекає на відповідь')
        ->and($notices[0]['data']['client_id'])->toBeNull()
        ->and(collect($this->published->summary())->where('type', 'conversation.message')->last()['topics'])->toBe([
            "https://example.ua/rt/t/{$this->tenant}/s/{$this->owner['staff']}",
        ]);
});
