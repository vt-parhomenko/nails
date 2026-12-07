<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Actions\ConfirmPlan;
use App\Modules\Ai\Actions\StartMasterTurn;
use App\Modules\Ai\Agent\MasterTurn;
use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Data\NewMasterTurn;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\PlanConfirmedVia;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\PlanNotOpen;
use App\Modules\Ai\Exceptions\UndoRejected;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Stub\StubScenarios;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Хід агента майстра з консолі (задача 1.5.5): та сама команда, що надіслав би застосунок текстом (StartMasterTurn →
 * MasterTurn синхронно, без черги), від імені власниці тенанта, і що з неї вийшло — кроки LLM з викликами інструментів,
 * картка відповіді чи план дій (1.5.6; --confirm — підтвердити його, як кнопка в застосунку), текст, помилка, витрати
 * й затримки. Для перевірки зі справжнім ключем OpenRouter на staging (Z5) і
 * п'яти фраз ТЗ на заглушці в dev (--phrase). Хід — справжній: пишеться в agent_turns і обліковується CostMeter.
 */
final class MasterTurnCommand extends Command
{
    protected $signature = 'ai:master-turn
        {slug : Тенант (демо-кабінет)}
        {text? : Команда майстра текстом}
        {--phrase= : Фраза зі сценаріїв: schedule, free_slots, book, cancel_rebook, sick_day (ТЗ), undo}
        {--confirm : Підтвердити план ходу (усі увімкнені пункти), якщо його можна підтвердити}';

    protected $description = 'Run one master agent turn as the tenant owner and print the steps, tool calls and answer';

    public function handle(TenantSlugResolver $slugs, TenantDb $db, MemberDirectory $members, StartMasterTurn $start, MasterTurn $turn, ConfirmPlan $confirm): int
    {
        $tenant = $slugs->resolve((string) $this->argument('slug'))?->tenantId;
        $phrase = $this->option('phrase');
        $text = is_string($phrase) && $phrase !== ''
            ? (StubScenarios::load()->transcripts[$phrase] ?? null)
            : (is_string($this->argument('text')) ? trim($this->argument('text')) : null);

        if ($tenant === null || $text === null || $text === '') {
            $this->error('Unknown tenant slug, or no command: pass a text or --phrase=schedule|free_slots|book|cancel_rebook|sick_day|undo.');

            return self::FAILURE;
        }

        $member = $db->run($tenant, function () use ($members, $tenant): ?Member {
            $owner = $members->activeOwnerUserIds($tenant)[0] ?? null;

            return $owner === null ? null : $members->active($tenant, $owner);
        });

        if ($member === null) {
            $this->error('The tenant has no active owner.');

            return self::FAILURE;
        }

        /** @var array{AgentTurn, bool} $started */
        $started = $db->run($tenant, fn (Connection $c): array => $start->handle(
            $c, $member, new NewMasterTurn((string) Str::uuid7(), AgentTurnInput::Text, [], $text), CarbonImmutable::now(),
        ));
        $turn->run($tenant, $started[0]->id);

        $planId = $this->report($db, $tenant, $started[0]->id);

        if ($planId !== null && $this->option('confirm') === true) {
            $this->confirmPlan($db, $member, $planId, $confirm);
        }

        return self::SUCCESS;
    }

    /**
     * Підтвердити план від імені власниці (те саме, що POST /agent/plans/{id}/confirm) і показати картку результату.
     */
    private function confirmPlan(TenantDb $db, Member $member, string $planId, ConfirmPlan $confirm): void
    {
        try {
            $plan = $db->run($member->tenantId, function (Connection $c) use ($member, $planId, $confirm): ActionPlan {
                $plan = PlanRows::find($c, $planId) ?? throw new PlanNotFound;

                return $confirm->handle($c, $member, $planId, $plan->version, null, (string) Str::uuid7(), PlanConfirmedVia::App, CarbonImmutable::now());
            });
        } catch (PlanNotOpen|UndoRejected|ValidationException $e) {
            $this->error('Not confirmed: '.$e->getMessage());

            return;
        }

        $this->printPlan($plan);
    }

    private function printPlan(ActionPlan $plan): void
    {
        $card = $plan->card ?? [];
        $this->line("Plan {$plan->id} v{$plan->version} ({$plan->status->value}): ".($card['title'] ?? $plan->title ?? ''));

        foreach ((array) ($card['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $this->line('  '.($item['seq'] ?? '?').' '.($item['type'] ?? '').' ['.($item['status'] ?? '').', '.($item['exec_status'] ?? '').(($item['enabled'] ?? true) === true ? '' : ', off').']');

            foreach ((array) ($item['blocks'] ?? []) as $block) {
                $this->line('      '.(is_array($block) ? str_replace("\n", ' / ', (string) ($block['fallback_text'] ?? '')) : ''));
            }
        }

        $actions = (array) ($card['actions'] ?? []);
        $this->line('  Confirm: '.($actions['confirm_label'] ?? '').((($actions['confirm_enabled'] ?? false) === true) ? '' : ' (disabled)'));
    }

    private function report(TenantDb $db, string $tenant, string $turnId): ?string
    {
        [$result, $steps] = $db->run($tenant, fn (Connection $c): array => [
            AgentTurnRows::find($c, $turnId),
            $c->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get()->all(),
        ]);

        if (! $result instanceof AgentTurn) {
            return null;
        }

        $this->line("Turn {$result->id}: {$result->status->value}".($result->error === null ? '' : " ({$result->error->value})"));
        $this->line("Command: {$result->transcript}");

        foreach ($steps as $step) {
            $calls = (array) json_decode((string) $step->tool_calls, true);
            $results = (array) json_decode((string) $step->tool_results, true);
            $this->line("  step {$step->seq}".($step->escalated ? ' (escalated)' : '').": {$step->model} via {$step->provider}, {$step->finish_reason}, {$step->latency_ms} ms");

            foreach ($calls as $i => $call) {
                $outcome = is_array($results[$i] ?? null) ? (array) ($results[$i]['result'] ?? []) : [];
                $status = ($outcome['ok'] ?? false) === true ? 'ok' : 'error '.($outcome['error'] ?? '?');
                $this->line('    '.($call['name'] ?? '?').' '.json_encode($call['arguments'] ?? [], JSON_UNESCAPED_UNICODE)." → {$status}");
            }
        }

        if ($result->answer !== null) {
            $this->line('Card: '.($result->answer['title'] ?? ''));

            foreach ((array) ($result->answer['blocks'] ?? []) as $block) {
                $this->line('  '.(is_array($block) ? ($block['fallback_text'] ?? '') : ''));
            }
        }

        if ($result->planId !== null) {
            $plan = $db->run($tenant, fn (Connection $c): ?ActionPlan => PlanRows::find($c, (string) $result->planId));

            if ($plan !== null) {
                $this->printPlan($plan);
            }
        }

        if ($result->clarification !== null) {
            $this->line('Question: '.($result->clarification['question'] ?? '').' '.json_encode($result->clarification['options'] ?? [], JSON_UNESCAPED_UNICODE));
        }

        $this->line('Message: '.($result->responseText ?? '—'));
        $this->line("Model: {$result->model}, cost: {$result->costMicros} µ$, latencies: ".json_encode($result->stageLatencies));

        return $result->planId;
    }
}
