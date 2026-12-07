<?php

use App\Modules\Booking\Http\Resources\ManagePageBootstrap;
use App\Platform\Http\Middleware\ProtectSecretUrl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * GET /b/{code} — сторінка керування записом за посиланням (задача 1.3.3, арх. 11.3, 11.5): Blade з bootstrap-JSON
 * острівця (сам запис, адреса API, горизонт), без сесії й cookies, не кешується, не індексується й не передає адресу
 * в Referer. API — tests/Feature/PublicApi/ManageAppointmentTest.php, потік у браузері — tests/e2e/manage.spec.ts.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->withoutVite();
    $this->a = PublicApi::tenant(['mode' => 'studio'], ['horizon_days' => 45]);
    $response = $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a))
        ->assertCreated();
    $this->code = Str::afterLast((string) $response->json('data.manage_url'), '/b/');
    $this->flushHeaders();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @return array<string, mixed>|null
 */
function manageBootstrapOf(TestResponse $response): ?array
{
    $pattern = '#<script type="application/json" id="'.ManagePageBootstrap::ELEMENT_ID.'">(.*?)</script>#s';

    if (preg_match($pattern, (string) $response->getContent(), $match) !== 1) {
        return null;
    }

    /** @var array<string, mixed> */
    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

function expectPrivatePage(TestResponse $response): void
{
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe(ProtectSecretUrl::ROBOTS)
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
}

it('renders the manage page with the appointment in the island bootstrap', function () {
    $response = $this->get("/b/{$this->code}")->assertOk();
    $boot = manageBootstrapOf($response);

    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and($boot)->not->toBeNull()
        ->and($boot['api_url'] ?? null)->toBe("/api/public/v1/b/{$this->code}")
        ->and($boot['rules'] ?? null)->toBe(['horizon_days' => 45])
        // Той самий запис, що й GET /api/public/v1/b/{code}.
        ->and($boot['appointment'] ?? null)->toBe($this->getJson("/api/public/v1/b/{$this->code}")->json('data'))
        ->and($boot['appointment']['show_staff'] ?? null)->toBeTrue()
        ->and($response->getContent())
        ->toContain('<meta name="robots" content="noindex, nofollow">')
        ->toContain('<meta name="referrer" content="no-referrer">')
        ->toContain('Ваш запис — Олена Манікюр')
        // Ні імені, ні телефону клієнта.
        ->not->toContain('Ірина')->not->toContain('671234567');
    expectPrivatePage($response);
});

it('embeds the bootstrap safely', function () {
    Seed::db()->table('appointment_items')->update(['name_snapshot' => 'Манікюр </script><script>alert(1)</script>']);

    $response = $this->get("/b/{$this->code}")->assertOk();

    expect($response->getContent())->not->toContain('<script>alert(1)')
        ->and(manageBootstrapOf($response)['appointment']['service']['name'] ?? null)->toBe('Манікюр </script><script>alert(1)</script>');
});

it('answers 404 for an unknown or expired link, still private', function () {
    expectPrivatePage($this->get('/b/'.Str::random(12))->assertNotFound());

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 00:00', PublicApi::TZ));
    expectPrivatePage($this->get("/b/{$this->code}")->assertNotFound());

    // Не той формат — маршрут не збігається, до БД запит не доходить.
    $this->get('/b/short')->assertNotFound();
});

it('shows a cancelled appointment too, so the client sees what happened', function () {
    $this->postJson("/api/public/v1/b/{$this->code}/cancel")->assertOk();

    expect(manageBootstrapOf($this->get("/b/{$this->code}")->assertOk())['appointment'] ?? null)
        ->toMatchArray(['status' => 'cancelled', 'can_cancel' => false, 'can_reschedule' => false]);
});
