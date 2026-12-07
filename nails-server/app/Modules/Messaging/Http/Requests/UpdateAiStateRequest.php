<?php

namespace App\Modules\Messaging\Http\Requests;

use App\Modules\Messaging\Enums\ConversationAiState;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/conversations/{id}/ai-state {state, pin_human?} (арх. 7.4, 8.6.5; задача 2.1.3).
 */
final class UpdateAiStateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `ai_active` — «Повернути AI зараз»; `human_active` — майстер веде розмову сам (AI на паузі). */
            'state' => ['required', 'in:ai_active,human_active'],
            /** Лише з `human_active`: «Не повертати автоматично» — AI не повернеться після тиші, доки майстер не поверне сам. */
            'pin_human' => ['nullable', 'boolean'],
        ];
    }

    public function state(): ConversationAiState
    {
        return ConversationAiState::from((string) $this->validated('state'));
    }

    public function pinHuman(): bool
    {
        return $this->state() === ConversationAiState::HumanActive && $this->boolean('pin_human');
    }
}
