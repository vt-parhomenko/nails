<?php

namespace App\Modules\Tenants\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/tenant/landing/photos/{photo} (арх. 7.4, 11.7): multipart з полем photo.
 */
final class LandingPhotoRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Фото: JPEG, PNG або WebP до 8 МБ, від 320 до 6000 пікселів по кожній стороні. */
            'photo' => PhotoUploadRules::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return PhotoUploadRules::messages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['photo' => (string) __('tenants.attributes.photo')];
    }

    public function contents(): string
    {
        return (string) $this->file('photo')?->get();
    }
}
