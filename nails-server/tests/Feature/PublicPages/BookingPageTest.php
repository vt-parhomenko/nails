<?php

use App\Modules\Booking\Http\Resources\BookingPageBootstrap;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * GET /{slug}/book — сторінка запису v0 (задача 1.1.7, арх. 7.5 «Bootstrap», 11.2–11.4): Blade з bootstrap-JSON
 * острівця, без сесії й cookies, кешується на edge; ізоляція тенантів; сторінка без онлайн-запису.
 * Потік у браузері перевіряє Playwright (tests/e2e/booking.spec.ts).
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    $this->withoutVite();
    $this->a = PublicApi::tenant(['legal_name' => 'ФОП Олена Коваль', 'name' => 'Олена Манікюр']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @return array<string, mixed>|null
 */
function bootstrapOf(TestResponse $response): ?array
{
    $pattern = '#<script type="application/json" id="'.BookingPageBootstrap::ELEMENT_ID.'">(.*?)</script>#s';

    if (preg_match($pattern, (string) $response->getContent(), $match) !== 1) {
        return null;
    }

    /** @var array<string, mixed> */
    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

it('renders the booking page with the island bootstrap', function () {
    $response = $this->get("/{$this->a['slug']}/book")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and(bootstrapOf($response))->toBe([
            'api_url' => "/api/public/v1/{$this->a['slug']}",
            'tenant' => ['name' => 'Олена Манікюр', 'timezone' => 'Europe/Kyiv', 'currency' => 'UAH'],
            'services' => [[
                'id' => $this->a['service'],
                'kind' => 'main',
                'name' => 'Манікюр з покриттям',
                'duration_min' => 60,
                'price_amount' => 50000,
                'price_is_from' => false,
                'addon_ids' => [],
            ]],
            'addons' => [],
            'staff' => [[
                'id' => $this->a['staff'],
                'display_name' => 'Олена',
                'offers' => [['service_id' => $this->a['service'], 'duration_min' => 60, 'price_amount' => 50000, 'regular_price_amount' => null]],
            ]],
            'rules' => ['min_lead_minutes' => 0, 'horizon_days' => 60, 'any_staff' => false],
            'consent' => ['version' => PublicApi::CONSENT_VERSION],
            'phone' => ['operator_codes' => config('booking.mobile_operator_codes')],
            'turnstile' => ['site_key' => '1x00000000000000000000AA'],
        ]);

    $response->assertSee('<html lang="uk">', false)
        ->assertSee('Запис — Олена Манікюр', false)
        ->assertSee('id="booking"', false)
        ->assertSee('id="consent-text"', false);
});

it('describes the page for search engines with the name and the city, escaping them', function () {
    // Зауваження приймання 1.3.5: без meta description Lighthouse SEO сторінки запису — 91.
    expect((string) $this->get("/{$this->a['slug']}/book")->assertOk()->getContent())
        ->toContain('<meta name="description" content="Онлайн-запис до Олена Манікюр: вільні вікна, послуги й ціни. Запис за хвилину без дзвінків.">');

    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['name' => 'Олена "<b>"', 'city' => 'Київ']);

    expect((string) $this->get("/{$this->a['slug']}/book")->assertOk()->getContent())
        ->toContain('<meta name="description" content="Онлайн-запис до Олена &quot;&lt;b&gt;&quot; (Київ): вільні вікна, послуги й ціни. Запис за хвилину без дзвінків.">')
        ->not->toContain('<b>');
});

it('is cacheable on the edge and sets no cookies', function () {
    $response = $this->get("/{$this->a['slug']}/book")->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=3600')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('lists only the services clients can book themselves, in the master\'s order', function () {
    $tenant = $this->a['tenant'];
    Seed::db()->table('services')->where('id', $this->a['service'])->update(['position' => 5]);
    $first = Seed::service($tenant, 90, ['name' => 'Педикюр', 'position' => 1, 'price_amount' => 85000, 'price_is_from' => true]);
    Seed::service($tenant, 15, ['name' => 'Дизайн', 'kind' => 'addon', 'position' => 0]);
    Seed::service($tenant, 60, ['name' => 'Вимкнена', 'is_active' => false]);
    Seed::service($tenant, 60, ['name' => 'Лише майстер', 'is_bookable_online' => false]);
    Seed::service($tenant, 60, ['name' => 'Видалена', 'deleted_at' => '2026-12-01 00:00:00+00']);

    $services = bootstrapOf($this->get("/{$this->a['slug']}/book")->assertOk())['services'] ?? null;

    expect($services)->toBe([
        ['id' => $first, 'kind' => 'main', 'name' => 'Педикюр', 'duration_min' => 90, 'price_amount' => 85000, 'price_is_from' => true, 'addon_ids' => []],
        ['id' => $this->a['service'], 'kind' => 'main', 'name' => 'Манікюр з покриттям', 'duration_min' => 60, 'price_amount' => 50000, 'price_is_from' => false, 'addon_ids' => []],
    ]);
});

it('lists only active masters who accept online bookings', function () {
    $tenant = $this->a['tenant'];
    $second = Seed::staff($tenant, null, ['display_name' => 'Ірина', 'position' => 1]);
    Seed::staff($tenant, null, ['display_name' => 'Не онлайн', 'is_bookable' => false]);
    Seed::staff($tenant, null, ['display_name' => 'Звільнена', 'is_active' => false]);

    $staff = bootstrapOf($this->get("/{$this->a['slug']}/book")->assertOk())['staff'] ?? null;

    expect(array_column((array) $staff, 'display_name'))->toEqualCanonicalizing(['Олена', 'Ірина'])
        ->and(array_column((array) $staff, 'id'))->toContain($second);
});

it('gives every master the prices of the studio with the overrides, the combos with the sum of their items and the online addons (task 1.3.2)', function () {
    $tenant = $this->a['tenant'];
    $mani = $this->a['service'];
    Seed::db()->table('tenants')->where('id', $tenant)->update(['mode' => 'studio']);
    Seed::db()->table('booking_rules')->where('tenant_id', $tenant)->update(['allow_any_staff' => true]);
    $maria = Seed::staff($tenant, null, ['display_name' => 'Марія', 'position' => 1]);
    $pedi = Seed::service($tenant, 90, ['name' => 'Педикюр', 'price_amount' => 80000, 'position' => 1]);
    $combo = Seed::combo($tenant, [$mani, $pedi], 150, ['name' => 'Манікюр + педикюр', 'price_amount' => 117000, 'position' => 2]);
    $french = Seed::addon($tenant, [$mani, $combo], 20, ['name' => 'Френч', 'price_amount' => 15000, 'position' => 3]);
    Seed::addon($tenant, [$mani], 10, ['name' => 'Лише майстер', 'is_bookable_online' => false]);
    Seed::addon($tenant, [$mani], 10, ['name' => 'Вимкнена', 'is_active' => false]);
    Seed::addon($tenant, [], 10, ['name' => 'Ні до чого']);
    // Марія: манікюр дорожчий і довший, педикюр (а отже й комбо) не робить, Френч — своя ціна.
    Seed::staffService($tenant, $maria, $mani, 75, 60000);
    Seed::staffService($tenant, $maria, $pedi, isEnabled: false);
    Seed::staffService($tenant, $maria, $french, null, 20000);

    $bootstrap = bootstrapOf($this->get("/{$this->a['slug']}/book")->assertOk());
    $offer = fn (string $service, int $duration, int $price, ?int $regular = null) => ['service_id' => $service, 'duration_min' => $duration, 'price_amount' => $price, 'regular_price_amount' => $regular];

    expect(array_column((array) $bootstrap['services'], 'addon_ids', 'name'))->toBe(['Манікюр з покриттям' => [$french], 'Педикюр' => [], 'Манікюр + педикюр' => [$french]])
        ->and(array_column((array) $bootstrap['services'], 'kind', 'name'))->toBe(['Манікюр з покриттям' => 'main', 'Педикюр' => 'main', 'Манікюр + педикюр' => 'combo'])
        ->and($bootstrap['addons'])->toBe([['id' => $french, 'name' => 'Френч', 'duration_min' => 20, 'price_amount' => 15000, 'price_is_from' => false]])
        ->and($bootstrap['staff'])->toBe([
            ['id' => $this->a['staff'], 'display_name' => 'Олена', 'offers' => [
                $offer($mani, 60, 50000), $offer($pedi, 90, 80000), $offer($combo, 150, 117000, 130000), $offer($french, 20, 15000),
            ]],
            ['id' => $maria, 'display_name' => 'Марія', 'offers' => [$offer($mani, 75, 60000), $offer($french, 20, 20000)]],
        ])
        ->and($bootstrap['rules']['any_staff'])->toBeTrue();
});

it('offers any free master only in a studio with several masters online and allow_any_staff in the general rules', function (string $case, bool $expected) {
    $tenant = $this->a['tenant'];
    Seed::db()->table('tenants')->where('id', $tenant)->update(['mode' => $case === 'solo' ? 'solo' : 'studio']);
    Seed::db()->table('booking_rules')->where('tenant_id', $tenant)->update(['allow_any_staff' => $case !== 'rules']);

    if ($case !== 'one master') {
        Seed::staff($tenant, null, ['display_name' => 'Марія', 'position' => 1]);
    }

    expect(bootstrapOf($this->get("/{$this->a['slug']}/book")->assertOk())['rules']['any_staff'] ?? null)->toBe($expected);
})->with([
    'studio' => ['studio', true],
    'solo' => ['solo', false],
    'rules' => ['rules', false],
    'one master' => ['one master', false],
]);

it('leaves out the services nobody online performs and the masters who perform none of them', function () {
    $tenant = $this->a['tenant'];
    $orphan = Seed::service($tenant, 30, ['name' => 'Нікому', 'position' => 1]);
    $idle = Seed::staff($tenant, null, ['display_name' => 'Без послуг', 'position' => 1]);
    $offline = Seed::staff($tenant, null, ['display_name' => 'Не онлайн', 'is_bookable' => false, 'position' => 2]);
    Seed::staffService($tenant, $this->a['staff'], $orphan, isEnabled: false);
    Seed::staffService($tenant, $idle, $orphan, isEnabled: false);
    Seed::staffService($tenant, $idle, $this->a['service'], isEnabled: false);

    $bootstrap = bootstrapOf($this->get("/{$this->a['slug']}/book")->assertOk());

    expect(array_column((array) $bootstrap['services'], 'id'))->toBe([$this->a['service']])
        ->and(array_column((array) $bootstrap['staff'], 'id'))->toBe([$this->a['staff']])
        ->and($offline)->not->toBeIn(array_column((array) $bootstrap['staff'], 'id'));

    // Ніхто не виконує жодної послуги — онлайн-запису немає.
    Seed::staffService($tenant, $this->a['staff'], $this->a['service'], isEnabled: false);

    $this->get("/{$this->a['slug']}/book")->assertOk()->assertSee(__('booking_page.unavailable_title'));
});

it('shows only the tenant of the slug', function () {
    $b = PublicApi::tenant(['name' => 'Студія Б']);
    Seed::service($b['tenant'], 30, ['name' => 'Послуга тенанта Б']);

    $response = $this->get("/{$this->a['slug']}/book")->assertOk();
    $bootstrap = bootstrapOf($response);

    expect(array_column((array) ($bootstrap['services'] ?? []), 'id'))->toBe([$this->a['service']])
        ->and(array_column((array) ($bootstrap['staff'] ?? []), 'id'))->toBe([$this->a['staff']]);
    $response->assertDontSee('Послуга тенанта Б')->assertDontSee('Студія Б')->assertDontSee($b['service']);
});

it('embeds the JSON safely inside the script element', function () {
    Seed::db()->table('services')->where('id', $this->a['service'])
        ->update(['name' => '</script><script>alert("x")</script> & \'']);

    $response = $this->get("/{$this->a['slug']}/book")->assertOk();

    expect((string) $response->getContent())->not->toContain('<script>alert')
        ->and(bootstrapOf($response)['services'][0]['name'] ?? null)->toBe('</script><script>alert("x")</script> & \'');
});

it('renders the consent text with the tenant details for the dialog, escaping HTML', function () {
    PublicApi::consent('2026-12-07', "Згода для {{tenant_legal_name}}.\n\n<b>не HTML</b> і [політика]({{tenant_privacy_url}}).\n");
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['legal_name' => 'ФОП <Коваль>']);

    $response = $this->get("/{$this->a['slug']}/book")->assertOk();

    expect(bootstrapOf($response)['consent'] ?? null)->toBe(['version' => '2026-12-07']);
    $response->assertSee('Згода для ФОП &lt;Коваль&gt;.', false)
        ->assertSee('&lt;b&gt;не HTML&lt;/b&gt;', false)
        ->assertSee('href="https://example.ua/'.$this->a['slug'].'/privacy"', false)
        ->assertDontSee('<b>не HTML</b>', false);
});

it('tells to contact the master when online booking is not possible', function (Closure $breakBooking) {
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update([
        'contacts' => json_encode(['phone_public' => '+380671234567', 'instagram_username' => 'olena.nails', 'viber_url' => 'javascript:alert(1)']),
    ]);
    $breakBooking($this->a);

    $response = $this->get("/{$this->a['slug']}/book")->assertOk();

    expect(bootstrapOf($response))->toBeNull();
    $response->assertSee('Онлайн-запис тимчасово недоступний')
        ->assertSee('href="tel:+380671234567"', false)
        ->assertSee('+380 67 123 4567')
        ->assertSee('href="https://instagram.com/olena.nails"', false)
        ->assertDontSee('javascript:alert', false)
        ->assertDontSee('booking/main.tsx', false);
})->with([
    // Параметр типізовано Closure, тож Pest передає замикання як є, не викликаючи його.
    'no consent text' => [fn () => Seed::db()->table('consent_documents')->delete()],
    'no bookable services' => [fn (array $a) => Seed::db()->table('services')->where('tenant_id', $a['tenant'])->update(['is_bookable_online' => false])],
    'no bookable masters' => [fn (array $a) => Seed::db()->table('staff')->where('tenant_id', $a['tenant'])->update(['is_bookable' => false])],
    'no booking rules' => [fn (array $a) => Seed::db()->table('booking_rules')->where('tenant_id', $a['tenant'])->delete()],
]);

it('answers 404 for an unknown or malformed slug without caching it', function (string $path) {
    $response = $this->get($path)->assertNotFound();

    expect((string) $response->headers->get('Cache-Control'))->not->toContain('s-maxage');
})->with([
    'unknown slug' => '/no-such-master/book',
    'reserved slug' => '/api/book',
    'malformed slug' => '/Bad_Slug/book',
]);

it('answers 404 for a suspended tenant', function () {
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['status' => 'suspended']);

    $this->get("/{$this->a['slug']}/book")->assertNotFound();
});
