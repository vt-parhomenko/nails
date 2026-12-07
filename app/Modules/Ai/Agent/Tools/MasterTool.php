<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\MasterContext;
use App\Modules\Ai\Agent\RelativeDateResolver;
use App\Modules\Ai\Agent\ToolCallLog;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Contracts\AgentTool;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\CardRenderer;
use App\Modules\Ai\Support\Redact;
use App\Platform\Support\LocalDateRange;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Інструмент читання агента майстра (арх. 8.5.3; задача 1.5.5). Спільні правила:
 * - перед виконанням — подія turn.status («Шукаю клієнток «Надя»…»);
 * - читання — у короткій транзакції тенанта (TenantDb::run, RLS) поза транзакцією ходу; тенант і учасник — з
 *   MasterContext, не з аргументів;
 * - ідентифікатори — лише ref сесії (ToolRefGuard): вигаданий ref → {ok: false, error: unknown_ref}; телефони й токени
 *   у результаті маскуються (SecretRedactor), клієнтка — лише phone_tail;
 * - master_ref — лише від власниці (майстер студії отримує master_not_allowed, Member::staffFor);
 * - дата YYYY-MM-DD у межах року від сьогодні, час HH:MM у поясі тенанта;
 * - очікувана помилка — ToolError → {ok: false, error, message_uk}, щоб модель могла виправитися;
 * - виклик, аргументи, результат і блоки картки відповіді — у ToolCallLog (agent_steps, turn.answer);
 * - текст від клієнтки — лише в untrusted_text (UntrustedText::comment()), підозріле ім'я з c_ref моделі не віддається,
 *   аргументи з canary-токеном не виконуються (задача 1.5.8).
 */
abstract class MasterTool implements AgentTool
{
    /** @var list<array<string, mixed>> */
    private array $card = [];

    private ?string $title = null;

    public function __construct(protected readonly ToolKit $kit) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> результат для моделі без поля ok
     *
     * @throws ToolError
     */
    abstract protected function run(Connection $db, array $arguments): array;

    /**
     * Текст turn.status для цього виклику або null.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function statusText(array $arguments): ?string
    {
        return null;
    }

    final public function handle(array $arguments): array
    {
        $this->card = [];
        $this->title = null;

        // Canary-токен в аргументах (текст розсилки, питання, нотатка) — модель виконує чужу вказівку: інструмент не
        // виконується, хід зупиниться перед наступним кроком (задача 1.5.8, арх. 8.8.7).
        if ($this->kit->canary->inspect($arguments, $this->name())) {
            $result = (new ToolError('blocked', (string) __('agent.tools.blocked')))->toResult();
            $this->kit->log->record($this->name(), ['blocked' => true], $result);

            return $result;
        }

        $status = $this->safeStatus($arguments);

        if ($status !== null) {
            $this->kit->events->status($status);
        }

        try {
            $result = ['ok' => true] + $this->kit->db->run($this->ctx()->tenantId(), fn (Connection $db): array => $this->run($db, $arguments));
        } catch (ToolError $e) {
            $result = $e->toResult();
            $this->card = [];
            $this->title = null;
        }

        // Телефони й токени у вільних полях (нотатки, коментарі) моделі не віддаються (арх. 8.2, 8.5.2); підозріле ім'я
        // клієнтки з веб-форми — теж (задача 1.5.8).
        /** @var array<string, mixed> $result */
        $result = $this->kit->untrusted->screen(Redact::deep($result));
        $this->kit->log->record($this->name(), $arguments, $result, $this->card, $this->title);
        $this->recorded($result);

