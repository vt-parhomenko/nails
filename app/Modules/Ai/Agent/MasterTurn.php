<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Actions\FinishAgentTurn;
use App\Modules\Ai\Actions\RecordAgentSteps;
use App\Modules\Ai\Agent\Tools\ToolKit;
use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Data\AgentMessage;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\AgentResult;
use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Enums\AgentTurnError;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\AgentTurnStatus;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Enums\VoiceSttMode;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Ai\Support\VoiceRecognition;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Realtime\RealtimePublisher;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Хід агента майстра (арх. 8.5.1, кроки 4–7; задача 1.5.5) — те, що виконує задача RunMasterTurn у черзі ai-master поза
 * транзакцією (БД — короткими блоками TenantDb::run, LLM і STT — між ними):
 * 1. хід ще queued і членство досі активне (вимкнений майстер чи призупинений тенант — failed forbidden);
 * 2. turn.accepted; аудіо — VoiceRecognition (Scribe v2 → Nova-3, CostMeter) → turn.transcript; відмова — turn.failed
 *    (stt_failed, credits_exhausted, ai_daily_limit, ai_unavailable);
 * 3. контекст (MasterPrompt), інструменти читання (MasterToolset) з ref сесії (ToolRefGuard), останні обміни сесії;
 * 4. AgentGateway::run ролі master_agent з межею часу 45 с мінус час розпізнавання (45 + 2 × 15 с STT не вміщаються в
 *    70 с Horizon) і перевіркою скасування перед кожним кроком; вичерпано кроки — ескалація тим самим ходом на
 *    master_agent_escalation із рештою часу й бюджету ходу (арх. 8.4);
 * 5. кроки — agent_steps; completed → turn.answer (картка з даних інструментів, AnswerCard) і turn.message (текст
 *    моделі), turn.completed; бюджет — turn_budget_exceeded, час — turn_timeout, кроки після ескалації —
 *    turn_steps_exceeded. Скасований хід нічого не публікує.
 *
 * Хід не повторюється (tries = 1, арх. 8.2): майстер повторює команду сам, розпізнаний текст зберігається.
 */
