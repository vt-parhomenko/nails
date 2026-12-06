<?php

namespace App\Modules\Identity\Http\Resources;

use App\Platform\Realtime\SubscriberToken;
use App\Platform\Realtime\TopicMatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Відповідь POST /api/v1/realtime/token (арх. 7.3, 7.7).
 *
 * @property-read SubscriberToken $resource
 */
final class RealtimeTokenResource extends JsonResource
{
    public function __construct(private readonly SubscriberToken $token, private readonly string $timezone)
    {
        parent::__construct($token);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** JWT підписника для заголовка `Authorization: Bearer <token>` запиту підписки (SSE). */
            'token' => $this->token->token,
            'token_type' => 'Bearer',
            /**
             * Кінець строку дії. Хаб сам закриває підписку незадовго до нього (через 80–100 % залишку строку), тож
             * перед кожним перепідключенням варто брати новий токен.
             *
             * @format date-time
             */
            'expires_at' => $this->token->expiresAt->setTimezone($this->timezone)->toIso8601String(),
            /**
             * Готова адреса підписки (GET, `Accept: text/event-stream`): хаб із параметрами `match`/`match_urlpattern`.
             * Події: `calendar.changed {from, to}` у топіках майстрів (дати Y-m-d включно, `to: null` — безстроково).
             */
            'subscribe_url' => $this->token->subscribeUrl(),
            /** Топіки, які дозволяє токен (ті самі, що в `subscribe_url`). */
            'topics' => collect($this->token->topics)->map(static fn (TopicMatcher $topic): array => [
                'match' => $topic->match,
                /** `exact` — точний топік, `urlpattern` — шаблон URL Pattern (напр. усі майстри тенанта). */
                'match_type' => $topic->type,
            ])->values()->all(),
        ];
    }
}
