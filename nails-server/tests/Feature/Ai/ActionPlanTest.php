<?php

use App\Modules\Ai\Enums\PlanStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * План дій агента майстра (задача 1.5.6, арх. 8.5.4–8.5.7): пропозиції → детермінована картка → правки → підтвердження
 * тими самими Actions під lock-ами з повторною перевіркою → відкат. Фрази ТЗ — на заглушці AI (AI_DRIVER=stub, правила
 * resources/ai/stub-scenarios.json); кабінет — MasterScenario («зараз» — нд 2026-12-06 10:15, пн–пт 9–18 з обідом 13–14).
 */

beforeEach(function () {
    config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
    Sleep::fake();
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    Http::fake();
    $this->events = RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Sleep::fake(false);
});

function planPhrase(string $key): string
{
    return json_decode((string) file_get_contents(resource_path('ai/stub-scenarios.json')), true)['transcripts'][$key];
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function planApi(object $test, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($test->s['token'])->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * Команда на заглушці: хід і план, який він дав (або null).
 *
 * @return array{array<string, mixed>, array<string, mixed>|null}
 */
function proposeBy(object $test, string $text): array
{
    $id = planApi($test, 'POST', 'agent/turns', ['client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => $text])
        ->assertStatus(202)->json('data.id');
    $turn = planApi($test, 'GET', "agent/turns/{$id}")->assertOk()->json('data');
    $plan = $turn['plan_id'] === null ? null : planApi($test, 'GET', "agent/plans/{$turn['plan_id']}")->assertOk()->json('data');

    return [$turn, $plan];
}

/**
 * @param  array<string, mixed>  $plan
 * @param  list<int>|null  $seqs
 */
function confirmPlan(object $test, array $plan, ?array $seqs = null, ?int $version = null): TestResponse
{
    return planApi($test, 'POST', "agent/plans/{$plan['id']}/confirm", array_filter([
        'version' => $version ?? $plan['version'],
        'item_seqs' => $seqs,
    ], fn (mixed $v): bool => $v !== null), ['Idempotency-Key' => (string) Str::uuid()]);
}

/**
 * @param  array<string, mixed>  $plan
 */
function patchItem(object $test, array $plan, int $seq, string $operation, string $key, mixed $value): TestResponse
{
    return planApi($test, 'PATCH', "agent/plans/{$plan['id']}/items/{$seq}", [$operation => ['key' => $key, 'value' => $value]], ['If-Match' => (string) $plan['version']]);
}

/**
 * Пункт картки за seq.
 *
 * @param  array<string, mixed>  $card
 * @return array<string, mixed>
 */
function cardItem(array $card, int $seq): array
{
    return collect($card['items'])->firstWhere('seq', $seq) ?? throw new RuntimeException("No item {$seq} in the card.");
}

/**
 * Блоки пункту одного типу.
 *
 * @param  array<string, mixed>  $card
 * @return list<array<string, mixed>>
 */
function cardBlocks(array $card, int $seq, string $type): array
{
    return array_values(array_filter(cardItem($card, $seq)['blocks'], fn (array $b): bool => $b['type'] === $type));
}

/** Неділя — робочий день 09:00–18:00 (арх. 8.5.7: «для сценарію 3 вважаємо неділю робочим днем»). */
function sundayWorking(array $s): void
{
    $template = Seed::db()->table('schedule_templates')->where('staff_id', $s['owner']['staff'])->value('id');
    Seed::db()->table('schedule_template_intervals')->insert([
        'tenant_id' => $s['tenant'], 'template_id' => $template, 'weekday' => 7, 'start_time' => '09:00', 'end_time' => '18:00', 'kind' => 'work',
    ]);
}

/**
 * Стан доменних таблиць, які змінює план: записи, розклад, клієнти, розмовні назви, журнал.
 *
 * @return array<string, mixed>
 */
function domainState(string $tenant): array
{
    $db = Seed::db();

    return [
        'appointments' => $db->table('appointments')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'status', 'starts_at', 'staff_id', 'version'])->map(fn ($r) => (array) $r)->all(),
        'exceptions' => $db->table('schedule_exceptions')->where('tenant_id', $tenant)->count(),
        'templates' => $db->table('schedule_templates')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'valid_to'])->map(fn ($r) => (array) $r)->all(),
        'clients' => $db->table('clients')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'version', 'blocked_at'])->map(fn ($r) => (array) $r)->all(),
        'aliases' => $db->table('client_aliases')->where('tenant_id', $tenant)->orderBy('id')->get(['id', 'uses'])->map(fn ($r) => (array) $r)->all(),
        'action_log' => $db->table('action_log')->where('tenant_id', $tenant)->count(),
        'appointment_events' => $db->table('appointment_events')->where('tenant_id', $tenant)->count(),
    ];
}

