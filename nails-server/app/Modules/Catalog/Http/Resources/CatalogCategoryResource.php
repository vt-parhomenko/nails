<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Data\CatalogCategoryView;
use App\Modules\Catalog\Data\CatalogServiceView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Категорія стандартного довідника з її позиціями (GET /catalog/services, арх. 4.3.1).
 *
 * @property-read CatalogCategoryView $resource
 */
final class CatalogCategoryResource extends JsonResource
{
    public function __construct(private readonly CatalogCategoryView $category)
    {
        parent::__construct($category);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->category->id,
            /** Незмінний код категорії. */
            'code' => $this->category->code,
            'name' => $this->category->name,
            /** Активні позиції категорії за порядком. */
            'services' => collect($this->category->services)->map(static fn (CatalogServiceView $service): array => [
                /** Передається в `catalog_service_id` під час створення послуги. */
                'id' => $service->id,
                /** Незмінний код позиції. */
                'code' => $service->code,
                'name' => $service->name,
                /** Тип-підказка для форми: `main` або `addon`. */
                'default_kind' => $service->defaultKind,
                /** Розмовні форми для пошуку в довіднику, у нижньому регістрі. */
                'synonyms' => $service->synonyms,
            ])->values()->all(),
        ];
    }
}
