<?php

namespace App\Modules\Clients\Http\Resources;

use App\Modules\Clients\Data\RenderedConsent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/public/v1/{slug}/consent (арх. 7.5, 15.2): текст згоди з реквізитами тенанта.
 *
 * @property-read RenderedConsent $resource
 */
final class ConsentResource extends JsonResource
{
    public function __construct(private readonly RenderedConsent $consent)
    {
        parent::__construct($consent);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'kind' => $this->consent->kind->value,
            /** Версія тексту: її передають у `POST /bookings` як `consent.document_version`. */
            'version' => $this->consent->version,
            'locale' => $this->consent->locale,
            /** Текст згоди (Markdown) з підставленими реквізитами тенанта. */
            'text' => $this->consent->text,
            /** SHA-256 саме цього тексту; його фіксує згода клієнта. */
            'sha256' => $this->consent->renderedSha256,
            /** Сторінка політики конфіденційності тенанта. */
            'privacy_url' => $this->consent->privacyUrl,
        ];
    }
}
