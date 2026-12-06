<?php

namespace Tests\Support\Ai;

use App\Modules\Ai\Contracts\AgentTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * Інструмент читання для тестів шлюзу: запам'ятовує аргументи й повертає фіксовані вільні вікна.
 */
final class FindSlotsTool implements AgentTool
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function name(): string
    {
        return 'find_slots';
    }

    public function description(): string
    {
        return 'Вільні вікна майстра на дату (YYYY-MM-DD) і частину доби.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'part_of_day' => $schema->string()->enum(['morning', 'afternoon', 'evening']),
        ];
    }

    public function handle(array $arguments): array
    {
        $this->calls[] = $arguments;

        return ['ok' => true, 'slots' => ['14:00', '15:30']];
    }
}
