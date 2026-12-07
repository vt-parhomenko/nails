<?php

namespace App\Modules\Catalog\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Перевизначення послуги для майстра (арх. 4.3, 6.1): ціна й тривалість (null — як у послузі) і чи виконує майстер
 * послугу. Немає рядка — виконує за ціною й тривалістю послуги, тож нова послуга вмикається всім.
 *
 * Ключ складений (tenant_id, staff_id, service_id): модель лише для читання, пише Actions\SetStaffServices.
 *
 * @property string $tenant_id
 * @property string $staff_id
 * @property string $service_id
 * @property int|null $price_amount
 * @property int|null $duration_min
 * @property bool $is_enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class StaffService extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    protected $table = 'staff_services';

    protected $primaryKey = 'service_id';

    protected $keyType = 'string';

    protected $guarded = ['tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_amount' => 'integer',
            'duration_min' => 'integer',
            'is_enabled' => 'boolean',
        ];
    }
}
