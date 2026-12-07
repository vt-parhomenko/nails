<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\BroadcastText;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Tenants\Contracts\TenantDirectory;

/**
 * send_broadcast (draft_broadcast, арх. 8.5.3, 8.5.7 сценарій 5). **Етап 1: каналів ще немає, outbox не пишеться**
 * (таблиця outbound_messages і диспетчер — 2.1.2): пункт нічого не надсилає, а картка (і до, і після підтвердження)
 * дає для кожної отримувачки ручні дії contact_action з уже персоналізованим текстом — зателефонувати, «Надіслати SMS
 * зі свого телефона» (smsto: з sms_body), поділитися, скопіювати. Тож після запуску каналів нічого старого не
 * розішлеться. Отримувачку можна прибрати (PATCH exclude recipient), текст — змінити (PATCH edit text / sms_text).
 */
final class BroadcastHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly ClientDirectory $clients,
        private readonly TenantDirectory $tenants,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        return ['dates' => [], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $recipients = array_values(array_filter((array) $item->param('recipients'), 'is_array'));
        $excluded = array_values(array_map('strval', (array) $item->param('excluded')));
        $summaries = $this->clients->summaries(array_values(array_unique(array_map(static fn (array $r): string => (string) ($r['client_id'] ?? ''), $recipients))));
        $text = (string) $item->stringParam('text');
        $sms = $item->stringParam('sms_text') ?? $text;
        $include = $item->param('include_booking_link') === true;
        $link = $include || BroadcastText::hasLink($text) || BroadcastText::hasLink($sms) ? $this->tenants->bookingUrl($run->tenantId()) : null;

        if ($include && ! BroadcastText::hasLink($text)) {
            $text .= ' {посилання}';
        }

        $rows = [];

        foreach ($recipients as $recipient) {
            $client = $summaries[(string) ($recipient['client_id'] ?? '')] ?? null;

            if ($client === null || in_array($client->id, $excluded, true)) {
                continue;
            }

            $first = CancelAppointmentHandler::firstName($client->displayName);
            $date = is_string($recipient['date'] ?? null) ? self::date($recipient['date']) : '';
            $time = is_string($recipient['start'] ?? null) ? $recipient['start'] : '';
            $rows[] = [
                'client_id' => $client->id,
                'label' => trim($first.' '.$time),
                'phone' => $client->phoneE164,
                'text' => BroadcastText::personalize($text, $first, $date, $time, $link),
                'sms_body' => BroadcastText::personalize($sms, $first, $date, $time, $link),
            ];
        }

        return ['recipients' => $rows, 'excluded' => count($excluded)];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $recipients = array_values(array_filter((array) ($preview['recipients'] ?? []), 'is_array'));
        $withoutPhone = array_values(array_filter($recipients, static fn (array $r): bool => ! is_string($r['phone'] ?? null)));
        $warnings = $withoutPhone === [] ? [] : [['code' => 'no_phone', 'text' => (string) __('agent.plan.warning.no_phone', [
            'list' => implode(', ', array_map(static fn (array $r): string => (string) ($r['label'] ?? ''), $withoutPhone)),
        ])]];

        // Етап 1: нічого не надсилаємо й outbox не пишемо — повідомлення надсилає майстер сам (contact_action).
        return new ItemOutcome($warnings, result: ['manual' => true, 'recipients' => count($recipients)]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $text = (string) $item->stringParam('text');
        $blocks = [
            Blocks::header((string) __('agent.plan.broadcast_header')),
            Blocks::textEditable('text', (string) __('agent.plan.broadcast_text'), $text, 'sms_text', $item->stringParam('sms_text') ?? $text),
            Blocks::lines([(string) __('agent.plan.broadcast_manual')]),
        ];

        foreach ((array) ($p['recipients'] ?? []) as $r) {
            if (is_array($r)) {
                $blocks[] = Blocks::contactAction(
                    (string) ($r['client_id'] ?? ''),
                    (string) ($r['label'] ?? ''),
                    is_string($r['phone'] ?? null) ? $r['phone'] : null,
                    (string) ($r['text'] ?? ''),
                    (string) ($r['sms_body'] ?? ''),
                );
            }
        }

        return [...$blocks, ...ItemCards::problem($item), ...ItemCards::warnings($item)];
    }

    public function summary(PlanItem $item): string
    {
        return (string) trans_choice('agent.plan.broadcast_summary', count((array) ($item->preview()['recipients'] ?? [])));
    }
}
