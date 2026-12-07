<?php

use App\Platform\EdgeCache\CloudflareEdgeCache;
use App\Platform\EdgeCache\EdgeCache;
use App\Platform\EdgeCache\NullEdgeCache;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * Purge HTML публічних сторінок на Cloudflare (задача 1.2.12, арх. 11.3): клієнт API, вибір реалізації за конфігом,
 * задача черги.
 */

beforeEach(function () {
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
});

it('only logs purges until Cloudflare credentials are configured', function () {
    config(['services.cloudflare.zone_id' => null, 'services.cloudflare.api_token' => null]);

    expect(app(EdgeCache::class))->toBeInstanceOf(NullEdgeCache::class);

    (new PurgeEdgeCache(['https://example.ua/olena']))->handle(app(EdgeCache::class));

    Http::assertNothingSent();
});

it('purges URLs on Cloudflare in chunks of 30 without duplicates', function () {
    config(['services.cloudflare.zone_id' => 'zone-1', 'services.cloudflare.api_token' => 'token-1']);
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'errors' => [], 'messages' => [], 'result' => ['id' => 'p']])]);
    $urls = array_map(fn (int $i) => "https://example.ua/t{$i}", range(1, 31));

    $cache = app(EdgeCache::class);
    expect($cache)->toBeInstanceOf(CloudflareEdgeCache::class);

    $cache->purge([...$urls, 'https://example.ua/t1']);

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]['files'])->all();
    expect($sent)->toBe([array_slice($urls, 0, 30), [$urls[30]]]);
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer token-1'));
});

it('fails the job on a Cloudflare error so that the queue retries it, without leaking the response', function (int $status, array $body) {
    Http::fake(['api.cloudflare.com/*' => Http::response($body, $status)]);
    $cache = new CloudflareEdgeCache(app(HttpFactory::class), 'zone-1', 'token-1');

    expect(fn () => $cache->purge(['https://example.ua/olena']))
        ->toThrow(RuntimeException::class, "Cloudflare cache purge failed with HTTP {$status}.");
})->with([
    'rejected' => [403, ['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]]],
    'not successful' => [200, ['success' => false, 'errors' => [['code' => 1012, 'message' => 'Request must contain one of…']]]],
    'server error' => [502, []],
]);

it('queues the purge as a system job on the default queue', function () {
    $job = new PurgeEdgeCache(['https://example.ua/olena']);

    expect($job->queue)->toBe('default');
});
