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
 * в поясі ai.stub.timezone; {date:next@15:00} — сьогодні, якщо цей час ще не настав, інакше завтра; {catalog:N:вираз} —
 * N-й ref послуги з каталогу в промпті, чий рядок містить вираз; {result:інструмент.шлях} — значення з останнього
 * результату цього інструмента в цьому ході (find_clients.candidates.0.c_ref).
 *
 * Даних для кроку немає (підстановка не розв'язалась: на тиждень уперед немає запису, клієнтки без візитів) — заглушка
 * не викликає інструмент з невалідними аргументами, а одразу відповідає текстом no_data_text правила (чи типовим): хід
 * чесно завершується без плану, без ескалації. Так само текст правила, що обіцяє картку, замінюється на no_data_text,
 * якщо жодна пропозиція ходу не вдалась.
 */
final readonly class StubScenarios
{
    /** Ключ кешу стенограми, яку ставить ai:stub-transcript (лише local/testing). */
    public const string CACHE_KEY = 'ai:stub:transcript';

    /** Типовий текст, коли даних для правила немає (no_data_text сценаріїв його перекриває). */
    public const string NO_DATA_TEXT = 'Заглушка AI: у кабінеті немає даних для цієї команди — план не складено.';

    /**
     * @param  array<string, string>  $transcripts
     * @param  list<array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>, no_data_text?: string}>  $rules
     * @param  array<string, mixed>  $structured
     */
    public function __construct(
        public string $transcript,
        public array $transcripts,
        public string $defaultText,
        public array $structured,
        public array $rules,
        public string $noDataText = self::NO_DATA_TEXT,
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
                /** @var array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>, no_data_text?: string} $rule */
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
            noDataText: is_string($data['no_data_text'] ?? null) && $data['no_data_text'] !== '' ? $data['no_data_text'] : self::NO_DATA_TEXT,
        );
    }

    /**
     * Перше правило, чий вираз збігся з реплікою і чий перший інструмент (якщо крок перший — виклик інструмента) є в
     * запиті: правила п'яти фраз ТЗ на інструментах агента майстра не перехоплюють запитів з іншими інструментами.
     *
     * @param  list<string>|null  $toolNames  інструменти запиту (null — не перевіряти)
     * @return array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>, no_data_text?: string}|null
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

    /**
     * Текст правила, коли даних для нього немає (no_data_text правила, інакше типовий).
     *
     * @param  array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>, no_data_text?: string}|null  $rule
     */
    public function noDataText(?array $rule): string
    {
        $text = $rule['no_data_text'] ?? null;

        return is_string($text) && $text !== '' ? $text : $this->noDataText;
    }
}
