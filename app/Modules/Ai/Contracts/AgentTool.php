<?php

namespace App\Modules\Ai\Contracts;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * Інструмент агента (арх. 8.5.3, 8.6.2) без залежності від SDK: шлюз сам загортає його в інструмент laravel/ai.
 * Аргументи — від моделі, тож інструмент перевіряє їх сам (ToolRefGuard, 1.5.5); помилку повертає структурою
 * {ok: false, error, message_uk}, щоб модель могла виправитися.
 */
interface AgentTool
{
    /** Ім'я для моделі: латиниця, цифри й «_». */
    public function name(): string;

    public function description(): string;

    /**
     * @return array<string, mixed> властивості JSON-схеми аргументів (типи Illuminate\JsonSchema)
     */
    public function schema(JsonSchema $schema): array;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|string результат для моделі (масив — як JSON)
     */
    public function handle(array $arguments): array|string;
}
