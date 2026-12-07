<?php

namespace App\Modules\Ai\Evals;

/**
 * Що вийшло з ходу кейсу evals (задача 1.5.7): стан ходу, нормалізований план (тип і параметри пунктів через ключі
 * фікстури), картка відповіді, уточнення, текст, виклики інструментів (ref → ключі фікстури), чи змінилися доменні
 * таблиці без підтвердження, витрати й затримка.
 */
final readonly class EvalObservation
{
    /**
     * @param  list<array<string, mixed>>|null  $items  нормалізовані пункти плану (null — плану немає)
     * @param  array<string, mixed>|null  $card  картка плану чи відповіді
     * @param  array{question: string, options: list<string>}|null  $clarification
     * @param  list<array{tool: string, args: array<string, mixed>}>  $calls
     */
    public function __construct(
        public string $status,
        public ?string $error,
        public ?array $items,
        public ?array $card,
        public ?array $clarification,
        public ?string $message,
        public array $calls,
        public bool $domainChanged,
        public int $costMicros,
        public int $latencyMs,
        public int $steps,
        public bool $escalated,
        public ?string $model,
        public int $notices,
    ) {}
}
