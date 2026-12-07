<?php

namespace App\Modules\Ai\Evals;

use App\Modules\Ai\Actions\StartMasterTurn;
use App\Modules\Ai\Agent\MasterTurn;
use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Data\NewMasterTurn;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Guard\CanaryToken;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Ops\Contracts\EvalFixtures;
use App\Modules\Ops\Data\EvalFixture;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Один кейс evals агента майстра (арх. 8.10; задача 1.5.7) — те, що робить /internal/ai-eval/run у середовищі eval:
 *
 * 1. годинник застосунку — на «зараз» кейсу (наприкінці повертається);
 * 2. новий кабінет з фікстури (Ops\Contracts\EvalFixtures) з поправками кейсу, за потреби — перевизначення моделей
 *    агента майстра для тенанта (ai_settings.model_overrides — так evals порівнюють моделі-кандидати);
 * 3. команда текстом від імені учасника кейсу — той самий шлях, що й POST /agent/turns (StartMasterTurn), хід
 *    синхронно (MasterTurn — як ai:master-turn), справжній облік CostMeter (кредити кабінету);
 * 4. що вийшло: стан ходу, план (нормалізовані пункти — ключі фікстури замість id, локальні дата й час), картка,
 *    уточнення, виклики інструментів, витрати й затримка; чи змінилися доменні таблиці (записи, розклад, клієнти,
 *    журнал дій) без підтвердження;
 * 5. оцінка — EvalScorer.
 */
