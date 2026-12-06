<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Catalog\Data\ServiceDetails;

/**
 * Дані публічного лендінгу /{slug} (арх. 11.7): профіль, опублікований вміст (до першої публікації — типовий, без
 * індексації), послуги каталогу, які показуються, готові фото портфоліо й токени акценту. Однакові для всіх
 * відвідувачів — сторінка кешується на edge (арх. 11.3).
 */
final readonly class LandingPage
{
    /**
     * @param  list<ServiceDetails>  $services  видимі послуги в порядку лендінгу
     * @param  list<PortfolioItem>  $portfolio  готові фото в порядку портфоліо
     */
    public function __construct(
        public TenantProfile $tenant,
        public LandingContent $content,
        public bool $isPublished,
        public array $services,
        public array $portfolio,
        public AccentTokens $accent,
    ) {}

    /** Чи індексувати сторінку: лише опублікований лендінг із дозволом (арх. 11.7). */
    public function isIndexable(): bool
    {
        return $this->isPublished && $this->content->indexable;
    }
}
