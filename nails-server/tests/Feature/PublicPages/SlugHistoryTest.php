<?php

use App\Platform\EdgeCache\PurgeEdgeCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Зміна slug і 301 зі старого (задача 1.3.1; арх. 4.1, 5.3, 11.3): PATCH /tenant зі slug, tenant_slug_history,
 * tenant_id_by_slug() з is_current = false, 301 на сторінках у межах того самого хоста, старий slug у публічному API як
 * синонім, зайнятість slug між тенантами (поточні й старі), повернення власного старого slug, purge і /sitemap.xml.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    $this->withoutVite();
    Queue::fake([PurgeEdgeCache::class]);

    $this->a = PublicApi::tenant(['slug' => 'olena-nails', 'name' => 'Олена Манікюр']);
    $owner = MasterApi::member('owner', tenantId: $this->a['tenant']);
    $this->token = MasterApi::token($owner['user'], $this->a['tenant']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function changeSlug(object $test, string $slug, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $version = (string) Seed::db()->table('tenants')->where('id', $test->a['tenant'])->value('version');

    return $test->withToken($token ?? $test->token)->patchJson('/api/v1/tenant', ['slug' => $slug], ['If-Match' => $version]);
}

it('moves the pages to the new slug and redirects the old one with 301 on the same host', function () {
    changeSlug($this, ' Olena-Studio ')->assertOk()->assertJsonPath('data.slug', 'olena-studio');
    app('auth')->forgetGuards();
    $this->flushHeaders();

    expect(Seed::db()->table('tenant_slug_history')->where('tenant_id', $this->a['tenant'])->pluck('slug')->all())->toBe(['olena-nails']);

    $this->get('/olena-studio')->assertOk()->assertSee('Олена Манікюр');
    $this->get('/olena-studio/book')->assertOk();

    $landing = $this->get('/olena-nails')->assertStatus(301)->assertHeader('Location', url('/olena-studio'));
    $book = $this->get('/olena-nails/book?s=abc&src=qr')->assertStatus(301)->assertHeader('Location', url('/olena-studio/book?s=abc&src=qr'));

    expect($landing->headers->get('Cache-Control'))->toContain('max-age=3600')->not->toContain('31536000')
        ->and($book->headers->getCookies())->toBe([]);

    // Публічний API приймає старий slug як синонім: острівець відкритої до зміни сторінки не ламається.
    $this->getJson('/api/public/v1/olena-nails/consent')->assertOk();
    $this->getJson('/api/public/v1/olena-studio/consent')->assertOk();

    // Журнал і purge: нові адреси (профіль) і старі разом із картою сайту.
    $log = Seed::db()->table('action_log')->where('operation', 'tenant.profile_update')->sole();
    expect(json_decode((string) $log->before, true))->toBe(['slug' => 'olena-nails'])
        ->and(json_decode((string) $log->after, true))->toBe(['slug' => 'olena-studio']);

    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => in_array('https://example.ua/olena-studio', $job->urls, true));
    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === [
        'https://example.ua/olena-nails', 'https://example.ua/olena-nails/book', 'https://example.ua/olena-nails/tg',
        'https://example.ua/olena-nails/privacy', 'https://example.ua/sitemap.xml',
    ]);
});

it('follows several changes to the current slug and lets the tenant take back its old slug', function () {
    changeSlug($this, 'olena-two')->assertOk();
    changeSlug($this, 'olena-three')->assertOk();
    app('auth')->forgetGuards();
    $this->flushHeaders();

    $this->get('/olena-nails')->assertRedirect(url('/olena-three'));
    $this->get('/olena-two')->assertRedirect(url('/olena-three'));

    changeSlug($this, 'olena-nails')->assertOk();
    app('auth')->forgetGuards();
    $this->flushHeaders();

    $this->get('/olena-nails')->assertOk();
    $this->get('/olena-three')->assertRedirect(url('/olena-nails'));
    expect(Seed::db()->table('tenant_slug_history')->orderBy('slug')->pluck('slug')->all())->toBe(['olena-three', 'olena-two']);
});

it('refuses a slug that another tenant uses now or used before, a reserved or malformed one', function (string $slug, string $message) {
    $other = PublicApi::tenant(['slug' => 'busy-studio']);
    Seed::db()->table('tenant_slug_history')->insert(['tenant_id' => $other['tenant'], 'slug' => 'old-studio']);

    changeSlug($this, $slug)->assertUnprocessable()->assertJsonValidationErrors(['slug' => $message]);

    expect(Seed::db()->table('tenants')->where('id', $this->a['tenant'])->value('slug'))->toBe('olena-nails')
        ->and(Seed::db()->table('tenant_slug_history')->where('tenant_id', $this->a['tenant'])->count())->toBe(0);
})->with([
    'current slug of another tenant' => ['busy-studio', 'Ця адреса вже зайнята. Оберіть іншу.'],
    'old slug of another tenant' => ['old-studio', 'Ця адреса вже зайнята. Оберіть іншу.'],
    'reserved' => ['admin', 'Ця адреса зарезервована сервісом. Оберіть іншу.'],
    'too short' => ['ab', 'Адреса — від 3 до 40 символів: малі латинські літери, цифри й дефіс (не на початку й не в кінці).'],
    'dash at the end' => ['olena-', 'Адреса — від 3 до 40 символів: малі латинські літери, цифри й дефіс (не на початку й не в кінці).'],
    'cyrillic' => ['олена', 'Адреса — від 3 до 40 символів: малі латинські літери, цифри й дефіс (не на початку й не в кінці).'],
]);

it('lets only the owner change the slug and sends no redirect for a suspended tenant', function () {
    $master = MasterApi::member('master', tenantId: $this->a['tenant'], name: 'Марія');
    changeSlug($this, 'olena-studio', MasterApi::token($master['user'], $this->a['tenant']))->assertForbidden();

    changeSlug($this, 'olena-studio')->assertOk();
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['status' => 'suspended']);
    app('auth')->forgetGuards();
    $this->flushHeaders();

    $this->get('/olena-nails')->assertNotFound();
    $this->get('/olena-studio')->assertNotFound();
});

it('lists only published indexable landings of active tenants in the sitemap', function () {
    $published = PublicApi::tenant(['slug' => 'aaa-published']);
    $hidden = PublicApi::tenant(['slug' => 'bbb-hidden']);
    $suspended = PublicApi::tenant(['slug' => 'ccc-suspended', 'status' => 'suspended']);
    $draftOnly = PublicApi::tenant(['slug' => 'ddd-draft']);
    $at = '2026-12-06 10:00:00+00';

    foreach ([[$published, true], [$hidden, false], [$suspended, true]] as [$tenant, $indexable]) {
        Seed::db()->table('tenant_landing')->insert([
            'tenant_id' => $tenant['tenant'],
            'draft' => json_encode(['indexable' => $indexable]),
            'published' => json_encode(['indexable' => $indexable]),
            'published_at' => $at,
        ]);
    }
    Seed::db()->table('tenant_landing')->insert(['tenant_id' => $draftOnly['tenant'], 'draft' => '{}']);

    $response = $this->get('/sitemap.xml')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/xml; charset=UTF-8')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=3600')
        ->and($response->headers->getCookies())->toBe([])
        ->and((string) $response->getContent())->toBe(
            '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            .'  <url><loc>https://example.ua/aaa-published</loc><lastmod>2026-12-06T10:00:00+00:00</lastmod></url>'."\n"
            .'</urlset>'."\n",
        );
});
