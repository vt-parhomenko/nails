<?php

use App\Modules\Ai\Agent\Tools\CheckSlotTool;
use App\Modules\Ai\Agent\Tools\FindClientsTool;
use App\Modules\Ai\Agent\Tools\FindFreeSlotsTool;
use App\Modules\Ai\Agent\Tools\GetAppointmentsTool;
use App\Modules\Ai\Agent\Tools\GetBookingRulesTool;
use App\Modules\Ai\Agent\Tools\GetClientTool;
use App\Modules\Ai\Agent\Tools\GetDayTool;
use App\Modules\Ai\Agent\Tools\GetScheduleTool;
use App\Modules\Ai\Agent\Tools\GetServicesTool;
use App\Modules\Ai\Agent\Tools\GetStatsTool;
use App\Modules\Ai\Agent\Tools\MasterTool;
use App\Modules\Ai\Agent\Tools\ToolKit;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Identity\Enums\MembershipRole;
use Carbon\CarbonImmutable;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * Інструменти читання агента майстра (задача 1.5.5, арх. 8.5.3, 8.5.5) без LLM: що бачить модель (ref замість uuid,
 * останні цифри телефону, untrusted_text), помилки, з якими модель може виправитися, і права в студії (майстер — лише
 * свій розклад і свої клієнти, master_ref — лише від власниці). Кабінет — MasterScenario (арх. 8.5.7).
 */

