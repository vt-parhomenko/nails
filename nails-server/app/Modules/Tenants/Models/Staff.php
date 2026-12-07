<?php

namespace App\Modules\Tenants\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Людина, що надає послуги (арх. 4.2, глосарій 1.4). У режимі соло — один запис.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $user_id
 * @property string $display_name
 * @property string|null $bio
 * @property string|null $photo_path
 * @property string|null $color
 * @property int $position
 * @property bool $is_bookable
 * @property bool $is_active
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
final class Staff extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'staff';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_bookable' => 'boolean',
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }
}
