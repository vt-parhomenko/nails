<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Billing\Actions\SetDefaultCreditAllowance;
use App\Modules\Identity\Actions\FindOrCreateUser;
use App\Modules\Identity\Actions\GrantMembership;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Scheduling\Actions\CreateDefaultBookingRules;
use App\Modules\Scheduling\Actions\CreateStubWeeklyTemplate;
use App\Modules\Tenants\Data\CreatedTenant;
use App\Modules\Tenants\Data\NewTenant;
use App\Modules\Tenants\Exceptions\TenantAlreadyExists;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Новий тенант «під ключ» (tenant:create, арх. 14.7): тенант, власник (наявний або новий користувач), його запис
 * staff, членство owner, дефолтні правила запису, тижневий шаблон-заглушка й типовий ліміт кредитів (з 1.5.1:
 * config billing.defaults, обсяг поточного місяця нараховано одразу).
 *
 * Викликається в одній транзакції pgsql_ops (OpsDb::run): nails_app не має INSERT на tenants (арх. 5.1, 5.5),
 * тож усе створюється атомарно під nails_ops. Рядки інших модулів пишуть їхні Actions на тому самому з'єднанні.
 *
 * Не створюється, бо таблиці ще немає: ai_settings (AI-віха).
 */
final class CreateTenant
{
    public function __construct(
        private readonly FindOrCreateUser $users,
        private readonly AddStaff $staff,
        private readonly GrantMembership $memberships,
        private readonly CreateDefaultBookingRules $bookingRules,
        private readonly CreateStubWeeklyTemplate $weeklyTemplate,
        private readonly SetDefaultCreditAllowance $creditAllowance,
    ) {}

    /**
     * @throws TenantAlreadyExists
     */
    public function handle(Connection $db, NewTenant $data): CreatedTenant
    {
        // Старий slug іншого тенанта теж зайнятий: він веде 301 на нову адресу того тенанта (tenant_slug_history, 1.3.1).
        if ($db->table('tenants')->where('slug', $data->slug)->exists() || $db->table('tenant_slug_history')->where('slug', $data->slug)->exists()) {
            throw TenantAlreadyExists::slug($data->slug);
        }

        $tenantId = (string) Str::uuid7();

        try {
            $db->table('tenants')->insert([
                'id' => $tenantId,
                'slug' => $data->slug,
                'name' => $data->name,
                'mode' => $data->mode->value,
                'timezone' => $data->timezone,
                'created_at' => $db->raw('now()'),
                'updated_at' => $db->raw('now()'),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Паралельний tenant:create з тим самим slug.
            throw TenantAlreadyExists::slug($data->slug);
        }

        $owner = $this->users->handle($db, $data->ownerPhoneE164, $data->ownerName);
        $staffId = $this->staff->handle($db, $tenantId, $owner['id'], $data->ownerName ?? $data->name);
        $membershipId = $this->memberships->handle($db, $tenantId, $owner['id'], $staffId, MembershipRole::Owner);

        $this->bookingRules->handle($db, $tenantId);

        // Шаблон діє з сьогоднішньої дати тенанта (локальні дати розкладу — у його часовому поясі, арх. 4.0).
        $validFrom = CarbonImmutable::now($data->timezone)->toDateString();
        $this->weeklyTemplate->handle($db, $tenantId, $staffId, $validFrom);
        $this->creditAllowance->handle($db, $tenantId, 'tenant:create', CarbonImmutable::now());

        return new CreatedTenant(
            tenantId: $tenantId,
            ownerUserId: $owner['id'],
            ownerCreated: $owner['created'],
            staffId: $staffId,
            membershipId: $membershipId,
            scheduleValidFrom: $validFrom,
        );
    }
}
