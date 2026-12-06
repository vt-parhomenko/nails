<?php

namespace App\Modules\Ai\Stub;

use App\Modules\Ai\Support\UsdMicros;
use App\Modules\Billing\Contracts\ModelCatalog;
use Generator;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * Детермінована заглушка LLM для dev без ключа OpenRouter (AI_DRIVER=stub, лише local/testing): за останньою реплікою
 * користувача обирає правило StubScenarios, крок правила — за кількістю відповідей агента після цієї репліки: виклик
 * інструмента (якщо такий інструмент є в запиті) або текст; охоронцю — структурована відповідь. Відповідь має форму
 * відповіді OpenRouter (id, model, usage.cost за цінами каталогу), тож облік, бюджет і ai_payloads працюють так само.
 */
final readonly class StubTextGateway implements StepTextGateway
{
    public function __construct(private ModelCatalog $catalog) {}

    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $scenarios = StubScenarios::load();
        [$userText, $answered] = self::lastUserTurn($messages);
        $rule = $scenarios->ruleFor($userText);
        $step = $rule['steps'][$answered] ?? null;
        $toolNames = array_map(fn (mixed $tool): string => ToolNameResolver::resolve($tool), $tools);
        $toolCalls = [];
        $structured = null;

        if (is_array($step) && is_string($step['tool'] ?? null) && in_array($step['tool'], $toolNames, true)) {
            $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
            $toolCalls[] = new ToolCall('call_stub_'.($answered + 1), $step['tool'], $arguments);
            $text = '';
        } elseif ($schema !== null && $schema !== []) {
            $structured = $rule['structured'] ?? $scenarios->structured;
            $text = (string) json_encode($structured, JSON_UNESCAPED_UNICODE);
        } else {
            $text = is_array($step) && is_string($step['text'] ?? null) ? $step['text'] : $scenarios->defaultText;
        }

        $promptTokens = intdiv(strlen((string) $instructions) + strlen((string) json_encode(array_map(fn (Message $m): ?string => $m->content, $messages))) + 3, 4) + 20;
        $completionTokens = intdiv(strlen($text) + strlen((string) json_encode(array_map(fn (ToolCall $c): array => $c->arguments, $toolCalls))) + 3, 4) + 5;
        $cost = $this->costMicros($model, $promptTokens, $completionTokens);
        $id = 'stub-'.Str::uuid7();

        $raw = new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => $id,
            'model' => $model,
            'provider' => 'Stub',
            'object' => 'chat.completion',
            'choices' => [['index' => 0, 'finish_reason' => $toolCalls === [] ? 'stop' : 'tool_calls', 'message' => ['role' => 'assistant', 'content' => $text]]],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $promptTokens + $completionTokens, 'cost' => $cost / 1_000_000],
        ], JSON_UNESCAPED_UNICODE)));

        return (new StepResponse(
            text: $text,
            toolCalls: $toolCalls,
            finishReason: $toolCalls === [] ? FinishReason::Stop : FinishReason::ToolCalls,
            usage: new TextUsage($promptTokens, $completionTokens),
            meta: new Meta($provider->name(), $model),
            structured: $structured,
        ))->withRawResponse($raw);
    }

    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $response = $this->generateTextStep($provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext);

        yield from [];

        return $response;
    }

    /**
     * Остання репліка користувача і скільки відповідей агента вже було після неї.
     *
     * @param  array<int, Message>  $messages
     * @return array{string, int}
     */
    private static function lastUserTurn(array $messages): array
    {
        $answered = 0;

        foreach (array_reverse($messages) as $message) {
            if ($message->role === MessageRole::User) {
                return [(string) $message->content, $answered];
            }

            if ($message instanceof AssistantMessage) {
                $answered++;
            }
        }

        return ['', $answered];
    }

    private function costMicros(string $model, int $promptTokens, int $completionTokens): int
    {
        $info = $this->catalog->model($model);

        if ($info === null || $info->pricePrompt === null || $info->priceCompletion === null) {
            return 0;
        }

        $dollars = bcadd(
            bcmul((string) $promptTokens, UsdMicros::numeric($info->pricePrompt), 12),
            bcmul((string) $completionTokens, UsdMicros::numeric($info->priceCompletion), 12),
            12,
        );

        return UsdMicros::fromDecimal($dollars) ?? 0;
    }
}
