<?php

namespace App\Modules\Booking\Models;

use App\Platform\Audit\ActorKind;
use App\Platform\Support\Casts\JsonObject;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Подія історії запису (арх. 4.6): created, confirmed, rescheduled, restored, reminder_*…
 * Append-only: nails_app не має UPDATE і DELETE, тож модель лише створюється.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $appointment_id
 * @property string $event
 * @property ActorKind $actor_type
 * @property string|null $actor_id
 * @property array<string, mixed> $data
 * @property Carbon $created_at
 */
final class AppointmentEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'appointment_events';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actor_type' => ActorKind::class,
            'data' => JsonObject::class,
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
