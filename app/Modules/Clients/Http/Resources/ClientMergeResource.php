<?php

namespace App\Modules\Clients\Http\Resources;

use App\Modules\Clients\Data\ClientMergeView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Склейка клієнтів (POST /clients/merge, POST /client-merges/{id}/revert, арх. 4.5) з обома картками після дії.
 *
 * @property-read ClientMergeView $resource
 */
final class ClientMergeResource extends JsonResource
{
    public function __construct(private readonly ClientMergeView $merge, private readonly string $timezone)
    {
        parent::__construct($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $merge = $this->merge;

        return [
            /** Для `POST /client-merges/{id}/revert`. */
            'id' => $merge->id,
            'from_client_id' => $merge->fromClientId,
            'into_client_id' => $merge->intoClientId,
            /** `manual` — вручну, `verified_phone` — за підтвердженим телефоном у каналі. */
            'reason' => $merge->reason,
            /** @format date-time */
            'created_at' => $merge->createdAt->setTimezone($this->timezone)->toIso8601String(),
            /**
             * Коли роз'єднано; `null` — склейка діє.
             *
             * @format date-time
             */
            'reverted_at' => $merge->revertedAt?->setTimezone($this->timezone)->toIso8601String(),
            /** Клієнт, якого об'єднали (після склейки в списках його немає). */
            'from_client' => new ClientResource($merge->fromClient, $this->timezone),
            /** Клієнт, який лишився. */
            'into_client' => new ClientResource($merge->intoClient, $this->timezone),
        ];
    }
}
