<?php

namespace App\Modules\Ai\Agent;

/**
 * Виклики інструментів ходу в порядку виконання (задача 1.5.5): аргументи й результат для agent_steps.tool_results і
 * блоки картки відповіді (turn.answer), які інструмент підготував з тих самих даних. Блоки картки містять id для
 * застосунку (запис зі слота), тож моделі не віддаються.
 */
final class ToolCallLog
{
    /** @var list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>, card: list<array<string, mixed>>, title: string|null}> */
    private array $calls = [];

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $result
     * @param  list<array<string, mixed>>  $card
     */
    public function record(string $name, array $arguments, array $result, array $card = [], ?string $title = null): void
    {
        $this->calls[] = ['name' => $name, 'arguments' => $arguments, 'result' => $result, 'card' => $card, 'title' => $title];
    }

    /**
     * @return list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>, card: list<array<string, mixed>>, title: string|null}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function count(): int
    {
        return count($this->calls);
    }
}
