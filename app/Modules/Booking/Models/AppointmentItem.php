<?php

namespace App\Modules\Booking\Models;

use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Позиція запису (арх. 4.6): знімок назви, тривалості й ціни послуги на момент запису.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $appointment_id
 * @property string $service_id
 * @property ServiceKind $kind
 * @property string $name_snapshot
 * @property int $duration_min
 * @property int $price_amount
 * @property int $position
 */
final class AppointmentItem extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'appointment_items';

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
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
