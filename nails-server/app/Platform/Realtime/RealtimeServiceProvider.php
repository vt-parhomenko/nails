<?php

namespace App\Platform\Realtime;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Realtime (арх. 7.7): токени Mercure, топіки, публікація і директиви вбудованого хаба для Octane.
 */
final class RealtimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RealtimeTopics::class, fn (): RealtimeTopics => new RealtimeTopics((string) config('realtime.topic_base')));

        $this->app->bind(MercureTokens::class, fn (): MercureTokens => new MercureTokens(
            issuer: (string) config('realtime.issuer'),
            audience: (string) config('realtime.audience'),
            publicUrl: (string) config('realtime.public_url'),
            publisherKey: self::stringOrNull(config('realtime.publisher_key')),
            subscriberKey: self::stringOrNull(config('realtime.subscriber_key')),
            subscriberTtl: (int) config('realtime.subscriber_ttl'),
            publisherTtl: (int) config('realtime.publisher_ttl'),
        ));

        // Хаб і ключ видавця є — HTTP POST у хаб, інакше лише журнал (тести, CI).
        $this->app->bind(RealtimePublisher::class, function (Application $app): RealtimePublisher {
            $hubUrl = self::stringOrNull(config('realtime.hub_url'));

            return $hubUrl !== null && self::stringOrNull(config('realtime.publisher_key')) !== null
                ? new MercurePublisher($app->make(HttpFactory::class), $app->make(MercureTokens::class), $hubUrl)
                : $app->make(NullRealtimePublisher::class);
        });

        // Директиви хаба для octane:frankenphp (config/octane.php лишає mercure = null): одне джерело — config/realtime.php.
        if (config('octane.mercure') === null) {
            config(['octane.mercure' => MercureHub::directives((array) config('realtime'))]);
        }
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