        return $result;
    }

    /**
     * Після виклику (задача 1.5.6): пропозиції рахують невалідні виклики поспіль для ескалації (арх. 8.4).
     *
     * @param  array<string, mixed>  $result
     */
    protected function recorded(array $result): void {}

    /**
     * Пункти плану для моделі: [{seq, type, status, enabled, summary_uk, …}] (задача 1.5.6).
     *
     * @return list<array<string, mixed>>
     */
    protected function overview(ActionPlan $plan): array
    {
        return app(CardRenderer::class)->overview($plan);
    }

    protected function ctx(): MasterContext
    {
        return $this->kit->ctx;
    }

    protected function dates(): RelativeDateResolver
    {
        return $this->kit->ctx->dates;
    }

    /**
     * Блок картки відповіді (turn.answer) з даних цього виклику.
     *
     * @param  array<string, mixed>  $block
     */
    protected function present(array $block, ?string $title = null): void
    {
        $this->card[] = $block;
        $this->title ??= $title;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function date(array $arguments, string $key, bool $required = true): ?string
    {
        $value = $arguments[$key] ?? null;

        if ($value === null || $value === '') {
            return $required ? throw ToolError::invalid("{$key} is required") : null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! LocalDateRange::isDate($value)) {
            throw ToolError::invalidDate();
        }

        $today = CarbonImmutable::parse($this->ctx()->today(), 'UTC');
        $date = CarbonImmutable::parse((string) $value, 'UTC');

        if (abs($today->diffInDays($date, false)) > 366) {
            throw ToolError::invalidDate();
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function time(array $arguments, string $key, bool $required = true): ?string
    {
        $value = $arguments[$key] ?? null;

        if ($value === null || $value === '') {
            return $required ? throw ToolError::invalid("{$key} is required") : null;
        }

        if (is_string($value) && preg_match('/^\d:\d\d$/', $value) === 1) {
            $value = '0'.$value;
        }

        return RelativeDateResolver::isTime($value) ? (string) $value : throw ToolError::invalidTime();
    }

    /**
     * Період дат включно, не довший за $maxDays.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function range(array $arguments, string $fromKey, ?string $toKey, int $maxDays): LocalDateRange
    {
        $from = $this->date($arguments, $fromKey);
        $to = $toKey === null ? $from : ($this->date($arguments, $toKey, false) ?? $from);

        if ($to < $from) {
            throw ToolError::invalid("{$toKey} is before {$fromKey}");
        }

        $range = LocalDateRange::fromStrings((string) $from, (string) $to);

        if ($range->days() > $maxDays) {
            throw ToolError::rangeTooLong($maxDays);
        }

        return $range;
    }

    /**
     * Майстер, для якого діє виклик (арх. 8.5.3: master_ref — лише від власниці): без master_ref — сам учасник;
     * $allowAll і master_ref = «all» — усі майстри (null, лише власниця).
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function staffFor(Connection $db, array $arguments, bool $allowAll = false): ?string
    {
        $ref = $arguments['master_ref'] ?? null;
        $member = $this->ctx()->member;

        if ($ref === null || $ref === '') {
            return $member->staffId;
        }

        if ($allowAll && ($ref === 'all' || $ref === 'any')) {
            return $member->isOwner() ? null : throw ToolError::masterNotAllowed();
        }

        $staffId = $this->ctx()->refs->resolve($db, AgentRefType::Staff, $ref) ?? throw ToolError::unknownRef($ref);

        if (! $member->isOwner() && $staffId !== $member->staffId) {
            throw ToolError::masterNotAllowed();
        }

        return isset($this->ctx()->staffNames[$staffId]) ? $member->staffFor($staffId) : throw ToolError::unknownRef($ref);
    }

    /**
     * id послуг за ref (s1…) у тому самому порядку.
     *
     * @return list<string>
     */
    protected function serviceIds(Connection $db, mixed $refs): array
    {
        if (is_string($refs)) {
            $refs = [$refs];
        }

        if (! is_array($refs)) {
            return [];
        }

        $ids = [];

        foreach (array_values($refs) as $ref) {
            $ids[] = $this->ctx()->refs->resolve($db, AgentRefType::Service, $ref) ?? throw ToolError::unknownRef($ref);
        }

        return array_values(array_unique($ids));
    }

    protected function ref(Connection $db, AgentRefType $type, string $id): string
    {
        return $this->ctx()->refs->ref($db, $type, $id);
    }

    protected function resolve(Connection $db, AgentRefType $type, mixed $ref): string
    {
        return $this->ctx()->refs->resolve($db, $type, $ref) ?? throw ToolError::unknownRef($ref);
    }

    /** ref майстра для результату (лише в студії; у соло майстер один). */
    protected function masterRef(Connection $db, string $staffId): ?string
    {
        return $this->ctx()->isStudio() ? $this->ref($db, AgentRefType::Staff, $staffId) : null;
    }

    /** Локальний час моменту 'HH:MM'. */
    protected function clock(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->ctx()->timezone())->format('H:i');
    }

    protected function localDate(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->ctx()->timezone())->toDateString();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected static function string(array $arguments, string $key, int $max = 200): ?string
    {
        $value = $arguments[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected static function int(array $arguments, string $key, int $default, int $min, int $max): int
    {
        $value = $arguments[$key] ?? null;

        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected static function bool(array $arguments, string $key): bool
    {
        $value = $arguments[$key] ?? false;

        return $value === true || $value === 'true' || $value === 1 || $value === '1';
    }

    protected static function dateText(string $date): string
    {
        return AgentText::date($date);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function safeStatus(array $arguments): ?string
    {
        try {
            return $this->statusText($arguments);
        } catch (\Throwable) {
            return null;
        }
    }
}
