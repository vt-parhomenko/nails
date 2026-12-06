<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Категорія стандартного довідника послуг (арх. 4.1, 4.3.1). Глобальна; nails_app лише читає,
 * наповнює catalog:seed через pgsql_ops. code незмінний, рядки не видаляються (is_active = false).
 *
 * @property string $id
 * @property string $code
 * @property string $name_uk
 * @property int $position
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class CatalogCategory extends Model
{
    use HasUuids;

    protected $table = 'catalog_categories';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CatalogService, $this>
     */
    public function services(): HasMany
    {
        return $this->hasMany(CatalogService::class, 'category_id');
    }
}
