<?php

namespace App\Modules\Clients\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/channel-identities/{id}/link (арх. 4.5, 7.4; задача 2.1.1).
 */
final class LinkChannelIdentityRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Клієнт, до якого прив'язати ідентичність: у каналі стануть видимі всі його записи. */
            'client_id' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ClientFields::attributes();
    }

    public function clientId(): string
    {
        return strtolower($this->string('client_id')->toString());
    }
}
