<?php

namespace App\Platform\Realtime;

/**
 * Директиви хаба Mercure 1.x у FrankenPHP (арх. 7.7, 14.2, спайк 1.1.S1). Octane 2.26 вставляє їх блоком
 * mercure { … } у плейсхолдер {$CADDY_SERVER_EXTRA_DIRECTIVES} маршруту PHP у deploy/Caddyfile (config octane.mercure).
 * Хаб працює на /.well-known/mercure кожного хоста (api.* — Bearer, app.* — cookie, внутрішній app:8080 — публікація).
 */
final class MercureHub
{
    public const string NAME = 'nails';

    /**
     * null — хаб вимкнено (не задано ключів): /.well-known/mercure тоді йде в Laravel (404).
     *
     * @param  array<string, mixed>  $config  config('realtime')
     * @return array<string, mixed>|null
     */
    public static function directives(array $config): ?array
    {
        if (! self::filled($config['publisher_key'] ?? null) || ! self::filled($config['subscriber_key'] ?? null)) {
            return null;
        }

        return [
            // Caddyfile імпортує маршрут PHP двічі (хост адмінки й решта хостів), тож хабів два. Безіменний хаб
            // дозволено лише один, а однакова назва дає обом той самий транспорт: публікація через будь-який хост
            // доходить до підписників на всіх.
            'name' => self::NAME,
            // Довіряємо одному видавцю токенів — самому серверу (iss). Ключі хаб читає з оточення під час запуску.
            'issuer '.$config['issuer'] => [
                'publisher' => ['jwt' => '{env.MERCURE_PUBLISHER_JWT_KEY} HS256'],
                'subscriber' => ['jwt' => '{env.MERCURE_SUBSCRIBER_JWT_KEY} HS256'],
            ],
            // aud однаковий для всіх адрес хаба (публічної й внутрішньої).
            'resource_identifier' => $config['audience'],
            // Без історії: SSE не є джерелом істини, після перепідключення клієнт дочитує стан через REST (арх. 7.7).
            // Не потрібні ні файл BoltDB, ні том.
            'transport' => 'local',
            'heartbeat' => $config['heartbeat'],
            // З'єднання не ротуються за таймером (типово 600 с): живуть до exp токена (80–100 % залишку строку, ≤ 1 год)
            // або розриву. На зупинці хаб закриває їх одразу, клієнти перепідключаються.
            'write_timeout' => '0s',
            'cookie_name' => self::filled($config['cookie_name'] ?? null) ? $config['cookie_name'] : false,
        ];
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }
}
