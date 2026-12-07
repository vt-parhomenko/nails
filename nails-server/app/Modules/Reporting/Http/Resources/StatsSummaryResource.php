<?php

namespace App\Modules\Reporting\Http\Resources;

use App\Modules\Booking\Data\ActorCancellations;
use App\Modules\Booking\Data\ServiceUsage;
use App\Modules\Booking\Data\SourceUsage;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Reporting\Data\StatsSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/stats/summary (арх. 7.4, задача 1.2.10). Гроші — копійки + currency (арх. 7.1).
 *
 * @property-read StatsSummary $resource
 */
final class StatsSummaryResource extends JsonResource
{
    public function __construct(private readonly StatsSummary $summary)
    {
        parent::__construct($summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = $this->summary;
        $stats = $summary->appointments;

        return [
            /** @format date */
            'from' => $summary->range->from->toDateString(),
            /** @format date */
            'to' => $summary->range->to->toDateString(),
            /** Майстер, за яким пораховано; `null` — уся студія. */
            'staff_id' => $summary->staffId,
            /** Часовий пояс IANA тенанта, у якому задано дати періоду. */
            'timezone' => $summary->timezone,
            'currency' => $summary->currency,
            /** Записи періоду (за часом візиту) за статусами; `total` — усі. */
            'appointments' => [
                'total' => $stats->total(),
                'pending' => $stats->count(AppointmentStatus::Pending),
                'confirmed' => $stats->count(AppointmentStatus::Confirmed),
                'completed' => $stats->count(AppointmentStatus::Completed),
                'cancelled' => $stats->count(AppointmentStatus::Cancelled),
                'declined' => $stats->count(AppointmentStatus::Declined),
                /** Неявки. */
                'no_show' => $stats->count(AppointmentStatus::NoShow),
            ],
            /** Скасовані записи періоду: хто скасував. */
            'cancellations' => [
                'total' => $stats->count(AppointmentStatus::Cancelled),
                // (int): Scramble виводить з лічильника `$count = 0` у циклі константу 0 (`const: 0` у openapi.json) і
                // ігнорує @var int як «надлишковий»; приведення дає просто ціле.
                /** Клієнт: сторінка запису, Mini App, клієнтський агент. */
                'by_client' => (int) $summary->cancelledBy(StatsSummary::CLIENT_ACTORS),
                /** Майстер: застосунок, адмінка, голосовий агент. */
                'by_staff' => (int) $summary->cancelledBy(StatsSummary::STAFF_ACTORS),
                /** Система, оператор або невідомо хто. */
                'by_other' => $summary->cancelledByOthers(),
                /** Докладно за актором журналу (`staff`, `master_agent`, `client_web`, …), без нулів. */
                'by_actor' => collect($stats->cancelledBy)->map(fn (ActorCancellations $row): array => [
                    'actor' => $row->actor,
                    'appointments' => $row->appointments,
                ])->values()->all(),
            ],
            /** Виручка — сума фактичних сум (`final_price_amount`) виконаних записів, у копійках. */
            'revenue_amount' => $stats->revenueAmount,
            /** Середній чек виконаного запису в копійках; `null` — виконаних записів немає. */
            'average_check_amount' => $summary->averageCheckAmount(),
            /** До 5 послуг, що найчастіше були у виконаних записах; назва — з найновішого запису. */
            'top_services' => collect($stats->topServices)->map(fn (ServiceUsage $service): array => [
                'service_id' => $service->serviceId,
                'name' => $service->name,
                'kind' => $service->kind,
                /** У скількох виконаних записах була послуга. */
                'visits' => $service->visits,
            ])->values()->all(),
            /** Звідки прийшли записи періоду (у будь-якому статусі): канал і мітка посилання (`qr`, `ig`, `link`, `tg` або `null`). */
            'sources' => collect($stats->sources)->map(fn (SourceUsage $source): array => [
                'source' => $source->source,
                'referral_src' => $source->referralSrc,
                'appointments' => $source->appointments,
            ])->values()->all(),
            /**
             * Клієнти з візитом у періоді (запис, крім скасованого й відхиленого): повторні — з візитом і раніше
             * (до цього майстра, якщо статистика майстра), нові — решта.
             */
            'clients' => [
                'total' => $stats->clients,
                'new' => $stats->newClients,
                'returning' => $stats->returningClients,
            ],
        ];
    }
}
