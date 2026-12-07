<?php

use App\Modules\Tenants\Support\LandingScripts;
use App\Platform\Http\Csp\ContentSecurityPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;

/*
 * Заголовки публічних сторінок (задача 1.3.4, арх. 11.2, 11.3): Content-Security-Policy з хешами inline-коду, без
 * 'unsafe-inline' і 'unsafe-eval', frame-ancestors 'none'; без cookies на жодній сторінці; robots.txt з картою сайту.
 * У браузері те саме перевіряє Playwright (tests/e2e/security.spec.ts): порушень CSP немає, Turnstile працює.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->withoutVite();
    $this->a = PublicApi::tenant();
    $booking = $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a))
        ->assertCreated();
    $this->manage = '/b/'.Str::afterLast((string) $booking->json('data.manage_url'), '/b/');
    $this->flushHeaders();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * Джерела директиви CSP.
 *
 * @return list<string>
 */
function cspSources(string $policy, string $directive): array
{
    foreach (explode(';', $policy) as $part) {
        $tokens = preg_split('/\s+/', trim($part)) ?: [];

        if (($tokens[0] ?? null) === $directive) {
            return array_values(array_slice($tokens, 1));
        }
    }

    return [];
}

/**
 * Хеші inline-коду, який браузер виконає: <style> і <script> без src, крім блоків даних (JSON, JSON-LD).
 *
 * @return array{script: list<string>, style: list<string>}
 */
function inlineCodeHashes(string $html): array
{
    preg_match_all('#<script\b([^>]*)>(.*?)</script>#s', $html, $scripts, PREG_SET_ORDER);
    preg_match_all('#<style\b[^>]*>(.*?)</style>#s', $html, $styles);

    $executable = array_filter($scripts, fn (array $m): bool => ! str_contains($m[1], 'src=') && preg_match('#type="application/(ld\+)?json"#', $m[1]) !== 1);

    return [
        'script' => array_values(array_map(fn (array $m): string => ContentSecurityPolicy::hash($m[2]), $executable)),
        'style' => array_values(array_map(ContentSecurityPolicy::hash(...), $styles[1])),
    ];
}

function expectStrictPolicy(TestResponse $response): string
{
    $policy = (string) $response->headers->get('Content-Security-Policy');
    $hashes = inlineCodeHashes((string) $response->getContent());

    expect($policy)->not->toBe('')
        ->not->toContain("'unsafe-inline'")
        ->not->toContain("'unsafe-eval'")
        ->and(cspSources($policy, 'default-src'))->toBe(["'self'"])
        ->and(cspSources($policy, 'frame-ancestors'))->toBe(["'none'"])
        ->and(cspSources($policy, 'object-src'))->toBe(["'none'"])
        ->and(cspSources($policy, 'base-uri'))->toBe(["'none'"])
        ->and(cspSources($policy, 'frame-src'))->toBe([ContentSecurityPolicy::TURNSTILE_ORIGIN])
        ->and(cspSources($policy, 'connect-src'))->toBe(["'self'"])
        // Кожен inline-фрагмент сторінки дозволено саме його хешем.
        ->and(array_diff($hashes['style'], cspSources($policy, 'style-src')))->toBe([])
        ->and(array_diff($hashes['script'], cspSources($policy, 'script-src')))->toBe([])
        ->and($hashes['style'])->not->toBe([]);

    return $policy;
}

it('allows the inline code of every public page only by its hash', function (Closure $url) {
    $response = $this->get($url($this))->assertOk();
    $policy = expectStrictPolicy($response);

    expect(cspSources($policy, 'script-src'))->toContain("'self'", ContentSecurityPolicy::TURNSTILE_ORIGIN);
})->with([
    'landing' => [fn (object $test): string => "/{$test->a['slug']}"],
    'booking page' => [fn (object $test): string => "/{$test->a['slug']}/book"],
    'manage page' => [fn (object $test): string => $test->manage],
]);

it('allows the lightbox script of the landing by the hash of its file', function () {
    $policy = (string) $this->get("/{$this->a['slug']}")->assertOk()->headers->get('Content-Security-Policy');

    expect(cspSources($policy, 'script-src'))->toContain(ContentSecurityPolicy::hash(LandingScripts::lightbox()));
});

it('builds the policy per request: the hashes of one page do not leak into the next', function () {
    $lightbox = ContentSecurityPolicy::hash(LandingScripts::lightbox());

    expect(cspSources((string) $this->get("/{$this->a['slug']}")->headers->get('Content-Security-Policy'), 'script-src'))->toContain($lightbox)
        ->and(cspSources((string) $this->get("/{$this->a['slug']}/book")->headers->get('Content-Security-Policy'), 'script-src'))->not->toContain($lightbox);
});

it('sends no policy on error pages and JSON', function () {
    expect($this->get('/nobody-here-at-all')->assertNotFound()->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($this->get('/b/'.Str::random(12))->assertNotFound()->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($this->getJson("/api/public/v1/{$this->a['slug']}/consent")->assertOk()->headers->has('Content-Security-Policy'))->toBeFalse();
});

it('sets no cookies on any public page', function (Closure $url) {
    $response = $this->get($url($this));

    expect($response->getStatusCode())->toBeLessThan(400)
        ->and($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($response->headers->getCookies())->toBe([]);
})->with([
    'landing' => [fn (object $test): string => "/{$test->a['slug']}"],
    'booking page' => [fn (object $test): string => "/{$test->a['slug']}/book"],
    'manage page' => [fn (object $test): string => $test->manage],
    'sitemap' => [fn (): string => '/sitemap.xml'],
    'robots' => [fn (): string => '/robots.txt'],
]);

it('serves robots.txt with the sitemap of the public domain', function () {
    $response = $this->get('/robots.txt')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/plain; charset=UTF-8')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=86400')
        ->and($response->getContent())->toBe("User-agent: *\nDisallow: /api/\n\nSitemap: https://example.ua/sitemap.xml\n");
});
