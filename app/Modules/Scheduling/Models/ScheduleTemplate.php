<?php

namespace App\Modules\Scheduling\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Версія тижневого шаблону майстра (арх. 4.4). Версії одного майстра не перетинаються (EXCLUDE);
 * нова версія закриває valid_to попередньої.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $staff_id
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ScheduleTemplate extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'schedule_templates';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
        ];
    }

    /**
     * @return HasMany<ScheduleTemplateInterval, $this>
     */
    public function intervals(): HasMany
    {
        return $this->hasMany(ScheduleTemplateInterval::class, 'template_id');
    }
}
