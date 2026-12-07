<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Actions\StartMasterTurn;
use App\Modules\Ai\Agent\MasterTurn;
use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Data\NewMasterTurn;
use App\Modules\Ai\Enums\AgentTurnInput;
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

/**
 * Хід агента майстра з консолі (задача 1.5.5): та сама команда, що надіслав би застосунок текстом (StartMasterTurn →
 * MasterTurn синхронно, без черги), від імені власниці тенанта, і що з неї вийшло — кроки LLM з викликами інструментів,
 * картка відповіді, текст, помилка, витрати й затримки. Для перевірки зі справжнім ключем OpenRouter на staging (Z5) і
 * п'яти фраз ТЗ на заглушці в dev (--phrase). Хід — справжній: пишеться в agent_turns і обліковується CostMeter.
 */
final class MasterTurnCommand extends Command
{
    protected $signature = 'ai:master-turn
        {slug : Тенант (демо-кабінет)}
        {text? : Команда майстра текстом}
        {--phrase= : Одна з п\'яти фраз ТЗ: schedule, free_slots, book, cancel_rebook, sick_day}';

    protected $description = 'Run one master agent turn as the tenant owner and print the steps, tool calls and answer';

    public function handle(TenantSlugResolver $slugs, TenantDb $db, MemberDirectory $members, StartMasterTurn $start, MasterTurn $turn): int
    {
        $tenant = $slugs->resolve((string) $this->argument('slug'))?->tenantId;
        $phrase = $this->option('phrase');
        $text = is_string($phrase) && $phrase !== ''
            ? (StubScenarios::load()->transcripts[$phrase] ?? null)
            : (is_string($this->argument('text')) ? trim($this->argument('text')) : null);

        if ($tenant === null || $text === null || $text === '') {
            $this->error('Unknown tenant slug, or no command: pass a text or --phrase=schedule|free_slots|book|cancel_rebook|sick_day.');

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

        $this->report($db, $tenant, $started[0]->id);

        return self::SUCCESS;
    }

    private function report(TenantDb $db, string $tenant, string $turnId): void
    {
        [$result, $steps] = $db->run($tenant, fn (Connection $c): array => [
            AgentTurnRows::find($c, $turnId),
            $c->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get()->all(),
        ]);

        if (! $result instanceof AgentTurn) {
            return;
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

        $this->line('Message: '.($result->responseText ?? '—'));
        $this->line("Model: {$result->model}, cost: {$result->costMicros} µ$, latencies: ".json_encode($result->stageLatencies));
    }
}