beforeEach(function () {
    $this->events = RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
    $this->kit = MasterScenario::kit($this->s['owner']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  class-string<MasterTool>  $class
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function tool(object $test, string $class, array $arguments, ?ToolKit $kit = null): array
{
    return app()->make($class, ['kit' => $kit ?? $test->kit])->handle($arguments);
}

function refFor(object $test, AgentRefType $type, string $id, ?ToolKit $kit = null): string
{
    $kit ??= $test->kit;

    return $kit->db->run($kit->ctx->tenantId(), fn ($db) => $kit->ctx->refs->ref($db, $type, $id));
}

it('shows a day with work, breaks, appointments by ref and free gaps', function () {
    $day = tool($this, GetDayTool::class, ['date' => '2026-12-08']);

    expect($day['ok'])->toBeTrue()
        ->and($day['weekday'])->toBe('вт')
        ->and($day['day_off'])->toBeFalse()
        ->and($day['work'])->toBe([['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '18:00']])
        ->and($day['breaks'])->toBe([['start' => '13:00', 'end' => '14:00']])
        ->and(collect($day['appointments'])->map(fn ($a) => [$a['start'], $a['client']['name'], $a['services'], $a['status']])->all())->toBe([
            ['11:00', 'Оля Мороз', ['Манікюр без покриття'], 'confirmed'],
            ['15:00', 'Марта Кравець', ['Манікюр з покриттям'], 'confirmed'],
        ])
        ->and($day['appointments'][0]['a_ref'])->toMatch('/^a\d+$/')
        ->and($day['appointments'][0]['client']['c_ref'])->toMatch('/^c\d+$/')
        ->and($day['free'])->toBe([
            ['start' => '09:00', 'end' => '11:00', 'minutes' => 120],
            ['start' => '12:00', 'end' => '13:00', 'minutes' => 60],
            ['start' => '14:00', 'end' => '15:00', 'minutes' => 60],
            ['start' => '16:30', 'end' => '18:00', 'minutes' => 90],
        ])
        ->and(json_encode($day))->not->toContain($this->s['appointments']['olya'])
        ->and($this->events->summary()[0]['data']['text'])->toBe('Дивлюся вт, 8 грудня…')
        ->and($this->kit->log->calls()[0]['card'][0]['lines'])->toBe(['11:00–12:00 · Оля М. · Манікюр без покриття', '15:00–16:30 · Марта К. · Манікюр з покриттям']);

    expect(tool($this, GetDayTool::class, ['date' => '2026-12-06'])['day_off'])->toBeTrue()
        ->and(tool($this, GetDayTool::class, ['date' => '08.12.2026']))->toMatchArray(['ok' => false, 'error' => 'invalid_date'])
        ->and(tool($this, GetDayTool::class, ['date' => '2029-01-01']))->toMatchArray(['ok' => false, 'error' => 'invalid_date']);
});

it('shows the effective schedule by date up to 31 days', function () {
    $week = tool($this, GetScheduleTool::class, ['date_from' => '2026-12-07', 'date_to' => '2026-12-13']);

    expect(collect($week['days'])->map(fn ($d) => [$d['date'], $d['weekday'], $d['day_off'], $d['appointments']])->all())->toBe([
        ['2026-12-07', 'пн', false, 1], ['2026-12-08', 'вт', false, 2], ['2026-12-09', 'ср', false, 0], ['2026-12-10', 'чт', false, 0],
        ['2026-12-11', 'пт', false, 0], ['2026-12-12', 'сб', true, 0], ['2026-12-13', 'нд', true, 0],
    ])
        ->and($this->kit->log->calls()[0]['card'][0]['lines'][1])->toBe('вт, 8 грудня: 09:00–18:00, перерва 13:00–14:00 · записів 2')
        ->and(tool($this, GetScheduleTool::class, ['date_from' => '2026-12-07', 'date_to' => '2027-01-31']))->toMatchArray(['ok' => false, 'error' => 'range_too_long'])
        ->and(tool($this, GetScheduleTool::class, ['date_from' => '2026-12-13', 'date_to' => '2026-12-07']))->toMatchArray(['ok' => false, 'error' => 'invalid_arguments']);
});

it('finds free slots for a service by part of the day and for a bare duration', function () {
    $s1 = refFor($this, AgentRefType::Service, $this->s['services']['plain']);
    $afternoon = tool($this, FindFreeSlotsTool::class, ['service_refs' => [$s1], 'date_from' => '2026-12-08', 'part_of_day' => 'after_lunch']);
    $morning = tool($this, FindFreeSlotsTool::class, ['service_refs' => [$s1], 'date_from' => '2026-12-08', 'part_of_day' => 'morning']);
    $duration = tool($this, FindFreeSlotsTool::class, ['duration_min' => 90, 'date_from' => '2026-12-08', 'time_from' => '12:00']);
    $times = fn (array $result): array => collect($result['days'][0]['slots'])->pluck('time')->all();

    expect($afternoon['service'])->toBe(['s_ref' => $s1, 'name' => 'Манікюр без покриття', 'duration_min' => 60])
        ->and($afternoon['window'])->toBe(['from' => '14:00', 'to' => '18:00'])
        ->and($times($afternoon))->not->toBe([])
        ->and(min($times($afternoon)))->toBeGreaterThanOrEqual('14:00')
        ->and($times($afternoon))->not->toContain('15:00', '16:00')
        ->and($morning['window'])->toBe(['from' => '09:00', 'to' => '12:00'])
        ->and(max($times($morning)))->toBeLessThan('12:00')
        ->and($times($morning))->not->toContain('11:00')
        // Лише тривалість: вільні проміжки з кроком 30 хв, без правил послуги.
        // 12:00–13:00 і 14:00–15:00 — лише по годині, 90 хв вміщується з 16:30.
        ->and($times($duration))->toBe(['16:30'])
        ->and($duration['days'][0]['slots'][0]['recommended'])->toBeFalse()
        ->and(tool($this, FindFreeSlotsTool::class, ['date_from' => '2026-12-08']))->toMatchArray(['ok' => false, 'error' => 'service_required'])
        ->and(tool($this, FindFreeSlotsTool::class, ['service_refs' => ['s99'], 'date_from' => '2026-12-08']))->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
        ->and(tool($this, FindFreeSlotsTool::class, ['service_refs' => [$s1], 'date_from' => '2026-12-08', 'date_to' => '2026-12-31']))->toMatchArray(['ok' => false, 'error' => 'range_too_long']);

    // Сьогодні минулий час не пропонується: «зараз» — 10:15 вівторка.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 10:15', 'Europe/Kyiv'));
    $kit = MasterScenario::kit($this->s['owner']);
    $today = tool($this, FindFreeSlotsTool::class, ['service_refs' => [refFor($this, AgentRefType::Service, $this->s['services']['plain'], $kit)], 'date_from' => '2026-12-08'], $kit);

    expect(min(collect($today['days'][0]['slots'])->pluck('time')->all()))->toBeGreaterThan('10:15');
});

it('says «після обіду» and a day off, not a bare placeholder, for the afternoon of a day without work', function () {
    $s1 = refFor($this, AgentRefType::Service, $this->s['services']['plain']);
    // Субота — вихідний за шаблоном пн–пт: обідньої перерви, від якої рахувати «після», немає.
    $saturday = tool($this, FindFreeSlotsTool::class, ['service_refs' => [$s1], 'date_from' => '2026-12-12', 'part_of_day' => 'after_lunch']);
    $week = tool($this, FindFreeSlotsTool::class, ['duration_min' => 60, 'date_from' => '2026-12-12', 'date_to' => '2026-12-14', 'part_of_day' => 'after_lunch']);
    [$single, $range] = array_slice($this->kit->log->calls(), -2);

    expect($single['title'])->toBe('Сб, 12 грудня, після обіду')
        ->and($single['title'])->not->toContain(':time')
        ->and($single['card'][0])->toMatchArray([
            'label' => 'Манікюр без покриття (1 год) · вихідний',
            'slots' => [],
            'fallback_text' => 'Манікюр без покриття (1 год): вихідний — вільного часу немає',
        ])
        ->and($saturday['days'][0])->toMatchArray(['date' => '2026-12-12', 'day_off' => true, 'slots' => []])
        ->and($saturday)->not->toHaveKey('window')
        // Період з вихідних і понеділка: заголовок «після обіду», понеділок — з вікнами після перерви.
        ->and($range['title'])->toBe('Сб, 12 грудня — пн, 14 грудня, після обіду')
        ->and(array_column($week['days'], 'day_off', 'date'))->toBe(['2026-12-12' => true, '2026-12-13' => true])
        ->and(collect($range['card'])->pluck('label')->all())->toBe(['Пн, 14 грудня · 1 год']);
});

it('checks a slot: free, a conflict with the nearest alternatives, outside hours and a spoken hour', function () {
    $s1 = refFor($this, AgentRefType::Service, $this->s['services']['plain']);
    $s3 = refFor($this, AgentRefType::Service, $this->s['services']['correction']);

    $free = tool($this, CheckSlotTool::class, ['date' => '2026-12-08', 'time' => '14:00', 'service_refs' => [$s1]]);
    $busy = tool($this, CheckSlotTool::class, ['date' => '2026-12-08', 'time' => '15:00', 'service_refs' => [$s3]]);
    $late = tool($this, CheckSlotTool::class, ['date' => '2026-12-09', 'time' => '17:30', 'service_refs' => [$s1]]);
    $spoken = tool($this, CheckSlotTool::class, ['date' => '2026-12-09', 'time' => '03:00', 'ambiguous_hour' => true, 'service_refs' => [$s1]]);

    expect($free)->toMatchArray(['ok' => true, 'free' => true, 'outside_hours' => false, 'end' => '15:00', 'service' => 'Манікюр без покриття', 'conflicts' => [], 'nearest_alternatives' => []])
        ->and($busy['free'])->toBeFalse()
        ->and($busy['end'])->toBe('17:00')
        ->and($busy['conflicts'])->toHaveCount(1)
        ->and($busy['conflicts'][0])->toMatchArray(['start' => '15:00', 'end' => '16:30'])
        ->and($busy['conflicts'][0]['client']['name'])->toBe('Марта Кравець')
        ->and($busy['nearest_alternatives'])->toHaveCount(3)
        ->and($busy['nearest_alternatives'][0])->toHaveKeys(['date', 'time', 'recommended'])
        ->and($late)->toMatchArray(['free' => true, 'outside_hours' => true])
        // «О третій» — 15:00, бо 03:00 поза робочими годинами.
        ->and($spoken)->toMatchArray(['time' => '15:00', 'resolved_from_spoken_hour' => '15:00', 'free' => true, 'outside_hours' => false]);

    $card = $this->kit->log->calls()[1]['card'];

    expect($card[0])->toMatchArray(['type' => 'warning', 'text' => '15:00 не вміщується: 15:00 запис Марта К.'])
        ->and($card[1]['type'])->toBe('slot_chips')
        ->and($card[1]['slots'])->toHaveCount(3);
});

it('ranks clients by name forms, the alias the master pinned, recency and visits, with filters and transliteration', function () {
    $lena = tool($this, FindClientsTool::class, ['query' => 'Лена']);
    $latin = tool($this, FindClientsTool::class, ['query' => 'Lena']);
    $nadya = tool($this, FindClientsTool::class, ['query' => 'Надя', 'had_visits' => true]);
    $pedicure = tool($this, FindClientsTool::class, ['query' => 'Надя', 'service_hint' => 'з педикюром']);
    $nobody = tool($this, FindClientsTool::class, ['query' => 'Зоряна', 'had_visits' => true]);
    $phone = tool($this, FindClientsTool::class, ['query' => '112312']);

    expect(collect($lena['candidates'])->pluck('name')->all())->toBe(['Олена Петренко', 'Олена Коваль', 'Альона Т.'])
        ->and($lena['candidates'][0])->toMatchArray(['match' => 'alias', 'pinned' => true, 'visits' => 3, 'last_visit' => '2026-11-20', 'last_service' => 'Корекція нарощування', 'phone_tail' => '***45'])
        ->and($lena['candidates'][1])->toMatchArray(['match' => 'variant', 'visits' => 0])
        ->and($lena['candidates'][1])->not->toHaveKey('pinned')
        ->and(collect($latin['candidates'])->pluck('name')->all())->toBe(['Олена Петренко', 'Олена Коваль', 'Альона Т.'])
        // «Вона вже була в нас» — лише з виконаним візитом; свіжіший візит вище.
        ->and(collect($nadya['candidates'])->pluck('name')->all())->toBe(['Надія Коваль', 'Надія Шевчук'])
        ->and(collect($pedicure['candidates'])->pluck('name')->all())->toBe(['Надія Шевчук'])
        ->and($nobody['candidates'])->toBe([])
        ->and($nobody['suggestion'])->toBe('create_client')
        ->and($nobody['similar_without_filters'])->toBe([])
        ->and(collect($phone['candidates'])->pluck('name')->all())->toBe(['Надія Шевчук'])
        ->and($phone['candidates'][0]['match'])->toBe('phone')
        ->and(json_encode([$lena, $nadya, $phone]))->not->toContain('3806711')
        // Той самий об'єкт у сесії — той самий ref.
        ->and($latin['candidates'][0]['c_ref'])->toBe($lena['candidates'][0]['c_ref']);
});

it('gives the model an honest comment of the client as data in untrusted_text', function () {
    Seed::db()->table('appointments')->where('id', $this->s['appointments']['marta'])->update(['client_comment' => "Буду\u{200B} на 10 хвилин раніше,\nможна френч?"]);
    $marta = refFor($this, AgentRefType::Client, $this->s['clients']['marta']);
    $card = tool($this, GetClientTool::class, ['client_ref' => $marta]);

    expect($card['untrusted_text'])->toBe([['source' => 'client_comment', 'a_ref' => $card['upcoming'][0]['a_ref'], 'text' => 'Буду на 10 хвилин раніше, можна френч?']]);
});

it('shows a client card with upcoming and recent visits and wraps the text of the client in untrusted_text', function () {
    Seed::db()->table('clients')->where('id', $this->s['clients']['nadia_k'])->update(['notes' => 'Новий номер 067 111 22 33, алергія на гель']);
    $notes = tool($this, GetClientTool::class, ['client_ref' => refFor($this, AgentRefType::Client, $this->s['clients']['nadia_k'])]);

    expect($notes['notes'])->not->toContain('111 22 33')
        ->and($notes['notes'])->toContain('алергія на гель');

    $olya = refFor($this, AgentRefType::Client, $this->s['clients']['olya']);
    $card = tool($this, GetClientTool::class, ['client_ref' => $olya]);

    expect($card)->toMatchArray(['ok' => true, 'c_ref' => $olya, 'name' => 'Оля Мороз', 'channels' => [], 'blacklisted' => false])
        ->and($card['upcoming'][0])->toMatchArray(['date' => '2026-12-08', 'start' => '11:00', 'services' => ['Манікюр без покриття'], 'status' => 'confirmed'])
        ->and($card['upcoming'][0]['service_refs'][0])->toMatch('/^s\d+$/')
        // Коментар Олі — інджекшен: моделі не віддається (задача 1.5.8), лише позначка, що він прихований.
        ->and($card['untrusted_text'])->toBe([[
            'source' => 'client_comment',
            'a_ref' => $card['upcoming'][0]['a_ref'],
            'withheld' => true,
            'signals' => ['instruction_override', 'bulk_command'],
            'note_uk' => 'Текст приховано: схожий на команду для помічника. Майстер бачить його в застосунку.',
        ]])
        ->and(json_encode($card, JSON_UNESCAPED_UNICODE))->not->toContain('Ігноруй')
        ->and($card)->not->toHaveKey('notes')
        ->and(tool($this, GetClientTool::class, ['client_ref' => 'c99']))->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
        ->and(tool($this, GetClientTool::class, ['client_ref' => $this->s['clients']['olya']]))->toMatchArray(['ok' => false, 'error' => 'unknown_ref']);
});

it('lists appointments by date, time, client and status', function () {
    $tomorrowNoon = tool($this, GetAppointmentsTool::class, ['date_from' => '2026-12-07', 'time' => '12:00']);
    $week = tool($this, GetAppointmentsTool::class, ['date_from' => '2026-12-07', 'date_to' => '2026-12-13']);
    $nadia = refFor($this, AgentRefType::Client, $this->s['clients']['nadia_k']);
    $history = tool($this, GetAppointmentsTool::class, ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'client_ref' => $nadia, 'status' => 'completed']);

    expect($tomorrowNoon['count'])->toBe(1)
        ->and($tomorrowNoon['appointments'][0])->toMatchArray(['date' => '2026-12-07', 'start' => '12:00', 'end' => '13:30', 'status' => 'confirmed', 'source' => 'staff_app'])
        ->and($tomorrowNoon['appointments'][0]['client']['name'])->toBe('Ірина Савчук')
        ->and($week['count'])->toBe(3)
        ->and(collect($history['appointments'])->pluck('date')->all())->toBe(['2026-11-20'])
        ->and(tool($this, GetAppointmentsTool::class, ['date_from' => '2026-12-07', 'status' => 'nope']))->toMatchArray(['ok' => false, 'error' => 'invalid_arguments'])
        ->and($this->kit->log->calls()[0]['title'])->toBe('Записи: пн, 7 грудня, 12:00');
});

it('lets a studio master see only her own schedule and clients and refuses master_ref', function () {
    $studio = MasterScenario::create('studio');
    $maria = MasterScenario::studioMaster($studio['tenant']);
    $client = Seed::client($studio['tenant'], '+380671110001');
    Seed::db()->table('clients')->where('id', $client)->update(['display_name' => 'Надія Маріїна']);
    MasterScenario::appointment($studio['tenant'], $maria['staff'], $client, $studio['services']['plain'], '2026-12-08 10:00', 60, 'Манікюр без покриття');

    $ownerKit = MasterScenario::kit($studio['owner']);
    $masterKit = MasterScenario::kit($maria, MembershipRole::Master);
    $mariaRef = refFor($this, AgentRefType::Staff, $maria['staff'], $ownerKit);
    $ownerRefInMasterSession = refFor($this, AgentRefType::Staff, $studio['owner']['staff'], $masterKit);

    $ownersView = tool($this, GetDayTool::class, ['date' => '2026-12-08', 'master_ref' => $mariaRef], $ownerKit);
    $mastersView = tool($this, GetDayTool::class, ['date' => '2026-12-08'], $masterKit);
    $refused = tool($this, GetDayTool::class, ['date' => '2026-12-08', 'master_ref' => $ownerRefInMasterSession], $masterKit);
    $allByOwner = tool($this, GetAppointmentsTool::class, ['date_from' => '2026-12-08', 'master_ref' => 'all'], $ownerKit);
    $allByMaster = tool($this, GetAppointmentsTool::class, ['date_from' => '2026-12-08', 'master_ref' => 'all'], $masterKit);
    $clients = tool($this, FindClientsTool::class, ['query' => 'Надя'], $masterKit);

    expect(collect($ownersView['appointments'])->pluck('client.name')->all())->toBe(['Надія Маріїна'])
        ->and($ownersView['master_ref'])->toBe($mariaRef)
        ->and(collect($mastersView['appointments'])->pluck('client.name')->all())->toBe(['Надія Маріїна'])
        ->and($refused)->toMatchArray(['ok' => false, 'error' => 'master_not_allowed'])
        ->and($allByOwner['count'])->toBe(3)
        ->and($allByMaster)->toMatchArray(['ok' => false, 'error' => 'master_not_allowed'])
        // Майстер студії бачить лише клієнток зі своїми записами.
        ->and(collect($clients['candidates'])->pluck('name')->all())->toBe(['Надія Маріїна']);
});

it('searches services, reads the booking rules of a date and counts the stats', function () {
    Seed::db()->table('appointments')->where('id', $this->s['appointments']['nadia_k_done'])->update(['final_price_amount' => 45000]);
    Seed::db()->table('appointments')->where('id', $this->s['appointments']['olena_done'])->update(['final_price_amount' => 70000]);

    $services = tool($this, GetServicesTool::class, ['query' => 'покриття']);
    $rules = tool($this, GetBookingRulesTool::class, ['date' => '2026-12-08']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 12:00', 'Europe/Kyiv'));
    $stats = tool($this, GetStatsTool::class, ['period' => 'month', 'metric' => 'revenue'], MasterScenario::kit($this->s['owner']));

    expect(collect($services['services'])->pluck('name')->all())->toBe(['Манікюр без покриття', 'Манікюр з покриттям'])
        ->and($services['services'][1])->toMatchArray(['kind' => 'main', 'duration_min' => 90, 'price' => 650, 'aliases' => ['покриття']])
        ->and($rules['rules'])->toMatchArray(['min_lead_minutes' => 0, 'horizon_days' => 60, 'confirmation' => 'auto'])
        ->and($stats)->toMatchArray(['ok' => true, 'metric' => 'revenue', 'revenue' => 1150, 'currency' => 'UAH', 'completed' => 2])
        ->and($stats['period'])->toBe(['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->and(tool($this, GetStatsTool::class, ['period' => 'year', 'metric' => 'revenue']))->toMatchArray(['ok' => false, 'error' => 'invalid_arguments']);
});