function appointmentAt(array $s, string $local): ?object
{
    return Seed::db()->table('appointments')->where('tenant_id', $s['tenant'])
        ->where('starts_at', CarbonImmutable::parse($local, MasterScenario::TZ)->toIso8601String())
        ->whereIn('status', ['pending', 'confirmed'])->first();
}

describe('the five phrases of the spec', function () {
    it('scenario 1: proposes the schedule of next week day by day and creates one exception per enabled day', function () {
        // Віка — запис у п'ятницю о 10:00, що опиниться поза новими годинами (арх. 8.5.7).
        $vika = Seed::client($this->s['tenant']);
        Seed::db()->table('clients')->where('id', $vika)->update(['display_name' => 'Віка Лис']);
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $vika, $this->s['services']['plain'], '2026-12-11 10:00', 60, 'Манікюр без покриття');

        [$turn, $plan] = proposeBy($this, planPhrase('schedule'));
        $card = $plan['card'];

        expect($turn['status'])->toBe('completed')
            ->and($plan['status'])->toBe('proposed')
            ->and($card['kind'])->toBe('plan')
            ->and($card['title'])->toBe('Розклад на пн, 7 грудня — пт, 11 грудня')
            ->and(array_column($card['items'], 'type'))->toBe(['set_schedule_override', 'set_day_off', 'set_schedule_override', 'set_schedule_override', 'set_schedule_override'])
            ->and(cardBlocks($card, 1, 'diff_row')[0])->toMatchArray(['label' => 'Пн, 7 грудня', 'before' => '09:00–18:00, перерва 13:00–14:00', 'after' => '10:00–18:00, перерва 13:00–14:00'])
            ->and(cardBlocks($card, 2, 'diff_row')[0])->toMatchArray(['label' => 'Вт, 8 грудня', 'after' => 'вихідний'])
            ->and(cardBlocks($card, 2, 'lines')[0]['lines'])->toBe(['Цей день не згадано — вважаю вихідним.'])
            ->and(cardBlocks($card, 2, 'warning')[0]['text'])->toBe('2 записи лишаються (Оля М. 11:00, Марта К. 15:00), нові записи на цей день закриються.')
            ->and(cardBlocks($card, 5, 'diff_row')[0]['after'])->toBe('14:00–17:00')
            ->and(cardBlocks($card, 5, 'warning')[0]['text'])->toBe('Поза новими годинами: Віка Л. 10:00.')
            ->and(cardBlocks($card, 3, 'toggle')[0])->toMatchArray(['key' => 'enabled', 'value' => true])
            ->and($card['actions'])->toMatchArray(['confirm_enabled' => true, 'confirm_label' => 'Застосувати розклад'])
            // Кожен блок має fallback_text, дата — з днем тижня.
            ->and(collect($card['items'])->flatMap(fn (array $i) => $i['blocks'])->every(fn (array $b) => is_string($b['fallback_text']) && $b['fallback_text'] !== ''))->toBeTrue()
            ->and(array_column(array_map(fn (array $e) => ['type' => $e['type']], $this->events->summary()), 'type'))->toContain('turn.plan');

        // Майстер вимикає вівторок: винятку на 08.12 не буде, день лишиться за шаблоном.
        $plan = patchItem($this, $plan, 2, 'toggle', 'enabled', false)->assertOk()->json('data');
        expect($plan['version'])->toBe(2)->and(cardItem($plan['card'], 2)['enabled'])->toBeFalse();

        $done = confirmPlan($this, $plan)->assertOk()->json('data');
        $exceptions = Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->s['tenant'])->orderBy('date_from')->get();
        $intervals = fn (string $id): array => Seed::db()->table('schedule_exception_intervals')->where('exception_id', $id)->orderBy('start_time')
            ->get(['start_time', 'end_time', 'kind'])->map(fn ($r) => substr($r->start_time, 0, 5).'–'.substr($r->end_time, 0, 5).' '.$r->kind)->all();

        expect($done['status'])->toBe('executed')
            ->and(array_column($done['card']['items'], 'exec_status'))->toBe(['executed', 'skipped', 'executed', 'executed', 'executed'])
            ->and($exceptions->map(fn ($e) => [substr($e->date_from, 0, 10), substr($e->date_to, 0, 10), $e->mode, $e->source, $e->created_by_type])->all())->toBe([
                ['2026-12-07', '2026-12-07', 'replace', 'agent', 'master_agent'],
                ['2026-12-09', '2026-12-09', 'replace', 'agent', 'master_agent'],
                ['2026-12-10', '2026-12-10', 'replace', 'agent', 'master_agent'],
                ['2026-12-11', '2026-12-11', 'replace', 'agent', 'master_agent'],
            ])
            ->and($intervals($exceptions[0]->id))->toBe(['10:00–18:00 work', '13:00–14:00 break'])
            ->and($intervals($exceptions[3]->id))->toBe(['14:00–17:00 work'])
            // Записи не скасовуються.
            ->and(Seed::db()->table('appointments')->where('tenant_id', $this->s['tenant'])->where('status', 'cancelled')->count())->toBe(0)
            ->and(Seed::db()->table('action_log')->where('plan_id', $plan['id'])->where('operation', 'schedule_exception.create')->count())->toBe(4)
            ->and(Seed::db()->table('action_log')->where('plan_id', $plan['id'])->where('reversible', true)->count())->toBe(4);
    });

    it('scenario 3 (a): books «Лена» at 15:00 with the pinned client chosen and the others aside', function () {
        sundayWorking($this->s);

        [, $plan] = proposeBy($this, planPhrase('book'));
        $card = $plan['card'];
        $choice = cardBlocks($card, 1, 'choice')[0];

        expect($card['title'])->toBe('Новий запис: нд, 6 грудня, 15:00')
            ->and(cardItem($card, 1)['status'])->toBe('ok')
            ->and(cardBlocks($card, 1, 'header')[0]['text'])->toBe('Новий запис: Олена Петренко (***45)')
            ->and(cardBlocks($card, 1, 'lines')[0]['lines'])->toBe(['Нд, 6 грудня, 15:00–17:00 · Корекція нарощування · 700 грн'])
            ->and($choice['label'])->toBe('Інша «Лена»? (2)')
            ->and($choice['selected'])->toBe($this->s['clients']['olena_p'])
            ->and(array_column($choice['options'], 'label'))->toBe(['Олена Петренко', 'Олена Коваль', 'Альона Т.'])
            ->and($card['actions'])->toMatchArray(['confirm_enabled' => true, 'confirm_label' => 'Записати']);

        confirmPlan($this, $plan)->assertOk()->assertJsonPath('data.status', 'executed');
        $booked = appointmentAt($this->s, '2026-12-06 15:00');

        expect($booked)->not->toBeNull()
            ->and($booked->client_id)->toBe($this->s['clients']['olena_p'])
            ->and($booked->source)->toBe('staff_voice')
            ->and($booked->created_by_type)->toBe('master_agent')
            ->and((bool) $booked->outside_hours)->toBeFalse()
            ->and(Seed::db()->table('action_log')->where('plan_id', $plan['id'])->where('operation', 'appointment.create')->value('inverse'))->toContain('appointment.cancel');
    });

    it('scenario 3 (b): shows a busy 15:00 as a conflict with the nearest free time and books the chosen one', function () {
        sundayWorking($this->s);
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $this->s['clients']['marta'], $this->s['services']['gel'], '2026-12-06 16:00', 90, 'Манікюр з покриттям');

        [, $plan] = proposeBy($this, planPhrase('book'));
        $item = cardItem($plan['card'], 1);
        $chips = cardBlocks($plan['card'], 1, 'slot_chips')[0];

        expect($item['status'])->toBe('conflict')
            ->and(cardBlocks($plan['card'], 1, 'warning')[0]['text'])->toBe('15:00 не вміщується: 16:00 запис Марта К.')
            ->and($chips['key'])->toBe('start')
            ->and($chips['slots'])->not->toBe([])
            ->and($plan['card']['actions']['confirm_enabled'])->toBeFalse();

        confirmPlan($this, $plan)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        // Час не з чипів картки не приймається.
        patchItem($this, $plan, 1, 'select', 'start', '2026-12-06T09:00:00+02:00')->assertStatus(422);

        $start = $chips['slots'][0]['start'];
        $plan = patchItem($this, $plan, 1, 'select', 'start', $start)->assertOk()->json('data');
        expect(cardItem($plan['card'], 1)['status'])->toBeIn(['ok', 'warning'])
            ->and($plan['card']['actions']['confirm_enabled'])->toBeTrue();

        confirmPlan($this, $plan)->assertOk();
        expect(Seed::db()->table('appointments')->where('client_id', $this->s['clients']['olena_p'])->where('starts_at', CarbonImmutable::parse($start)->toIso8601String())->exists())->toBeTrue()
            // Виконаний план більше не змінюється.
            ->and(patchItem($this, $plan, 1, 'toggle', 'enabled', false)->json('code'))->toBe('plan_stale');
    });

    it('scenario 4: replaces the cancelled appointment with a Nadia the master chooses, atomically, and remembers the choice', function () {
        [, $plan] = proposeBy($this, planPhrase('cancel_rebook'));
        $card = $plan['card'];
        $choice = cardBlocks($card, 2, 'choice')[0];

        expect($card['title'])->toBe('Заміна запису: пн, 7 грудня, 12:00')
            ->and(cardItem($card, 1))->toMatchArray(['type' => 'cancel_appointment', 'status' => 'ok', 'group' => 'g1'])
            ->and(cardBlocks($card, 1, 'lines')[0]['lines'])->toBe(['Ірина С. · Манікюр з покриттям', 'пн, 7 грудня, 12:00–13:30'])
            // Етап 1: каналів немає — не перемикач «Повідомити клієнтку», що нічого не надсилає, а «повідомте самі».
            ->and(cardBlocks($card, 1, 'toggle'))->toBe([])
            ->and(cardBlocks($card, 1, 'lines')[1]['lines'])->toBe(['Клієнтці нічого не надсилається — повідомте її самі.'])
            ->and(cardItem($card, 2))->toMatchArray(['type' => 'create_appointment', 'status' => 'needs_input', 'group' => 'g1'])
            ->and($choice['label'])->toBe('Хто саме «Надя»?')
            ->and(array_column($choice['options'], 'label'))->toBe(['Надія Коваль', 'Надія Шевчук'])
            ->and($choice['selected'])->toBeNull()
            ->and($card['actions']['confirm_enabled'])->toBeFalse();

        $plan = patchItem($this, $plan, 2, 'select', 'client', $this->s['clients']['nadia_k'])->assertOk()->json('data');
        expect(cardItem($plan['card'], 2)['status'])->toBeIn(['ok', 'warning'])
            ->and($plan['card']['actions'])->toMatchArray(['confirm_enabled' => true, 'confirm_label' => 'Підтвердити 2 дії']);

        confirmPlan($this, $plan)->assertOk()->assertJsonPath('data.status', 'executed');
        $iryna = Seed::db()->table('appointments')->where('id', $this->s['appointments']['iryna'])->first();
        $nadia = appointmentAt($this->s, '2026-12-07 12:00');

        expect($iryna->status)->toBe('cancelled')
            ->and($iryna->cancel_reason)->toBe('client_cancelled')
            ->and($iryna->cancelled_by)->toBe('master_agent')
            ->and($nadia->client_id)->toBe($this->s['clients']['nadia_k'])
            ->and(Seed::db()->table('appointment_items')->where('appointment_id', $nadia->id)->value('service_id'))->toBe($this->s['services']['gel'])
            ->and(Seed::db()->table('client_aliases')->where('client_id', $this->s['clients']['nadia_k'])->value('alias_normalized'))->toBe('надя')
            ->and(Seed::db()->table('ai_feedback')->where('plan_id', $plan['id'])->value('kind'))->toBe('edited');
    });

    it('scenario 5: cancels the day, closes it and gives manual messages for each client without any outbox row', function () {
        $vika = Seed::client($this->s['tenant']);
        Seed::db()->table('clients')->where('id', $vika)->update(['display_name' => 'Віка Лис']);
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $this->s['clients']['olya'], $this->s['services']['plain'], '2026-12-07 10:00', 60, 'Манікюр без покриття');
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $vika, $this->s['services']['plain'], '2026-12-07 14:00', 60, 'Манікюр без покриття');

        [, $plan] = proposeBy($this, planPhrase('sick_day'));
        $card = $plan['card'];
        $types = array_column($card['items'], 'type');
        $contacts = cardBlocks($card, 5, 'contact_action');
        $iryna = collect($contacts)->firstWhere('label', 'Ірина 12:00');

        expect($card['title'])->toBe('Пн, 7 грудня: скасувати 3 записи й закрити день')
            ->and($types)->toBe(['cancel_appointment', 'cancel_appointment', 'cancel_appointment', 'set_day_off', 'send_broadcast'])
            ->and(array_column($contacts, 'label'))->toBe(['Оля 10:00', 'Ірина 12:00', 'Віка 14:00'])
            ->and($iryna['phone'])->toBe('+380671119999')
            ->and($iryna['actions'])->toBe(['call', 'sms', 'share', 'copy'])
            ->and($iryna['text'])->toStartWith('Добрий день, Ірина! На жаль, я захворіла і мушу скасувати ваш запис на пн, 7 грудня о 12:00.')
            ->and($iryna['text'])->toContain('/book?src=link')
            ->and($iryna['sms_body'])->toStartWith('Ірина, я захворіла: запис пн, 7 грудня о 12:00 скасовано')
            ->and(collect($contacts)->firstWhere('label', 'Віка 14:00')['actions'])->toBe(['share', 'copy'])
            ->and(cardBlocks($card, 5, 'text_editable')[0]['key'])->toBe('text')
            ->and(cardBlocks($card, 5, 'warning')[0]['text'])->toContain('Віка 14:00')
            ->and($card['actions'])->toMatchArray(['confirm_enabled' => true, 'confirm_label' => 'Скасувати записи й закрити день']);

        $done = confirmPlan($this, $plan)->assertOk()->json('data');
        $cancelled = Seed::db()->table('appointments')->where('tenant_id', $this->s['tenant'])->where('status', 'cancelled')->pluck('cancel_reason')->all();

        expect($done['status'])->toBe('executed')
            ->and($cancelled)->toBe(['master_unavailable', 'master_unavailable', 'master_unavailable'])
            ->and(Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->s['tenant'])->where('date_from', '2026-12-07')->value('mode'))->toBe('day_off')
            // Картка результату лишає ручні дії для кожної клієнтки.
            ->and(array_column(cardBlocks($done['card'], 5, 'contact_action'), 'label'))->toBe(['Оля 10:00', 'Ірина 12:00', 'Віка 14:00'])
            ->and(cardItem($done['card'], 5)['exec_status'])->toBe('executed')
            // Етап 1: outbox не пишеться (таблиці outbound_messages ще немає — 2.1.2; якщо з'явиться, рядків від плану немає).
            ->and(Schema::connection('pgsql_migrator')->hasTable('outbound_messages') ? Seed::db()->table('outbound_messages')->count() : 0)->toBe(0);
    });
});

