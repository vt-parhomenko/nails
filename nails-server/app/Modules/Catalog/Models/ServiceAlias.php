<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Enums\AliasSource;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Розмовна назва послуги («манік», «гелька») для агента і словника STT (арх. 4.3, 8.3).
 *
 * Ключ складений (tenant_id, service_id, alias_normalized): модель лише для читання, пише Actions\SetServiceAliases.
 *
 * @property string $tenant_id
 * @property string $service_id
 * @property string $alias_normalized
 * @property AliasSource $source
 * @property Carbon|null $created_at
 */
final class ServiceAlias extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'service_aliases';

    protected $primaryKey = 'alias_normalized';

    protected $keyType = 'string';

    protected $guarded = ['tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => AliasSource::class,
        ];
    }
}
