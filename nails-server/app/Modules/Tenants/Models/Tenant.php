<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Platform\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Тенант (арх. 4.2). RLS пропускає nails_app лише до рядка поточного тенанта, а створює й видаляє тенантів
 * тільки nails_ops (tenant:create) — у nails_app прав INSERT і DELETE немає.
 *
 * - contacts і settings — JSON-об'єкти (CHECK jsonb_typeof = 'object'); каст JsonObject записує й порожній
 *   масив як {}, а не [].
 * - show_in_catalog — заготовка під каталог майстрів (арх. 4.11): не заповнюється масово й не потрапляє
 *   в серіалізацію, тож API майстра його не віддає й не змінює (арх. 7.4).
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property TenantMode $mode
 * @property string $timezone
 * @property string $currency
 * @property string $locale
 * @property TenantStatus $status
 * @property string|null $legal_name
 * @property string|null $city
 * @property string|null $address
 * @property AddressPrecision $address_precision
 * @property string|null $lat
 * @property string|null $lng
 * @property bool $show_in_catalog
 * @property array<string, string> $contacts
 * @property int $calendar_version
 * @property array<string, mixed> $settings
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Tenant extends Model
{
    use HasUuids;

    protected $table = 'tenants';

    /** Профіль, який майстер змінює сам (PATCH /tenant, арх. 7.4). */
    protected $fillable = ['name', 'mode', 'city', 'address', 'address_precision', 'lat', 'lng', 'contacts'];

    protected $hidden = ['show_in_catalog'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => TenantMode::class,
            'status' => TenantStatus::class,
            'address_precision' => AddressPrecision::class,
            'lat' => 'decimal:6',
            'lng' => 'decimal:6',
            'show_in_catalog' => 'boolean',
            'contacts' => JsonObject::class,
            'settings' => JsonObject::class,
            'calendar_version' => 'integer',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<Staff, $this>
     */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }
}
