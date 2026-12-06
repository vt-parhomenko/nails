<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Ai\Events\CostReconciliationMismatch;
use App\Modules\Ai\Events\ModelParamsMismatched;
use App\Modules\Ai\Events\OpenRouterCreditsExhausted;
use App\Modules\Notifications\Jobs\AlertSystemOwnerAboutAi;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Алерти власнику системи від шлюзу OpenRouter (задача 1.5.2, арх. 8.2, 9.3). Слухач синхронний і лише ставить задачу
 * (арх. 3.2); «не частіше» тримає той, хто подію кидає.
 */
final readonly class AiAlerts
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(ModelParamsMismatched|OpenRouterCreditsExhausted|CostReconciliationMismatch $event): void
    {
        $this->bus->dispatch(match (true) {
            $event instanceof ModelParamsMismatched => new AlertSystemOwnerAboutAi('model_params', [
                'problems' => '- '.implode("\n- ", $event->problems),
            ]),
            $event instanceof OpenRouterCreditsExhausted => new AlertSystemOwnerAboutAi('openrouter_credits', ['key' => $event->key]),
            $event instanceof CostReconciliationMismatch => new AlertSystemOwnerAboutAi('reconcile', [
                'from' => $event->from,
                'to' => $event->to,
                'openrouter' => self::usd($event->openRouterMicros),
                'recorded' => self::usd($event->recordedMicros),
                'diff' => self::usd(abs($event->openRouterMicros - $event->recordedMicros)),
            ]),
        });
    }

    private static function usd(int $micros): string
    {
        return bcdiv((string) $micros, '1000000', 6);
    }
}
