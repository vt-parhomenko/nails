<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Actions\UpdateTenantProfile;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\ShareLinks;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Http\Requests\UpdateTenantProfileRequest;
use App\Modules\Tenants\Http\Resources\TenantProfileResource;
use App\Modules\Tenants\Http\Resources\TenantShareResource;
use App\Modules\Tenants\Policies\TenantPolicy;
use App\Modules\Tenants\Support\TenantLinks;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Профіль тенанта й «Поділитись» в API майстра (арх. 7.4, 10.10). Тенант — завжди тенант токена (tenant.token),
 * тож чужого профілю не адресувати навіть теоретично. Залежності — через параметри методів, а не конструктор:
 * екземпляр контролера маршрут тримає між запитами Octane, а MemberDirectory і TenantDirectory — scoped.
 */
#[Group('Tenant')]
final class TenantController
{
    /**
     * Профіль.
     *
     * Назва, режим, місто, адреса й точність її показу, координати, публічні контакти й `version` для `If-Match`.
     * Доступно всім учасникам тенанта.
     */
    public function show(MemberDirectory $members, TenantDirectory $tenants): TenantProfileResource
    {
        return new TenantProfileResource(self::profile($tenants, self::member($members)));
    }

    /**
     * Змінити профіль.
     *
     * Лише власник (майстру студії — 403). Передані поля змінюються, решта лишається; `null` очищає необов'язкове поле,
     * у `contacts` — прибирає контакт. Заголовок `If-Match` — `version` з останньої відповіді: якщо профіль тим часом
     * змінили — 412 `version_mismatch`, перечитайте його. Відповідь — оновлений профіль (з новою `version`, якщо щось
     * змінилося). Зміна оновлює публічні сторінки майстра. `slug` — адреса сторінок `example.ua/{slug}`: стара адреса й
     * далі веде на нову (301), зайнята іншим майстром чи зарезервована — 422 `errors.slug`.
     *
     * @throws VersionMismatch
     */
    public function update(
        UpdateTenantProfileRequest $request,
        UpdateTenantProfile $update,
        MemberDirectory $members,
        DatabaseManager $db,
    ): TenantProfileResource {
        $member = self::member($members);

        if (! (new TenantPolicy)->updateProfile($member)) {
            throw new AccessDeniedHttpException;
        }

        try {
            $profile = $update->handle(
                $db->connection(TenantDb::CONNECTION),
                $member->tenantId,
                RequireIfMatch::version($request),
                $request->changes(),
                ActorKind::Staff,
                $member->staffId,
                $member->userId,
            );
        } catch (VersionConflict) {
            throw new VersionMismatch;
        }

        return new TenantProfileResource($profile);
    }

    /**
     * Посилання для «Поділитись».
     *
     * Сторінка запису з мітками джерела (`src=link`, `qr`, `ig` — потрапляють у статистику джерел), лендінг, підпис під QR
     * і контакти з профілю. Незаповнений контакт — `null`; `telegram` — `null`, доки бота не підключено (етап 2).
     * Застосунок зберігає останню відповідь, щоб «Поділитись» і QR працювали без мережі. Доступно всім учасникам.
     */
    public function share(MemberDirectory $members, TenantDirectory $tenants): TenantShareResource
    {
        $profile = self::profile($tenants, self::member($members));
        $contacts = $profile->contacts;

        return new TenantShareResource(new ShareLinks(
            bookingUrl: TenantLinks::booking($profile->slug, ReferralSource::Link),
            qrUrl: TenantLinks::booking($profile->slug, ReferralSource::Qr),
            instagramBioUrl: TenantLinks::booking($profile->slug, ReferralSource::Instagram),
            landingUrl: TenantLinks::landing($profile->slug),
            qrCaption: (string) __('tenants.qr_caption', ['name' => $profile->name]),
            instagramUsername: $contacts->instagramUsername,
            instagramUrl: $contacts->instagramUrl(),
            viberUrl: $contacts->viberUrl,
        ));
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    private static function profile(TenantDirectory $tenants, Member $member): TenantProfile
    {
        return $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
    }
}
