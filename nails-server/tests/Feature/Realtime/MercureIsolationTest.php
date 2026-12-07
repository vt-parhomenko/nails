<?php

use App\Platform\Realtime\MercurePublisher;
use App\Platform\Realtime\MercureTokens;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\RealtimeUpdate;
use App\Platform\Realtime\TopicMatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Tests\Support\Api\MasterApi;
use Tests\Support\Realtime\MercureTestHub;
use Tests\Support\Realtime\SseSubscription;

/*
 * Ізоляція топіків Mercure на справжньому хабі (арх. 5.7 п. 8, задача 1.2.11): токен підписника тенанта A не отримує
 * оновлень B, токен майстра не отримує топіків іншого майстра, хоч би які матчери він передав у підписці. Токени —
 * з POST /api/v1/realtime/token, публікація — MercurePublisher (HTTP POST з JWT видавця), хаб — бінарник FrankenPHP
 * з директивами MercureHub::directives() (tests/Support/Realtime/MercureTestHub.php).
 */

/** @var list<SseSubscription> $openSubscriptions */
$openSubscriptions = [];

/**
 * @return array{token: string, subscribe_url: string}
 */
function realtimeTokenFor(array $member): array
{
    app('auth')->forgetGuards();

    $response = test()->withToken(MasterApi::token($member['user'], $member['tenant']))
        ->postJson('/api/v1/realtime/token')
        ->assertCreated();

    return ['token' => $response->json('data.token'), 'subscribe_url' => $response->json('data.subscribe_url')];
}

function hubPublisher(MercureTestHub $hub): MercurePublisher
{
    return new MercurePublisher(app(HttpFactory::class), app(MercureTokens::class), $hub->url());
}

beforeEach(function () {
    $this->hub = MercureTestHub::instance((array) config('realtime'));
});

afterEach(function () use (&$openSubscriptions) {
    foreach ($openSubscriptions as $subscription) {
        $subscription->close();
    }

    $openSubscriptions = [];
});

it('delivers each private update only to subscribers whose token allows its topic', function () use (&$openSubscriptions) {
    $ownerA = MasterApi::member('owner', ['mode' => 'studio'], name: 'Власниця A');
    $masterA1 = MasterApi::member('master', tenantId: $ownerA['tenant'], name: 'Майстер A1');
    $masterA2 = MasterApi::member('master', tenantId: $ownerA['tenant'], name: 'Майстер A2');
    $ownerB = MasterApi::member('owner', name: 'Власниця B');

    $tokens = [
        'ownerA' => realtimeTokenFor($ownerA),
        'masterA1' => realtimeTokenFor($masterA1),
        'masterA2' => realtimeTokenFor($masterA2),
        'ownerB' => realtimeTokenFor($ownerB),
    ];

    $topics = app(RealtimeTopics::class);
    $base = (string) config('realtime.topic_base');
    $subscribe = function (string $token, string $url) use (&$openSubscriptions): SseSubscription {
        $subscription = SseSubscription::open($url, ['Authorization' => "Bearer {$token}"]);
        $openSubscriptions[] = $subscription;

        expect($subscription->status)->toBe(200);

        return $subscription;
    };

    $streams = [
        // Кожен зі своєю підпискою з API.
        'ownerA' => $subscribe($tokens['ownerA']['token'], $this->hub->localize($tokens['ownerA']['subscribe_url'])),
        'masterA1' => $subscribe($tokens['masterA1']['token'], $this->hub->localize($tokens['masterA1']['subscribe_url'])),
        'masterA2' => $subscribe($tokens['masterA2']['token'], $this->hub->localize($tokens['masterA2']['subscribe_url'])),
        'ownerB' => $subscribe($tokens['ownerB']['token'], $this->hub->localize($tokens['ownerB']['subscribe_url'])),
        // Майстер A1 просить у підписці все, що бачить власниця A (усіх майстрів і її топік користувача).
        'masterA1AsOwner' => $subscribe($tokens['masterA1']['token'], $this->hub->localize($tokens['ownerA']['subscribe_url'])),
        // Тенант B просить топіки всіх тенантів шаблонами.
        'ownerBEverything' => $subscribe($tokens['ownerB']['token'], $this->hub->url()
            .'?match_urlpattern='.rawurlencode($base.'/rt/t/:tenant/s/:staff')
            .'&match_urlpattern='.rawurlencode($base.'/rt/t/:tenant/u/:user')),
        // Тенант B просить топіки A точними матчерами.
        'ownerBAsOwnerA' => $subscribe($tokens['ownerB']['token'], $this->hub->localize($tokens['ownerA']['subscribe_url'])),
    ];

    // Веб (етап 3): той самий токен у cookie хаба (типова назва __Secure-mercure_access_token).
    $streams['ownerACookie'] = SseSubscription::open($this->hub->localize($tokens['ownerA']['subscribe_url']), [
        'Cookie' => '__Secure-mercure_access_token='.$tokens['ownerA']['token'],
    ]);
    $openSubscriptions[] = $streams['ownerACookie'];
    expect($streams['ownerACookie']->status)->toBe(200);

    $updates = [
        'A/s/owner' => $topics->staff($ownerA['tenant'], $ownerA['staff']),
        'A/s/master1' => $topics->staff($ownerA['tenant'], $masterA1['staff']),
        'A/s/master2' => $topics->staff($ownerA['tenant'], $masterA2['staff']),
        'A/u/owner' => $topics->user($ownerA['tenant'], $ownerA['user']),
        'A/u/master1' => $topics->user($ownerA['tenant'], $masterA1['user']),
        'B/s/owner' => $topics->staff($ownerB['tenant'], $ownerB['staff']),
        'B/u/owner' => $topics->user($ownerB['tenant'], $ownerB['user']),
    ];

    $publisher = hubPublisher($this->hub);

    foreach ($updates as $label => $topic) {
        $publisher->publish(new RealtimeUpdate([$topic], 'probe', ['label' => $label]));
    }

    // Останнім — маркер у всі топіки (канонічний + альтернативні): кожен підписник має право хоча б на один, а хаб
    // доставляє підписнику оновлення по черзі, тож після маркера все, що мало дійти, уже дійшло.
    $publisher->publish(new RealtimeUpdate(array_values($updates), 'done', ['label' => 'done']));

    $received = [];

    foreach ($streams as $name => $stream) {
        $stream->readUntil(fn (array $events): bool => in_array('done', array_column($events, 'type'), true));
        $received[$name] = array_column($stream->data('probe'), 'label');

        expect($stream->data('done'))->toHaveCount(1, "{$name} did not receive the marker");
    }

    expect($received)->toBe([
        'ownerA' => ['A/s/owner', 'A/s/master1', 'A/s/master2', 'A/u/owner'],
        'masterA1' => ['A/s/master1', 'A/u/master1'],
        'masterA2' => ['A/s/master2'],
        'ownerB' => ['B/s/owner', 'B/u/owner'],
        // Матчер підписки лише вибирає, токен вирішує, що можна отримати: вужче з двох.
        'masterA1AsOwner' => ['A/s/master1'],
        'ownerBEverything' => ['B/s/owner', 'B/u/owner'],
        'ownerBAsOwnerA' => [],
        'ownerACookie' => ['A/s/owner', 'A/s/master1', 'A/s/master2', 'A/u/owner'],
    ]);
});

