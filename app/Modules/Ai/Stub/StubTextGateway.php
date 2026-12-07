<?php

namespace App\Modules\Ai\Stub;

use App\Modules\Ai\Support\UsdMicros;
use App\Modules\Billing\Contracts\ModelCatalog;
use Carbon\CarbonImmutable;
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
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * Детермінована заглушка LLM для dev без ключа OpenRouter (AI_DRIVER=stub, лише local/testing): за останньою реплікою
 * користувача (для агента майстра — за самою командою) обирає правило StubScenarios, крок правила — за кількістю
 * відповідей агента після цієї репліки: виклик інструмента (якщо такий інструмент є в запиті; аргументи — з
 * підстановками дат, ref каталогу й результатів попередніх інструментів, «*» — список з усіх елементів) або текст;
 * охоронцю — структурована відповідь. Відповідь має форму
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
        $toolNames = array_values(array_map(fn (mixed $tool): string => ToolNameResolver::resolve($tool), $tools));
        $rule = $scenarios->ruleFor(self::command($userText), $toolNames);
        $step = $rule['steps'][$answered] ?? null;
        $toolCalls = [];
        $structured = null;

        if (is_array($step) && is_string($step['tool'] ?? null) && in_array($step['tool'], $toolNames, true)) {
            $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
            $arguments = self::substitute($arguments, (string) $instructions, $messages);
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

    /**
     * Команда майстра з повідомлення агента майстра («Команда майстра: «…»», MasterPrompt): правило обирається за нею,
     * а не за контекстом (календар і розклад теж містять слова на кшталт «вільно»).
     */
    private static function command(string $text): string
    {
        return preg_match('/Команда майстра: «(.*)»\s*$/su', $text, $m) === 1 ? $m[1] : $text;
    }

    /**
     * Підстановки в аргументах кроку (StubScenarios): дати, ref послуг з каталогу промпту, значення з результатів
     * інструментів. Рядок, що цілком є підстановкою, замінюється значенням будь-якого типу.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  array<int, Message>  $messages
     * @return array<array-key, mixed>
     */
    private static function substitute(array $arguments, string $instructions, array $messages): array
    {
        foreach ($arguments as $key => $value) {
            if (is_array($value)) {
                $arguments[$key] = self::substitute($value, $instructions, $messages);
            } elseif (is_string($value) && preg_match('/^\{(date|catalog|result):([^}]+)\}$/u', $value, $m) === 1) {
                $arguments[$key] = match ($m[1]) {
                    'date' => self::stubDate($m[2]),
                    'catalog' => self::catalogRef($m[2], $instructions),
                    default => self::resultValue($m[2], $messages),
                } ?? $value;
            }
        }

        return $arguments;
    }

    /** today+2, next_monday+6 → Y-m-d у поясі ai.stub.timezone. */
    private static function stubDate(string $spec): ?string
    {
        if (preg_match('/^(today|next_monday)([+-]\d+)?$/', $spec, $m) !== 1) {
            return null;
        }

        $today = CarbonImmutable::now((string) config('ai.stub.timezone', 'Europe/Kyiv'))->startOfDay();
        $base = $m[1] === 'today' ? $today : $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek();

        return $base->addDays((int) ($m[2] ?? 0))->toDateString();
    }

    /** «N:вираз» → N-й (з 1) ref послуги, чий рядок каталогу в промпті містить вираз. */
    private static function catalogRef(string $spec, string $instructions): ?string
    {
        [$index, $pattern] = array_pad(explode(':', $spec, 2), 2, '');
        preg_match_all('/^- (s\d+) · (.+)$/mu', $instructions, $lines, PREG_SET_ORDER);
        $found = array_values(array_filter($lines, static fn (array $line): bool => @preg_match('~'.str_replace('~', '\~', $pattern).'~iu', $line[2]) === 1));

        return $found[max(0, (int) $index - 1)][1] ?? null;
    }

    /**
     * «інструмент.шлях» → значення з останнього результату інструмента (крапки — ключі й індекси).
     *
     * @param  array<int, Message>  $messages
     */
    private static function resultValue(string $spec, array $messages): mixed
    {
        [$tool, $path] = array_pad(explode('.', $spec, 2), 2, '');

        foreach (array_reverse($messages) as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            foreach ($message->toolResults->reverse() as $result) {
                if ($result->name !== $tool) {
                    continue;
                }

                $value = is_string($result->result) ? json_decode($result->result, true) : $result->result;

                return self::dig($value, $path === '' ? [] : explode('.', $path));
            }
        }

        return null;
    }

    /**
     * Значення за шляхом: ключі й індекси, «*» — кожен елемент списку (find_clients.candidates.*.c_ref → список ref).
     *
     * @param  list<string>  $segments
     */
    private static function dig(mixed $value, array $segments): mixed
    {
        foreach ($segments as $i => $segment) {
            if ($segment === '*') {
                return is_array($value) ? array_values(array_map(static fn (mixed $item): mixed => self::dig($item, array_slice($segments, $i + 1)), $value)) : null;
            }

            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }

        return $value;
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
