<?php

namespace App\Modules\Ai\Journal;

use App\Modules\Ai\Agent\AgentText;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;
use Throwable;

/**
 * Людські тексти журналу дій (задача 1.6.6, resources/lang/uk/action_log.php): хто (actor.label), що зроблено (title)
 * і подробиці (details: клієнтка коротким ім'ям, дата з днем тижня, час, послуга, майстер).
 *
 * Мінімум ПД: клієнтка — лише видима учаснику й лише «Олена П.» (стерта — позначка стирання, рядок client.erase —
 * без імені); телефонів, нотаток, коментарів, причин і стану before/after у текстах немає. Майстер у подробицях — лише
 * коли зміна стосується не того, хто дивиться (власниця студії бачить зміни майстрів).
 */
final class ActionLogText
{
    public function actor(LoggedRow $row, LoggedNames $names): string
    {
        $isMe = $row->userId !== null && $row->userId === $names->viewer->userId;
        $name = $row->actorId === null ? null : ($names->staff[$row->actorId] ?? null);

        return match ($row->actor) {
            ActorKind::Staff => $isMe ? self::t('actor.me') : ($name ?? self::t('actor.staff')),
            ActorKind::MasterAgent => $isMe || $name === null ? self::t('actor.assistant') : self::t('actor.assistant_of', ['name' => $name]),
            ActorKind::ClientAgent => self::t('actor.client_agent'),
            ActorKind::ClientWeb => self::t('actor.client_web'),
            ActorKind::ClientTgApp => self::t('actor.client_tg_app'),
            ActorKind::System => self::t('actor.system'),
            ActorKind::Ops => self::t('actor.ops'),
        };
    }

    public function title(LoggedRow $row): string
    {
        $key = 'action_log.op.'.$row->operation;

        if ($row->operation === 'schedule_exception.create') {
            $key .= '.'.($row->string('mode') ?? 'replace');
        } elseif ($row->operation === 'schedule_exception.delete') {
            $key .= $row->string('mode') === 'day_off' ? '.day_off' : '.default';
        } elseif ($row->operation === 'conversation.ai_state') {
            $key .= $row->string('ai_state') === 'ai_active' ? '.ai_active' : (($row->after['pin_human'] ?? false) === true ? '.pinned' : '.human_active');
        }

        $text = Lang::has($key) ? __($key) : null;

        return is_string($text) ? $text : self::t('fallback');
    }

    public function details(LoggedRow $row, LoggedNames $names): ?string
    {
        try {
            $details = match ($row->entityType) {
                'appointment' => $this->appointment($row, $names),
                'client' => $row->operation === 'client.erase' ? null : $this->client($row->entityId, $names),
                'schedule_exception' => $this->exception($row, $names),
                'staff' => $this->staff($row, $names),
                'booking_rules' => $this->period($row),
                'service' => $this->service($row, $names),
                default => null,
            };
        } catch (Throwable) {
            // Старий рядок з іншим форматом стану не валить сторінку журналу: лише без подробиць.
            $details = null;
        }

        return $details === null || $details === '' ? null : $details;
    }

    private function appointment(LoggedRow $row, LoggedNames $names): ?string
    {
        $digest = $names->appointments[$row->entityId] ?? null;
        $client = $digest === null ? null : self::shortName($digest->clientName);

        if ($row->operation === 'appointment.reschedule' && ($from = self::moment($row->before['starts_at'] ?? null)) !== null
            && ($to = self::moment($row->after['starts_at'] ?? null)) !== null) {
            $when = self::t('details.moved', ['from' => $this->when($from, $names), 'to' => $this->when($to, $names)]);
        } else {
            $start = self::moment($row->after['starts_at'] ?? null) ?? $digest?->startsAt;
            $when = $start === null ? null : $this->when($start, $names);
        }

        $text = implode(', ', array_filter([$client, $when], static fn (?string $part): bool => $part !== null && $part !== ''));

        if ($row->operation === 'appointment.create' && $digest !== null && $digest->services !== []) {
            $text .= ' · '.implode(', ', array_column($digest->services, 'name'));
        }

        $staffId = $row->string('staff_id') ?? $digest?->staffId;

        return self::join($text, $this->otherStaff($staffId, $names));
    }

