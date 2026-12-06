<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\ConsentSource;

/**
 * Згода клієнта для запису в client_consents (арх. 4.5, 15.2). IP і User-Agent — як прийшли: дія сама
 * усікає IP і хешує User-Agent.
 */
final readonly class NewClientConsent
{
    /**
     * @param  array<string, mixed>  $evidence  доказ: id запису чи повідомлення
     */
    public function __construct(
        public string $clientId,
        public RenderedConsent $consent,
        public ConsentSource $source,
        public ?string $ip,
        public ?string $userAgent,
        public array $evidence,
    ) {}
}
