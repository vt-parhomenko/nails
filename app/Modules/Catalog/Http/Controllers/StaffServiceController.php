<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Actions\SetStaffServices;
use App\Modules\Catalog\Data\StaffServiceOverride;
use App\Modules\Catalog\Http\Requests\StaffServicesRequest;
use App\Modules\Catalog\Http\Resources\StaffServiceResource;
use App\Modules\Catalog\Policies\ServicePolicy;
use App\Modules\Catalog\Support\ServiceViews;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Послуги майстра: перевизначення ціни й тривалості та «не виконує» (арх. 4.3, 6.1, 7.4). Бачить власник (будь-кого)
 * і сам майстер (себе), змінює лише власник.
 */
#[Group('Services')]
final class StaffServiceController
{
    /**
     * Послуги майстра.
     *
     * Для кожної послуги тенанта (за порядком списку послуг): чи виконує її майстер і його ціна й тривалість
     * (`null` — як у послузі). Нова послуга одразу доступна всім майстрам. Власник бачить будь-якого майстра,
     * майстер студії — лише себе.
     *
     * @throws NotFoundHttpException
     */
    public function index(string $staff, MemberDirectory $members, TenantDirectory $tenants, ServiceViews $views): AnonymousResourceCollection
    {
        $member = self::member($members);

        if (! (new ServicePolicy)->viewStaffServices($member, $staff)) {
            throw new AccessDeniedHttpException;
        }

        if ($tenants->staffMember($staff) === null) {
            throw new NotFoundHttpException;
        }

        return self::collection($views->forStaff($staff));
    }

    /**
     * Змінити послуги майстра.
     *
     * Замінює налаштування майстра цілком: послуга, якої немає в списку, — типова (виконує за ціною й тривалістю
     * послуги). Власна тривалість змінює вікна запису майстра, власна ціна — ціну його записів. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function update(
        string $staff,
        StaffServicesRequest $request,
        SetStaffServices $set,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): AnonymousResourceCollection {
        $member = self::member($members);

        if (! (new ServicePolicy)->updateStaffServices($member)) {
            throw new AccessDeniedHttpException;
        }

        if ($tenants->staffMember($staff) === null) {
            throw new NotFoundHttpException;
        }

        $set->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, $request->settings(),
            ActorKind::Staff, $member->staffId, $member->userId);

        return self::collection($views->forStaff($staff));
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    /**
     * @param  list<StaffServiceOverride>  $settings
     */
    private static function collection(array $settings): AnonymousResourceCollection
    {
        return StaffServiceResource::collection(array_map(
            static fn (StaffServiceOverride $setting): StaffServiceResource => new StaffServiceResource($setting),
            $settings,
        ));
    }
}
