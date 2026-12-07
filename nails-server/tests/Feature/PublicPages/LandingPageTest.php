<?php

use App\Modules\Tenants\Support\LandingMedia;
use App\Modules\Tenants\Support\LandingScripts;
use App\Platform\EdgeCache\PurgeEdgeCache;
use App\Platform\Http\Csp\ContentSecurityPolicy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Media\TestPhotos;
use Tests\Support\Schema\Seed;

/*
 * GET /{slug} — лендінг майстра (задача 1.3.1; арх. 11.2, 11.3, 11.7): фіксовані блоки з опублікованої версії (до
 * першої публікації — типовий вигляд з noindex), контакти й адреса з профілю, послуги з каталогу, портфоліо з
 * лайтбоксом, акцент майстра і на сторінці запису, SEO й JSON-LD NailSalon, без JS (крім лайтбоксу), cookies і з
 * кешем на edge.
 */

beforeEach(function () {
    $this->withoutVite();
    Queue::fake([PurgeEdgeCache::class]);
    Storage::fake(LandingMedia::PUBLIC_DISK);
    Storage::fake(LandingMedia::ORIGINALS_DISK);

    $this->a = PublicApi::tenant([
        'name' => 'Олена Манікюр',
        'city' => 'Київ',
        'address' => 'вул. Героїв Дніпра, 5',
        'lat' => '50.522300',
        'lng' => '30.498100',
        'contacts' => json_encode(['phone_public' => '+380671112233', 'instagram_username' => 'olena.nails', 'viber_url' => 'viber://chat?number=%2B380671112233']),
    ]);
    $this->pedicure = Seed::service($this->a['tenant'], 90, ['name' => 'Педикюр', 'price_amount' => 85000, 'price_is_from' => true, 'position' => 2]);
    $owner = MasterApi::member('owner', tenantId: $this->a['tenant']);
    $this->token = MasterApi::token($owner['user'], $this->a['tenant']);
});

function ownerCall(object $test, string $method, string $uri, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($test->token)->json($method, $uri, $body);
}

function ownerUpload(object $test, string $uri, string $contents, array $fields = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($test->token)->withHeaders(['Accept' => 'application/json'])->post($uri, ['photo' => TestPhotos::upload($contents), ...$fields]);
}

function publishLanding(object $test, array $overrides = []): void
{
    ownerCall($test, 'PUT', '/api/v1/tenant/landing', array_merge([
        'accent_color' => 'teal',
        'headline' => 'Манікюр на Оболоні',
        'about' => "Працюю з 2019 року.\n\nСтерильні <b>інструменти</b> & чай.",
        'contacts' => [['kind' => 'address', 'visible' => true], ['kind' => 'phone', 'visible' => true]],
        'services' => [['service_id' => $test->pedicure, 'visible' => true], ['service_id' => $test->a['service'], 'visible' => true]],
        'blocks' => [],
        'indexable' => true,
    ], $overrides))->assertOk();
    ownerCall($test, 'POST', '/api/v1/tenant/landing/publish')->assertOk();
    app('auth')->forgetGuards();
    $test->flushHeaders();
}

/**
 * @return array<string, mixed>
 */
function jsonLdOf(TestResponse $response): array
{
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $match);

    return json_decode($match[1] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
}

