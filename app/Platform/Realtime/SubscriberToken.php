<?php

namespace App\Platform\Realtime;

use Carbon\CarbonImmutable;

/**
 * Токен підписника Mercure (арх. 7.3, 7.7) і підписка, яку він дозволяє: клієнт відкриває subscribeUrl() із заголовком
 * Authorization: Bearer <token> і отримує лише приватні оновлення своїх топіків.
 */
final readonly class SubscriberToken
{
    /**
     * @param  non-empty-list<TopicMatcher>  $topics
     */
    public function __construct(
        public string $token,
        public CarbonImmutable $expiresAt,
        public string $hubUrl,
        public array $topics,
    ) {}

    /** Адреса підписки: хаб із параметрами match/match_urlpattern — саме ті матчери, які дозволяє токен. */
    public function subscribeUrl(): string
    {
        $query = array_map(
            static fn (TopicMatcher $topic): string => $topic->queryParameter().'='.rawurlencode($topic->match),
            $this->topics,
        );

        return $this->hubUrl.'?'.implode('&', $query);
    }
}
