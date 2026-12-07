<?php

namespace App\Modules\Clients\Http\Resources;

use App\Modules\Clients\Data\ChannelIdentityView;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ідентичність клієнта в каналі (арх. 4.5, 7.4; задача 2.1.1): відповідь link/unlink і канали в картці клієнта
 * («Telegram ✓, телефон підтверджено», «Кандидат» з «Об'єднати»). Моменти — у зсуві часового поясу тенанта.
 *
 * @property-read ChannelIdentityView $resource
 */
final class ChannelIdentityResource extends JsonResource
{
    public function __construct(ChannelIdentityView $identity, private readonly string $timezone)
    {
        parent::__construct($identity);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $identity = $this->resource;

        return [
            'id' => $identity->id,
            /** Канал: `telegram`, `viber`, `instagram`, `sms`. */
            'channel' => $identity->channel->value,
            /** Клієнт ідентичності або `null` (не прив'язана). */
            'client_id' => $identity->clientId,
            /**
             * Як прив'язана: `verified` — за підтвердженим телефоном (свій контакт у Telegram); `by_staff` — прив'язав
             * майстер; `candidate` — номер не підтверджено («Можливо, це …», «Об'єднати»): у каналі видно лише записи,
             * створені самою ідентичністю; `unlinked` — без клієнта.
             */
            'link_status' => $identity->linkStatus->value,
            /** Ім'я з профілю каналу або `null`. */
            'display_name' => $identity->displayName,
            /** Username у каналі (без `@`) або `null`. */
            'username' => $identity->username,
            /** Телефон ідентичності в E.164 або `null`. */
            'phone' => $identity->phoneE164,
            /** Телефон підтверджено (клієнт поділився своїм контактом). */
            'phone_verified' => $identity->phoneVerifiedAt !== null,
            /** Бот може написати першим: клієнт натискав Start чи дав дозвіл і не заблокував бота. */
            'can_message' => $identity->reachable(),
            /** Клієнт заблокував бота: нагадування йдуть SMS. */
            'bot_blocked' => $identity->blockedBotAt !== null,
            /**
             * Останнє повідомлення чи дія клієнта в каналі.
             *
             * @format date-time
             */
            'last_inbound_at' => $this->moment($identity->lastInboundAt),
            /** @format date-time */
            'created_at' => (string) $this->moment($identity->createdAt),
        ];
    }

    private function moment(?CarbonInterface $moment): ?string
    {
        return $moment?->toImmutable()->setTimezone($this->timezone)->toIso8601String();
    }
}