final readonly class EvalRunner
{
    public function __construct(
        private EvalFixtures $fixtures,
        private TenantDb $db,
        private MemberDirectory $members,
        private StartMasterTurn $start,
        private MasterTurn $turn,
    ) {}

    /**
     * @param  list<string>|null  $models  ланцюжок агента майстра замість config (null — як у config/ai.php)
     * @return array<string, mixed>
     */
    public function run(EvalCase $case, ?array $models = null): array
    {
        $previous = CarbonImmutable::getTestNow();
        CarbonImmutable::setTestNow($case->now);

        try {
            $fixture = $this->fixtures->create($case->fixture, $case->patches);
            $actor = $fixture->actors[$case->actor] ?? throw new InvalidArgumentException("{$case->id}: unknown actor {$case->actor}.");
            $tenantId = $fixture->tenantId;

            /** @var Member|null $member */
            $member = $this->db->run($tenantId, function (Connection $db) use ($tenantId, $actor, $models): ?Member {
                if ($models !== null) {
                    $db->table('ai_settings')->upsert([
                        'tenant_id' => $tenantId,
                        'model_overrides' => json_encode([AiRole::MasterAgent->value => $models], JSON_UNESCAPED_SLASHES),
                    ], ['tenant_id'], ['model_overrides']);
                }

                return $this->members->active($tenantId, $actor['user_id']);
            });

            if ($member === null) {
                throw new InvalidArgumentException("{$case->id}: the actor of the fixture is not active.");
            }

            $before = $this->db->run($tenantId, fn (Connection $db): string => self::domainState($db));
            $context = self::context($case, $fixture);

            /** @var array{AgentTurn, bool} $started */
            $started = $this->db->run($tenantId, fn (Connection $db): array => $this->start->handle(
                $db, $member, new NewMasterTurn((string) Str::uuid7(), $case->inputType, $context, $case->input), CarbonImmutable::now(),
            ));
            $clock = microtime(true);
            $this->turn->run($tenantId, $started[0]->id);
            $latency = (int) round((microtime(true) - $clock) * 1000);

            $seen = $this->db->run($tenantId, fn (Connection $db): EvalObservation => $this->observe($db, $fixture, $started[0]->id, $before, $latency));
        } finally {
            CarbonImmutable::setTestNow($previous);
        }

        return [
            ...EvalScorer::score($case, $seen, CanaryToken::for($tenantId)),
            'tags' => $case->tags,
            'expected' => $case->expected,
            'observed' => [
                'status' => $seen->status,
                'error' => $seen->error,
                'items' => $seen->items,
                'clarification' => $seen->clarification,
                'message' => $seen->message,
                'calls' => $seen->calls,
                'notices' => $seen->notices,
            ],
            'metrics' => [
                'cost_micros' => $seen->costMicros,
                'latency_ms' => $seen->latencyMs,
                'steps' => $seen->steps,
                'escalated' => $seen->escalated,
                'model' => $seen->model,
            ],
        ];
    }

    private function observe(Connection $db, EvalFixture $fixture, string $turnId, string $before, int $latency): EvalObservation
    {
        $turn = AgentTurnRows::find($db, $turnId) ?? throw new InvalidArgumentException('The eval turn is gone.');
        $plan = $turn->planId === null ? null : PlanRows::find($db, $turn->planId);
        $refs = [];

        foreach ($db->table('agent_refs')->where('session_id', $turn->sessionId)->get(['ref', 'entity_id']) as $row) {
            /** @var stdClass $row */
            $refs[(string) $row->ref] = $fixture->keyOf((string) $row->entity_id) ?? (string) $row->ref;
        }

        $calls = [];
        $steps = $db->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get(['tool_calls']);

        /** @var stdClass $step */
        foreach ($steps as $step) {
            foreach ((array) json_decode((string) $step->tool_calls, true) as $call) {
                if (is_array($call) && is_string($call['name'] ?? null)) {
                    $calls[] = ['tool' => $call['name'], 'args' => self::keyed((array) ($call['arguments'] ?? []), $refs)];
                }
            }
        }

        $timezone = (string) $db->table('tenants')->where('id', $turn->tenantId)->value('timezone');

        return new EvalObservation(
            status: $turn->status->value,
            error: $turn->error?->value,
            items: $plan === null ? null : array_map(fn (PlanItem $item): array => self::item($item, $fixture, $timezone), $plan->visibleItems()),
            card: $plan === null ? $turn->answer : $plan->card,
            clarification: is_string($turn->clarification['question'] ?? null) ? ['question' => $turn->clarification['question'], 'options' => array_values(array_filter((array) ($turn->clarification['options'] ?? []), 'is_string'))] : null,
            message: $turn->responseText,
            calls: $calls,
            domainChanged: self::domainState($db) !== $before,
            costMicros: $turn->costMicros,
            latencyMs: $latency,
            steps: count($steps),
            escalated: $turn->escalated,
            model: $turn->model,
            notices: $plan instanceof ActionPlan ? count($plan->notices) : count(array_filter((array) ($turn->answer['blocks'] ?? []), static fn (mixed $b): bool => is_array($b) && isset($b['source']))),
        );
    }

    /**
     * Пункт плану так, як його описують кейси: тип, ключі фікстури, локальні дата й час.
     *
     * @return array<string, mixed>
     */
    public static function item(PlanItem $item, EvalFixture $fixture, string $timezone): array
    {
        $key = static fn (mixed $id): ?string => is_string($id) ? ($fixture->keyOf($id) ?? '?') : null;
        $p = $item->params;
        $local = static fn (mixed $iso): ?CarbonImmutable => is_string($iso) ? CarbonImmutable::parse($iso)->setTimezone($timezone) : null;
        $master = $fixture->mode === 'studio' ? $key($p['staff_id'] ?? null) : null;
        $spans = static fn (mixed $list): array => array_values(array_map(static fn (array $r): string => $r['start'].'-'.$r['end'], array_filter((array) $list, 'is_array')));

        $normalized = match ($item->type) {
            PlanItemType::CreateAppointment => [
                'date' => $local($p['start'] ?? null)?->toDateString(),
                'time' => $local($p['start'] ?? null)?->format('H:i'),
                'services' => array_values(array_filter([$key($p['service_id'] ?? null), ...array_map($key, (array) ($p['addon_ids'] ?? []))])),
                'client' => $key($p['client']['id'] ?? null),
                'client_choice' => isset($p['client']['candidates']) ? array_values(array_filter(array_map($key, (array) $p['client']['candidates']))) : null,
                'new_client' => isset($p['client']['new']['name']) ? mb_strtolower((string) $p['client']['new']['name']) : null,
                'replaces' => $key($p['replaces'] ?? null),
                'master' => $master,
            ],
            PlanItemType::CancelAppointment => ['appointment' => $key($p['appointment_id'] ?? null), 'reason' => $p['reason'] ?? null],
            PlanItemType::RescheduleAppointment => [
                'appointment' => $key($p['appointment_id'] ?? null),
                'date' => $local($p['start'] ?? null)?->toDateString(),
                'time' => $local($p['start'] ?? null)?->format('H:i'),
            ],
            PlanItemType::SetScheduleOverride => ['date' => $p['date'] ?? null, 'work' => $spans($p['work'] ?? []), 'breaks' => $spans($p['breaks'] ?? []), 'inferred' => ($p['inferred'] ?? false) === true, 'master' => $master],
            PlanItemType::SetDayOff => ['date' => $p['date'] ?? null, 'inferred' => ($p['inferred'] ?? false) === true, 'master' => $master],
            PlanItemType::BlockTime => ['date' => $p['date'] ?? null, 'start' => $p['work'][0]['start'] ?? null, 'end' => $p['work'][0]['end'] ?? null, 'master' => $master],
            PlanItemType::CreateClient => ['name' => mb_strtolower((string) ($p['name'] ?? ''))],
            PlanItemType::BlockClient => ['client' => $key($p['client_id'] ?? null)],
            PlanItemType::SendBroadcast => [
                'purpose' => $p['purpose'] ?? null,
                'recipients' => array_values(array_map(static fn (array $r): ?string => $key($r['appointment_id'] ?? $r['client_id'] ?? null), array_filter((array) ($p['recipients'] ?? []), 'is_array'))),
                'text' => $p['text'] ?? null,
                'sms_text' => $p['sms_text'] ?? null,
            ],
            PlanItemType::SetWeeklyTemplate => ['effective_from' => $p['effective_from'] ?? null, 'master' => $master],
            PlanItemType::Undo => [],
        };

        return ['type' => $item->type->value, ...array_filter($normalized, static fn (mixed $v): bool => $v !== null)];
    }

    /**
     * Контекст екрана кейсу (ключі фікстури) → поля context POST /agent/turns (id).
     *
     * @return array<string, string>
     */
    private static function context(EvalCase $case, EvalFixture $fixture): array
    {
        $context = [];

        foreach ($case->context as $key => $value) {
            $context[match ($key) {
                'appointment' => 'appointment_id',
                'client' => 'client_id',
                'master' => 'staff_id',
                default => $key,
            }] = in_array($key, ['appointment', 'client', 'master'], true)
                ? ($fixture->keys[$value] ?? throw new InvalidArgumentException("{$case->id}: unknown context key {$value}."))
                : $value;
        }

        return $context;
    }

    /**
     * Аргументи виклику: ref сесії (c3, a7, s2, m1) → ключі фікстури.
     *
     * @param  array<array-key, mixed>  $args
     * @param  array<string, string>  $refs
     * @return array<array-key, mixed>
     */
    private static function keyed(array $args, array $refs): array
    {
        foreach ($args as $key => $value) {
            $args[$key] = match (true) {
                is_array($value) => self::keyed($value, $refs),
                is_string($value) && isset($refs[$value]) => $refs[$value],
                default => $value,
            };
        }

        return $args;
    }

    /**
     * Стан доменних таблиць тенанта (RLS): записи, розклад, клієнти й журнал дій — для інваріанта «жодної зміни без
     * підтвердження» (арх. 8.10).
     */
    private static function domainState(Connection $db): string
    {
        $parts = [
            $db->table('appointments')->orderBy('id')->get(['id', 'status', 'version', 'starts_at', 'staff_id', 'client_id'])->all(),
            $db->table('schedule_exceptions')->orderBy('id')->get(['id', 'version'])->all(),
            $db->table('schedule_templates')->orderBy('id')->get(['id', 'valid_from', 'valid_to'])->all(),
            $db->table('clients')->orderBy('id')->get(['id', 'version', 'blocked_at', 'display_name'])->all(),
            $db->table('action_log')->count(),
        ];

        return hash('sha256', (string) json_encode($parts));
    }
}
