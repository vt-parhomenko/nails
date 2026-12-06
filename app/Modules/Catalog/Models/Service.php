<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Послуга тенанта (арх. 4.3): з довідника (catalog_service_id) або кастомна (NULL).
 * Назву, ціну й тривалість майстер задає сам; ціна — у копійках. buffer_*_min: NULL — з правил запису.
 * Зміни — лише через Actions модуля (журнал, calendar_version, подія ServicesChanged); модель — для читання.
 *
 * @property string $id
 * @property string $tenant_id
 * @property ServiceKind $kind
 * @property string|null $catalog_service_id
 * @property string|null $catalog_category_id
 * @property string $name
 * @property string|null $description
 * @property int $duration_min
 * @property int $price_amount
 * @property bool $price_is_from
 * @property int|null $buffer_before_min
 * @property int|null $buffer_after_min
 * @property bool $is_bookable_online
 * @property bool $is_active
 * @property int $position
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
final class Service extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'services';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ServiceKind::class,
            'duration_min' => 'integer',
            'price_amount' => 'integer',
            'price_is_from' => 'boolean',
            'buffer_before_min' => 'integer',
            'buffer_after_min' => 'integer',
            'is_bookable_online' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CatalogService, $this>
     */
    public function catalogService(): BelongsTo
    {
        return $this->belongsTo(CatalogService::class);
    }

    /**
     * @return BelongsTo<CatalogCategory, $this>
     */
    public function catalogCategory(): BelongsTo
    {
        return $this->belongsTo(CatalogCategory::class);
    }

    /**
     * Складові комбо в порядку position.
     *
     * @return HasMany<ServiceComboItem, $this>
     */
    public function comboItems(): HasMany
    {
        return $this->hasMany(ServiceComboItem::class, 'combo_service_id')->orderBy('position')->orderBy('item_service_id');
    }

    /**
     * Додаткові послуги, які можна обрати до цієї, у порядку position.
     *
     * @return HasMany<ServiceAddon, $this>
     */
    public function addons(): HasMany
    {
        return $this->hasMany(ServiceAddon::class, 'service_id')->orderBy('position')->orderBy('addon_service_id');
    }

    /**
     * @return HasMany<ServiceAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(ServiceAlias::class, 'service_id')->orderBy('alias_normalized');
    }
}
