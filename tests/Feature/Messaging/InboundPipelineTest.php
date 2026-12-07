<?php

use App\Modules\Messaging\Events\MessageReceived;
use App\Modules\Messaging\Jobs\ProcessInboundEvent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * Вхідний конвеєр каналів (арх. 13.1; задача 2.1.1) на фейковому драйвері telegram і JSON-фікстурах оновлень Bot API:
 * вебхук → перевірка секрету → inbound_events (дедуплікація) → ProcessInboundEvent → ідентичність, розмова,
 * повідомлення. Справжнього Telegram немає: TelegramDriver — задача 2.3.3.
 */

beforeEach(function () {
    Channels::useFakeDriver();
    $this->tenant = Seed::tenant(['slug' => 'pipeline-'.Str::lower(Str::random(6))]);
    $this->account = Channels::account($this->tenant);
});

function pipelineRows(string $table, string $tenantId): array
{
    return Seed::db()->table($table)->where('tenant_id', $tenantId)->orderBy('id')->get()->all();
}

function identityOf(string $tenantId, string $userId = '7770001'): ?stdClass
{
    return Seed::db()->table('channel_identities')->where('tenant_id', $tenantId)->where('external_user_id', $userId)->first();
}

it('turns the fixtures of a new client into an identity, a conversation and messages', function () {
    Event::fake([MessageReceived::class]);

    foreach (['start', 'text', 'voice', 'callback'] as $fixture) {
        Channels::deliver($this, $this->account, Channels::update($fixture))->assertOk()->assertExactJson(['ok' => true]);
    }

    $identity = identityOf($this->tenant);
    $conversation = Seed::db()->table('conversations')->where('tenant_id', $this->tenant)->sole();
    $messages = Seed::db()->table('messages')->where('conversation_id', $conversation->id)->orderBy('created_at')->get();

    expect($identity)->not->toBeNull()
        ->and($identity->channel)->toBe('telegram')
        ->and($identity->channel_account_id)->toBe($this->account)
        ->and($identity->link_status)->toBe('unlinked')
        ->and($identity->client_id)->toBeNull()
        ->and($identity->can_message)->toBeTrue()
        ->and($identity->started_at)->not->toBeNull()
        ->and($identity->last_inbound_at)->not->toBeNull()
        ->and(json_decode($identity->profile, true))->toEqual(['first_name' => 'Олена', 'last_name' => 'Фікстурна', 'username' => 'olena_fixture', 'language_code' => 'uk'])
        ->and($conversation->channel_identity_id)->toBe($identity->id)
        ->and($conversation->channel_account_id)->toBe($this->account)
        ->and($conversation->ai_state)->toBe('ai_active')
        ->and($conversation->unread_for_staff)->toBe(3)
        ->and($conversation->last_message_at)->not->toBeNull()
        // /start — без параметра, текст як є, голосове — опис без вмісту файлу; натиск кнопки повідомленням не стає.
        ->and($messages->pluck('body')->all())->toBe(['/start', 'Добрий день! Чи є вільний час на манікюр у п\'ятницю?', null])
        ->and($messages->pluck('direction')->unique()->all())->toBe(['in'])
        ->and($messages->pluck('author_type')->unique()->all())->toBe(['client'])
        ->and(json_decode($messages[2]->payload, true))->toEqual(['attachments' => [['kind' => 'voice', 'duration_s' => 7, 'file_id' => 'AwACAgIAAxkBAAIFake', 'mime' => 'audio/ogg']]])
        ->and($messages->pluck('external_message_id')->all())->toBe(['1', '2', '5']);

    $events = pipelineRows('inbound_events', $this->tenant);
    expect(array_map(fn ($e) => [$e->source, $e->type, $e->external_event_id, $e->processed_at !== null, $e->error, $e->channel_identity_id], $events))->toBe([
        ['telegram', 'message', '900000001', true, null, $identity->id],
        ['telegram', 'message', '900000002', true, null, $identity->id],
        ['telegram', 'message', '900000005', true, null, $identity->id],
        ['telegram', 'callback_query', '900000006', true, null, $identity->id],
    ]);

    Event::assertDispatchedTimes(MessageReceived::class, 3);
    Event::assertDispatched(MessageReceived::class, fn (MessageReceived $e) => $e->conversationId === $conversation->id && $e->clientId === null);
});

it('deduplicates a repeated delivery of the same update', function () {
    Event::fake([MessageReceived::class]);
    $update = Channels::update('text');

    Channels::deliver($this, $this->account, $update)->assertOk();
    Channels::deliver($this, $this->account, $update)->assertOk();
    // Інший update_id з тим самим повідомленням (повтор Telegram після збою) — у стрічці теж один рядок.
    Channels::deliver($this, $this->account, ['update_id' => 900000102] + $update)->assertOk();

    expect(pipelineRows('inbound_events', $this->tenant))->toHaveCount(2)
        ->and(pipelineRows('messages', $this->tenant))->toHaveCount(1)
        ->and(Seed::db()->table('conversations')->where('tenant_id', $this->tenant)->value('unread_for_staff'))->toBe(1)
        ->and(pipelineRows('channel_identities', $this->tenant))->toHaveCount(1);

    Event::assertDispatchedTimes(MessageReceived::class, 1);
});

