<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Правила запису (арх. 4.4). Дефолтний рядок — date_from = NULL (один на тенант, усі поля заповнені, крім
 * slot_step_minutes); рядок періоду перевизначає лише непорожні поля, NULL — «успадкувати з дефолту».
 *
 * @property string $id
 * @property string $tenant_id
 * @property Carbon|null $date_from
 * @property Carbon|null $date_to
 * @property int|null $min_lead_minutes
 * @property int|null $horizon_days
 * @property int|null $slot_step_minutes
 * @property int|null $default_buffer_before_min
 * @property int|null $default_buffer_after_min
 * @property bool|null $compaction_enabled
 * @property int|null $compaction_slots
 * @property ConfirmationMode|null $confirmation_mode
 * @property bool|null $reminders_enabled
 * @property string|null $reminder_time
 * @property bool|null $allow_any_staff
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class BookingRule extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'booking_rules';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'min_lead_minutes' => 'integer',
            'horizon_days' => 'integer',
            'slot_step_minutes' => 'integer',
            'default_buffer_before_min' => 'integer',
            'default_buffer_after_min' => 'integer',
            'compaction_enabled' => 'boolean',
            'compaction_slots' => 'integer',
            'confirmation_mode' => ConfirmationMode::class,
            'reminders_enabled' => 'boolean',
            'allow_any_staff' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * Дефолтний рядок правил тенанта.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDefaults(Builder $query): void
    {
        $query->whereNull('date_from');
    }
}
