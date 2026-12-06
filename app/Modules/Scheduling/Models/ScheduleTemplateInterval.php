<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Scheduling\Enums\IntervalKind;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Інтервал тижневого шаблону (арх. 4.4): день тижня ISO (1 = понеділок … 7 = неділя), локальний час
 * тенанта ('HH:MM:SS'), без змін через опівніч.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $template_id
 * @property int $weekday
 * @property string $start_time
 * @property string $end_time
 * @property IntervalKind $kind
 */
final class ScheduleTemplateInterval extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'schedule_template_intervals';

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
     * @return BelongsTo<ScheduleTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class, 'template_id');
    }
}
