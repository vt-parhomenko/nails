<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Scheduling\Enums\IntervalKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Інтервал винятку розкладу (арх. 4.4): день тижня ISO або null (кожен день періоду), локальний час тенанта
 * ('HH:MM:SS'), без змін через опівніч.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $exception_id
 * @property int|null $weekday
 * @property string $start_time
 * @property string $end_time
 * @property IntervalKind $kind
 */
final class ScheduleExceptionInterval extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'schedule_exception_intervals';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'kind' => IntervalKind::class,
        ];
    }

    /**
     * @return BelongsTo<ScheduleException, $this>
     */
    public function exception(): BelongsTo
    {
        return $this->belongsTo(ScheduleException::class, 'exception_id');
    }
}
