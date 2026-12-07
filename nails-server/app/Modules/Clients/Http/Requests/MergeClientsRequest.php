<?php

namespace App\Modules\Clients\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/clients/merge (арх. 4.5, 7.4).
 */
final class MergeClientsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Клієнт, якого об'єднуємо: його записи, згоди й телефон (якщо в `into` його немає) переходять до `into_client_id`, а сам він більше не показується. */
            'from_client_id' => ['required', 'uuid'],
            /** Клієнт, який лишається (з його іменем). */
            'into_client_id' => ['required', 'uuid', 'different:from_client_id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ClientFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['into_client_id.different' => (string) __('clients.merge_same_client')];
    }

    public function fromClientId(): string
    {
        return strtolower($this->string('from_client_id')->toString());
    }

    public function intoClientId(): string
    {
        return strtolower($this->string('into_client_id')->toString());
    }
}
