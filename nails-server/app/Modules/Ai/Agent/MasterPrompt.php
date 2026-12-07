<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Guard\CanaryToken;
use App\Modules\Ai\Plan\CardRenderer;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\StaffDay;
use App\Platform\Support\LocalDateRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Що бачить модель агента майстра (арх. 8.5.2; задача 1.5.5). Промпти — у resources/prompts/master.
 *
 * - Статична частина (системне повідомлення, кешується #[CacheInstructions]): роль і правила (system.md), canary-токен
 *   тенанта (задача 1.5.8, CanaryToken — однаковий в усіх сесіях, тож кеш не ламає), роль користувача, майстри студії
 *   (лише власниці, з ref), каталог послуг тенанта до 100 позицій (ref, назва, розмовні назви, тривалість, ціна, склад
 *   комбо, додаткові). Змінюється лише разом із каталогом чи складом майстрів.
 * - Динамічна частина — у повідомленні користувача перед командою, щоб не ламати кеш системного: «зараз» з поясом і днем
 *   тижня, календар на 14 днів з мітками, стислий розклад майстра на 7 днів, дата за замовчуванням, контекст екрана
 *   (запис, клієнтка, майстер, дата — ref, а не uuid), відкритий план сесії (1.5.6: пункти з seq — команда його
 *   уточнює), примітка про голос.
 * - Останні обміни сесії (10 хв) — окремими повідомленнями до команди (MasterTurn).
 *
 * Список клієнтів у контекст не потрапляє (лише через інструменти), телефонів — лише останні цифри; підозріле ім'я
 * клієнтки з веб-форми в контексті екрана приховано (UntrustedText::modelName, задача 1.5.8).
 */
final readonly class MasterPrompt
{
    public const string VERSION = 'master-3';

    /** Скільки послуг ще кладемо в промпт (арх. 8.5.2). */
    public const int CATALOG_LIMIT = 100;

    public function __construct(
        private StaffCalendars $calendars,
        private StaffAppointments $appointments,
        private ClientDirectory $clients,
        private CardRenderer $cards,
    ) {}

    /** Версія промпту (agent_turns.prompt_version): назва й хеш шаблону. */
    public static function version(): string
    {
        return self::VERSION.':'.substr(hash('sha256', self::template()), 0, 8);
    }

    public function instructions(Connection $db, MasterContext $ctx, AgentCatalog $catalog): string
    {
        $member = $ctx->member;
        $role = match (true) {
            ! $member->isOwner() => __('agent.prompt.role_master'),
            $ctx->isStudio() => __('agent.prompt.role_owner_studio'),
            default => __('agent.prompt.role_owner_solo'),
        };

        return strtr(self::template(), [
            '{{canary}}' => CanaryToken::for($ctx->tenantId()),
            '{{role}}' => (string) $role,
            '{{masters}}' => $this->masters($db, $ctx),
            '{{catalog}}' => $this->catalog($db, $ctx, $catalog),
        ]);
    }

    /**
     * Динамічна частина й команда майстра.
     *
     * @param  array{screen?: string|null, date?: string|null, appointment_id?: string|null, client_id?: string|null, staff_id?: string|null}  $screen
     */
    public function prompt(Connection $db, MasterContext $ctx, string $command, bool $voice, array $screen): string
    {
        $now = $ctx->localNow();
        $dates = $ctx->dates;
        $lines = [(string) __('agent.prompt.context')];
        $lines[] = (string) __('agent.prompt.now', [
            'now' => $now->format('Y-m-d H:i'), 'weekday' => AgentText::weekday($now->dayOfWeekIso), 'timezone' => $ctx->timezone(), 'offset' => $now->format('P'),
        ]);
        $lines[] = (string) __('agent.prompt.calendar');

        foreach ($dates->calendar($ctx->now, (int) config('ai.master.calendar_days', 14)) as $row) {
            $labels = array_map(static fn (string $label): string => (string) __('agent.calendar_labels.'.$label), $row['labels']);
            $lines[] = '- '.$row['date'].' '.AgentText::weekdayShort($row['weekday']).($labels === [] ? '' : ' — '.implode(', ', $labels));
        }

        $days = (int) config('ai.master.schedule_days', 7);
        $range = LocalDateRange::fromStrings($ctx->today(), $dates->relativeDay($ctx->now, $days - 1));
        $calendar = $this->calendars->build($ctx->tenant, $range, [$ctx->member->staffId]);
        $working = [];
        $lines[] = (string) __('agent.prompt.schedule', ['days' => $days]);

        foreach ($calendar->days as $day) {
            $staffDay = $day->staff[0];
            $working[$day->date] = $staffDay->work !== [];
            $lines[] = '- '.$day->date.' '.AgentText::weekdayShort(CarbonImmutable::parse($day->date, 'UTC')->dayOfWeekIso).': '.$this->daySummary($ctx, $staffDay);
        }

        $screenDate = ($screen['screen'] ?? null) === 'day' && is_string($screen['date'] ?? null) ? $screen['date'] : null;
        $lines[] = (string) __('agent.prompt.default_date', ['date' => $this->defaultDate($ctx, $screenDate, $working)]);

        foreach ($this->screen($db, $ctx, $screen) as $line) {
            $lines[] = $line;
        }

        foreach ($this->openPlan($db, $ctx) as $line) {
            $lines[] = $line;
        }

        if ($voice) {
            $lines[] = (string) __('agent.prompt.voice_note');
        }

        $lines[] = '';
        $lines[] = (string) __('agent.prompt.command', ['command' => trim($command)]);

        return implode("\n", $lines);
    }

    /**
     * Відкритий план сесії (арх. 8.5.2): нова команда його уточнює — модель бачить пункти з seq (remove_plan_item).
     *
     * @return list<string>
     */
    private function openPlan(Connection $db, MasterContext $ctx): array
    {
        $id = $db->table('agent_sessions')->where('id', $ctx->sessionId)->value('open_plan_id');
        $plan = is_string($id) ? PlanRows::find($db, $id) : null;

        if ($plan === null || $plan->userId !== $ctx->member->userId || $plan->effectiveStatus($ctx->now) !== PlanStatus::Proposed) {
            return [];
        }

        $lines = [(string) __('agent.prompt.open_plan')];

        foreach ($this->cards->overview($plan) as $row) {
            $lines[] = '- '.$row['seq'].' · '.$row['status'].(($row['enabled'] ?? true) === true ? '' : ' · '.__('agent.prompt.plan_item_off')).' · '.$row['summary_uk'];
        }

        return $lines;
    }

    /**
     * «09:00–18:00, перерва 13:00–14:00 · записів 3»; вихідний — «вихідний», а з записами, що лишились на вихідний (день
     * закрили, записи — ні), — ще й «· записів N»: модель має знати, що їх треба скасувати чи перенести.
     */
    private function daySummary(MasterContext $ctx, StaffDay $day): string
    {
        $appointments = (string) __('agent.prompt.appointments', ['count' => count($day->appointments)]);

        if ($day->work === []) {
            return (string) __('agent.prompt.day_off').($day->appointments === [] ? '' : ' · '.$appointments);
        }

        return AgentText::workDay($day->work, $day->breaks, $ctx->timezone()).' · '.$appointments;
    }

    /**
     * @param  array<string, bool>  $working
     */
    private function defaultDate(MasterContext $ctx, ?string $screenDate, array $working): string
    {
        if ($screenDate !== null) {
            return (string) __('agent.prompt.default_screen', ['date' => $screenDate]);
        }

        $isWorking = static fn (string $date): bool => $working[$date] ?? true;
        $today = $ctx->today();
        $next = $ctx->dates->defaultDate($ctx->now, null, '00:00', $isWorking);

        return $isWorking($today)
            ? (string) __('agent.prompt.default_today', ['today' => $today, 'next' => $next])
            : (string) __('agent.prompt.default_next', ['next' => $next]);
    }

    /**
     * Що відкрито на екрані застосунку (арх. 8.5.1, context): ref замість uuid; невидимі учаснику об'єкти пропускаються.
     *
     * @param  array{screen?: string|null, date?: string|null, appointment_id?: string|null, client_id?: string|null, staff_id?: string|null}  $screen
     * @return list<string>
     */
    private function screen(Connection $db, MasterContext $ctx, array $screen): array
    {
        $lines = [];
        $name = $screen['screen'] ?? null;

        if (is_string($name) && $name !== '') {
            $lines[] = (string) __(is_string($screen['date'] ?? null) ? 'agent.prompt.screen_date' : 'agent.prompt.screen', ['screen' => $name, 'date' => $screen['date'] ?? '']);
        }

        $appointmentId = $screen['appointment_id'] ?? null;

        if (is_string($appointmentId) && ($appointment = $this->appointments->digest($ctx->member, $appointmentId)) !== null) {
            $local = $appointment->startsAt->setTimezone($ctx->timezone());
            $lines[] = (string) __('agent.prompt.open_appointment', [
                'ref' => $ctx->refs->ref($db, AgentRefType::Appointment, $appointment->id),
                'start' => $local->format('Y-m-d H:i'),
                'client' => UntrustedText::modelName($appointment->clientName),
                'client_ref' => $ctx->refs->ref($db, AgentRefType::Client, $appointment->clientId),
                'services' => implode(' + ', array_column($appointment->services, 'name')),
                'status' => $appointment->status->value,
            ]);
        }

        $clientId = $screen['client_id'] ?? null;

        if (is_string($clientId) && ($client = $this->clients->visibleTo($ctx->member, $clientId)) !== null) {
            $lines[] = (string) __('agent.prompt.open_client', ['ref' => $ctx->refs->ref($db, AgentRefType::Client, $client->id), 'name' => UntrustedText::modelName($client->displayName)]);
        }

        $staffId = $screen['staff_id'] ?? null;

        if (is_string($staffId) && isset($ctx->staffNames[$staffId]) && $ctx->member->canSeeStaff($staffId) && $ctx->isStudio()) {
            $lines[] = (string) __('agent.prompt.open_master', ['ref' => $ctx->refs->ref($db, AgentRefType::Staff, $staffId), 'name' => $ctx->staffNames[$staffId]]);
        }

        return $lines;
    }

    private function masters(Connection $db, MasterContext $ctx): string
    {
        if (! $ctx->isStudio()) {
            return '';
        }

        if (! $ctx->member->isOwner()) {
            return (string) __('agent.prompt.master_self', ['name' => $ctx->staffNames[$ctx->member->staffId] ?? '']);
        }

        $refs = $ctx->refs->refs($db, AgentRefType::Staff, array_keys($ctx->staffNames));
        $rows = [];

        foreach ($ctx->staffNames as $id => $name) {
            $rows[] = ($refs[$id] ?? '?').' · '.$name.($id === $ctx->member->staffId ? (string) __('agent.prompt.masters_you') : '');
        }

        return (string) __('agent.prompt.masters', ['masters' => implode('; ', $rows)]);
    }

    private function catalog(Connection $db, MasterContext $ctx, AgentCatalog $catalog): string
    {
        $services = $catalog->services();

        if ($services === []) {
            return (string) __('agent.prompt.catalog_empty');
        }

        if (count($services) > self::CATALOG_LIMIT) {
            return (string) __('agent.prompt.catalog_too_large', ['count' => count($services)]);
        }

        $refs = $ctx->refs->refs($db, AgentRefType::Service, array_map(static fn (ServiceDetails $s): string => $s->id, $services));
        $lines = [];

        foreach ($services as $service) {
            $aliases = $catalog->aliases($service->id);
            $extra = match ($service->kind) {
                ServiceKind::Combo => (string) __('agent.prompt.combo', ['items' => implode(' + ', array_map(static fn (string $id): string => $refs[$id] ?? '?', $catalog->comboItemIds($service->id)))]),
                ServiceKind::Addon => (string) __('agent.prompt.addon'),
                ServiceKind::Main => $catalog->addonIds($service->id) === [] ? null : (string) __('agent.prompt.addons', ['items' => implode(', ', array_map(static fn (string $id): string => $refs[$id] ?? '?', $catalog->addonIds($service->id)))]),
            };

            $lines[] = '- '.implode(' · ', array_filter([
                $refs[$service->id] ?? '?',
                $service->name,
                $aliases === [] ? null : implode(', ', array_slice($aliases, 0, 8)),
                AgentText::duration($service->durationMin),
                ($service->priceIsFrom ? (string) __('agent.prompt.price_from') : '').AgentText::money($service->priceAmount),
                $extra,
            ], static fn (?string $part): bool => $part !== null && $part !== ''));
        }

        return implode("\n", $lines);
    }

    private static function template(): string
    {
        $path = resource_path('prompts/master/system.md');
        $content = is_file($path) ? file_get_contents($path) : false;

        return is_string($content) ? trim($content) : throw new RuntimeException("Prompt template {$path} is missing.");
    }
}
