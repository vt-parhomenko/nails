<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Модель тестової таблиці rls_probe_notes.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $body
 */
final class ProbeNote extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'rls_probe_notes';

    protected $guarded = [];
}
