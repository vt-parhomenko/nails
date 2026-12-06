<?php

namespace App\Modules\Tenants\Data;

/**
 * Нове фото портфоліо (POST /portfolio): вміст файлу (вже перевірений: JPEG, PNG чи WebP, розміри), підпис і
 * необов'язкові майстер і послуга.
 */
final readonly class NewPortfolioItem
{
    public function __construct(
        public string $contents,
        public ?string $caption = null,
        public ?string $staffId = null,
        public ?string $serviceId = null,
    ) {}
}
