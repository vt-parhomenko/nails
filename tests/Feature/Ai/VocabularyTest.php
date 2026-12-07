<?php

use App\Modules\Ai\Support\VocabularyBuilder;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Clients\Actions\SeedNameVariants;
use App\Modules\Clients\Events\ClientsChanged;
use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;
use Tests\TestCase;

/*
 * Словник розпізнавання мовлення (задача 1.5.3, арх. 8.3): VocabularyBuilder збирає keyterms тенанта у видимості
 * учасника — розмовні назви клієнтів, імена клієнтів за близькістю записів (за 12 місяців чи майбутні, або створені за
 * цей час), послуги з назвами й синонімами довідника, доменний список, розмовні форми імен, прізвища; ≤ 500 термінів по
 * ≤ 50 символів; кеш скидають ClientsChanged, ServicesChanged і AppointmentChanged. GET /api/v1/agent/vocabulary віддає
 * той самий список (майстру студії — лише своїх клієнтів).
 *
 * Час БД (created_at, now()) не підкоряється setTestNow, тож усі дати тут — відносно справжнього «зараз».
 */

beforeEach(function () {
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Марія');
    $this->tenant = $this->owner['tenant'];
    $this->now = CarbonImmutable::now();
    app(SeedNameVariants::class)->handle(Seed::db(), [
        'Олена' => ['Лена', 'Альона', 'Льона'],
        'Надія' => ['Надя', 'Надюша'],
        'Світлана' => ['Світа', 'Свєта', 'Лана'],
    ]);
});

/**
 * Клієнт із явним created_at (за замовчуванням — три роки тому, щоб лише записи вирішували, чи він у словнику).
 *
 * @param  array<string, mixed>  $attributes
 */
function vocabularyClient(object $test, string $name, ?CarbonImmutable $createdAt = null, array $attributes = []): string
{
    $id = (string) Str::uuid7();
    Seed::db()->table('clients')->insert([
        'id' => $id,
        'tenant_id' => $test->tenant,
        'display_name' => $name,
        'created_at' => ($createdAt ?? $test->now->subYears(3))->toIso8601String(),
        ...$attributes,
    ]);

    return $id;
}

function vocabularyAppointment(object $test, string $clientId, CarbonImmutable $start, ?string $staffId = null, string $status = 'confirmed'): void
{
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->tenant, $staffId ?? $test->owner['staff'], $clientId, $start->toIso8601String(), $start->addHour()->toIso8601String(), ['status' => $status],
    ));
}

function vocabularyOwner(object $test): Member
{
    return new Member($test->owner['membership'], $test->tenant, $test->owner['user'], MembershipRole::Owner, $test->owner['staff']);
}

function vocabularyApi(TestCase $test, string $userId): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken(MasterApi::token($userId, $test->tenant))->getJson('/api/v1/agent/vocabulary');
}

/** Клієнти й послуги «звичайного» тенанта: хто має потрапити в словник, хто ні. */
function vocabularyFixture(object $test): void
{
    $svitlana = vocabularyClient($test, 'Світлана');
    vocabularyAppointment($test, $svitlana, $test->now->subHours(2), status: 'completed');
    Seed::db()->table('client_aliases')->insert(['tenant_id' => $test->tenant, 'client_id' => $svitlana, 'alias_normalized' => 'светік', 'source' => 'staff_choice', 'uses' => 3]);
    vocabularyAppointment($test, vocabularyClient($test, 'Олена Петрук'), $test->now->addHours(22));
    vocabularyClient($test, 'Мілана Нова', $test->now->subDays(2));
    vocabularyAppointment($test, vocabularyClient($test, 'Надія Коваль'), $test->now->subMonths(3), status: 'completed');
    // Поза словником: останній запис 14 місяців тому; склеєний; стертий.
    vocabularyAppointment($test, vocabularyClient($test, 'Оксана Давня'), $test->now->subMonths(14), status: 'completed');
    $kept = vocabularyClient($test, 'Злата Основна');
    vocabularyAppointment($test, vocabularyClient($test, 'Злита Клієнтка', attributes: ['merged_into_id' => $kept]), $test->now->addDays(3));
    vocabularyAppointment($test, vocabularyClient($test, 'Стерта Клієнтка', attributes: ['erased_at' => $test->now->subDay()->toIso8601String()]), $test->now->addDays(4));

    $catalog = Seed::catalog();
    Seed::db()->table('catalog_services')->where('id', $catalog['service'])->update(['synonyms' => '{"манікюрчик"}']);
    $manicure = Seed::service($test->tenant, 60, ['name' => 'Манікюр', 'position' => 0, 'catalog_service_id' => $catalog['service'], 'catalog_category_id' => $catalog['category']]);
    Seed::db()->table('service_aliases')->insert(['tenant_id' => $test->tenant, 'service_id' => $manicure, 'alias_normalized' => 'манік']);
    Seed::service($test->tenant, 90, ['name' => 'Педикюр', 'position' => 1]);
    Seed::service($test->tenant, 30, ['name' => 'Старе зняття', 'position' => 2, 'is_active' => false]);
}

