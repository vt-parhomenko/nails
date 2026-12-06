<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Actions\CreateBookingRulesPeriod;
use App\Modules\Scheduling\Actions\DeleteBookingRulesPeriod;
use App\Modules\Scheduling\Actions\UpdateBookingRulesPeriod;
use App\Modules\Scheduling\Data\BookingRulesPeriodView;
use App\Modules\Scheduling\Exceptions\BookingRulesPeriodNotFound;
use App\Modules\Scheduling\Http\Requests\CreateBookingRulesPeriodRequest;
use App\Modules\Scheduling\Http\Requests\UpdateBookingRulesPeriodRequest;
use App\Modules\Scheduling\Http\Resources\BookingRulesPeriodResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Scheduling\Support\BookingRulesViews;
use App\Modules\Scheduling\Support\ScheduleValidation;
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
 * Періоди з іншими правилами запису (арх. 4.4, 7.4): наприклад, «на свята — підтвердження вручну й горизонт 7 днів».
 * Дивитися можуть усі учасники, змінювати — лише власник.
 */
#[Group('Booking rules')]
final class BookingRulesPeriodController
{
    /**
     * Періоди правил.
     *
     * Чинні й майбутні періоди за датою початку (минулі не повертаються); увесь список одразу. Поле `null` —
     * «як у загальних правилах».
     *
     * @throws NotFoundHttpException
     */
    public function index(MemberDirectory $members, TenantDirectory $tenants, BookingRulesViews $views): AnonymousResourceCollection
    {
        $member = self::member($members);
        $today = ScheduleValidation::today($tenants->timezone($member->tenantId) ?? throw new NotFoundHttpException);

        return BookingRulesPeriodResource::collection(array_map(
            static fn (BookingRulesPeriodView $period): BookingRulesPeriodResource => new BookingRulesPeriodResource($period),
            $views->periods($today),
        ));
    }

    /**
     * Створити період.
     *
     * На дати `date_from`–`date_to` (без `date_to` — безстроково, початок не раніше сьогодні) діють задані правила,
     * решта — із загальних. Періоди не перетинаються. Нагадування — лише в загальних правилах. Лише власник.
     */
    public function store(CreateBookingRulesPeriodRequest $request, CreateBookingRulesPeriod $create, MemberDirectory $members, BookingRulesViews $views, DatabaseManager $db): JsonResponse
    {
        $member = self::owner($members);
        $id = $create->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->changes(), ActorKind::Staff, $member->staffId, $member->userId);

        return (new BookingRulesPeriodResource(self::view($views, $id)))->response()->setStatusCode(201);
    }

    /**
     * Змінити період.
     *
     * Передані поля змінюються, решта лишається; `null` у правилі — «як у загальних правилах». Заголовок `If-Match` —
     * `version` з останньої відповіді: якщо період тим часом змінили — 412 `version_mismatch`. Лише власник.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(
        string $period,
        UpdateBookingRulesPeriodRequest $request,
        UpdateBookingRulesPeriod $update,
        MemberDirectory $members,
        BookingRulesViews $views,
        DatabaseManager $db,
    ): BookingRulesPeriodResource {
        $member = self::owner($members);

        try {
            $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $period, RequireIfMatch::version($request),
                $request->changes(), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (VersionConflict) {
            throw new VersionMismatch;
        } catch (BookingRulesPeriodNotFound) {
            throw new NotFoundHttpException;
        }

        return new BookingRulesPeriodResource(self::view($views, $period));
    }

    /**
     * Видалити період.
     *
     * Його дати повертаються до загальних правил. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function destroy(string $period, DeleteBookingRulesPeriod $delete, MemberDirectory $members, DatabaseManager $db): Response
    {
        $member = self::owner($members);

        try {
            $delete->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $period, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (BookingRulesPeriodNotFound) {
            throw new NotFoundHttpException;
        }

        return response()->noContent();
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    private static function owner(MemberDirectory $members): Member
    {
        $member = self::member($members);

        return (new SchedulePolicy)->updateBookingRules($member) ? $member : throw new AccessDeniedHttpException;
    }

    private static function view(BookingRulesViews $views, string $periodId): BookingRulesPeriodView
    {
        return $views->find($periodId) ?? throw new NotFoundHttpException;
    }
}
