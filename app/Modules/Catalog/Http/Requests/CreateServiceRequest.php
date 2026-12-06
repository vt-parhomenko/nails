<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Data\NewService;
use App\Modules\Catalog\Enums\ServiceKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/services (арх. 4.3, 7.4). Форму перевіряє запит, а зв'язки (позиція довідника активна, складові
 * комбо й додаткові — живі послуги потрібного типу, тривалість за типом) — Actions\CreateService під блокуванням.
 */
final class CreateServiceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Позиція стандартного довідника (`GET /catalog/services`); без неї — своя послуга. Категорію тоді визначає довідник. */
            'catalog_service_id' => ['sometimes', 'nullable', 'uuid'],
            /** Категорія довідника для своєї послуги; `null` — група «Інше». */
            'catalog_category_id' => ['sometimes', 'nullable', 'uuid'],
            /** Тип: `main` — основна, `addon` — додаткова до основної, `combo` — комбо зі своїх послуг. Без нього — тип-підказка позиції довідника або `main`. Після створення не змінюється. */
            'kind' => ['sometimes', 'required', Rule::enum(ServiceKind::class)],
            /** Назва, як її бачать клієнти; для позиції довідника застосунок підставляє її назву, але майстер може змінити. */
            'name' => ['required', 'string', 'max:'.ServiceFields::NAME_MAX, 'regex:'.ServiceFields::PLAIN_TEXT],
            /** Опис, до 1000 символів. */
            'description' => ['sometimes', 'nullable', 'string', 'max:'.ServiceFields::DESCRIPTION_MAX, 'regex:'.ServiceFields::DESCRIPTION_TEXT],
            /** Тривалість у хвилинах: основна й комбо — від 1, додаткова — від 0 (не додає часу). */
            'duration_min' => ['required', 'integer', 'min:0', 'max:'.ServiceFields::DURATION_MAX],
            /** Ціна в копійках. */
            'price_amount' => ['required', 'integer', 'min:0', 'max:'.ServiceFields::PRICE_MAX],
            /** Ціна «від»: остаточна залежить від роботи. */
            'price_is_from' => ['sometimes', 'boolean'],
            /** Перерва до послуги, хв; `null` — з правил запису. */
            'buffer_before_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::BUFFER_MAX],
            /** Перерва після послуги, хв; `null` — з правил запису. */
            'buffer_after_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::BUFFER_MAX],
            /** Чи можна записатися онлайн (сторінка запису, Telegram); за замовчуванням так. */
            'is_bookable_online' => ['sometimes', 'boolean'],
            /** Активна послуга; неактивну не пропонують ні клієнтам, ні агенту. */
            'is_active' => ['sometimes', 'boolean'],
            /** Порядок у списку; без нього — у кінець. */
            'position' => ['sometimes', 'integer', 'min:0', 'max:'.ServiceFields::POSITION_MAX],
            /** Складові комбо (лише для `combo`, щонайменше дві): основні чи додаткові послуги, у порядку показу. */
            'combo_item_ids' => ['sometimes', 'list', 'max:'.ServiceFields::COMBO_ITEMS_MAX],
            'combo_item_ids.*' => ['uuid', 'distinct:ignore_case'],
            /** Додаткові послуги, які клієнт може обрати до цієї (для `main` і `combo`). */
            'addon_ids' => ['sometimes', 'list', 'max:'.ServiceFields::ADDONS_MAX],
            'addon_ids.*' => ['uuid', 'distinct:ignore_case'],
            /** Розмовні назви для голосового агента («манік», «гелька»). */
            'aliases' => ['sometimes', 'list', 'max:'.ServiceFields::ALIASES_MAX],
            'aliases.*' => ['string', 'max:'.ServiceFields::ALIAS_MAX, 'regex:'.ServiceFields::PLAIN_TEXT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ServiceFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ServiceFields::messages();
    }

    public function newService(): NewService
    {
        return new NewService(
            name: $this->string('name')->toString(),
            durationMin: $this->integer('duration_min'),
            priceAmount: $this->integer('price_amount'),
            kind: $this->filled('kind') ? ServiceKind::from($this->string('kind')->toString()) : null,
            catalogServiceId: ServiceFields::id($this->input('catalog_service_id')),
            categoryId: ServiceFields::id($this->input('catalog_category_id')),
            description: $this->filled('description') ? $this->string('description')->toString() : null,
            priceIsFrom: $this->boolean('price_is_from'),
            bufferBeforeMin: $this->filled('buffer_before_min') ? $this->integer('buffer_before_min') : null,
            bufferAfterMin: $this->filled('buffer_after_min') ? $this->integer('buffer_after_min') : null,
            isBookableOnline: $this->boolean('is_bookable_online', true),
            isActive: $this->boolean('is_active', true),
            position: $this->has('position') ? $this->integer('position') : null,
            comboItemIds: ServiceFields::ids($this->input('combo_item_ids')),
            addonIds: ServiceFields::ids($this->input('addon_ids')),
            aliases: ServiceFields::strings($this->input('aliases')),
        );
    }
}
