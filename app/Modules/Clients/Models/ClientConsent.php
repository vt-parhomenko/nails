<?php

namespace App\Modules\Clients\Models;

use App\Modules\Clients\Enums\ConsentSource;
use App\Platform\Support\Casts\JsonObject;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Згода клієнта (арх. 4.5, 15.2): на який текст (rendered_sha256 — після підстановки реквізитів тенанта),
 * коли й звідки. evidence — id запису чи повідомлення.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $client_id
 * @property string $consent_document_id
 * @property string $rendered_sha256
 * @property string $purpose
 * @property ConsentSource $source
 * @property Carbon $granted_at
 * @property string|null $ip_truncated
 * @property string|null $user_agent_hash
 * @property array<string, mixed> $evidence
 * @property Carbon|null $withdrawn_at
 */
final class ClientConsent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'client_consents';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => ConsentSource::class,
            'granted_at' => 'datetime',
            'evidence' => JsonObject::class,
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<ConsentDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class, 'consent_document_id');
    }
}
