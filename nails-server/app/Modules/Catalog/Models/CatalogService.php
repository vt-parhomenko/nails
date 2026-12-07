<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Support\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Позиція стандартного довідника послуг (арх. 4.1, 4.3.1). Глобальна; nails_app лише читає.
 * default_kind — лише підказка для форми послуги; synonyms — для агента і словника STT.
 *
 * @property string $id
 * @property string $category_id
 * @property string $code
 * @property string $name_uk
 * @property ServiceKind $default_kind
 * @property list<string> $synonyms
 * @property int $position
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class CatalogService extends Model
{
    use HasUuids;

    protected $table = 'catalog_services';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'default_kind' => ServiceKind::class,
            'synonyms' => PostgresTextArray::class,
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<CatalogCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CatalogCategory::class, 'category_id');
    }
}
