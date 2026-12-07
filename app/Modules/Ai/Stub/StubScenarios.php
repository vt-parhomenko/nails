<?php

namespace App\Modules\Ai\Stub;

/**
 * Сценарії заглушки (resources/ai/stub-scenarios.json, config ai.stub.scenarios): стенограма для будь-якого аудіо,
 * п'ять фраз ТЗ за ключами (transcripts) і правила агента — регулярний вираз за останньою реплікою користувача → кроки
 * (виклик інструмента з аргументами або текст), структурована відповідь для охоронця. Без збігу — типовий текст.
 *
 * Стенограма — за пріоритетом: ai:stub-transcript (кеш, CACHE_KEY) → AI_STUB_TRANSCRIPT → transcript сценаріїв.
 *
 * Аргументи кроків можуть мати підстановки (StubTextGateway, задача 1.5.5): {date:today+2}, {date:next_monday+6} — дата
 * в поясі ai.stub.timezone; {catalog:N:вираз} — N-й ref послуги з каталогу в промпті, чий рядок містить вираз;
 * {result:інструмент.шлях} — значення з останнього результату цього інструмента (find_clients.candidates.0.c_ref).
 */
final readonly class StubScenarios
{
    /** Ключ кешу стенограми, яку ставить ai:stub-transcript (лише local/testing). */
    public const string CACHE_KEY = 'ai:stub:transcript';

    /**
     * @param  array<string, string>  $transcripts
     * @param  list<array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>}>  $rules
     * @param  array<string, mixed>  $structured
     */
    public function __construct(
        public string $transcript,
        public array $transcripts,
        public string $defaultText,
        public array $structured,
        public array $rules,
    ) {}

    public static function load(): self
    {
        $path = config()->string('ai.stub.scenarios');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $data = is_array($data) ? $data : [];
        $override = cache()->get(self::CACHE_KEY);
        $override = is_string($override) && $override !== '' ? $override : config('ai.stub.transcript');

        $rules = [];

        foreach ((array) ($data['agent'] ?? []) as $rule) {
            if (is_array($rule) && is_string($rule['match'] ?? null) && is_array($rule['steps'] ?? null)) {
                /** @var array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>} $rule */
                $rules[] = $rule;
            }
        }

        $transcripts = [];

        foreach ((array) ($data['transcripts'] ?? []) as $key => $text) {
            if (is_string($key) && is_string($text) && $text !== '') {
                $transcripts[$key] = $text;
            }
        }

        return new self(
            transcript: is_string($override) && $override !== '' ? $override : (string) ($data['transcript'] ?? 'Заглушка розпізнавання.'),
            transcripts: $transcripts,
            defaultText: (string) ($data['default_text'] ?? 'Заглушка AI.'),
            structured: is_array($data['structured'] ?? null) ? $data['structured'] : [],
            rules: $rules,
        );
    }

    /**
     * Перше правило, чий вираз збігся з реплікою і чий перший інструмент (якщо крок перший — виклик інструмента) є в
     * запиті: правила п'яти фраз ТЗ на інструментах агента майстра не перехоплюють запитів з іншими інструментами.
     *
     * @param  list<string>|null  $toolNames  інструменти запиту (null — не перевіряти)
     * @return array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>}|null
     */
    public function ruleFor(string $text, ?array $toolNames = null): ?array
    {
        foreach ($this->rules as $rule) {
            if (@preg_match('~'.str_replace('~', '\~', $rule['match']).'~iu', $text) !== 1) {
                continue;
            }

            $firstTool = $rule['steps'][0]['tool'] ?? null;

            if ($toolNames === null || ! is_string($firstTool) || in_array($firstTool, $toolNames, true)) {
                return $rule;
            }
        }

        return null;
    }
}
