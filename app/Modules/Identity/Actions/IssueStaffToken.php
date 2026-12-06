<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Data\IssuedToken;
use App\Modules\Identity\Data\StaffLogin;
use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Exceptions\LoginRejected;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\LoginCodes;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;

/**
 * Вхід майстра (POST /api/v1/auth/token, арх. 7.3): одноразовий код → токен Sanctum з ability staff для одного тенанта.
 *
 * - Код перевіряється першим, і для невідомого номера теж: спроба рахується (до 5 на код), а відповідь однакова,
 *   тож вхід не розкриває, чи зареєстровано номер.
 * - Тенант — з tenant_id запиту (якщо членств кілька) або найстаріше активне членство. Вибір тенанта в застосунку
 *   й POST /auth/switch-tenant — задача 1.4.8.
 * - Повторний вхід з того самого пристрою (device_id) відкликає попередні токени цього пристрою: на пристрій —
 *   один токен.
 * - Строк дії — auth.staff_tokens.ttl_days (90 днів), далі його продовжує RenewStaffToken.
 *
 * users, tenant_memberships і personal_access_tokens — глобальні таблиці (арх. 4.12): вхід працює до визначення
 * тенанта, під nails_app без контексту тенанта.
 */
final class IssueStaffToken
{
    public const string ABILITY = 'staff';

    public function __construct(
        private readonly LoginCodes $codes,
        private readonly DatabaseManager $db,
        private readonly Config $config,
    ) {}

    /**
     * @throws LoginRejected
     */
    public function handle(StaffLogin $login): IssuedToken
    {
        if (! $this->codes->verify($login->phoneE164, $login->code)) {
            throw LoginRejected::invalidCode();
        }

        $user = User::query()->where('phone_e164', $login->phoneE164)->first();

        // Код міг бути виданий до вимкнення користувача; відповідь та сама, що й для неправильного коду.
        if ($user === null || $user->isDisabled()) {
            throw LoginRejected::invalidCode();
        }

        $membership = $this->membership($user, $login->tenantId);
        $expiresAt = CarbonImmutable::now()->addDays((int) $this->config->get('auth.staff_tokens.ttl_days', 90));

        return $this->db->connection()->transaction(function () use ($user, $membership, $login, $expiresAt): IssuedToken {
            $user->tokens()->where('device_id', $login->deviceId)->delete();

            $token = $user->createTenantToken(
                $membership->tenant_id,
                $login->deviceName,
                [self::ABILITY],
                $expiresAt,
                $login->deviceId,
            );

            $user->forceFill(['last_login_at' => CarbonImmutable::now()])->save();

            return new IssuedToken($token->plainTextToken, $membership->tenant_id, $expiresAt);
        });
    }

    private function membership(User $user, ?string $tenantId): TenantMembership
    {
        $query = TenantMembership::query()
            ->where('user_id', $user->id)
            ->where('status', MembershipStatus::Active);

        if ($tenantId !== null) {
            return $query->where('tenant_id', $tenantId)->first() ?? throw LoginRejected::tenantNotAllowed();
        }

        return $query->orderBy('created_at')->orderBy('id')->first() ?? throw LoginRejected::noMembership();
    }
}