describe('confirmation', function () {
    it('changes nothing in the domain without confirm', function () {
        sundayWorking($this->s);
        $before = domainState($this->s['tenant']);

        foreach (['schedule', 'book', 'cancel_rebook', 'sick_day', 'free_slots'] as $key) {
            [$turn, $plan] = proposeBy($this, planPhrase($key));
            expect($turn['status'])->toBe('completed');

            if ($plan !== null && $key === 'cancel_rebook') {
                // Уточнення відкритого плану «запиши Лену»: вибір клієнтки — у пункті з блоком choice без вибору.
                $seq = collect($plan['card']['items'])->first(fn (array $i) => $i['status'] === 'needs_input')['seq'];
                patchItem($this, $plan, $seq, 'select', 'client', $this->s['clients']['nadia_s'])->assertOk();
            }

            if ($plan !== null && $key === 'sick_day') {
                planApi($this, 'POST', "agent/plans/{$plan['id']}/reject")->assertOk()->assertJsonPath('data.status', 'rejected');
            }
        }

        expect(domainState($this->s['tenant']))->toBe($before)
            ->and(Seed::db()->table('action_plans')->where('tenant_id', $this->s['tenant'])->whereIn('status', ['executed', 'partially_executed'])->count())->toBe(0);

        // Уточнення замінювали відкритий план (superseded), відхилений — закрито; лише confirm змінює дані.
        expect(Seed::db()->table('action_plans')->where('tenant_id', $this->s['tenant'])->pluck('status')->countBy()->all())
            ->toMatchArray(['superseded' => 3, 'rejected' => 1]);
        [, $plan] = proposeBy($this, planPhrase('book'));
        confirmPlan($this, $plan)->assertOk();
        expect(domainState($this->s['tenant']))->not->toBe($before);
    });

    it('answers 409 with a fresh card when a client takes the slot between the card and confirm', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        expect(cardItem($plan['card'], 1)['status'])->toBe('ok');

        // Клієнтка записалася на 15:00 через сторінку, поки майстер дивився на картку.
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $this->s['clients']['marta'], $this->s['services']['gel'], '2026-12-06 15:00', 90, 'Манікюр з покриттям');

        $stale = confirmPlan($this, $plan)->assertStatus(409)->assertJsonPath('code', 'plan_stale');
        $fresh = planApi($this, 'GET', "agent/plans/{$plan['id']}")->assertOk()->json('data');

        expect($stale->json('card.version'))->toBe(2)
            ->and(cardItem($stale->json('card'), 1)['status'])->toBe('conflict')
            ->and(cardBlocks($stale->json('card'), 1, 'warning')[0]['text'])->toBe('15:00 не вміщується: 15:00 запис Марта К.')
            // Нова версія плану збережена, хоч відповідь 409 відкотила транзакцію запиту.
            ->and($fresh['version'])->toBe(2)
            ->and($fresh['status'])->toBe('proposed')
            ->and(cardItem($fresh['card'], 1)['status'])->toBe('conflict')
            ->and(Seed::db()->table('appointments')->where('client_id', $this->s['clients']['olena_p'])->where('status', 'confirmed')->count())->toBe(0);

        // Стара версія — теж 409, а не тихий запис.
        confirmPlan($this, $plan)->assertStatus(409)->assertJsonPath('code', 'plan_stale');
    });

    it('answers 409 with an updated card when a booking appears on the day the plan closes', function () {
        [, $plan] = proposeBy($this, planPhrase('sick_day'));
        $dayOff = collect($plan['card']['items'])->firstWhere('type', 'set_day_off');

        // Новий запис на день, який план закриває, з'явився після показу картки.
        $late = Seed::client($this->s['tenant'], '+380671110000');
        Seed::db()->table('clients')->where('id', $late)->update(['display_name' => 'Ліна Нова']);
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $late, $this->s['services']['plain'], '2026-12-07 16:00', 60, 'Манікюр без покриття');

        $card = confirmPlan($this, $plan)->assertStatus(409)->assertJsonPath('code', 'plan_stale')->json('card');

        expect(cardItem($card, $dayOff['seq'])['status'])->toBe('warning')
            ->and(cardBlocks($card, $dayOff['seq'], 'warning')[0]['text'])->toContain('Ліна Н. 16:00')
            ->and(Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->s['tenant'])->count())->toBe(0)
            ->and(appointmentAt($this->s, '2026-12-07 16:00'))->not->toBeNull();

        // Майстер бачить оновлену картку й підтверджує: день закрито, новий запис лишився (з попередженням), не тихо.
        confirmPlan($this, ['id' => $plan['id'], 'version' => $card['version']])->assertOk()->assertJsonPath('data.status', 'executed');
        expect(appointmentAt($this->s, '2026-12-07 16:00'))->not->toBeNull();
    });

    it('executes only the confirmed items and skips the rest', function () {
        [, $plan] = proposeBy($this, planPhrase('schedule'));

        $done = confirmPlan($this, $plan, [1, 3])->assertOk()->json('data');

        expect(array_column($done['card']['items'], 'exec_status'))->toBe(['executed', 'skipped', 'executed', 'skipped', 'skipped'])
            ->and(Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->s['tenant'])->orderBy('date_from')->pluck('date_from')->map(fn ($d) => substr($d, 0, 10))->all())
            ->toBe(['2026-12-07', '2026-12-09'])
            ->and(confirmPlan($this, $plan, [9])->status())->toBe(409);
    });

    it('refuses an expired or a superseded plan and replays the same confirmation', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        $key = (string) Str::uuid();
        $first = planApi($this, 'POST', "agent/plans/{$plan['id']}/confirm", ['version' => 1], ['Idempotency-Key' => $key])->assertOk();
        $again = planApi($this, 'POST', "agent/plans/{$plan['id']}/confirm", ['version' => 1], ['Idempotency-Key' => $key])->assertOk();

        expect($again->headers->get('Idempotent-Replayed'))->toBe('true')
            ->and($again->json('data.id'))->toBe($first->json('data.id'))
            ->and(Seed::db()->table('appointments')->where('client_id', $this->s['clients']['olena_p'])->where('status', 'confirmed')->count())->toBe(1);

        [, $next] = proposeBy($this, planPhrase('cancel_rebook'));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(16));
        confirmPlan($this, $next)->assertStatus(409)->assertJsonPath('code', 'plan_expired')->assertJsonPath('card.status', 'expired');
        patchItem($this, $next, 2, 'select', 'client', $this->s['clients']['nadia_k'])->assertStatus(409)->assertJsonPath('code', 'plan_expired');
    });

    it('refines the open plan of the session with the next command', function () {
        sundayWorking($this->s);
        [, $first] = proposeBy($this, planPhrase('book'));
        [, $second] = proposeBy($this, planPhrase('cancel_rebook'));

        expect(array_column($second['card']['items'], 'type'))->toBe(['create_appointment', 'cancel_appointment', 'create_appointment'])
            ->and(array_column($second['card']['items'], 'seq'))->toBe([1, 2, 3])
            ->and(planApi($this, 'GET', "agent/plans/{$first['id']}")->json('data.status'))->toBe('superseded');

        confirmPlan($this, $first)->assertStatus(409)->assertJsonPath('code', 'plan_stale');
        expect(Seed::db()->table('agent_sessions')->where('tenant_id', $this->s['tenant'])->value('open_plan_id'))->toBe($second['id']);
    });

    it('keeps another user out of the plan and publishes plan events to the owner', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        $master = MasterScenario::studioMaster($this->s['tenant']);
        $token = MasterApi::token($master['user'], $this->s['tenant']);

        foreach ([['GET', ''], ['POST', '/confirm'], ['POST', '/reject'], ['POST', '/undo']] as [$method, $suffix]) {
            app('auth')->forgetGuards();
            $this->flushHeaders();
            $this->withToken($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                ->json($method, "/api/v1/agent/plans/{$plan['id']}{$suffix}", ['version' => 1])->assertNotFound();
        }

        $this->events->published = [];
        confirmPlan($this, $plan)->assertOk();
        expect(array_column($this->events->summary(), 'type'))->toContain('plan.executed');
    });
});

