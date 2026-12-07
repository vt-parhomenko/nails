<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Data\PortfolioItemChanges;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/portfolio/{id} (арх. 7.4): передані поля змінюються, null очищає.
 */
final class UpdatePortfolioItemRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Підпис під фото, один рядок до 200 символів; `null` — без підпису. */
            'caption' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:'.UpdateTenantProfileRequest::PLAIN_TEXT],
            /** Майстер, чия це робота; `null` — не вказано. */
            'staff_id' => ['sometimes', 'nullable', 'uuid'],
            /** Послуга на фото; `null` — не вказано. */
            'service_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['caption.regex' => (string) __('tenants.plain_text')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return array_map(static fn (string $key): string => (string) __("tenants.attributes.{$key}"), [
            'caption' => 'caption', 'staff_id' => 'staff_id', 'service_id' => 'service_id',
        ]);
    }

    public function changes(): PortfolioItemChanges
    {
        $fields = [];

        foreach (['caption', 'staff_id', 'service_id'] as $key) {
            if ($this->has($key)) {
                $value = $this->input($key);
                $fields[$key] = is_string($value) ? ($key === 'caption' ? $value : strtolower($value)) : null;
            }
        }

        /** @var array{caption?: string|null, staff_id?: string|null, service_id?: string|null} $fields */
        return new PortfolioItemChanges($fields);
    }
}
