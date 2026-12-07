<?php

use App\Modules\Tenants\Support\LandingMedia;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Media\TestPhotos;
use Tests\Support\Schema\Seed;

/*
 * Лендінг в API майстра (задача 1.3.1; арх. 4.2, 7.4, 11.7): чернетка (GET/PUT /tenant/landing), публікація, фото
 * обкладинки й аватара з обробкою в черзі media (варіанти WebP без EXIF і GPS, OG 1200×630), права в студії, purge.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    Storage::fake(LandingMedia::PUBLIC_DISK);
    Storage::fake(LandingMedia::ORIGINALS_DISK);

    $this->owner = MasterApi::member('owner', ['slug' => 'olena-nails', 'name' => 'Олена Манікюр', 'mode' => 'studio',
        'contacts' => json_encode(['phone_public' => '+380671112233', 'instagram_username' => 'olena.nails'])]);
    $this->tenant = $this->owner['tenant'];
    $this->token = MasterApi::token($this->owner['user'], $this->tenant);
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->manicure = Seed::service($this->tenant, 60, ['name' => 'Манікюр', 'position' => 1]);
    $this->pedicure = Seed::service($this->tenant, 90, ['name' => 'Педикюр', 'position' => 2]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function landingBody(object $test, array $overrides = []): array
{
    return array_merge([
        'accent_color' => 'teal',
        'headline' => 'Манікюр на Оболоні',
        'about' => "Працюю з 2019 року.\n\nСтерильні інструменти.",
        'contacts' => [['kind' => 'instagram', 'visible' => true], ['kind' => 'phone', 'visible' => false]],
        'services' => [['service_id' => $test->pedicure, 'visible' => true], ['service_id' => $test->manicure, 'visible' => false]],
        'blocks' => ['portfolio' => false],
        'indexable' => true,
    ], $overrides);
}

function putLanding(object $test, array $body, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->putJson('/api/v1/tenant/landing', $body);
}

function uploadLandingPhoto(object $test, string $photo, string $contents, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->withHeaders(['Accept' => 'application/json'])
        ->post("/api/v1/tenant/landing/photos/{$photo}", ['photo' => TestPhotos::upload($contents)]);
}

it('returns the default draft before the first change', function () {
    $this->withToken($this->token)->getJson('/api/v1/tenant/landing')
        ->assertOk()
        ->assertJsonPath('data.url', 'https://example.ua/olena-nails')
        ->assertJsonPath('data.accent_color', 'violet')
        ->assertJsonPath('data.accent_presets.0', ['key' => 'violet', 'color' => '#7b5bd6'])
        ->assertJsonCount(8, 'data.accent_presets')
        ->assertJsonPath('data.headline', null)
        ->assertJsonPath('data.hero', null)
        ->assertJsonPath('data.contacts', [
            ['kind' => 'phone', 'visible' => true, 'filled' => true],
            ['kind' => 'address', 'visible' => true, 'filled' => false],
            ['kind' => 'instagram', 'visible' => true, 'filled' => true],
            ['kind' => 'telegram', 'visible' => true, 'filled' => false],
            ['kind' => 'viber', 'visible' => true, 'filled' => false],
        ])
        ->assertJsonPath('data.services', [
            ['service_id' => $this->manicure, 'name' => 'Манікюр', 'visible' => true],
            ['service_id' => $this->pedicure, 'name' => 'Педикюр', 'visible' => true],
        ])
        ->assertJsonPath('data.blocks', ['about' => true, 'services' => true, 'portfolio' => true, 'contacts' => true])
        ->assertJsonPath('data.indexable', true)
        ->assertJsonPath('data.published_at', null)
        ->assertJsonPath('data.has_unpublished_changes', true)
        ->assertJsonPath('data.version', 1);

    expect(Seed::db()->table('tenant_landing')->count())->toBe(0);
});

it('replaces the draft, keeps the order of contacts and services and logs the change', function () {
    $newService = Seed::service($this->tenant, 30, ['name' => 'Зняття покриття', 'position' => 3]);

    putLanding($this, landingBody($this))
        ->assertOk()
        ->assertJsonPath('data.accent_color', 'teal')
        ->assertJsonPath('data.headline', 'Манікюр на Оболоні')
        ->assertJsonPath('data.about', "Працюю з 2019 року.\n\nСтерильні інструменти.")
        ->assertJsonPath('data.contacts.0', ['kind' => 'instagram', 'visible' => true, 'filled' => true])
        ->assertJsonPath('data.contacts.1', ['kind' => 'phone', 'visible' => false, 'filled' => true])
        ->assertJsonPath('data.contacts.2.kind', 'address')
        // Послуга, якої немає в збереженому порядку, — у кінці й видима.
        ->assertJsonPath('data.services', [
            ['service_id' => $this->pedicure, 'name' => 'Педикюр', 'visible' => true],
            ['service_id' => $this->manicure, 'name' => 'Манікюр', 'visible' => false],
            ['service_id' => $newService, 'name' => 'Зняття покриття', 'visible' => true],
        ])
        ->assertJsonPath('data.blocks.portfolio', false)
        ->assertJsonPath('data.blocks.about', true)
        ->assertJsonPath('data.version', 2);

    $log = Seed::db()->table('action_log')->where('operation', 'landing.update')->sole();
    expect($log)->entity_type->toBe('landing')->entity_id->toBe($this->tenant)->actor_type->toBe('staff')
        ->and(array_keys(json_decode((string) $log->after, true)))->toEqualCanonicalizing(['accent_color', 'headline', 'about', 'contacts', 'services', 'blocks']);

    // Той самий вміст удруге — нічого не пишеться.
    putLanding($this, landingBody($this))->assertOk()->assertJsonPath('data.version', 2);
    expect(Seed::db()->table('action_log')->where('operation', 'landing.update')->count())->toBe(1);
});

it('validates the draft', function (array $overrides, string $field) {
    putLanding($this, landingBody($this, $overrides))->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'unknown preset' => [['accent_color' => 'gold'], 'accent_color'],
    'not a colour' => [['accent_color' => '#12345'], 'accent_color'],
    'too light for the white page' => [['accent_color' => '#ffd6e7'], 'accent_color'],
    'headline with a line break' => [['headline' => "Рядок\nдругий"], 'headline'],
    'about too long' => [['about' => str_repeat('а', 1001)], 'about'],
    'unknown contact' => [['contacts' => [['kind' => 'email', 'visible' => true]]], 'contacts.0.kind'],
    'repeated contact' => [['contacts' => [['kind' => 'phone', 'visible' => true], ['kind' => 'phone', 'visible' => false]]], 'contacts.1.kind'],
    'unknown block' => [['blocks' => ['team' => true]], 'blocks'],
    'missing indexable' => [['indexable' => null], 'indexable'],
]);

it('accepts a custom dark enough colour and refuses services that cannot be booked online', function () {
    putLanding($this, landingBody($this, ['accent_color' => 'A0306B']))->assertOk()->assertJsonPath('data.accent_color', '#a0306b');

    $addon = Seed::addon($this->tenant, [$this->manicure]);
    $offline = Seed::service($this->tenant, 60, ['is_bookable_online' => false]);
    $foreign = Seed::service(MasterApi::member()['tenant']);

    foreach ([$addon, $offline, $foreign] as $serviceId) {
        putLanding($this, landingBody($this, ['services' => [['service_id' => $serviceId, 'visible' => true]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['services.0.service_id' => 'Такої послуги немає серед послуг для онлайн-запису.']);
    }
});

it('lets a studio master read the landing but not change or publish it', function () {
    $this->withToken($this->masterToken)->getJson('/api/v1/tenant/landing')->assertOk();
    putLanding($this, landingBody($this), $this->masterToken)->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($this->masterToken)->postJson('/api/v1/tenant/landing/publish')->assertForbidden();
    uploadLandingPhoto($this, 'hero', TestPhotos::jpeg(800, 600), $this->masterToken)->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($this->masterToken)->deleteJson('/api/v1/tenant/landing/photos/hero')->assertForbidden();

    expect(Seed::db()->table('tenant_landing')->value('draft'))->toBeNull();
});

it('publishes the draft and purges the pages that show it and the sitemap', function () {
    putLanding($this, landingBody($this))->assertOk();
    app('auth')->forgetGuards();

    $this->withToken($this->token)->postJson('/api/v1/tenant/landing/publish')
        ->assertOk()
        ->assertJsonPath('data.has_unpublished_changes', false)
        ->assertJson(fn ($json) => $json->where('data.published_at', fn (string $at) => preg_match('/\+02:00$/', $at) === 1)->etc());

    $row = Seed::db()->table('tenant_landing')->sole();
    expect(json_decode((string) $row->published, true))->toBe(json_decode((string) $row->draft, true))
        ->and($row->cache_rev)->toBe(1)
        ->and(Seed::db()->table('action_log')->where('operation', 'landing.publish')->count())->toBe(1);

    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === [
        'https://example.ua/olena-nails', 'https://example.ua/olena-nails/book', 'https://example.ua/olena-nails/tg', 'https://example.ua/sitemap.xml',
    ]);

    // Наступна зміна чернетки — знову є неопубліковані зміни.
    putLanding($this, landingBody($this, ['headline' => null]))->assertOk()->assertJsonPath('data.has_unpublished_changes', true);
});

it('processes a hero photo into WebP variants and an OG image without EXIF or GPS, rotated by its orientation', function () {
    // 1200×800 з Orientation 6 (повернути на 90°): на екрані — 800×1200.
    $original = TestPhotos::jpeg(1200, 800, orientation: 6, gps: true);
    expect(TestPhotos::exif($original))->toHaveKeys(['GPSLatitude', 'GPSLongitude', 'Orientation']);

    $response = uploadLandingPhoto($this, 'hero', $original)
        ->assertCreated()
        // Черга в тестах синхронна: задача відпрацювала після коміту запиту, тож у відповіді ще processing.
        ->assertJsonPath('data.hero.status', 'processing');

    $hero = $this->withToken($this->token)->getJson('/api/v1/tenant/landing')->assertOk()->json('data.hero');
    $draft = json_decode((string) Seed::db()->table('tenant_landing')->value('draft'), true)['hero'];
    $imageId = $draft['image_id'];

    expect($hero)->toMatchArray(['status' => 'ready', 'width' => 800, 'height' => 1200])
        // Найближчий згори до 1080 — найширший, 800 (ширших за оригінал варіантів немає).
        ->and($hero['url'])->toBe("https://example.ua/media/l/{$imageId}-800.webp")
        ->and($hero['thumbnail_url'])->toBe("https://example.ua/media/l/{$imageId}-320.webp")
        ->and($draft)->toMatchArray(['status' => 'ready', 'widths' => [320, 640, 800], 'og' => true]);

    $disk = Storage::disk(LandingMedia::PUBLIC_DISK);

    foreach ([320 => 480, 640 => 960, 800 => 1200] as $width => $height) {
        $variant = $disk->get("l/{$imageId}-{$width}.webp");
        $size = getimagesizefromstring($variant);

        expect($size[0])->toBe($width)->and($size[1])->toBe($height)->and($size['mime'])->toBe('image/webp')
            ->and(TestPhotos::hasMetadata($variant))->toBeFalse();
    }

    $og = $disk->get("l/{$imageId}-og.jpg");
    expect(array_slice(getimagesizefromstring($og), 0, 2))->toBe([1200, 630])
        ->and(TestPhotos::hasMetadata($og))->toBeFalse()
        ->and(TestPhotos::exif($og))->not->toHaveKey('GPSLatitude')
        // Оригінал з EXIF лишається лише на приватному диску.
        ->and(Storage::disk(LandingMedia::ORIGINALS_DISK)->get($imageId))->toBe($original)
        ->and($disk->exists("l/{$imageId}-1080.webp"))->toBeFalse();
});

it('replaces and removes photos and deletes the files nobody shows any more', function () {
    uploadLandingPhoto($this, 'avatar', TestPhotos::png(400, 400))->assertCreated();
    $first = json_decode((string) Seed::db()->table('tenant_landing')->value('draft'), true)['avatar']['image_id'];
    $disk = Storage::disk(LandingMedia::PUBLIC_DISK);
    expect($disk->exists("l/{$first}-320.webp"))->toBeTrue()
        ->and($disk->exists("l/{$first}-og.jpg"))->toBeFalse();

    // Опубліковане фото лишається, доки його показує сторінка.
    app('auth')->forgetGuards();
    $this->withToken($this->token)->postJson('/api/v1/tenant/landing/publish')->assertOk();
    uploadLandingPhoto($this, 'avatar', TestPhotos::jpeg(500, 500))->assertCreated();
    $second = json_decode((string) Seed::db()->table('tenant_landing')->value('draft'), true)['avatar']['image_id'];
    expect($disk->exists("l/{$first}-320.webp"))->toBeTrue();

    app('auth')->forgetGuards();
    $this->withToken($this->token)->postJson('/api/v1/tenant/landing/publish')->assertOk();
    expect($disk->exists("l/{$first}-320.webp"))->toBeFalse()
        ->and(Storage::disk(LandingMedia::ORIGINALS_DISK)->exists($first))->toBeFalse();

    // Неопубліковане фото, яке прибрали з чернетки, видаляється одразу; опубліковане — після публікації.
    app('auth')->forgetGuards();
    $this->withToken($this->token)->deleteJson('/api/v1/tenant/landing/photos/avatar')->assertOk()->assertJsonPath('data.avatar', null);
    expect($disk->exists("l/{$second}-320.webp"))->toBeTrue();

    uploadLandingPhoto($this, 'hero', TestPhotos::jpeg(800, 600))->assertCreated();
    $hero = json_decode((string) Seed::db()->table('tenant_landing')->value('draft'), true)['hero']['image_id'];
    app('auth')->forgetGuards();
    $this->withToken($this->token)->deleteJson('/api/v1/tenant/landing/photos/hero')->assertOk();
    expect($disk->exists("l/{$hero}-320.webp"))->toBeFalse()
        ->and(Seed::db()->table('action_log')->whereIn('operation', ['landing.photo_set', 'landing.photo_remove'])->count())->toBe(5);
});

it('validates the uploaded photo', function (string $contents, string $name, string $message) {
    uploadLandingPhoto($this, 'hero', $contents === 'pdf' ? '%PDF-1.4 not an image' : $contents)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['photo' => $message]);

    expect(Storage::disk(LandingMedia::ORIGINALS_DISK)->allFiles())->toBe([]);
})->with([
    'not an image' => ['pdf', 'a.pdf', 'Підтримуються фото JPEG, PNG або WebP.'],
    'too small' => [fn () => TestPhotos::jpeg(300, 600), 'a.jpg', 'Фото має бути щонайменше 320 пікселів і не більше 6000 пікселів по кожній стороні.'],
    'too large' => [fn () => TestPhotos::png(6001, 400), 'a.png', 'Фото має бути щонайменше 320 пікселів і не більше 6000 пікселів по кожній стороні.'],
]);

it('marks a photo that cannot be decoded as failed', function () {
    // Заголовок PNG правильний (розміри проходять), а дані пошкоджені.
    $broken = substr(TestPhotos::png(400, 400), 0, 60).str_repeat("\0", 200);

    uploadLandingPhoto($this, 'hero', $broken)->assertCreated();

    $this->withToken($this->token)->getJson('/api/v1/tenant/landing')->assertOk()
        ->assertJsonPath('data.hero.status', 'failed')
        ->assertJsonPath('data.hero.url', null);
});
