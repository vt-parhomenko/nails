<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Actions\UpdateStaff;
use App\Modules\Tenants\Data\StaffView;
use App\Modules\Tenants\Exceptions\StaffNotFound;
use App\Modules\Tenants\Http\Requests\UpdateStaffRequest;
use App\Modules\Tenants\Http\Resources\StaffResource;
use App\Modules\Tenants\Policies\TenantPolicy;
use App\Modules\Tenants\Support\StaffViews;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Персонал у API майстра (арх. 4.2, 5.6, 7.4, задача 1.2.9). Додає майстрів поки оператор (tenant:staff:add).
 */
#[Group('Staff')]
final class StaffController
{
    /**
     * Майстри.
     *
     * Власник бачить усіх майстрів студії, зокрема неактивних (ними він керує), майстер студії — лише себе. Порядок —
     * `position`, потім ім'я; увесь список одразу, без сторінок.
     */
    public function index(MemberDirectory $members, StaffViews $views): AnonymousResourceCollection
    {
        return StaffResource::collection(array_map(
            static fn (StaffView $staff): StaffResource => new StaffResource($staff),
            $views->visibleTo(self::member($members)),
        ));
    }

    /**
     * Змінити майстра.
     *
     * Ім'я, опис, колір, порядок, онлайн-запис (`is_bookable`) і активність (`is_active`); передані поля змінюються,
     * решта лишається. Неактивний майстер не приймає записів і не входить у застосунок; наявні записи лишаються —
     * перенесіть чи скасуйте їх. Себе й останнього активного майстра вимкнути не можна (422). Заголовок `If-Match` —
     * `version` з останньої відповіді: якщо майстра тим часом змінили — 412 `version_mismatch`. Лише власник.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(string $staff, UpdateStaffRequest $request, UpdateStaff $update, MemberDirectory $members, StaffViews $views, DatabaseManager $db): StaffResource
    {
        $member = self::member($members);

        if (! (new TenantPolicy)->manageStaff($member)) {
            throw new AccessDeniedHttpException;
        }

        try {
            $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, RequireIfMatch::version($request), $request->changes(),
                ActorKind::Staff, $member->staffId, $member->userId);
        } catch (VersionConflict) {
            throw new VersionMismatch;
        } catch (StaffNotFound) {
            throw new NotFoundHttpException;
        }

        return new StaffResource($views->find($staff) ?? throw new NotFoundHttpException);
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }
}
