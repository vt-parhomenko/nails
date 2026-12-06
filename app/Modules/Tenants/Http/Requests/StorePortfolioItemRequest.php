<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Data\NewPortfolioItem;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/portfolio (арх. 7.4, 11.7): multipart з фото, підписом і необов'язковими майстром і послугою.
 */
final class StorePortfolioItemRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Фото: JPEG, PNG або WebP до 8 МБ, від 320 до 6000 пікселів по кожній стороні. */
            'photo' => PhotoUploadRules::rules(),
            /** Підпис під фото, один рядок до 200 символів. */
            'caption' => ['nullable', 'string', 'max:200', 'regex:'.UpdateTenantProfileRequest::PLAIN_TEXT],
            /** Майстер, чия це робота (студія). */
            'staff_id' => ['nullable', 'uuid'],
            /** Послуга на фото. */
            'service_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...PhotoUploadRules::messages(), 'caption.regex' => (string) __('tenants.plain_text')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return array_map(static fn (string $key): string => (string) __("tenants.attributes.{$key}"), [
            'photo' => 'photo', 'caption' => 'caption', 'staff_id' => 'staff_id', 'service_id' => 'service_id',
        ]);
    }

    public function item(): NewPortfolioItem
    {
        $value = fn (string $key): ?string => is_string($this->validated($key)) ? (string) $this->validated($key) : null;

        return new NewPortfolioItem(
            contents: (string) $this->file('photo')?->get(),
            caption: $value('caption'),
            staffId: ($id = $value('staff_id')) === null ? null : strtolower($id),
            serviceId: ($id = $value('service_id')) === null ? null : strtolower($id),
        );
    }
}