it('orders the vocabulary: aliases, names by the nearest appointment, services, domain terms, name forms, surnames', function () {
    vocabularyFixture($this);

    $terms = app(VocabularyBuilder::class)->build(vocabularyOwner($this), $this->now);
    $domain = array_values(array_filter(VocabularyBuilder::domainTerms(), fn (string $term): bool => ! in_array(mb_strtolower($term), ['манікюр', 'педикюр', 'манік'], true)));
    $forms = array_slice($terms, 8 + count($domain), 8);

    expect(array_slice($terms, 0, 8))->toBe(['Светік', 'Світлана', 'Олена', 'Надія', 'Манікюр', 'манік', 'манікюрчик', 'Педикюр'])
        ->and(array_slice($terms, 8, count($domain)))->toBe($domain)
        ->and($forms)->toEqualCanonicalizing(['Лана', 'Света', 'Світа', 'Лена', 'Альона', 'Льона', 'Надя', 'Надюша'])
        // По колу: перша форма кожного імені раніше за другу будь-якого.
        ->and(array_map(fn (string $form): string => match (true) {
            in_array($form, ['Лана', 'Света', 'Світа'], true) => 'Світлана',
            in_array($form, ['Лена', 'Альона', 'Льона'], true) => 'Олена',
            default => 'Надія',
        }, array_slice($forms, 0, 3)))->toBe(['Світлана', 'Олена', 'Надія'])
        ->and(array_slice($terms, 16 + count($domain)))->toBe(['Петрук', 'Мілана', 'Нова', 'Коваль'])
        ->and($terms)->not->toContain('Оксана', 'Давня', 'Злита', 'Стерта', 'Старе зняття');
});

it('keeps at most 500 terms of up to 50 characters however big the tenant is', function () {
    $letters = mb_str_split('абвгґдежзиіїйклмнопрстуфхцчшщюя');

    foreach (range(0, 399) as $i) {
        $word = $letters[intdiv($i, 31)].$letters[$i % 31];
        vocabularyAppointment($this, vocabularyClient($this, "Клієнт{$word}а Прізвищ{$word}енко"), $this->now->addHours($i + 1));
    }

    $long = Seed::service($this->tenant, 60, ['name' => str_repeat('Довга назва послуги ', 4)]);
    Seed::db()->table('service_aliases')->insert(['tenant_id' => $this->tenant, 'service_id' => $long, 'alias_normalized' => trim(str_repeat('дуже довга розмовна назва ', 2))]);

    $terms = app(VocabularyBuilder::class)->build(vocabularyOwner($this), $this->now);

    expect($terms)->toHaveCount(500)
        ->and(max(array_map('mb_strlen', $terms)))->toBeLessThanOrEqual(50)
        ->and(count(array_unique(array_map('mb_strtolower', $terms))))->toBe(500)
        ->and($terms)->not->toContain(trim(str_repeat('Довга назва послуги ', 4)));

    config(['ai.stt.max_keyterms' => 20, 'ai.vocabulary.max_clients' => 5]);
    $small = app(VocabularyBuilder::class)->build(vocabularyOwner($this), $this->now);

    expect($small)->toHaveCount(20)
        ->and(array_filter($small, fn (string $term): bool => str_starts_with($term, 'Прізвищ')))->toBe([]);
});

it('caches the vocabulary until clients, services or appointments change', function () {
    vocabularyFixture($this);
    $owner = vocabularyOwner($this);
    $builder = app(VocabularyBuilder::class);

    expect($builder->for($owner))->toContain('Олена')->not->toContain('Ярина');

    $yaryna = vocabularyClient($this, 'Ярина');
    vocabularyAppointment($this, $yaryna, $this->now->addDay());
    expect($builder->for($owner))->not->toContain('Ярина');

    event(new ClientsChanged($this->tenant, [$yaryna]));
    expect($builder->for($owner))->toContain('Ярина');

    Seed::service($this->tenant, 45, ['name' => 'Нарощування']);
    expect($builder->for($owner))->not->toContain('Нарощування');
    event(new ServicesChanged($this->tenant, 'slug', []));
    expect($builder->for($owner))->toContain('Нарощування');

    vocabularyAppointment($this, vocabularyClient($this, 'Богдана'), $this->now->addDays(2));
    expect($builder->for($owner))->not->toContain('Богдана');
    event(new AppointmentChanged($this->tenant, (string) Str::uuid7(), AppointmentEventType::Created, ActorKind::Staff, [$this->owner['staff']], []));
    expect($builder->for($owner))->toContain('Богдана');

    // Інший тенант не скидає чужого словника.
    $stale = vocabularyClient($this, 'Устина');
    vocabularyAppointment($this, $stale, $this->now->addDays(5));
    event(new ClientsChanged(MasterApi::member('owner')['tenant'], []));
    expect($builder->for($owner))->not->toContain('Устина');
});

it('rebuilds the vocabulary after a client is created through the API', function () {
    $owner = vocabularyOwner($this);
    app(VocabularyBuilder::class)->for($owner);

    app('auth')->forgetGuards();
    $this->withToken(MasterApi::token($this->owner['user'], $this->tenant))
        ->postJson('/api/v1/clients', ['display_name' => 'Віолетта Нова', 'phone' => '0671112233'])
        ->assertCreated();

    expect(app(VocabularyBuilder::class)->for($owner))->toContain('Віолетта', 'Нова');
});

it('serves the vocabulary to the app: all clients to the owner, own clients to a studio master', function () {
    vocabularyFixture($this);
    $yaryna = vocabularyClient($this, 'Ярина Майстрова');
    vocabularyAppointment($this, $yaryna, $this->now->addDay(), staffId: $this->master['staff']);

    $owner = vocabularyApi($this, $this->owner['user'])->assertOk()->json('data.terms');
    $master = vocabularyApi($this, $this->master['user'])->assertOk()->json('data.terms');

    expect($owner)->toContain('Олена', 'Ярина', 'Майстрова', 'Манікюр', 'гель-лак')
        ->and(count($owner))->toBeLessThanOrEqual(500)
        ->and($master)->toContain('Ярина', 'Майстрова', 'Манікюр', 'гель-лак')
        ->and($master)->not->toContain('Олена', 'Світлана', 'Светік', 'Петрук');

    app('auth')->forgetGuards();
    $this->flushHeaders();
    $this->getJson('/api/v1/agent/vocabulary')->assertUnauthorized();
});
