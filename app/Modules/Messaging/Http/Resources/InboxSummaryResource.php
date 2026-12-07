<?php

namespace App\Modules\Messaging\Http\Resources;

use App\Modules\Messaging\Data\InboxSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Лічильники скриньки для бейджа вкладки «Розмови» (GET /conversations/summary, задача 2.1.3).
 *
 * @property-read InboxSummary $resource
 */
final class InboxSummaryResource extends JsonResource
{
    public function __construct(InboxSummary $summary)
    {
        parent::__construct($summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Розмов, що чекають на майстра. */
            'attention' => (int) $this->resource->attention,
            /** Розмов із непрочитаними повідомленнями клієнток. */
            'unread' => (int) $this->resource->unread,
        ];
    }
}
