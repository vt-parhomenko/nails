<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Виняток розкладу майстра на дату чи період (арх. 4.4, задача 1.2.2). Лише читання: пишуть Actions модуля
 * (CreateScheduleException, UpdateScheduleException, DeleteScheduleException) — з lock розкладу, журналом
 * і calendar_version++.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $staff_id
 * @property Carbon $date_from
 * @property Carbon $date_to
 * @property ExceptionMode $mode
 * @property string|null $note
 * @property ExceptionSource $source
 * @property ActorKind $created_by_type
 * @property string|null $created_by_user_id
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ScheduleException extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'schedule_exceptions';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'mode' => ExceptionMode::class,
            'source' => ExceptionSource::class,
            'created_by_type' => ActorKind::class,
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<ScheduleExceptionInterval, $this>
     */
    public function intervals(): HasMany
    {
        return $this->hasMany(ScheduleExceptionInterval::class, 'exception_id');
    }
}
