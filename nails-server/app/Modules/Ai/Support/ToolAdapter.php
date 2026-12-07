<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Contracts\AgentTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Throwable;

/**
 * Інструмент агента (AgentTool) у вигляді інструмента laravel/ai: SDK лишається за шлюзом (арх. 8.0 п. 4).
 *
 * Непередбачений виняток інструмента не доходить до моделі текстом (SDK віддав би їй повідомлення винятку — там можуть
 * бути SQL чи ПД): він іде в журнал, а модель отримує структуровану помилку {ok: false, error: internal_error}.
 */
final readonly class ToolAdapter implements Tool
{
    public function __construct(private AgentTool $tool) {}

    public function name(): string
    {
        return $this->tool->name();
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    public function handle(Request $request): string
    {
        try {
            $result = $this->tool->handle($request->all());
        } catch (Throwable $e) {
            report($e);

            $result = ['ok' => false, 'error' => 'internal_error', 'message_uk' => __('agent.tools.internal_error')];
        }

        return is_string($result) ? $result : PromptSize::json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }
}
