<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Data\CatalogCategoryView;
use App\Modules\Catalog\Http\Resources\CatalogCategoryResource;
use App\Modules\Catalog\Support\ServiceViews;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * GET /api/v1/catalog/services (арх. 4.3.1, 7.4): стандартний довідник для форми послуги.
 */
#[Group('Services')]
final class CatalogController
{
    /**
     * Довідник послуг.
     *
     * Активні категорії стандартного довідника з активними позиціями, за порядком; увесь список одразу, без сторінок.
     * Позицію обирають у формі послуги (за назвою й синонімами) і передають її `id` у `catalog_service_id`; назва
     * й `default_kind` — лише підказки для форми. Прибрана з довідника позиція тут не показується, але послуги з нею
     * працюють далі. Однаковий для всіх майстрів.
     */
    public function __invoke(ServiceViews $views): AnonymousResourceCollection
    {
        return CatalogCategoryResource::collection(array_map(
            static fn (CatalogCategoryView $category): CatalogCategoryResource => new CatalogCategoryResource($category),
            $views->catalog(),
        ));
    }
}
