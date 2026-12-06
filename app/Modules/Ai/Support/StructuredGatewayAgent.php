<?php

namespace App\Modules\Ai\Support;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\HasStructuredOutput;

/**
 * Агент шлюзу зі структурованою відповіддю (охоронець, арх. 8.8): response_format json_schema strict. Атрибути класу
 * SDK читає з самого класу (без успадкування), тому #[CacheInstructions] повторено.
 */
#[CacheInstructions]
#[Strict]
final class StructuredGatewayAgent extends GatewayAgent implements HasStructuredOutput
{
    /**
     * @param  list<ToolAdapter>  $tools
     * @param  list<object>  $middleware
     * @param  array<string, mixed>  $body
     * @param  Closure(JsonSchema): array<string, mixed>  $schema
     */
    public function __construct(
        string $instructions,
        array $tools,
        array $middleware,
        array $body,
        ?int $maxTokens,
        int $maxSteps,
        private readonly Closure $schema,
    ) {
        parent::__construct($instructions, $tools, $middleware, $body, $maxTokens, $maxSteps);
    }

    public function schema(JsonSchema $schema): array
    {
        return ($this->schema)($schema);
    }
}
