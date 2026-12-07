<?php

namespace App\Modules\Ai\Http\Requests;

use App\Modules\Ai\Evals\EvalBudget;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /internal/ai-eval/run (арх. 8.10; задача 1.5.7) — кейс датасету від раннера promptfoo.
 */
final class RunEvalCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Прогін: спільний бюджет усіх його кейсів і повторів. */
            'run_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
            /** Рядок датасету (об'єкт або JSON-рядок). */
            'case' => ['required'],
            /** Ланцюжок моделей агента майстра через кому (матриця кандидатів); порожньо — як у config/ai.php. */
            'models' => ['nullable', 'string', 'max:500'],
            /** Бюджет прогону: ci (підмножина в CI) чи nightly (нічний). */
            'budget' => ['nullable', 'string', 'in:'.implode(',', EvalBudget::KINDS)],
        ];
    }

    public function runId(): string
    {
        return $this->string('run_id')->toString();
    }

    public function budgetKind(): string
    {
        return $this->filled('budget') ? $this->string('budget')->toString() : 'nightly';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function evalCase(): ?array
    {
        $case = $this->input('case');
        $case = is_string($case) ? json_decode($case, true) : $case;

        return is_array($case) ? $case : null;
    }

    /**
     * @return list<string>|null
     */
    public function modelChain(): ?array
    {
        $models = array_values(array_filter(array_map('trim', explode(',', (string) $this->input('models', ''))), static fn (string $m): bool => $m !== ''));

        return $models === [] ? null : $models;
    }
}