it('shows a default landing before the first publication, not indexed', function () {
    $response = $this->get("/{$this->a['slug']}")->assertOk()
        ->assertSee('<title>Олена Манікюр — манікюр, Київ</title>', false)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('<link rel="canonical" href="https://example.ua/'.$this->a['slug'].'">', false)
        ->assertSee('--accent:#7b5bd6', false)
        ->assertSeeInOrder(['Послуги й ціни', 'Манікюр з покриттям', '500 ₴', 'Педикюр', 'від 850 ₴', 'Контакти'], false)
        ->assertSee('href="https://example.ua/'.$this->a['slug'].'/book"', false)
        ->assertSee('href="tel:+380671112233"', false);

    expect($response->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=3600')
        ->and($response->headers->getCookies())->toBe([]);
});

it('renders the published blocks in the order and visibility set by the master', function () {
    publishLanding($this, [
        'contacts' => [['kind' => 'instagram', 'visible' => true], ['kind' => 'address', 'visible' => true], ['kind' => 'phone', 'visible' => false]],
        'services' => [['service_id' => $this->a['service'], 'visible' => false]],
    ]);

    $response = $this->get("/{$this->a['slug']}")->assertOk()
        ->assertDontSee('noindex', false)
        ->assertSee('<meta name="description" content="Працюю з 2019 року. Стерильні &lt;b&gt;інструменти&lt;/b&gt; &amp; чай.">', false)
        ->assertSee('--accent:#0e7c7b;--accent-soft:#0e7c7b1a;--on-accent:#ffffff', false)
        ->assertSee('Манікюр на Оболоні')
        ->assertSee('Про мене')
        // Опис — простий текст: HTML екранується, абзаци окремо.
        ->assertSee('Стерильні &lt;b&gt;інструменти&lt;/b&gt; &amp; чай.', false)
        ->assertDontSee('<b>інструменти</b>', false)
        ->assertSeeInOrder(['@olena.nails', 'вул. Героїв Дніпра, 5, Київ', 'Відкрити на карті', 'Viber'], false)
        ->assertSee('https://www.google.com/maps/search/?api=1&amp;query=50.522300%2C30.498100', false)
        ->assertSee('href="https://example.ua/'.$this->a['slug'].'/book?s='.$this->pedicure.'"', false)
        ->assertDontSee('Манікюр з покриттям')
        ->assertDontSee('tel:+380671112233', false);

    expect($response->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and(jsonLdOf($response))->toBe([
            '@context' => 'https://schema.org',
            '@type' => 'NailSalon',
            'name' => 'Олена Манікюр',
            'url' => 'https://example.ua/'.$this->a['slug'],
            'description' => 'Працюю з 2019 року. Стерильні <b>інструменти</b> & чай.',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'вул. Героїв Дніпра, 5', 'addressLocality' => 'Київ', 'addressCountry' => 'UA'],
            'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 50.5223, 'longitude' => 30.4981],
            'sameAs' => ['https://instagram.com/olena.nails'],
            'makesOffer' => [['@type' => 'Offer', 'itemOffered' => ['@type' => 'Service', 'name' => 'Педикюр'], 'price' => '850.00', 'priceCurrency' => 'UAH']],
        ])
        // JSON-LD не розриває <script>: < і > екрановано.
        ->and((string) $response->getContent())->toContain(trim((string) json_encode('<b>інструменти</b>', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG), '"'))
        ->and(substr_count((string) $response->getContent(), '<b>'))->toBe(0);
});

it('shows only the district when the master hides the exact address', function () {
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['address_precision' => 'district']);
    publishLanding($this);

    $response = $this->get("/{$this->a['slug']}")->assertOk()
        ->assertSee('Точну адресу майстер повідомить після запису.')
        ->assertDontSee('Героїв Дніпра')
        ->assertDontSee('google.com/maps', false)
        ->assertDontSee('50.5223', false);

    expect(jsonLdOf($response)['address'])->toBe(['@type' => 'PostalAddress', 'addressLocality' => 'Київ', 'addressCountry' => 'UA'])
        ->and(jsonLdOf($response))->not->toHaveKey('geo');
});

