<?php

namespace App\Modules\Identity\Models;

use App\Platform\Tenancy\Contracts\TenantScopedToken;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Токен доступу Sanctum із тенантом (арх. 4.1, 7.3). Реєструється через Sanctum::usePersonalAccessTokenModel().
 *
 * Тенант API майстра береться саме звідси (middleware tenant.token, арх. 5.5).
 *
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $tenant_id
 * @property string|null $device_id
 * @property string $name
 * @property string $token
 * @property list<string>|null $abilities
 */
final class PersonalAccessToken extends SanctumPersonalAccessToken implements TenantScopedToken
{
    use HasUuids;

    protected $table = 'personal_access_tokens';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'device_id', 'name', 'token', 'abilities', 'expires_at'];

    public function tenantId(): ?string
    {
        $tenantId = $this->getAttribute('tenant_id');

        return is_string($tenantId) ? $tenantId : null;
    }

    /**
     * Відкритий токен — «<uuid>|<секрет>». Некоректний id відсікається до запиту в БД:
     * інакше PostgreSQL відповів би помилкою типу uuid (500 замість 401).
     *
     * @param  string  $token
     */
    public static function findToken($token): ?self
    {
        if (str_contains($token, '|') && ! Str::isUuid(strstr($token, '|', true))) {
            return null;
        }

        $found = parent::findToken($token);

        return $found instanceof self ? $found : null;
    }
}
