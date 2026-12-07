<?php

namespace App\Modules\Booking\Models;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Booking\Enums\ReferralSource;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Запис на послугу (арх. 4.6, глосарій 1.4).
 *
 * occupied (tstzrange з буферами) заповнює тригер appointments_occupied — у моделі він лише для читання.
 * Перетин активних записів одного майстра відсікає EXCLUDE (SQLSTATE 23P01, арх. 6.5).
 * Назовні віддаються public_id і manage-код, а не id (арх. 4.0).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $channel_identity_id
 * @property string $public_id
 * @property string|null $manage_code_hash
 * @property Carbon|null $manage_code_expires_at
 * @property string $staff_id
 * @property string $client_id
 * @property AppointmentStatus $status
 * @property AppointmentSource $source
 * @property ReferralSource|null $referral_src
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int $buffer_before_min
 * @property int $buffer_after_min
 * @property string $occupied
 * @property int $total_duration_min
 * @property int $total_price_amount
 * @property int|null $final_price_amount
 * @property string $client_name_snapshot
 * @property string|null $client_phone_snapshot
 * @property string|null $client_comment
 * @property string|null $staff_note
 * @property bool $outside_hours
 * @property ActorKind $created_by_type
 * @property string|null $created_by_user_id
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property ActorKind|null $cancelled_by
 * @property CancelReason|null $cancel_reason
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Appointment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'appointments';

    protected $guarded = ['id', 'tenant_id', 'occupied'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'manage_code_expires_at' => 'datetime',
            'status' => AppointmentStatus::class,
            'source' => AppointmentSource::class,
            'referral_src' => ReferralSource::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'buffer_before_min' => 'integer',
            'buffer_after_min' => 'integer',
            'total_duration_min' => 'integer',
            'total_price_amount' => 'integer',
            'final_price_amount' => 'integer',
            'outside_hours' => 'boolean',
            'created_by_type' => ActorKind::class,
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => ActorKind::class,
            'cancel_reason' => CancelReason::class,
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<AppointmentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AppointmentItem::class)->orderBy('position');
    }

    /**
     * @return HasMany<AppointmentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AppointmentEvent::class);
    }
}