it('hides blocks the master switched off and honours indexable', function () {
    publishLanding($this, ['blocks' => ['about' => false, 'services' => false, 'contacts' => false], 'indexable' => false]);

    $response = $this->get("/{$this->a['slug']}")->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertDontSee('Про мене')
        ->assertDontSee('Послуги й ціни')
        ->assertDontSee('Контакти</h2>', false)
        ->assertSee('Записатися');

    expect($response->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and(jsonLdOf($response))->not->toHaveKeys(['makesOffer', 'telephone', 'address']);
});

it('shows the hero, avatar and ready portfolio photos and has no JavaScript but the lightbox', function () {
    ownerUpload($this, '/api/v1/tenant/landing/photos/hero', TestPhotos::jpeg(1600, 900))->assertCreated();
    ownerUpload($this, '/api/v1/tenant/landing/photos/avatar', TestPhotos::png(400, 400))->assertCreated();
    ownerUpload($this, '/api/v1/portfolio', TestPhotos::jpeg(900, 900), ['caption' => 'Френч <з блиском>'])->assertCreated();
    ownerUpload($this, '/api/v1/portfolio', TestPhotos::jpeg(600, 900))->assertCreated();
    // Фото, яке ще обробляється, на сторінці не показується.
    Seed::db()->table('portfolio_items')->insert(['tenant_id' => $this->a['tenant'], 'image_id' => str_repeat('p', 24), 'original_path' => 'x', 'position' => 9]);
    publishLanding($this);

    $draft = json_decode((string) Seed::db()->table('tenant_landing')->value('published'), true);
    $hero = $draft['hero']['image_id'];
    $avatar = $draft['avatar']['image_id'];
    $html = (string) $this->get("/{$this->a['slug']}")->assertOk()->getContent();

    expect($html)
        ->toContain('<meta property="og:image" content="https://example.ua/media/l/'.$hero.'-og.jpg">')
        ->toContain('src="https://example.ua/media/l/'.$hero.'-1080.webp"')
        ->toContain('srcset="https://example.ua/media/l/'.$hero.'-320.webp 320w, https://example.ua/media/l/'.$hero.'-640.webp 640w, https://example.ua/media/l/'.$hero.'-1080.webp 1080w, https://example.ua/media/l/'.$hero.'-1600.webp 1600w"')
        ->toContain('fetchpriority="high"')
        // Аватар 80 пікселів — варіант 320 (з запасом на щільні екрани).
        ->toContain('src="https://example.ua/media/l/'.$avatar.'-320.webp"')
        ->toContain('data-caption="Френч &lt;з блиском&gt;"')
        ->toContain('loading="lazy"')
        ->not->toContain(str_repeat('p', 24))
        ->and(substr_count($html, 'data-lightbox '))->toBe(2)
        ->and(jsonLdOf($this->get("/{$this->a['slug']}"))['image'])->toBe('https://example.ua/media/l/'.$hero.'-og.jpg');

    // JS на сторінці — лише inline-скрипт лайтбоксу: жодних зовнішніх скриптів і модулів Vite. CSP дозволяє саме його
    // хешем (задача 1.3.4).
    preg_match_all('#<script\b([^>]*)>(.*?)</script>#s', $html, $scripts);
    $policy = (string) $this->get("/{$this->a['slug']}")->headers->get('Content-Security-Policy');
    expect($scripts[1])->toBe([' type="application/ld+json"', ''])
        ->and($scripts[2][1])->toBe(LandingScripts::lightbox())
        ->and($policy)->toContain(ContentSecurityPolicy::hash($scripts[2][1]))
        ->and($html)->toContain('<dialog id="lightbox"')
        ->and($html)->not->toContain('type="module"');
});

it('has no lightbox script without portfolio photos', function () {
    publishLanding($this);

    preg_match_all('#<script\b([^>]*)>#', (string) $this->get("/{$this->a['slug']}")->assertOk()->getContent(), $scripts);
    expect($scripts[1])->toBe([' type="application/ld+json"']);
});

it('gives the booking page the accent of the published landing', function () {
    $this->get("/{$this->a['slug']}/book")->assertOk()->assertSee('--accent:#7b5bd6', false);

    publishLanding($this, ['accent_color' => '#2b2b2b']);

    $this->get("/{$this->a['slug']}/book")->assertOk()
        ->assertSee('<style>:root{--accent:#2b2b2b;--accent-soft:#2b2b2b1a;--on-accent:#ffffff}</style>', false)
        ->assertSee('<meta name="theme-color" content="#2b2b2b">', false);
});

it('answers 404 without cache for an unknown, reserved or suspended tenant and keeps tenants apart', function () {
    $other = PublicApi::tenant(['name' => 'Чужа Студія']);
    Seed::db()->table('tenants')->where('id', $other['tenant'])->update(['status' => 'suspended']);

    foreach (['/nobody-here', '/admin', "/{$other['slug']}"] as $path) {
        $response = $this->get($path)->assertNotFound();
        expect($response->headers->get('Cache-Control'))->not->toContain('s-maxage');
    }

    Seed::db()->table('tenants')->where('id', $other['tenant'])->update(['status' => 'active']);
    $this->get("/{$other['slug']}")->assertOk()->assertSee('Чужа Студія')->assertDontSee('Олена Манікюр');
});
