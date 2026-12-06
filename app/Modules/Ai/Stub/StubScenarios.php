<?php

namespace App\Modules\Ai\Stub;

/**
 * Сценарії заглушки (resources/ai/stub-scenarios.json, config ai.stub.scenarios): стенограма для будь-якого аудіо
 * (AI_STUB_TRANSCRIPT її перекриває) і правила агента — регулярний вираз за останньою реплікою користувача → кроки
 * (виклик інструмента з аргументами або текст), структурована відповідь для охоронця. Без збігу — типовий текст.
 */
final readonly class StubScenarios
{
    /**
     * @param  list<array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>}>  $rules
     * @param  array<string, mixed>  $structured
     */
    public function __construct(
        public string $transcript,
        public string $defaultText,
        public array $structured,
        public array $rules,
    ) {}

    public static function load(): self
    {
        $path = config()->string('ai.stub.scenarios');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $data = is_array($data) ? $data : [];
        $override = config('ai.stub.transcript');

        $rules = [];

        foreach ((array) ($data['agent'] ?? []) as $rule) {
            if (is_array($rule) && is_string($rule['match'] ?? null) && is_array($rule['steps'] ?? null)) {
                /** @var array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>} $rule */
                $rules[] = $rule;
            }
        }

        return new self(
            transcript: is_string($override) && $override !== '' ? $override : (string) ($data['transcript'] ?? 'Заглушка розпізнавання.'),
            defaultText: (string) ($data['default_text'] ?? 'Заглушка AI.'),
            structured: is_array($data['structured'] ?? null) ? $data['structured'] : [],
            rules: $rules,
        );
    }

    /**
     * @return array{match: string, steps: list<array<string, mixed>>, structured?: array<string, mixed>}|null
     */
    public function ruleFor(string $text): ?array
    {
        foreach ($this->rules as $rule) {
            if (@preg_match('~'.str_replace('~', '\~', $rule['match']).'~iu', $text) === 1) {
                return $rule;
            }
        }

        return null;
    }
}
