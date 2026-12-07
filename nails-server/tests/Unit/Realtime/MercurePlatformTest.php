<?php

use App\Platform\Realtime\MercureHub;
use App\Platform\Realtime\MercurePublisher;
use App\Platform\Realtime\MercureTokens;
use App\Platform\Realtime\NullRealtimePublisher;
use App\Platform\Realtime\RealtimePublisher;
use App\Platform\Realtime\RealtimeUpdate;
use App\Platform\Realtime\TopicMatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * Платформа realtime (задача 1.2.11, арх. 7.7): директиви хаба для Octane, публікація HTTP POST за специфікацією
 * Mercure, вибір реалізації за конфігом.
 */

beforeEach(function () {
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
});

it('builds the hub directives for Octane only when both keys are configured', function () {
    $config = [
        'publisher_key' => 'p', 'subscriber_key' => 's', 'issuer' => 'https://example.ua',
        'audience' => 'https://api.example.ua/.well-known/mercure', 'heartbeat' => '25s', 'cookie_name' => null,
    ];

    expect(MercureHub::directives($config))->toBe([
        'name' => 'nails',
        'issuer https://example.ua' => [
            'publisher' => ['jwt' => '{env.MERCURE_PUBLISHER_JWT_KEY} HS256'],
            'subscriber' => ['jwt' => '{env.MERCURE_SUBSCRIBER_JWT_KEY} HS256'],
        ],
        'resource_identifier' => 'https://api.example.ua/.well-known/mercure',
        'transport' => 'local',
        'heartbeat' => '25s',
        'write_timeout' => '0s',
        'cookie_name' => false,
    ])
        ->and(MercureHub::directives(['cookie_name' => 'mercure_access_token'] + $config)['cookie_name'])->toBe('mercure_access_token')
        ->and(MercureHub::directives(['publisher_key' => ''] + $config))->toBeNull()
        ->and(MercureHub::directives(['subscriber_key' => null] + $config))->toBeNull();

    // Ключі не потрапляють у текст Caddyfile: лише плейсхолдери оточення.
    expect(json_encode(MercureHub::directives(['publisher_key' => 'secret-p', 'subscriber_key' => 'secret-s'] + $config)))
        ->not->toContain('secret-');
});

it('hands the hub directives to Octane from config/realtime.php', function () {
    expect(config('octane.mercure'))->toBe(MercureHub::directives((array) config('realtime')))
        ->and(config('octane.mercure'))->not->toBeNull();
});

it('publishes a private update as a form POST with repeated topics and a publisher token', function () {
    Http::fake(['app:8080/*' => Http::response('urn:uuid:1')]);
    $tokens = app(MercureTokens::class);

    (new MercurePublisher(app(HttpFactory::class), $tokens, 'http://app:8080/.well-known/mercure'))
        ->publish(new RealtimeUpdate(['https://example.ua/rt/t/a/s/1', 'https://example.ua/rt/t/a/s/2'], 'calendar.changed', ['from' => '2026-12-08', 'to' => null]));

    Http::assertSent(function (HttpRequest $request): bool {
        [$header, $payload] = explode('.', substr((string) $request->header('Authorization')[0], 7));
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        return $request->url() === 'http://app:8080/.well-known/mercure'
            && $request->method() === 'POST'
            && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
            && $request->body() === 'topic='.rawurlencode('https://example.ua/rt/t/a/s/1')
                .'&topic='.rawurlencode('https://example.ua/rt/t/a/s/2')
                .'&type=calendar.changed'
                .'&data='.rawurlencode('{"from":"2026-12-08","to":null}')
                .'&private=on'
            && $claims['authorization_details'][0]['actions'] === ['publish']
            && $claims['authorization_details'][0]['topics'] === [['match' => '*', 'match_type' => 'exact']]
            && $claims['exp'] - $claims['iat'] === 300;
    });
});

it('fails the job on a hub error so that the queue retries it, without leaking the response', function () {
    Http::fake(['app:8080/*' => Http::response('insufficient_scope token=abc', 403)]);

    expect(fn () => (new MercurePublisher(app(HttpFactory::class), app(MercureTokens::class), 'http://app:8080/.well-known/mercure'))
        ->publish(new RealtimeUpdate(['t'], 'x', [])))
        ->toThrow(RuntimeException::class, 'Mercure publish failed with HTTP 403.');
});

it('only logs publications until the hub URL and the publisher key are configured', function () {
    config(['realtime.hub_url' => null]);
    expect(app(RealtimePublisher::class))->toBeInstanceOf(NullRealtimePublisher::class);

    config(['realtime.hub_url' => 'http://app:8080/.well-known/mercure', 'realtime.publisher_key' => '']);
    expect(app(RealtimePublisher::class))->toBeInstanceOf(NullRealtimePublisher::class);

    config(['realtime.publisher_key' => str_repeat('k', 48)]);
    expect(app(RealtimePublisher::class))->toBeInstanceOf(MercurePublisher::class);

    (new NullRealtimePublisher(logger()))->publish(new RealtimeUpdate(['t'], 'x', []));
    Http::assertNothingSent();
});

it('refuses to sign without a key', function () {
    $tokens = new MercureTokens('https://example.ua', 'https://api.example.ua/.well-known/mercure', 'https://api.example.ua/.well-known/mercure', null, '', 3600, 300);

    expect(fn () => $tokens->publisher())->toThrow(LogicException::class, 'MERCURE_PUBLISHER_JWT_KEY')
        ->and(fn () => $tokens->subscriber('u', [TopicMatcher::exact('t')]))->toThrow(LogicException::class, 'MERCURE_SUBSCRIBER_JWT_KEY');
});
