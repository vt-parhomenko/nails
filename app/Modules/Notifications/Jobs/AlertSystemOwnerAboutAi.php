<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Support\OwnerAlerts;
use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Алерт власнику системи про AI-підсистему без тенанта (задача 1.5.2, арх. 8.2, 9.3): ланцюжки моделей, 402 від
 * OpenRouter, нічна звірка витрат. Тема й текст — notifications.owner.{$key}_subject / _body.
 */
#[SystemJob]
final class AlertSystemOwnerAboutAi implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, scalar>  $params
     */
    public function __construct(public readonly string $key, public readonly array $params)
    {
        $this->onQueue('notifications');
    }

    public function handle(OwnerAlerts $alerts): void
    {
        $alerts->send(
            (string) __("notifications.owner.{$this->key}_subject", $this->params),
            (string) __("notifications.owner.{$this->key}_body", $this->params),
        );
    }
}
