<?php

namespace App\Modules\Catalog\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Складова комбо (арх. 4.3): основна чи додаткова послуга тенанта. Комбо має власні ціну й тривалість.
 *
 * Ключ складений (tenant_id, combo_service_id, item_service_id): модель лише для читання, пише Actions\SetComboItems.
 *
 * @property string $tenant_id
 * @property string $combo_service_id
 * @property string $item_service_id
 * @property int $position
 */
final class ServiceComboItem extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'service_combo_items';

    protected $primaryKey = 'item_service_id';

    protected $keyType = 'string';

    protected $guarded = ['tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }
}
