<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Actions\UpdateBookingRules;
use App\Modules\Scheduling\Http\Requests\BookingRulesRequest;
use App\Modules\Scheduling\Http\Resources\BookingRulesResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Scheduling\Support\BookingRulesViews;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Загальні правила запису тенанта (арх. 4.4, 7.4). Дивитися можуть усі учасники, змінювати — лише власник
 * (майстру студії — 403): правила спільні на студію.
 */
#[Group('Booking rules')]
final class BookingRulesController
{
    /**
     * Правила запису.
     *
     * Загальні правила: мінімальний час до запису, горизонт, крок сітки, перерви, ущільнення, підтвердження,
     * нагадування, «будь-який майстер». Періоди з іншими правилами — `GET /booking-rules/periods`.
     *
     * @throws NotFoundHttpException
     */
    public function show(MemberDirectory $members, BookingRulesViews $views): BookingRulesResource
    {
        self::member($members);

        return new BookingRulesResource($views->defaults() ?? throw new NotFoundHttpException);
    }

    /**
     * Змінити правила запису.
     *
     * Загальні правила цілком — усі поля обов'язкові. Нові правила одразу діють у вікнах сторінки запису (дати
     * періодів — за правилами періодів). Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function update(BookingRulesRequest $request, UpdateBookingRules $update, MemberDirectory $members, BookingRulesViews $views, DatabaseManager $db): BookingRulesResource
    {
        $member = self::member($members);

        if (! (new SchedulePolicy)->updateBookingRules($member)) {
            throw new AccessDeniedHttpException;
        }

        $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->ruleValues(), ActorKind::Staff, $member->staffId, $member->userId);

        return new BookingRulesResource($views->defaults() ?? throw new NotFoundHttpException);
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }
}
