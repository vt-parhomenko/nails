<?php

use App\Modules\Booking\Enums\ReferralSource;
use App\Platform\EdgeCache\CloudflareEdgeCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/tenant/share (задача 1.2.12, арх. 7.4, 10.10) і те, що профіль — єдине джерело контактів: «Поділитись»,
 * відповідь contact_master публічного запису, purge сторінок після зміни.
 */

it('builds the share links from the public base URL and the slug, with null for empty contacts', function () {
    $member = MasterApi::member(tenant: ['slug' => 'olena-nails', 'name' => 'Олена Манікюр']);

    $this->withToken(MasterApi::token($member['user'], $member['tenant']))->getJson('/api/v1/tenant/share')
        ->assertOk()
        ->assertExactJson(['data' => [
            'booking_url' => 'https://example.ua/olena-nails/book?src=link',
            'qr_url' => 'https://example.ua/olena-nails/book?src=qr',
            'instagram_bio_url' => 'https://example.ua/olena-nails/book?src=ig',
            'landing_url' => 'https://example.ua/olena-nails',
            'qr_caption' => 'Онлайн-запис · Олена Манікюр',
            'telegram' => null,
            'instagram' => null,
            'viber' => null,
        ]]);
});

it('adds Instagram and Viber from the profile contacts', function () {
    config(['app.public_url' => 'https://nails.example.com']);
    $member = MasterApi::member(tenant: ['slug' => 'olena-nails', 'contacts' => json_encode([
        'phone_public' => '+380671112233',
        'instagram_username' => 'olena.nails',
        'viber_url' => 'viber://chat?number=%2B380671234567',
    ])]);

    $this->withToken(MasterApi::token($member['user'], $member['tenant']))->getJson('/api/v1/tenant/share')
        ->assertOk()
        ->assertJsonPath('data.booking_url', 'https://nails.example.com/olena-nails/book?src=link')
        ->assertJsonPath('data.instagram', ['url' => 'https://instagram.com/olena.nails', 'username' => 'olena.nails'])
        ->assertJsonPath('data.viber', ['url' => 'viber://chat?number=%2B380671234567'])
        ->assertJsonPath('data.telegram', null);
});

describe('with a bookable tenant', function () {
    beforeEach(function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
        PublicApi::fakeTurnstile();
        $this->fixture = PublicApi::tenant();
        $user = Seed::user();
        $staff = Seed::staff($this->fixture['tenant'], $user, ['display_name' => 'Власниця', 'is_bookable' => false]);
        Seed::membership($this->fixture['tenant'], $user, $staff);
        $this->token = MasterApi::token($user, $this->fixture['tenant']);
    });

    afterEach(function () {
        CarbonImmutable::setTestNow();
    });

    it('labels the share links with the same src that bookings store as referral_src', function () {
        $share = $this->withToken($this->token)->getJson('/api/v1/tenant/share')->assertOk()->json('data');

        $labels = [];

        foreach (['booking_url' => '10:00', 'qr_url' => '11:00', 'instagram_bio_url' => '12:00'] as $field => $time) {
            parse_str((string) parse_url($share[$field], PHP_URL_QUERY), $query);
            $labels[$field] = $query['src'];

            $this->withHeader('Idempotency-Key', PublicApi::key())->postJson(
                "/api/public/v1/{$this->fixture['slug']}/bookings",
                PublicApi::booking($this->fixture, PublicApi::TUESDAY.' '.$time, ['src' => $query['src'], 'phone' => '+38067'.random_int(1_000_000, 9_999_999)]),
            )->assertCreated();
        }

        expect($labels)->toBe([
            'booking_url' => ReferralSource::Link->value,
            'qr_url' => ReferralSource::Qr->value,
            'instagram_bio_url' => ReferralSource::Instagram->value,
        ])->and(Seed::db()->table('appointments')->where('tenant_id', $this->fixture['tenant'])->orderBy('starts_at')->pluck('referral_src')->all())
            ->toBe(['link', 'qr', 'ig']);
    });

    it('answers contact_master with the contacts the owner set in the profile', function () {
        $this->withToken($this->token)->patchJson('/api/v1/tenant', ['contacts' => [
            'phone_public' => '044 234 56 78',
            'instagram_username' => 'instagram.com/olena.nails',
            'viber_url' => '0671234567',
        ]], ['If-Match' => '1'])->assertOk();

        $client = Seed::client($this->fixture['tenant'], '+380671234567');
        Seed::db()->table('clients')->where('id', $client)->update(['blocked_at' => now()]);

        $this->withHeader('Idempotency-Key', PublicApi::key())
            ->postJson("/api/public/v1/{$this->fixture['slug']}/bookings", PublicApi::booking($this->fixture))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'contact_master')
            ->assertJsonPath('contacts', [
                'phone' => '+380442345678',
                'instagram' => ['username' => 'olena.nails', 'url' => 'https://instagram.com/olena.nails'],
                'viber' => ['url' => 'viber://chat?number=%2B380671234567'],
            ]);
    });

    it('purges the tenant pages on Cloudflare after a profile change', function () {
        config(['services.cloudflare.zone_id' => 'zone-123', 'services.cloudflare.api_token' => 'cf-token']);
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([CloudflareEdgeCache::API_URL.'/*' => Http::response(['success' => true, 'errors' => [], 'result' => ['id' => 'x']])]);

        $this->withToken($this->token)->patchJson('/api/v1/tenant', ['address' => 'вул. Хрещатик, 1'], ['If-Match' => '1'])->assertOk();

        $slug = $this->fixture['slug'];
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === CloudflareEdgeCache::API_URL.'/zones/zone-123/purge_cache'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer cf-token')
            && $request['files'] === [
                "https://example.ua/{$slug}",
                "https://example.ua/{$slug}/book",
                "https://example.ua/{$slug}/tg",
                "https://example.ua/{$slug}/privacy",
            ]);
    });
});
