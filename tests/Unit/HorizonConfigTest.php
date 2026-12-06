<?php

/*
 * Supervisor-и, черги й з'єднання Horizon мають відповідати арх. 9.4.
 */

it('defines all supervisors with their queues and connections', function () {
    $supervisors = collect(config('horizon.defaults'))
        ->map(fn (array $s): array => [$s['connection'], $s['queue']])
        ->all();

    expect($supervisors)->toBe([
        'fast' => ['redis', ['webhooks', 'notifications', 'default']],
        'sms' => ['redis-long', ['sms']],
        'ai-master' => ['redis-long', ['ai-master']],
        'ai-bg' => ['redis-long', ['ai-client', 'ai-guard']],
        'low' => ['redis-long', ['media', 'ai-maint', 'low']],
    ]);
});

it('keeps every supervisor timeout below the retry_after of its connection', function () {
    foreach (config('horizon.defaults') as $name => $supervisor) {
        $retryAfter = config("queue.connections.{$supervisor['connection']}.retry_after");

        expect($supervisor['timeout'])->toBeLessThan($retryAfter, "supervisor {$name}");
    }
});

it('configures both queue connections on redis-queue with after_commit', function (string $connection, int $retryAfter) {
    expect(config("queue.connections.{$connection}"))
        ->toMatchArray([
            'driver' => 'redis',
            'connection' => 'default',
            'retry_after' => $retryAfter,
            'after_commit' => true,
        ]);
})->with([
    ['redis', 90],
    ['redis-long', 360],
]);

it('polls the fast queues every second so realtime events reach the app quickly', function () {
    // Публікації realtime (calendar.changed) ідуть через notifications: типові 3 с сну порожньої черги — більша
    // частина затримки «зміна → подія в застосунку» (задача 1.2.11, арх. 7.7).
    expect(config('horizon.defaults.fast.sleep'))->toBe(1);
});