it('refuses subscriptions without a valid subscriber token and publications without the publisher key', function () {
    $owner = MasterApi::member();
    $token = realtimeTokenFor($owner);
    $url = $this->hub->localize($token['subscribe_url']);
    $topic = app(RealtimeTopics::class)->staff($owner['tenant'], $owner['staff']);

    // Анонімна підписка вимкнена.
    expect(SseSubscription::open($url, [])->status)->toBe(401);

    // Токен, підписаний іншим ключем, і прострочений токен.
    $foreignKey = new MercureTokens('https://example.ua', (string) config('realtime.audience'), $this->hub->url(), null, str_repeat('x', 48), 3600, 300);
    expect(SseSubscription::open($url, ['Authorization' => 'Bearer '.$foreignKey->subscriber('x', [TopicMatcher::exact($topic)])->token])->status)->toBe(401);

    $expired = app(MercureTokens::class)->subscriber('x', [TopicMatcher::exact($topic)], now()->subHours(2)->toImmutable());
    expect(SseSubscription::open($url, ['Authorization' => "Bearer {$expired->token}"])->status)->toBe(401);

    // Токен видавця не годиться для підписки, токен підписника — для публікації.
    expect(SseSubscription::open($url, ['Authorization' => 'Bearer '.app(MercureTokens::class)->publisher()])->status)->toBe(401);

    $publish = app(HttpFactory::class)->withToken($token['token'])
        ->withBody('topic='.rawurlencode($topic).'&data=x&private=on', 'application/x-www-form-urlencoded')
        ->post($this->hub->url());
    expect($publish->status())->toBe(401);

    // Справжній токен видавця публікує.
    hubPublisher($this->hub)->publish(new RealtimeUpdate([$topic], 'probe', []));
});

it('isolates only through private updates: a public one reaches any matching subscription (control)', function () use (&$openSubscriptions) {
    // Контроль, що перевірка вище не холоста: підписка тенанта B з матчерами A справді вибирає топіки A, і без
    // private=on хаб доставив би їй оновлення. MercurePublisher завжди публікує приватно.
    $ownerA = MasterApi::member();
    $ownerB = MasterApi::member();
    $tokenA = realtimeTokenFor($ownerA);
    $tokenB = realtimeTokenFor($ownerB);
    $topicA = app(RealtimeTopics::class)->staff($ownerA['tenant'], $ownerA['staff']);

    $nosy = SseSubscription::open($this->hub->localize($tokenA['subscribe_url']), ['Authorization' => "Bearer {$tokenB['token']}"]);
    $openSubscriptions[] = $nosy;
    expect($nosy->status)->toBe(200);

    hubPublisher($this->hub)->publish(new RealtimeUpdate([$topicA], 'probe', ['label' => 'private']));
    app(HttpFactory::class)->withToken(app(MercureTokens::class)->publisher())
        ->withBody('topic='.rawurlencode($topicA).'&type=probe&data='.rawurlencode('{"label":"public"}'), 'application/x-www-form-urlencoded')
        ->post($this->hub->url())
        ->throw();

    $nosy->readUntil(fn (array $events): bool => $events !== []);

    expect(array_column($nosy->data('probe'), 'label'))->toBe(['public']);
});
