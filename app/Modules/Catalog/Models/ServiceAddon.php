<?php

namespace App\Modules\Catalog\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Додаткова послуга, яку можна обрати до основної чи комбо (арх. 4.3, 6.1).
 *
 * Ключ складений (tenant_id, service_id, addon_service_id): модель лише для читання, пише Actions\SetServiceAddons.
 *
 * @property string $tenant_id
 * @property string $service_id
 * @property string $addon_service_id
 * @property int $position
 */
final class ServiceAddon extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'service_addons';

    protected $primaryKey = 'addon_service_id';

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