it('processes a stored event only once when the job is repeated', function () {
    Channels::deliver($this, $this->account, Channels::update('text'))->assertOk();
    $event = Seed::db()->table('inbound_events')->where('tenant_id', $this->tenant)->sole();

    // Повтор задачі (backoff після збою іншої частини) нічого не дублює.
    ProcessInboundEvent::dispatchSync($this->tenant, $event->id);

    expect(pipelineRows('messages', $this->tenant))->toHaveCount(1)
        ->and(Seed::db()->table('conversations')->where('tenant_id', $this->tenant)->value('unread_for_staff'))->toBe(1);
});

it('rejects a webhook without the right secret and writes nothing', function (?string $secret) {
    Channels::deliver($this, $this->account, Channels::update('text'), $secret)
        ->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated');

    expect(pipelineRows('inbound_events', $this->tenant))->toBe([])
        ->and(pipelineRows('channel_identities', $this->tenant))->toBe([]);
})->with([
    'no secret' => [null],
    'wrong secret' => ['not-the-secret'],
    'the hash itself' => [hash('sha256', Channels::SECRET)],
]);

it('answers 404 for an unknown, disabled, foreign-channel or suspended-tenant account and without a driver', function (string $case) {
    $account = $this->account;
    $uri = "/webhooks/telegram/{$account}";

    match ($case) {
        'unknown account' => $uri = '/webhooks/telegram/'.Str::uuid7(),
        'disabled account' => Seed::db()->table('channel_accounts')->where('id', $account)->update(['status' => 'disabled']),
        'viber address' => $uri = "/webhooks/viber/{$account}",
        'suspended tenant' => Seed::db()->table('tenants')->where('id', $this->tenant)->update(['status' => 'suspended']),
        'no driver' => config(['channels.drivers.telegram' => null]),
        'not a uuid' => $uri = '/webhooks/telegram/12345',
    };

    $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => Channels::SECRET])->postJson($uri, Channels::update('text'))->assertNotFound();

    expect(Seed::db()->table('inbound_events')->count())->toBe(0);
})->with(['unknown account', 'disabled account', 'viber address', 'suspended tenant', 'no driver', 'not a uuid']);

it('answers 400 to a body that is not an update', function () {
    Channels::deliver($this, $this->account, ['message' => ['text' => 'без update_id']])->assertStatus(400)->assertJsonPath('code', 'bad_request');

    expect(Seed::db()->table('inbound_events')->count())->toBe(0);
});

it('marks a stored event of an unexpected shape as invalid without retries', function () {
    Channels::deliver($this, $this->account, ['update_id' => 900000301, 'message' => ['message_id' => 1, 'text' => 'без from']])->assertOk();

    $event = Seed::db()->table('inbound_events')->where('tenant_id', $this->tenant)->sole();

    expect($event->processed_at)->not->toBeNull()
        ->and($event->error)->toBe('invalid_payload')
        ->and(pipelineRows('channel_identities', $this->tenant))->toBe([]);
});

it('marks an event as driver_missing when the channel lost its driver before processing', function () {
    Seed::db()->table('inbound_events')->insert([
        'id' => $id = (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'source' => 'telegram', 'channel_account_id' => $this->account,
        'external_event_id' => '1', 'type' => 'message', 'payload' => json_encode(Channels::update('text')),
    ]);
    config(['channels.drivers.telegram' => null]);

    ProcessInboundEvent::dispatchSync($this->tenant, $id);

    expect(Seed::db()->table('inbound_events')->where('id', $id)->value('error'))->toBe('driver_missing');
});

it('keeps the bot state of the identity: blocked, unblocked, write access', function () {
    Channels::deliver($this, $this->account, Channels::update('blocked'))->assertOk();
    $blocked = identityOf($this->tenant);

    Channels::deliver($this, $this->account, Channels::update('unblocked'))->assertOk();
    $unblocked = identityOf($this->tenant);

    Channels::deliver($this, $this->account, Channels::update('write_access'))->assertOk();
    $access = identityOf($this->tenant);

    expect($blocked->blocked_bot_at)->not->toBeNull()
        ->and($blocked->can_message)->toBeFalse()
        ->and($unblocked->blocked_bot_at)->toBeNull()
        ->and($unblocked->can_message)->toBeTrue()
        ->and($access->write_access_at)->not->toBeNull()
        ->and($access->started_at)->toBeNull()
        // Жодне з цих оновлень повідомленням у стрічці не стає.
        ->and(pipelineRows('messages', $this->tenant))->toBe([])
        ->and(pipelineRows('conversations', $this->tenant))->toBe([]);

    // Заблокував після того, як писав: бот більше писати не може, але дозвіл лишається на розблокування.
    Channels::deliver($this, $this->account, Channels::update('blocked', ['update_id' => 900000107]))->assertOk();
    expect(identityOf($this->tenant)->blocked_bot_at)->not->toBeNull();
});

it('keeps identities of different users and bots apart', function () {
    $other = Seed::tenant();
    $otherAccount = Channels::account($other);

    Channels::deliver($this, $this->account, Channels::from(7770001, 'text', 1))->assertOk();
    Channels::deliver($this, $this->account, Channels::from(7770002, 'text', 2))->assertOk();
    // Той самий користувач Telegram пише боту іншого майстра: окрема ідентичність іншого тенанта.
    Channels::deliver($this, $otherAccount, Channels::from(7770001, 'text', 1))->assertOk();

    expect(pipelineRows('channel_identities', $this->tenant))->toHaveCount(2)
        ->and(pipelineRows('conversations', $this->tenant))->toHaveCount(2)
        ->and(pipelineRows('channel_identities', $other))->toHaveCount(1)
        ->and(pipelineRows('inbound_events', $other))->toHaveCount(1);
});
