<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\ConsentDocumentKind;

/**
 * Текст згоди з підставленими реквізитами тенанта (арх. 4.1, 15.2): саме його бачить клієнт, і саме на його хеш
 * (renderedSha256) посилається client_consents.rendered_sha256.
 */
final readonly class RenderedConsent
{
    public function __construct(
        public string $documentId,
        public ConsentDocumentKind $kind,
        public string $version,
        public string $locale,
        /** Markdown після підстановки {{tenant_legal_name}} і {{tenant_privacy_url}}. */
        public string $text,
        public string $renderedSha256,
        public string $privacyUrl,
    ) {}
}
