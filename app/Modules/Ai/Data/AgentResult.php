<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\StopReason;

/**
 * Результат ходу агента: останній текст (чи структурована відповідь охоронця), усі кроки з витратами і причина
 * завершення. Хід, зупинений бюджетом або часом, повертає те, що встиг (StopReason), — частковий план відкидає агент.
 */
final readonly class AgentResult
{
    /**
     * @param  list<AgentStep>  $steps
     * @param  array<string, mixed>|null  $structured
     * @param  list<string>  $models  ланцюжок моделей запиту
     */
    public function __construct(
        public AiRole $role,
        public string $text,
        public ?array $structured,
        public array $steps,
        public StopReason $stopReason,
        public int $costMicros,
        public array $models,
    ) {}

    /** Модель, що відповіла останньою (основна чи запасна з models[]). */
    public function model(): ?string
    {
        $last = $this->steps === [] ? null : $this->steps[array_key_last($this->steps)];

        return $last?->model;
    }
}