final readonly class MasterTurn
{
    public function __construct(
        private TenantDb $db,
        private MemberDirectory $members,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private VoiceRecognition $recognition,
        private AgentGateway $gateway,
        private MasterToolset $toolset,
        private MasterPrompt $prompt,
        private CostMeter $meter,
        private RecordAgentSteps $recordSteps,
        private FinishAgentTurn $finish,
        private RealtimePublisher $publisher,
        private RealtimeTopics $topics,
        private LoggerInterface $log,
    ) {}

    public function run(string $tenantId, string $turnId): void
    {
        $started = microtime(true);
        $deadline = $started + max(5, (int) config('ai.roles.master_agent.run_timeout', 45));

        /** @var array{AgentTurn|null, Member|null} $loaded */
        $loaded = $this->db->run($tenantId, function (Connection $db) use ($tenantId, $turnId): array {
            $turn = AgentTurnRows::find($db, $turnId);

            return [$turn, $turn === null ? null : $this->members->active($tenantId, $turn->userId)];
        });
        [$turn, $member] = $loaded;

        if ($turn === null || $turn->status !== AgentTurnStatus::Queued) {
            return;
        }

        $events = new TurnEvents($this->publisher, $this->topics, $this->log, $tenantId, $turn->userId, $turnId);
        $latencies = ['queue_ms' => max(0, (int) round($turn->createdAt->diffInMilliseconds(CarbonImmutable::now(), false)))];

        try {
            if ($member === null) {
                $this->fail($turn, $events, AgentTurnError::Forbidden, $latencies, $started);

                return;
            }

            $this->execute($turn, $member, $events, $latencies, $started, $deadline);
        } catch (Throwable $e) {
            report($e);
            $this->fail($turn, $events, AgentTurnError::InternalError, $latencies, $started);
        }
    }

    /**
     * Позначити хід, що впав поза run() (таймаут задачі Horizon), — failed internal_error, якщо він ще активний.
     */
    public function abandon(string $tenantId, string $turnId): void
    {
        $turn = $this->db->run($tenantId, fn (Connection $db): ?AgentTurn => AgentTurnRows::find($db, $turnId));

        if ($turn !== null && $turn->status->isActive()) {
            $events = new TurnEvents($this->publisher, $this->topics, $this->log, $tenantId, $turn->userId, $turnId);
            $this->fail($turn, $events, AgentTurnError::TurnTimeout, [], microtime(true));
        }
    }

    /**
     * @param  array<string, int>  $latencies
     */
    private function execute(AgentTurn $turn, Member $member, TurnEvents $events, array $latencies, float $started, float $deadline): void
    {
        $voice = $turn->input === AgentTurnInput::VoiceServer;
        $status = $voice ? AgentTurnStatus::Transcribing : AgentTurnStatus::Running;
        $now = CarbonImmutable::now();

        if (! $this->db->run($turn->tenantId, fn (Connection $db): bool => AgentTurnRows::updateActive($db, $turn->id, [
            'status' => $status->value,
            'started_at' => AgentTurnRows::at($now),
        ], $now))) {
            return;
        }

        $events->publish('turn.accepted', ['status' => $status->value]);
        $transcript = (string) $turn->transcript;

        if ($voice) {
            $events->status((string) __('agent.status.transcribing'));
            $sttStarted = microtime(true);
            $recognized = $this->transcribe($turn, $member, $events, $latencies, $started);
            $latencies['stt_ms'] = (int) round((microtime(true) - $sttStarted) * 1000);

            if ($recognized === null) {
                return;
            }

            $transcript = (string) $recognized->text;
            $saved = $this->db->run($turn->tenantId, fn (Connection $db): bool => AgentTurnRows::updateActive($db, $turn->id, [
                'transcript' => mb_substr($transcript, 0, 5000),
                'status' => AgentTurnStatus::Running->value,
            ], CarbonImmutable::now()));

            if (! $saved) {
                return;
            }

            $events->publish('turn.transcript', [
                'text' => $transcript,
                'low_confidence_spans' => $recognized->lowConfidenceSpans,
                'stt_model' => $recognized->sttModel,
                'fallback_used' => $recognized->fallbackUsed,
            ]);
        } elseif ($turn->input === AgentTurnInput::VoiceDevice) {
            $events->publish('turn.transcript', ['text' => $transcript, 'low_confidence_spans' => [], 'stt_model' => null, 'fallback_used' => false]);
        }

        $this->think($turn, $member, $transcript, $events, $latencies, $started, $deadline);
    }

    /**
     * @param  array<string, int>  $latencies
     */
    private function transcribe(AgentTurn $turn, Member $member, TurnEvents $events, array $latencies, float $started): ?VoiceInput
    {
        $voiceInputId = $this->db->run($turn->tenantId, fn (Connection $db): mixed => $db->table('voice_inputs')
            ->where('turn_id', $turn->id)
            ->where('stt_mode', VoiceSttMode::Server->value)
            ->orderByDesc('created_at')
            ->value('id'));

        $error = null;

        try {
            return is_string($voiceInputId)
                ? $this->recognition->transcribe($member, $voiceInputId)
                : throw new VoiceInputRejected(VoiceInputRejected::NO_AUDIO, 'The turn has no audio.');
        } catch (SttFailed|VoiceInputRejected) {
            $error = AgentTurnError::SttFailed;
        } catch (InsufficientCredits) {
            $error = AgentTurnError::CreditsExhausted;
        } catch (DailyAiLimitExceeded) {
            $error = AgentTurnError::AiDailyLimit;
        } catch (AiUnavailable|UsageCostUnknown) {
            $error = AgentTurnError::AiUnavailable;
        }

        $this->fail($turn, $events, $error, $latencies, $started);

        return null;
    }

    /**
     * @param  array<string, int>  $latencies
     */
    private function think(AgentTurn $turn, Member $member, string $transcript, TurnEvents $events, array $latencies, float $started, float $deadline): void
    {
        $log = new ToolCallLog;
        $catalog = new AgentCatalog($this->services);

        /** @var array{MasterContext, string, string, list<AgentMessage>} $prepared */
        $prepared = $this->db->run($turn->tenantId, function (Connection $db) use ($turn, $member, $transcript, $catalog): array {
            $ctx = $this->context($db, $turn, $member);

            return [
                $ctx,
                $this->prompt->instructions($db, $ctx, $catalog),
                $this->prompt->prompt($db, $ctx, $transcript, $turn->input->isVoice(), $turn->context),
                $this->history($db, $turn),
            ];
        });
        [$ctx, $instructions, $prompt, $history] = $prepared;
        $tools = $this->toolset->make(new ToolKit($ctx, $this->db, $events, $log, $catalog));
        $cancelled = fn (): bool => $this->db->run($turn->tenantId, fn (Connection $db): ?AgentTurnStatus => AgentTurnRows::status($db, $turn->id)) === AgentTurnStatus::Cancelled;
        $events->status((string) __('agent.status.thinking'));
        $agentStarted = microtime(true);
        $escalated = false;
        $results = [];

        try {
            $result = $this->gateway->run(new AgentRequest(
                tenantId: $turn->tenantId,
                role: AiRole::MasterAgent,
                instructions: $instructions,
                prompt: $prompt,
                history: $history,
                tools: $tools,
                turnId: $turn->id,
                timeoutSeconds: (int) floor($deadline - microtime(true)),
                cancelled: $cancelled,
            ));
            $results[] = [$result, false];

            if ($result->stopReason === StopReason::MaxSteps) {
                $escalated = true;
                $events->status((string) __('agent.status.escalated'));
                $budget = $this->meter->runBudget($turn->tenantId, AiRole::MasterAgentEscalation->runBudget());
                $result = $this->gateway->run(new AgentRequest(
                    tenantId: $turn->tenantId,
                    role: AiRole::MasterAgentEscalation,
                    instructions: $instructions,
                    prompt: $prompt,
                    history: $history,
                    tools: $tools,
                    turnId: $turn->id,
                    timeoutSeconds: (int) floor($deadline - microtime(true)),
                    budgetMicros: max(0, $budget - $result->costMicros),
                    cancelled: $cancelled,
                ));
                $results[] = [$result, true];
            }
        } catch (InsufficientCredits) {
            $this->recordSteps($turn, $results, $log);
            $this->fail($turn, $events, AgentTurnError::CreditsExhausted, $latencies, $started, $escalated);

            return;
        } catch (DailyAiLimitExceeded) {
            $this->recordSteps($turn, $results, $log);
            $this->fail($turn, $events, AgentTurnError::AiDailyLimit, $latencies, $started, $escalated);

            return;
        } catch (AiUnavailable|ModelChainUnavailable|UsageCostUnknown) {
            $this->recordSteps($turn, $results, $log);
            $this->fail($turn, $events, AgentTurnError::AiUnavailable, $latencies, $started, $escalated);

            return;
        }

        $this->recordSteps($turn, $results, $log);
        $latencies['agent_ms'] = (int) round((microtime(true) - $agentStarted) * 1000);
        $versions = [MasterPrompt::version(), MasterToolset::version($tools)];

        $error = match ($result->stopReason) {
            StopReason::Completed, StopReason::Cancelled => null,
            StopReason::Budget => AgentTurnError::TurnBudgetExceeded,
            StopReason::Timeout => AgentTurnError::TurnTimeout,
            StopReason::MaxSteps => AgentTurnError::TurnStepsExceeded,
        };

        if ($result->stopReason === StopReason::Cancelled) {
            $this->finishCancelled($turn, $result, $escalated, $latencies, $started);

            return;
        }

        if ($error !== null) {
            $this->fail($turn, $events, $error, $latencies, $started, $escalated, $result->model(), $versions);

            return;
        }

        $text = trim($result->text);
        $card = AnswerCard::from($log);
        $latencies['total_ms'] = (int) round((microtime(true) - $started) * 1000);
        $finished = $this->db->run($turn->tenantId, fn (Connection $db): bool => $this->finish->handle(
            $db, $turn->id, AgentTurnStatus::Completed, CarbonImmutable::now(),
            responseText: $text === '' ? null : $text,
            answer: $card,
            model: $result->model(),
            escalated: $escalated,
            stageLatencies: $latencies,
            promptVersion: $versions[0],
            toolsVersion: $versions[1],
        ));

        if (! $finished) {
            return;
        }

        if ($card !== null) {
            $events->publish('turn.answer', ['card' => $card]);
        }

        if ($text !== '') {
            $events->publish('turn.message', ['text' => $text]);
        }

        $events->publish('turn.completed', ['status' => AgentTurnStatus::Completed->value]);
    }

    private function context(Connection $db, AgentTurn $turn, Member $member): MasterContext
    {
        $tenant = $this->tenants->profile($turn->tenantId) ?? throw new RuntimeException('The tenant of a turn is not visible.');
        $staff = [];

        foreach ($this->tenants->activeStaff() as $staffMember) {
            $staff[$staffMember->id] = $staffMember->displayName;
        }

        $afterLunch = $db->table('ai_settings')->where('tenant_id', $turn->tenantId)->value('after_lunch_starts_at');
        $now = CarbonImmutable::now();

        return new MasterContext(
            member: $member,
            tenant: $tenant,
            now: $now,
            sessionId: $turn->sessionId,
            turnId: $turn->id,
            refs: new ToolRefGuard($turn->tenantId, $turn->sessionId, $now->addHours(max(1, (int) config('ai.master.refs_ttl_hours', 24)))),
            dates: new RelativeDateResolver($tenant->timezone),
            afterLunchStartsAt: is_string($afterLunch) ? substr($afterLunch, 0, 5) : '13:00',
            staffNames: $staff,
        );
    }

    /**
     * Останні обміни сесії (арх. 8.5.2: останні 3, сесія — 10 хв): команда майстра й відповідь агента завершених ходів.
     *
     * @return list<AgentMessage>
     */
    private function history(Connection $db, AgentTurn $turn): array
    {
        $rows = $db->table('agent_turns')
            ->where('session_id', $turn->sessionId)
            ->where('id', '!=', $turn->id)
            ->where('created_at', '<', AgentTurnRows::at($turn->createdAt))
            ->where('status', AgentTurnStatus::Completed->value)
            ->whereNotNull('transcript')
            ->orderByDesc('created_at')
            ->limit(max(0, (int) config('ai.master.history_exchanges', 3)))
            ->get(['transcript', 'response_text', 'answer']);

        $messages = [];

        foreach (array_reverse($rows->all()) as $row) {
            $answer = is_string($row->answer) ? json_decode($row->answer, true) : null;
            $card = is_array($answer) && is_string($answer['title'] ?? null) ? ' '.__('agent.prompt.history_card', ['title' => $answer['title']]) : '';
            $messages[] = new AgentMessage(AgentMessage::USER, (string) $row->transcript);
            $messages[] = new AgentMessage(AgentMessage::ASSISTANT, trim(($row->response_text ?? '').$card) ?: '—');
        }

        return $messages;
    }

    /**
     * Кроки обох спроб у agent_steps з результатами інструментів (за порядком викликів у ToolCallLog).
     *
     * @param  list<array{AgentResult, bool}>  $results
     */
    private function recordSteps(AgentTurn $turn, array $results, ToolCallLog $log): void
    {
        $calls = $log->calls();
        $cursor = 0;
        $seq = 1;

        $this->db->run($turn->tenantId, function (Connection $db) use ($turn, $results, $calls, &$cursor, &$seq): void {
            foreach ($results as [$result, $escalated]) {
                $stepResults = [];

                foreach ($result->steps as $step) {
                    $perCall = [];

                    foreach ($step->toolCalls as $call) {
                        $logged = $calls[$cursor] ?? null;

                        if ($logged !== null && $logged['name'] === $call['name']) {
                            $perCall[] = ['id' => $call['id'], 'name' => $call['name'], 'result' => $logged['result']];
                            $cursor++;
                        } else {
                            $perCall[] = null;
                        }
                    }

                    $stepResults[] = $perCall;
                }

                $this->recordSteps->handle($db, $turn->tenantId, $turn->id, $result->steps, $stepResults, $seq, $escalated);
                $seq += count($result->steps);
            }
        });
    }

    /**
     * @param  array<string, int>  $latencies
     */
    private function finishCancelled(AgentTurn $turn, AgentResult $result, bool $escalated, array $latencies, float $started): void
    {
        $latencies['total_ms'] = (int) round((microtime(true) - $started) * 1000);
        // Хід уже cancelled: FinishAgentTurn лише допише витрати й модель.
        $this->db->run($turn->tenantId, fn (Connection $db): bool => $this->finish->handle(
            $db, $turn->id, AgentTurnStatus::Completed, CarbonImmutable::now(),
            model: $result->model(), escalated: $escalated, stageLatencies: $latencies,
        ));
    }

    /**
     * @param  array<string, int>  $latencies
     * @param  array{string, string}|null  $versions
     */
    private function fail(AgentTurn $turn, TurnEvents $events, AgentTurnError $error, array $latencies, float $started, bool $escalated = false, ?string $model = null, ?array $versions = null): void
    {
        $latencies['total_ms'] = (int) round((microtime(true) - $started) * 1000);
        $failed = $this->db->run($turn->tenantId, fn (Connection $db): bool => $this->finish->handle(
            $db, $turn->id, AgentTurnStatus::Failed, CarbonImmutable::now(),
            error: $error,
            model: $model,
            escalated: $escalated,
            stageLatencies: $latencies,
            promptVersion: $versions[0] ?? null,
            toolsVersion: $versions[1] ?? null,
        ));

        if ($failed) {
            $events->publish('turn.failed', ['code' => $error->value, 'message' => (string) __('agent.failed.'.$error->value)]);
        }
    }
}
