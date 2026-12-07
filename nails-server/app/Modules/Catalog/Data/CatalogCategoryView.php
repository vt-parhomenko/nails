<?php

namespace App\Modules\Catalog\Data;

/**
 * Активна категорія стандартного довідника з активними позиціями (GET /catalog/services, арх. 4.3.1).
 */
final readonly class CatalogCategoryView
{
    /**
     * @param  list<CatalogServiceView>  $services  у порядку position
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public array $services,
    ) {}
}
