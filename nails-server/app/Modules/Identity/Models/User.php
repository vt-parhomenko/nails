<?php

namespace App\Modules\Identity\Models;

use App\Platform\Tenancy\Contracts\TokenAuthenticatable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use LogicException;

/**
 * Ідентичність майстра (глобальна таблиця users, арх. 4.1). Паролів немає: вхід за телефоном і кодом (арх. 7.3).
 *
 * Токени доступу завжди прив'язані до тенанта й мають строк дії: createTenantToken(), а не createToken().
 *
 * @property string $id
 * @property string $phone_e164
 * @property string|null $name
 * @property string|null $email
 * @property string $locale
 * @property Carbon|null $last_login_at
 * @property Carbon|null $disabled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class User extends Authenticatable implements TokenAuthenticatable
{
    /** @use HasApiTokens<PersonalAccessToken> */
    use HasApiTokens;

    use HasUuids;

    protected $table = 'users';

    protected $fillable = ['phone_e164', 'name', 'email', 'locale'];

    /** Remember-me не використовується: вхід лише токеном або (етап 3) сесією. */
    protected $rememberTokenName = '';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<TenantMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Токен майстра для конкретного тенанта (арх. 7.3): tenant_id і expires_at обов'язкові, device_id — пристрій.
     *
     * @param  list<string>  $abilities
     */
    public function createTenantToken(
        string $tenantId,
        string $name,
        array $abilities,
        DateTimeInterface $expiresAt,
        ?string $deviceId = null,
    ): NewAccessToken {
        $plainTextToken = $this->generateTokenString();

        $token = $this->tokens()->create([
            'tenant_id' => $tenantId,
            'device_id' => $deviceId,
            'name' => $name,
            'token' => hash('sha256', $plainTextToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        return new NewAccessToken($token, $token->getKey().'|'.$plainTextToken);
    }

    /**
     * Токен без тенанта й без строку дії суперечить моделі доступу (арх. 5.5, 7.3).
     *
     * @param  array<int, string>  $abilities
     */
    public function createToken(string $name, array $abilities = ['*'], ?DateTimeInterface $expiresAt = null): never
    {
        throw new LogicException('Access tokens are tenant-scoped: use createTenantToken().');
    }
}
