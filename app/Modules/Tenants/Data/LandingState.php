<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Enums\LandingContact;
use Carbon\CarbonImmutable;

/**
 * Лендінг для API майстра (GET/PUT /tenant/landing, арх. 7.4): чернетка з послугами каталогу й контактами профілю в
 * порядку показу, стан публікації й версія чернетки.
 */
final readonly class LandingState
{
    /**
     * @param  list<array{service: ServiceDetails, visible: bool}>  $services
     * @param  list<array{kind: LandingContact, visible: bool, filled: bool}>  $contacts  filled — значення є в профілі
     */
    public function __construct(
        public string $slug,
        public LandingContent $draft,
        public array $services,
        public array $contacts,
        public ?CarbonImmutable $publishedAt,
        public bool $hasUnpublishedChanges,
        public int $version,
        public string $timezone,
    ) {}
}
