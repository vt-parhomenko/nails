<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Actions\CreateScheduleException;
use App\Modules\Scheduling\Actions\DeleteScheduleException;
use App\Modules\Scheduling\Actions\UpdateScheduleException;
use App\Modules\Scheduling\Data\ScheduleExceptionView;
use App\Modules\Scheduling\Exceptions\ScheduleExceptionNotFound;
use App\Modules\Scheduling\Http\Requests\CreateScheduleExceptionRequest;
use App\Modules\Scheduling\Http\Requests\ScheduleExceptionsRequest;
use App\Modules\Scheduling\Http\Requests\UpdateScheduleExceptionRequest;
use App\Modules\Scheduling\Http\Resources\ScheduleExceptionResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Scheduling\Support\ScheduleViews;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Винятки розкладу майстра: вихідний, інший робочий час, додатковий час чи разова перерва на дату або період
 * (арх. 4.4, 7.4). Власник керує графіком будь-якого майстра, майстер студії — лише своїм (403 для чужого).
 */
#[Group('Schedule')]
final class ScheduleExceptionController
{
    /**
     * Винятки розкладу.
     *
     * Винятки майстра, що зачіпають період `from`–`to` (до 366 днів), за датою початку, далі в порядку створення:
     * на ту саму дату діє пізніший. Увесь список одразу, без сторінок.
     *
     * @throws NotFoundHttpException
     */
    public function index(string $staff, ScheduleExceptionsRequest $request, MemberDirectory $members, TenantDirectory $tenants, ScheduleViews $views): AnonymousResourceCollection
    {
        $timezone = self::timezone($tenants, self::member($members, $staff), $staff);
        $range = $request->dateRange();

        return ScheduleExceptionResource::collection(array_map(
            static fn (ScheduleExceptionView $exception): ScheduleExceptionResource => new ScheduleExceptionResource($exception, $timezone),
            $views->exceptions($staff, $range->from->toDateString(), $range->to->toDateString()),
        ));
    }

    /**
     * Створити виняток.
     *
     * На дату (`date_from`) чи період до `date_to` включно, не раніше сьогодні. `day_off` — вихідний; `replace` —
     * інтервали замість шаблону (день без інтервалів — вихідний); `add_work` — додатковий робочий час; `add_break` —
     * разова перерва чи зайнятість. Наявні записи не змінюються, нові вікна рахуються вже з винятком.
     *
     * @throws NotFoundHttpException
     */
    public function store(
        string $staff,
        CreateScheduleExceptionRequest $request,
        CreateScheduleException $create,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ScheduleViews $views,
        DatabaseManager $db,
    ): JsonResponse {
        $member = self::member($members, $staff);
        $timezone = self::timezone($tenants, $member, $staff);
        $id = $create->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, $request->newException(),
            ActorKind::Staff, $member->staffId, $member->userId);

        return (new ScheduleExceptionResource(self::view($views, $staff, $id), $timezone))->response()->setStatusCode(201);
    }

    /**
     * Змінити виняток.
     *
     * Передані поля змінюються, решта лишається; `intervals` — список цілком. Заголовок `If-Match` — `version`
     * з останньої відповіді: якщо виняток тим часом змінили — 412 `version_mismatch`.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(
        string $staff,
        string $exception,
        UpdateScheduleExceptionRequest $request,
        UpdateScheduleException $update,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ScheduleViews $views,
        DatabaseManager $db,
    ): ScheduleExceptionResource {
        $member = self::member($members, $staff);
        $timezone = self::timezone($tenants, $member, $staff);
        $current = self::view($views, $staff, $exception);

        try {
            $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, $exception, RequireIfMatch::version($request),
                $request->changes($current->mode), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (VersionConflict) {
            throw new VersionMismatch;
        } catch (ScheduleExceptionNotFound) {
            throw new NotFoundHttpException;
        }

        return new ScheduleExceptionResource(self::view($views, $staff, $exception), $timezone);
    }

    /**
     * Видалити виняток.
     *
     * Дні повертаються до тижневого шаблону (та інших винятків). Наявні записи не змінюються.
     *
     * @throws NotFoundHttpException
     */
    public function destroy(string $staff, string $exception, DeleteScheduleException $delete, MemberDirectory $members, TenantDirectory $tenants, DatabaseManager $db): Response
    {
        $member = self::member($members, $staff);
        self::timezone($tenants, $member, $staff);

        try {
            $delete->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, $exception, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ScheduleExceptionNotFound) {
            throw new NotFoundHttpException;
        }

        return response()->noContent();
    }

    private static function member(MemberDirectory $members, string $staffId): Member
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return (new SchedulePolicy)->update($member, $staffId) ? $member : throw new AccessDeniedHttpException;
    }

    /**
     * Часовий пояс тенанта; майстра немає серед живих майстрів тенанта — 404.
     */
    private static function timezone(TenantDirectory $tenants, Member $member, string $staffId): string
    {
        if ($tenants->staffMember($staffId) === null) {
            throw new NotFoundHttpException;
        }

        return $tenants->timezone($member->tenantId) ?? throw new NotFoundHttpException;
    }

    private static function view(ScheduleViews $views, string $staffId, string $exceptionId): ScheduleExceptionView
    {
        return $views->exception($staffId, $exceptionId) ?? throw new NotFoundHttpException;
    }
}
