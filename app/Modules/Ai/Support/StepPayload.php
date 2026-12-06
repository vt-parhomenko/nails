<?php

namespace App\Modules\Ai\Support;

use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * Що зберегти в ai_payloads про крок (арх. 4.8): запит — ланцюжок, інструкції, повідомлення з викликами й результатами
 * інструментів та імена інструментів (тіло HTTP будує SDK), відповідь — сире тіло OpenRouter. Телефони й токени
 * замасковано.
 */
final class StepPayload
{
    /**
     * @param  list<string>  $models
     * @param  array<string, mixed>  $body  поля OpenRouter понад повідомлення (provider, models, user…)
     * @return array<string, mixed>
     */
    public static function request(PendingStep $step, array $models, array $body): array
    {
        $messages = [];

        foreach ($step->messages as $message) {
            $item = ['role' => $message->role->value, 'content' => $message->content];

            if ($message instanceof AssistantMessage && $message->toolCalls->isNotEmpty()) {
                $item['tool_calls'] = $message->toolCalls
                    ->map(fn (ToolCall $call): array => ['id' => $call->id, 'name' => $call->name, 'arguments' => $call->arguments])
                    ->values()->all();
            }

            if ($message instanceof ToolResultMessage) {
                $item['tool_results'] = $message->toolResults
                    ->map(fn (ToolResult $result): array => ['id' => $result->id, 'name' => $result->name, 'result' => $result->result])
                    ->values()->all();
            }

            $messages[] = $item;
        }

        /** @var array<string, mixed> */
        return Redact::deep([
            'step' => $step->number,
            'models' => $models,
            'instructions' => $step->instructions,
            'messages' => $messages,
            'tools' => array_map(fn (mixed $tool): string => ToolNameResolver::resolve($tool), $step->tools),
            'body' => $body,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function response(StepResponse $response): array
    {
        $raw = $response->raw?->json();

        /** @var array<string, mixed> */
        return Redact::deep(is_array($raw) ? $raw : $response->toArray());
    }
}
