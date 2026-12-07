<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\PlanItemType;

/**
 * Пункт плану дій (action_items, арх. 4.8, 8.5.4; задача 1.5.6). params — що передати доменній Action (id, а не ref);
 * validation — результат останнього пробного прогону: preview (дані для картки: імена, час, послуги — картка
 * будується без БД), warnings, conflict, needs, alternatives; options — варіанти вибору (клієнтки, час); selectedOption —
 * вибір майстра в картці. Змінюється валідацією й правками, тож не readonly.
 */
final class PlanItem
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $validation
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>|null  $result
     */
    public function __construct(
        public ?string $id,
        public int $seq,
        public string $groupKey,
        public PlanItemType $type,
        public array $params,
        public ItemValidation $status = ItemValidation::Ok,
        public array $validation = [],
        public array $options = [],
        public ?string $selectedOption = null,
        public bool $enabled = true,
        public bool $removed = false,
        public ItemExecStatus $execStatus = ItemExecStatus::Pending,
        public ?array $result = null,
    ) {}

    /** Пункт бере участь у плані: не прибраний уточненням і не вимкнений майстром. */
    public function active(): bool
    {
        return $this->enabled && ! $this->removed;
    }

    /**
     * Дані для картки з останнього пробного прогону.
     *
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $preview = $this->validation['preview'] ?? [];

        return is_array($preview) ? $preview : [];
    }

    /**
     * Попередження останнього прогону: [{code, text}].
     *
     * @return list<array{code: string, text: string}>
     */
    public function warnings(): array
    {
        $warnings = [];

        foreach ((array) ($this->validation['warnings'] ?? []) as $warning) {
            if (is_array($warning) && is_string($warning['code'] ?? null) && is_string($warning['text'] ?? null)) {
                $warnings[] = ['code' => $warning['code'], 'text' => $warning['text']];
            }
        }

        return $warnings;
    }

    /**
     * Чому пункт не можна виконати (conflict) або чого бракує (needs_input): {code, text}.
     *
     * @return array{code: string, text: string}|null
     */
    public function problem(): ?array
    {
        $problem = $this->validation['problem'] ?? null;

        return is_array($problem) && is_string($problem['code'] ?? null) && is_string($problem['text'] ?? null)
            ? ['code' => $problem['code'], 'text' => $problem['text']]
            : null;
    }

    /**
     * Найближчий вільний час замість зайнятого: [{start, date, time, recommended}].
     *
     * @return list<array{start: string, date: string, time: string, recommended: bool}>
     */
    public function alternatives(): array
    {
        $alternatives = [];

        foreach ((array) ($this->validation['alternatives'] ?? []) as $slot) {
            if (is_array($slot) && is_string($slot['start'] ?? null)) {
                $alternatives[] = [
                    'start' => $slot['start'],
                    'date' => (string) ($slot['date'] ?? ''),
                    'time' => (string) ($slot['time'] ?? ''),
                    'recommended' => ($slot['recommended'] ?? false) === true,
                ];
            }
        }

        return $alternatives;
    }

    public function param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }

    public function stringParam(string $key): ?string
    {
        $value = $this->params[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Результат перевірки для порівняння під час підтвердження: стан і коди попереджень та проблеми — без текстів, що
     * залежать від «зараз» (найближчі вільні вікна).
     *
     * @return array<string, mixed>
     */
    public function fingerprint(): array
    {
        return [
            'seq' => $this->seq,
            'status' => $this->status->value,
            'problem' => $this->problem()['code'] ?? null,
            'warnings' => array_map(static fn (array $w): string => $w['code'].':'.$w['text'], $this->warnings()),
        ];
    }
}
