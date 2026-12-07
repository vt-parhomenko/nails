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
 * підстановками дат, ref каталогу й результатів попередніх інструментів цього ходу, «*» — список з усіх елементів) або
 * текст; охоронцю — структурована відповідь. Підстановка без значення (порожній результат) — замість виклику текст
 * no_data_text правила; текст правила з пропозиціями, жодна з яких не вдалась, — теж no_data_text: заглушка не каже
 * «перевірте картку», коли картки немає. Відповідь має форму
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

        $turn = self::sinceLastUser($messages);

        if (is_array($step) && is_string($step['tool'] ?? null) && in_array($step['tool'], $toolNames, true)) {
            $missing = false;
            $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
            $arguments = self::substitute($arguments, (string) $instructions, $turn, $missing);

            if ($missing) {
                $text = $scenarios->noDataText($rule);
            } else {
                $toolCalls[] = new ToolCall('call_stub_'.($answered + 1), $step['tool'], $arguments);
                $text = '';
            }
        } elseif ($schema !== null && $schema !== []) {
            $structured = $rule['structured'] ?? $scenarios->structured;
            $text = (string) json_encode($structured, JSON_UNESCAPED_UNICODE);
        } elseif (is_array($step) && is_string($step['text'] ?? null)) {
            $text = self::proposes($rule) && ! self::proposalSucceeded($turn) ? $scenarios->noDataText($rule) : $step['text'];
        } else {
            $text = $scenarios->defaultText;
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
     * Повідомлення ходу: усе після останньої репліки користувача (результати інструментів попередніх ходів сесії не
     * беруться).
     *
     * @param  array<int, Message>  $messages
     * @return list<Message>
     */
    private static function sinceLastUser(array $messages): array
    {
        $turn = [];

        foreach (array_reverse($messages) as $message) {
            if ($message->role === MessageRole::User) {
                break;
            }

            array_unshift($turn, $message);
        }

        return $turn;
    }

    /**
     * Чи є в правилі пропозиції (propose_*, draft_broadcast): його текст обіцяє картку плану.
     *
     * @param  array{steps: list<array<string, mixed>>}|null  $rule
     */
    private static function proposes(?array $rule): bool
    {
        foreach ($rule['steps'] ?? [] as $step) {
            if (is_string($step['tool'] ?? null) && self::isProposal($step['tool'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Чи вдалась у ході хоч одна пропозиція (результат з ok: true).
     *
     * @param  list<Message>  $turn
     */
    private static function proposalSucceeded(array $turn): bool
    {
        foreach ($turn as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            foreach ($message->toolResults as $result) {
                $value = is_string($result->result) ? json_decode($result->result, true) : $result->result;

                if (self::isProposal($result->name) && is_array($value) && ($value['ok'] ?? false) === true) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isProposal(string $tool): bool
    {
        return str_starts_with($tool, 'propose_') || $tool === 'draft_broadcast';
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
     * інструментів ходу. Рядок, що цілком є підстановкою, замінюється значенням будь-якого типу; без значення (null чи
     * порожній список) лишається як є, а $missing стає true.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  list<Message>  $turn
     * @return array<array-key, mixed>
     */
    private static function substitute(array $arguments, string $instructions, array $turn, bool &$missing): array
    {
        foreach ($arguments as $key => $value) {
            if (is_array($value)) {
                $arguments[$key] = self::substitute($value, $instructions, $turn, $missing);
            } elseif (is_string($value) && preg_match('/^\{(date|catalog|result):([^}]+)\}$/u', $value, $m) === 1) {
                $resolved = match ($m[1]) {
                    'date' => self::stubDate($m[2]),
                    'catalog' => self::catalogRef($m[2], $instructions),
                    default => self::resultValue($m[2], $turn),
                };

                if ($resolved === null || $resolved === []) {
                    $missing = true;
                } else {
                    $arguments[$key] = $resolved;
                }
            }
        }

        return $arguments;
    }

    /**
     * today+2, next_monday+6 → Y-m-d у поясі ai.stub.timezone; next@15:00 — сьогодні, якщо 15:00 ще не настало, інакше
     * завтра («запиши на 15:00» увечері — на завтра).
     */
    private static function stubDate(string $spec): ?string
    {
        $now = CarbonImmutable::now((string) config('ai.stub.timezone', 'Europe/Kyiv'));
        $today = $now->startOfDay();

        if (preg_match('/^next@([01]\d|2[0-3]):([0-5]\d)$/', $spec, $m) === 1) {
            return ($now->lessThan($today->setTime((int) $m[1], (int) $m[2])) ? $today : $today->addDay())->toDateString();
        }

        if (preg_match('/^(today|next_monday)([+-]\d+)?$/', $spec, $m) !== 1) {
            return null;
        }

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
     * «інструмент.шлях» → значення з останнього результату інструмента в ході (крапки — ключі й індекси).
     *
     * @param  list<Message>  $turn
     */
    private static function resultValue(string $spec, array $turn): mixed
    {
        [$tool, $path] = array_pad(explode('.', $spec, 2), 2, '');

        foreach (array_reverse($turn) as $message) {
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
