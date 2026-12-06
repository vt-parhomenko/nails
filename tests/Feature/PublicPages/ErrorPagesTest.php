<?php

use App\Platform\Http\Middleware\ProtectSecretUrl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Сторінки помилок публічних адрес (зауваження приймання 1.3; загальний критерій 4 плану): невідомий slug, призупинений
 * тенант, невідомий чи прострочений код посилання керування записом, ліміт запитів і збій віддають українську сторінку
 * з resources/views/errors (тексти — resources/lang/uk/errors.php), а не стандартну англійську сторінку Laravel.
 * Без даних із запиту, не індексуються; API й далі відповідає problem+json.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    $this->withoutVite();
    $this->a = PublicApi::tenant();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function expectUkrainianErrorPage(TestResponse $response, string $title): void
{
    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and((string) $response->getContent())
        ->toContain('<html lang="uk">')
        ->toContain('<meta name="robots" content="noindex, nofollow">')
        ->toContain("<title>{$title}</title>")
        ->not->toContain('Not Found')->not->toContain('Too Many Requests')->not->toContain('Server Error')
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
}

it('answers an unknown slug, its booking page and a suspended tenant with a Ukrainian 404 page', function () {
    expectUkrainianErrorPage($this->get('/no-such-master')->assertNotFound(), 'Сторінку не знайдено');
    expectUkrainianErrorPage($this->get('/no-such-master/book')->assertNotFound(), 'Сторінку не знайдено');

    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['status' => 'suspended']);
    $response = $this->get("/{$this->a['slug']}")->assertNotFound();

    expectUkrainianErrorPage($response, 'Сторінку не знайдено');
    expect($response->getContent())->not->toContain($this->a['slug'])
        // 404 не кешується на edge (cache.headers — після tenant.slug).
        ->and($response->headers->get('Cache-Control'))->not->toContain('s-maxage');
});

it('answers an unknown or expired manage link with a Ukrainian page that keeps the link private', function () {
    PublicApi::fakeTurnstile();
    $booked = $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a))
        ->assertCreated();
    $code = Str::afterLast((string) $booked->json('data.manage_url'), '/b/');
    $this->flushHeaders();

    $unknown = $this->get('/b/'.str_repeat('A', strlen($code)))->assertNotFound();
    // Код діє до кінця візиту + 7 днів.
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::TUESDAY.' 12:00', PublicApi::TZ)->addDays(8));
    $expired = $this->get("/b/{$code}")->assertNotFound();

    foreach ([$unknown, $expired] as $response) {
        expectUkrainianErrorPage($response, 'Посилання на запис недійсне');
        expect($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($response->headers->get('X-Robots-Tag'))->toBe(ProtectSecretUrl::ROBOTS)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->getContent())->not->toContain($code);
    }
});

it('answers the rate limit of manage links with a Ukrainian 429 page', function () {
    config(['api.public.manage_per_minute' => 1]);
    $code = str_repeat('B', 12);

    $this->get("/b/{$code}")->assertNotFound();
    $response = $this->get("/b/{$code}")->assertStatus(429);

    expectUkrainianErrorPage($response, 'Забагато запитів');
    expect($response->headers->has('Retry-After'))->toBeTrue();
});

it('answers a server error with a Ukrainian page without details', function () {
    config(['app.debug' => false]);
    Route::middleware('public')->get('/__error-page-test', fn () => throw new RuntimeException('secret detail'));

    $response = $this->get('/__error-page-test')->assertStatus(500);

    expectUkrainianErrorPage($response, 'Щось пішло не так');
    expect($response->getContent())->not->toContain('secret detail');
});

it('has a Ukrainian page for every status Laravel has its own English page for', function () {
    // errors::{status} шукається спершу в resources/views/errors, потім у пакеті: без своєї сторінки 403 чи 500 англійські.
    $vendor = glob(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/[0-9]*.blade.php')) ?: [];
    $statuses = array_map(fn (string $path): int => (int) basename($path, '.blade.php'), $vendor);

    expect($statuses)->toContain(403, 404, 419, 429, 500, 503);
    // Простір errors:: обробник винятків реєструє лише перед першою сторінкою помилки.
    (new RegisterErrorViewPaths)();

    foreach ($statuses as $status) {
        expect(base_path("resources/views/errors/{$status}.blade.php"))->toBeFile()
            ->and(view("errors::{$status}")->render())->toContain('<html lang="uk">')->not->toContain('lang="en"');
    }
});

it('keeps problem+json for the API', function () {
    $this->getJson('/api/public/v1/no-such-master/consent')->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'not_found');
});
