<?php

namespace App\Modules\Clients\Models;

use App\Modules\Clients\Enums\ConsentDocumentKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Опублікований шаблон тексту згоди або політики (арх. 4.1). Глобальний; публікує consent:publish.
 * Незмінний: nails_app має лише SELECT і INSERT, бо на sha256 тексту посилаються згоди клієнтів.
 *
 * @property string $id
 * @property ConsentDocumentKind $kind
 * @property string $version
 * @property string $locale
 * @property string $body_md
 * @property string $sha256
 * @property Carbon $published_at
 * @property Carbon $created_at
 */
final class ConsentDocument extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'consent_documents';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConsentDocumentKind::class,
            'published_at' => 'datetime',
        ];
    }
}
