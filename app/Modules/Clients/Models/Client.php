<?php

namespace App\Modules\Clients\Models;

use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Клієнт тенанта (арх. 4.5). Не видаляється, а анонімізується (erased_at); склеєний — merged_into_id.
 * Телефон (E.164) унікальний серед живих клієнтів тенанта. search_name — згенерована колонка для пошуку (1.2.6).
 * Змінюється лише через Actions модуля Clients (журнал, подія ClientsChanged), читається для API — ClientViews.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $display_name
 * @property string|null $phone_e164
 * @property Carbon|null $phone_verified_at
 * @property string|null $phone_source
 * @property string|null $notes
 * @property string|null $first_channel
 * @property string|null $created_by_staff_id
 * @property string|null $preferred_staff_id
 * @property Carbon|null $blocked_at
 * @property string|null $blocked_reason
 * @property string|null $blocked_by
 * @property int $visits_count
 * @property int $completed_visits_count
 * @property int $no_show_count
 * @property Carbon|null $last_visit_at
 * @property string|null $merged_into_id
 * @property Carbon|null $erased_at
 * @property int $version
 * @property string $search_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Client extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'clients';

    protected $guarded = ['id', 'tenant_id', 'search_name'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'blocked_at' => 'datetime',
            'visits_count' => 'integer',
            'completed_visits_count' => 'integer',
            'no_show_count' => 'integer',
            'last_visit_at' => 'datetime',
            'erased_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<ClientConsent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(ClientConsent::class);
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }
}
