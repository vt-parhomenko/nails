<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Data\ServiceView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Послуга тенанта в API майстра (GET/POST/PATCH /services, арх. 4.3, 7.4): однакова форма для послуги з довідника
 * й своєї (у своєї `catalog_service_id` — null).
 *
 * @property-read ServiceView $resource
 */
final class ServiceResource extends JsonResource
{
    public function __construct(private readonly ServiceView $service, private readonly string $currency)
    {
        parent::__construct($service);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->service->id,
            /** `main` — основна, `addon` — додаткова до основної, `combo` — комбо зі своїх послуг. Після створення не змінюється. */
            'kind' => $this->service->kind,
            'name' => $this->service->name,
            'description' => $this->service->description,
            /** Позиція стандартного довідника (`GET /catalog/services`) або `null` — своя послуга. */
            'catalog_service_id' => $this->service->catalogServiceId,
            /** Категорія довідника; `null` — група «Інше». У послуги з довідника — категорія позиції. */
            'catalog_category_id' => $this->service->catalogCategoryId,
            /** Тривалість у хвилинах; для окремого майстра може бути своя (`GET /staff/{id}/services`). */
            'duration_min' => $this->service->durationMin,
            /** Ціна в копійках; для окремого майстра може бути своя. */
            'price_amount' => $this->service->priceAmount,
            /** Ціна «від»: остаточна залежить від роботи. */
            'price_is_from' => $this->service->priceIsFrom,
            'currency' => $this->currency,
            /** Перерва до послуги, хв; `null` — з правил запису. */
            'buffer_before_min' => $this->service->bufferBeforeMin,
            /** Перерва після послуги, хв; `null` — з правил запису. */
            'buffer_after_min' => $this->service->bufferAfterMin,
            /** Чи можна записатися онлайн (сторінка запису, Telegram). */
            'is_bookable_online' => $this->service->isBookableOnline,
            'is_active' => $this->service->isActive,
            /** Порядок у списку. */
            'position' => $this->service->position,
            /** Складові комбо за порядком; для інших типів — порожньо. */
            'combo_item_ids' => $this->service->comboItemIds,
            /** Додаткові послуги, які клієнт може обрати до цієї, за порядком. */
            'addon_ids' => $this->service->addonIds,
            /** Розмовні назви для голосового агента, у нижньому регістрі. */
            'aliases' => $this->service->aliases,
            /** Версія для заголовка `If-Match` у `PATCH /services/{id}`. */
            'version' => $this->service->version,
        ];
    }
}