    private function client(string $clientId, LoggedNames $names): ?string
    {
        $client = $names->clients[$clientId] ?? null;

        return $client === null ? null : self::shortName($client->displayName);
    }

    private function exception(LoggedRow $row, LoggedNames $names): ?string
    {
        $dates = $this->dates($row->string('date_from'), $row->string('date_to'));
        $work = [];
        $breaks = [];

        // Інтервали — лише з повного стану (створення, скасування), не з часткової зміни.
        if ($row->operation !== 'schedule_exception.update' && is_array($intervals = $row->value('intervals'))) {
            foreach ($intervals as $interval) {
                if (! is_array($interval) || ! is_string($interval['start'] ?? null) || ! is_string($interval['end'] ?? null)) {
                    continue;
                }

                $span = substr($interval['start'], 0, 5).'–'.substr($interval['end'], 0, 5);

                if (($interval['kind'] ?? 'work') === 'break') {
                    $breaks[] = self::t('details.break', ['time' => $span]);
                } else {
                    $work[] = $span;
                }
            }
        }

        $text = implode(', ', array_filter([$dates, ...$work, ...$breaks], static fn (?string $part): bool => $part !== null && $part !== ''));

        return self::join($text, $this->otherStaff($row->string('staff_id'), $names));
    }

    private function staff(LoggedRow $row, LoggedNames $names): ?string
    {
        $name = $names->staff[$row->entityId] ?? null;

        if ($row->operation === 'schedule_template.set') {
            $since = $row->string('valid_from');
            $text = $since === null ? '' : self::t('details.since', ['date' => AgentText::date(substr($since, 0, 10))]);

            return self::join($text, $this->otherStaff($row->entityId, $names));
        }

        return $name;
    }

    private function period(LoggedRow $row): ?string
    {
        return str_starts_with($row->operation, 'booking_rules_period.') ? $this->dates($row->string('date_from'), $row->string('date_to')) : null;
    }

    private function service(LoggedRow $row, LoggedNames $names): ?string
    {
        return $row->string('name') ?? ($names->services[$row->entityId] ?? null);
    }

    private function dates(?string $from, ?string $to): ?string
    {
        if ($from === null) {
            return null;
        }

        $from = substr($from, 0, 10);
        $to = $to === null ? null : substr($to, 0, 10);

        return $to === null || $to === $from
            ? AgentText::date($from)
            : self::t('details.range', ['from' => AgentText::date($from), 'to' => AgentText::date($to)]);
    }

    private function when(CarbonImmutable $moment, LoggedNames $names): string
    {
        $local = $moment->setTimezone($names->timezone);

        return AgentText::date($local->toDateString()).', '.$local->format('H:i');
    }

    /** Ім'я майстра, якого стосується зміна, — якщо це не той, хто дивиться. */
    private function otherStaff(?string $staffId, LoggedNames $names): ?string
    {
        if ($staffId === null || $staffId === $names->viewer->staffId) {
            return null;
        }

        return $names->staff[$staffId] ?? null;
    }

    private static function join(string $text, ?string $staff): ?string
    {
        if ($staff === null) {
            return $text === '' ? null : $text;
        }

        return $text === '' ? $staff : $text.' · '.$staff;
    }

    /** «Олена Петренко» → «Олена П.»; позначку стертої клієнтки — як є. */
    private static function shortName(string $name): string
    {
        return $name === (string) __('clients.erased_name') ? $name : AgentText::shortName($name);
    }

    private static function moment(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function t(string $key, array $replace = []): string
    {
        return (string) __('action_log.'.$key, $replace);
    }
}
