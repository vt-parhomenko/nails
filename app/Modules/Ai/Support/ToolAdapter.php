<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Contracts\AgentTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * Інструмент агента (AgentTool) у вигляді інструмента laravel/ai: SDK лишається за шлюзом (арх. 8.0 п. 4).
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
        $result = $this->tool->handle($request->all());

        return is_string($result) ? $result : PromptSize::json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }
}
