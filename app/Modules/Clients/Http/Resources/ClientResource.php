<?php

namespace App\Modules\Clients\Http\Resources;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\ClientViews;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Клієнт у API майстра (GET/POST/PATCH /clients, арх. 4.5, 7.4). Моменти — у зсуві часового поясу тенанта.
 *
 * Зі сторінки списку приходить модель: курсор наступної сторінки береться з полів сортування самої моделі
 * (search_name, id), тож ресурс тримає її як resource, а віддає — ClientView.
 *
 * @property-read Client|ClientView $resource
 */
final class ClientResource extends JsonResource
{
    private readonly ClientView $client;

    /**
     * @param  list<ChannelIdentityView>|null  $channels  ідентичності в каналах — лише в картці (GET /clients/{id})
     */
    public function __construct(Client|ClientView $client, private readonly string $timezone, private readonly ?array $channels = null)
    {
        parent::__construct($client);
        $this->client = $client instanceof Client ? ClientViews::view($client) : $client;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $client = $this->client;

        return [
            'id' => $client->id,
            'display_name' => $client->displayName,
            /** Телефон у форматі E.164 або `null`. */
            'phone' => $client->phoneE164,
            'notes' => $client->notes,
            /** Звідки клієнт прийшов уперше: `web` (сторінка запису), `staff_app` (вніс майстер) тощо. */
            'first_channel' => $client->firstChannel,
            /** Майстер, що створив клієнта (`staff_id`), або `null`. */
            'created_by_staff_id' => $client->createdByStaffId,
            'preferred_staff_id' => $client->preferredStaffId,
            /** У чорному списку: сам записатися не може в жодному каналі (сторінка запису відповідає «зв'яжіться з майстром»). */
            'is_blocked' => $client->blockedAt !== null,
            /** @format date-time */
            'blocked_at' => $this->moment($client->blockedAt),
            'blocked_reason' => $client->blockedReason,
            /** Хто заблокував (`staff_id`). */
            'blocked_by' => $client->blockedBy,
            /** Записи, крім скасованих і відхилених. */
            'visits_count' => $client->visitsCount,
            /** Виконані записи. */
            'completed_visits_count' => $client->completedVisitsCount,
            'no_show_count' => $client->noShowCount,
            /**
             * Початок останнього виконаного запису.
             *
             * @format date-time
             */
            'last_visit_at' => $this->moment($client->lastVisitAt),
            /** @format date-time */
            'created_at' => (string) $this->moment($client->createdAt),
            /** Версія для `If-Match` у `PATCH`. */
            'version' => $client->version,
            /**
             * Клієнт у каналах (Telegram тощо): прив'язані за підтвердженим телефоном чи майстром, далі кандидати
             * («Можливо, це …» — `POST /channel-identities/{id}/link`). Лише в картці клієнта.
             */
            'channels' => $this->when($this->channels !== null, fn (): array => collect($this->channels ?? [])
                ->map(fn (ChannelIdentityView $identity): array => (new ChannelIdentityResource($identity, $this->timezone))->toArray(request()))
                ->values()->all()),
        ];
    }

    private function moment(?CarbonInterface $moment): ?string
    {
        return $moment?->toImmutable()->setTimezone($this->timezone)->toIso8601String();
    }
}
