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
                'name' => 'Манікюр з покриттям',
                'duration_min' => 60,
                'price_amount' => 50000,
                'price_is_from' => false,
            ]],
            'staff' => [['id' => $this->a['staff'], 'display_name' => 'Олена']],
            'rules' => ['min_lead_minutes' => 0, 'horizon_days' => 60],
            'consent' => ['version' => PublicApi::CONSENT_VERSION],
            'phone' => ['operator_codes' => config('booking.mobile_operator_codes')],
            'turnstile' => ['site_key' => '1x00000000000000000000AA'],
        ]);

    $response->assertSee('<html lang="uk">', false)
        ->assertSee('Запис — Олена Манікюр', false)
        ->assertSee('id="booking"', false)
        ->assertSee('id="consent-text"', false);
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
        ['id' => $first, 'name' => 'Педикюр', 'duration_min' => 90, 'price_amount' => 85000, 'price_is_from' => true],
        ['id' => $this->a['service'], 'name' => 'Манікюр з покриттям', 'duration_min' => 60, 'price_amount' => 50000, 'price_is_from' => false],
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
