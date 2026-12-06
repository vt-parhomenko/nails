<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Data\CatalogCategoryView;
use App\Modules\Catalog\Data\CatalogServiceView;
use App\Modules\Catalog\Data\ServiceView;
use App\Modules\Catalog\Data\StaffServiceOverride;
use App\Modules\Catalog\Models\CatalogCategory;
use App\Modules\Catalog\Models\CatalogService;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceAddon;
use App\Modules\Catalog\Models\ServiceAlias;
use App\Modules\Catalog\Models\ServiceComboItem;
use App\Modules\Catalog\Models\StaffService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Читання довідника й послуг для API майстра (арх. 7.4). Працює в транзакції тенанта запиту (tenant.token):
 * послуги — через моделі з TenantScope під RLS. Порядок — position, потім назва й id, як на сторінці запису.
 */
final class ServiceViews
{
    /**
     * Живі послуги тенанта (зокрема неактивні — майстер ними керує), без видалених.
     *
     * @return list<ServiceView>
     */
    public function all(): array
    {
        return array_values(self::query()->get()->map(self::view(...))->all());
    }

    public function find(string $serviceId): ?ServiceView
    {
        $service = self::query()->find($serviceId);

        return $service === null ? null : self::view($service);
    }

    /**
     * Активні категорії стандартного довідника з активними позиціями (арх. 4.3.1). Прибрана з довідника позиція
     * (is_active = false) сюди не потрапляє, хоча наявні послуги з нею працюють далі. Категорії без активних
     * позицій не показуються.
     *
     * @return list<CatalogCategoryView>
     */
    public function catalog(): array
    {
        $categories = CatalogCategory::query()
            ->where('is_active', true)
            ->with(['services' => fn ($query) => $query->where('is_active', true)->orderBy('position')->orderBy('code')])
            ->orderBy('position')
            ->orderBy('code')
            ->get();

        $result = [];

        foreach ($categories as $category) {
            $services = array_values($category->services->map(static fn (CatalogService $service): CatalogServiceView => new CatalogServiceView(
                id: $service->id,
                code: $service->code,
                name: $service->name_uk,
                defaultKind: $service->default_kind,
                synonyms: $service->synonyms,
            ))->all());

            if ($services !== []) {
                $result[] = new CatalogCategoryView($category->id, $category->code, $category->name_uk, $services);
            }
        }

        return $result;
    }

    /**
     * Налаштування кожної живої послуги для майстра: перевизначення з staff_services або типове (виконує за ціною
     * й тривалістю послуги). Порядок — як у списку послуг.
     *
     * @return list<StaffServiceOverride>
     */
    public function forStaff(string $staffId): array
    {
        $overrides = StaffService::query()->where('staff_id', $staffId)->get()->keyBy('service_id');
        $result = [];

        foreach (Service::query()->orderBy('position')->orderBy('name')->orderBy('id')->pluck('id') as $serviceId) {
            $override = $overrides->get($serviceId);

            $result[] = new StaffServiceOverride(
                serviceId: (string) $serviceId,
                isEnabled: $override === null || $override->is_enabled,
                priceAmount: $override?->price_amount,
                durationMin: $override?->duration_min,
            );
        }

        return $result;
    }

    /**
     * @return Builder<Service>
     */
    private static function query(): Builder
    {
        return Service::query()
            ->with(['comboItems', 'addons', 'aliases'])
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id');
    }

    private static function view(Service $service): ServiceView
    {
        $aliases = array_values($service->aliases->map(static fn (ServiceAlias $alias): string => $alias->alias_normalized)->all());
        sort($aliases, SORT_STRING);

        return new ServiceView(
            id: $service->id,
            kind: $service->kind,
            name: $service->name,
            description: $service->description,
            catalogServiceId: $service->catalog_service_id,
            catalogCategoryId: $service->catalog_category_id,
            durationMin: $service->duration_min,
            priceAmount: $service->price_amount,
            priceIsFrom: $service->price_is_from,
            bufferBeforeMin: $service->buffer_before_min,
            bufferAfterMin: $service->buffer_after_min,
            isBookableOnline: $service->is_bookable_online,
            isActive: $service->is_active,
            position: $service->position,
            comboItemIds: array_values($service->comboItems->map(static fn (ServiceComboItem $item): string => $item->item_service_id)->all()),
            addonIds: array_values($service->addons->map(static fn (ServiceAddon $addon): string => $addon->addon_service_id)->all()),
            aliases: $aliases,
            version: $service->version,
        );
    }
}
