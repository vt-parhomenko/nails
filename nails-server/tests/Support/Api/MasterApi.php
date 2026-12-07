<?php

namespace Tests\Support\Api;

use App\Modules\Identity\Models\User;
use DateTimeImmutable;
use Tests\Support\Schema\Seed;

/**
 * Фікстури API майстра (задача 1.1.8): тенант з учасником і Bearer-токен, виданий так само, як у POST /auth/token.
 */
final class MasterApi
{
    /**
     * Тенант, користувач, його запис staff і членство.
     *
     * @param  array<string, mixed>  $tenant  атрибути тенанта
     * @return array{tenant: string, user: string, staff: string, membership: string, phone: string}
     */
    public static function member(string $role = 'owner', array $tenant = [], ?string $tenantId = null, string $name = 'Олена'): array
    {
        $tenantId ??= Seed::tenant($tenant);
        $phone = '+38067'.random_int(1_000_000, 9_999_999);
        $user = Seed::user($phone);
        $staff = Seed::staff($tenantId, $user, ['display_name' => $name]);
        $membership = Seed::membership($tenantId, $user, $staff, 'active', $role);

        return ['tenant' => $tenantId, 'user' => $user, 'staff' => $staff, 'membership' => $membership, 'phone' => $phone];
    }

    public static function token(string $userId, string $tenantId, string $expiresIn = '+90 days', string $deviceId = 'device-1'): string
    {
        return User::query()->findOrFail($userId)
            ->createTenantToken($tenantId, 'Pixel 8', ['staff'], new DateTimeImmutable($expiresIn), $deviceId)
            ->plainTextToken;
    }

    /**
     * id токена з відкритого тексту «<uuid>|<секрет>».
     */
    public static function tokenId(string $plainTextToken): string
    {
        return explode('|', $plainTextToken, 2)[0];
    }
}
