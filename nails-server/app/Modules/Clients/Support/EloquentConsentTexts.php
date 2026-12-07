<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Clients\Data\RenderedConsent;
use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Clients\Models\ConsentDocument;
use App\Modules\Tenants\Contracts\TenantDirectory;

/**
 * Рендер шаблону згоди (consent_documents) для тенанта: {{tenant_legal_name}} — юридична назва тенанта (або назва,
 * якщо юридичну не задано), {{tenant_privacy_url}} — PUBLIC_BASE_URL/{slug}/privacy (сторінка політики тенанта,
 * арх. 11.3, 15.1). Значення підставляються як є, без екранування Markdown. rendered_sha256 — SHA-256 саме
 * відрендереного тексту: зміна реквізитів тенанта дає новий хеш, і згода фіксує, з яким текстом погодився клієнт.
 *
 * Поточна версія — остання опублікована (published_at, потім id): consent:publish лише додає нові версії.
 */
final readonly class EloquentConsentTexts implements ConsentTexts
{
    public const string LOCALE = 'uk';

    public function __construct(private TenantDirectory $tenants) {}

    public function currentForBooking(string $tenantId): ?RenderedConsent
    {
        $tenant = $this->tenants->profile($tenantId);

        if ($tenant === null) {
            return null;
        }

        $document = ConsentDocument::query()
            ->where('kind', ConsentDocumentKind::PdConsent->value)
            ->where('locale', self::LOCALE)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        if ($document === null) {
            return null;
        }

        $privacyUrl = rtrim((string) config('app.public_url'), '/').'/'.$tenant->slug.'/privacy';
        $text = strtr($document->body_md, [
            '{{tenant_legal_name}}' => $tenant->legalNameOrName(),
            '{{tenant_privacy_url}}' => $privacyUrl,
        ]);

        return new RenderedConsent(
            documentId: $document->id,
            kind: $document->kind,
            version: $document->version,
            locale: $document->locale,
            text: $text,
            renderedSha256: hash('sha256', $text),
            privacyUrl: $privacyUrl,
        );
    }
}