describe('undo', function () {
    it('undoes a creation by cancelling it with the reason undo', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        confirmPlan($this, $plan)->assertOk();
        $booked = appointmentAt($this->s, '2026-12-06 15:00');

        $undo = planApi($this, 'POST', "agent/plans/{$plan['id']}/undo")->assertOk()->json('data');
        $row = Seed::db()->table('appointments')->where('id', $booked->id)->first();
        $createLog = Seed::db()->table('action_log')->where('plan_id', $plan['id'])->where('operation', 'appointment.create')->value('id');

        expect($undo)->toMatchArray(['origin' => 'undo', 'status' => 'executed', 'undoes_plan_id' => $plan['id']])
            ->and($row->status)->toBe('cancelled')
            ->and($row->cancel_reason)->toBe('undo')
            ->and(Seed::db()->table('action_log')->where('plan_id', $undo['id'])->value('undoes_log_id'))->toBe($createLog)
            ->and(Seed::db()->table('action_log')->where('plan_id', $undo['id'])->value('reversible'))->toBeFalse()
            ->and(planApi($this, 'GET', "agent/plans/{$plan['id']}")->json('data'))->toMatchArray(['status' => 'reverted', 'reverted_by_plan_id' => $undo['id']]);

        // Відкат відкату не підтримується, а відкочений план — не відкочується вдруге.
        planApi($this, 'POST', "agent/plans/{$undo['id']}/undo")->assertStatus(409)->assertJsonPath('code', 'undo_conflict')->assertJsonPath('undo_reason', 'undo_of_undo');
        planApi($this, 'POST', "agent/plans/{$plan['id']}/undo")->assertStatus(409)->assertJsonPath('undo_reason', 'already_reverted');
    });

    it('undoes a cancellation by restoring the previous status, the replacement first', function () {
        [, $plan] = proposeBy($this, planPhrase('cancel_rebook'));
        $plan = patchItem($this, $plan, 2, 'select', 'client', $this->s['clients']['nadia_k'])->json('data');
        confirmPlan($this, $plan)->assertOk();
        $nadia = appointmentAt($this->s, '2026-12-07 12:00');

        $undo = planApi($this, 'POST', "agent/plans/{$plan['id']}/undo")->assertOk()->json('data');

        expect(array_column($undo['card']['items'], 'exec_status'))->toBe(['executed', 'executed'])
            ->and(Seed::db()->table('appointments')->where('id', $nadia->id)->value('cancel_reason'))->toBe('undo')
            ->and(Seed::db()->table('appointments')->where('id', $this->s['appointments']['iryna'])->first())->toMatchObject(['status' => 'confirmed', 'cancel_reason' => null])
            ->and(Seed::db()->table('appointment_events')->where('appointment_id', $this->s['appointments']['iryna'])->where('event', 'restored')->exists())->toBeTrue();
    });

    it('refuses with an explanation when the freed slot was taken meanwhile and changes nothing', function () {
        [, $plan] = proposeBy($this, planPhrase('sick_day'));
        confirmPlan($this, $plan)->assertOk();
        // Хтось записався на звільнене 12:00 (вручну, попри вихідний).
        MasterScenario::appointment($this->s['tenant'], $this->s['owner']['staff'], $this->s['clients']['marta'], $this->s['services']['plain'], '2026-12-07 12:30', 60, 'Манікюр без покриття');
        $before = domainState($this->s['tenant']);

        $refused = planApi($this, 'POST', "agent/plans/{$plan['id']}/undo")->assertStatus(409);

        expect($refused->json('code'))->toBe('undo_conflict')
            ->and($refused->json('undo_reason'))->toBe('conflict')
            ->and($refused->json('detail'))->toBe('Після дії були інші зміни — відкотити не можна.')
            ->and(collect($refused->json('card.items'))->pluck('status')->all())->toContain('conflict')
            ->and(collect($refused->json('card.items'))->flatMap(fn (array $i) => $i['blocks'])->pluck('text')->filter()->all())
            ->toContain('Цей час уже зайнято іншим записом — повернути не можна.')
            ->and(domainState($this->s['tenant']))->toBe($before)
            ->and(planApi($this, 'GET', "agent/plans/{$plan['id']}")->json('data.status'))->toBe('executed');
    });

    it('refuses when the created appointment was changed after the plan', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        confirmPlan($this, $plan)->assertOk();
        $booked = appointmentAt($this->s, '2026-12-06 15:00');
        Seed::db()->table('appointments')->where('id', $booked->id)->update(['version' => (int) $booked->version + 1]);

        $refused = planApi($this, 'POST', "agent/plans/{$plan['id']}/undo")->assertStatus(409)->json();

        expect($refused['undo_reason'])->toBe('conflict')
            ->and(collect($refused['card']['items'])->flatMap(fn (array $i) => $i['blocks'])->pluck('text')->filter()->all())
            ->toContain('Запис уже змінили після дії — повертати не буду.')
            ->and(Seed::db()->table('appointments')->where('id', $booked->id)->value('status'))->toBe('confirmed');
    });

    it('undoes only the last plan of the user within 24 hours', function () {
        sundayWorking($this->s);
        [, $first] = proposeBy($this, planPhrase('book'));
        confirmPlan($this, $first)->assertOk();
        [, $second] = proposeBy($this, planPhrase('cancel_rebook'));
        $second = patchItem($this, $second, 2, 'select', 'client', $this->s['clients']['nadia_s'])->json('data');
        confirmPlan($this, $second)->assertOk();

        planApi($this, 'POST', "agent/plans/{$first['id']}/undo")->assertStatus(409)->assertJsonPath('undo_reason', 'not_last');

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(25));
        planApi($this, 'POST', "agent/plans/{$second['id']}/undo")->assertStatus(409)->assertJsonPath('undo_reason', 'expired');
    });

    it('builds an undo plan for «верни як було» that the master confirms', function () {
        sundayWorking($this->s);
        [, $plan] = proposeBy($this, planPhrase('book'));
        confirmPlan($this, $plan)->assertOk();

        [$turn, $undo] = proposeBy($this, planPhrase('undo'));

        expect($turn['status'])->toBe('completed')
            ->and($undo)->toMatchArray(['origin' => 'undo', 'status' => 'proposed', 'undoes_plan_id' => $plan['id']])
            ->and($undo['card']['title'])->toBe('Повернути як було')
            ->and($undo['card']['actions'])->toMatchArray(['confirm_enabled' => true, 'confirm_label' => 'Відкотити'])
            ->and(cardBlocks($undo['card'], 1, 'lines')[0]['lines'][0])->toBe('Скасувати створений запис: Олена П., нд, 6 грудня, 15:00');

        confirmPlan($this, $undo)->assertOk()->assertJsonPath('data.status', 'executed');
        expect(planApi($this, 'GET', "agent/plans/{$plan['id']}")->json('data.status'))->toBe(PlanStatus::Reverted->value)
            ->and(Seed::db()->table('appointments')->where('client_id', $this->s['clients']['olena_p'])->where('status', 'cancelled')->value('cancel_reason'))->toBe('undo');
    });
});
