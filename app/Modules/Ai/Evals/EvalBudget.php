<?php

namespace App\Modules\Ai\Evals;

use App\Modules\Ai\Support\UsdMicros;
use Illuminate\Contracts\Cache\Repository;

/**
 * Бюджет прогону evals із жорсткою зупинкою (арх. 8.2, 8.10; задача 1.5.7): /internal/ai-eval/run підсумовує вартість
 * кейсів прогону (run_id — фактичний usage.cost кроків, agent_turns.cost_micros) і, щойно сума досягла бюджету,
 * відповідає 429 на кожен наступний кейс — моделі вже не викликаються. Межа — ai.evals.budgets.{ci,nightly}; у
 * польоті можуть бути ще кейси паралельних запитів (не більше бюджету ходу кожен, $0.05), останній бар'єр — денний ліміт
 * ключа nonprod (арх. 8.2). Лічильник — у кеші (redis-cache, атомарний increment), живе 3 доби.
 */
final readonly class EvalBudget
{
    public const array KINDS = ['ci', 'nightly'];

    private const int TTL = 259200;

    public function __construct(private Repository $cache) {}

    public function limitMicros(string $kind): int
    {
        return UsdMicros::fromDecimal((string) config("ai.evals.budgets.{$kind}", '0')) ?? 0;
    }

    public function spentMicros(string $runId): int
    {
        return (int) $this->cache->get(self::key($runId, 'spent'), 0);
    }

    public function cases(string $runId): int
    {
        return (int) $this->cache->get(self::key($runId, 'cases'), 0);
    }

    public function exhausted(string $runId, string $kind): bool
    {
        return $this->spentMicros($runId) >= $this->limitMicros($kind);
    }

    public function add(string $runId, int $micros): void
    {
        foreach (['spent' => max(0, $micros), 'cases' => 1] as $part => $value) {
            $this->cache->add(self::key($runId, $part), 0, self::TTL);
            $this->cache->increment(self::key($runId, $part), $value);
        }
    }

    private static function key(string $runId, string $part): string
    {
        return "ai-eval:run:{$runId}:{$part}";
    }
}
