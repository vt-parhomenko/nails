<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Data\IssuedToken;
use App\Modules\Identity\Data\StaffLogin;
use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Exceptions\LoginRejected;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\LoginCodes;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;

/**
 * Вхід майстра (POST /api/v1/auth/token, арх. 7.3): одноразовий код → токен Sanctum з ability staff для одного тенанта.
 *
 * - Код перевіряється першим, і для невідомого номера теж: спроба рахується (до 5 на код), а відповідь однакова,
 *   тож вхід не розкриває, чи зареєстровано номер.
 * - Тенант — з tenant_id запиту (якщо членств кілька) або найстаріше активне членство в кабінеті, який не призупинено,
 *   з активним майстром (1.2.9). Лише призупинені кабінети — tenant_suspended. Вибір тенанта в застосунку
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
        private readonly TenantDb $tenantDb,
        private readonly TenantDirectory $tenants,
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

    /**
     * Активне членство з активним майстром у кабінеті, який не призупинено: вказаний кабінет або найстаріше таке
     * членство. Членства лише в призупинених кабінетах — tenant_suspended; кабінет і майстра перевіряє його ж
     * транзакція (RLS), бо до входу контексту тенанта немає.
     *
     * @throws LoginRejected
     */
    private function membership(User $user, ?string $tenantId): TenantMembership
    {
        $memberships = TenantMembership::query()
            ->where('user_id', $user->id)
            ->where('status', MembershipStatus::Active)
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $suspended = false;

        foreach ($memberships as $membership) {
            [$status, $staffActive] = $this->tenantDb->run($membership->tenant_id, fn (): array => [
                $this->tenants->status($membership->tenant_id),
                $this->tenants->staffMember($membership->staff_id)?->isActive === true,
            ]);

            if ($status === TenantStatus::Suspended) {
                $suspended = true;
            } elseif ($status !== null && $staffActive) {
                return $membership;
            }
        }

        throw match (true) {
            $suspended => LoginRejected::tenantSuspended(),
            $tenantId !== null => LoginRejected::tenantNotAllowed(),
            default => LoginRejected::noMembership(),
        };
    }
}
