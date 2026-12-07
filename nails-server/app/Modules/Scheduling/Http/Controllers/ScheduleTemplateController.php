<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Actions\SetWeeklyTemplate;
use App\Modules\Scheduling\Data\WeeklyTemplateView;
use App\Modules\Scheduling\Http\Requests\WeeklyTemplateRequest;
use App\Modules\Scheduling\Http\Resources\WeeklyTemplateResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Modules\Scheduling\Support\ScheduleViews;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Тижневий шаблон майстра (арх. 4.4, 7.4). Власник бачить і змінює графік будь-якого майстра, майстер студії — лише
 * свій (403 для чужого). Залежності — через параметри методів: екземпляр контролера маршрут тримає між запитами Octane.
 */
#[Group('Schedule')]
final class ScheduleTemplateController
{
    /**
     * Тижневий шаблон.
     *
     * Чинна й майбутні версії тижневого шаблону майстра за датою початку (минулі не повертаються). Кожна версія —
     * робочий час і перерви на дні тижня; винятки на дати — `GET /staff/{id}/schedule/exceptions`.
     *
     * @throws NotFoundHttpException
     */
    public function index(string $staff, MemberDirectory $members, TenantDirectory $tenants, ScheduleViews $views): AnonymousResourceCollection
    {
        $member = self::member($members, $staff);

        return self::collection($views->templates($staff, self::today($tenants, $member, $staff)));
    }

    /**
     * Змінити тижневий шаблон.
     *
     * Новий шаблон цілком, чинний з `valid_from` (не раніше сьогодні; без дати — з сьогодні) безстроково: версія,
     * що діє на цю дату, закривається днем раніше, пізніші версії замінюються. Наявні записи не змінюються.
     * Повертає чинну й майбутні версії.
     *
     * @throws NotFoundHttpException
     */
    public function update(
        string $staff,
        WeeklyTemplateRequest $request,
        SetWeeklyTemplate $set,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ScheduleViews $views,
        DatabaseManager $db,
    ): AnonymousResourceCollection {
        $member = self::member($members, $staff);
        $today = self::today($tenants, $member, $staff);

        $set->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $staff, $request->validFrom(), $request->intervals(),
            ActorKind::Staff, $member->staffId, $member->userId);

        return self::collection($views->templates($staff, $today));
    }

    /**
     * Учасник, якому видно графік цього майстра: власник — будь-якого, майстер — свій.
     */
    private static function member(MemberDirectory $members, string $staffId): Member
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return (new SchedulePolicy)->update($member, $staffId) ? $member : throw new AccessDeniedHttpException;
    }

    /**
     * Сьогодні тенанта; майстра немає серед живих майстрів тенанта — 404.
     */
    private static function today(TenantDirectory $tenants, Member $member, string $staffId): string
    {
        if ($tenants->staffMember($staffId) === null) {
            throw new NotFoundHttpException;
        }

        return ScheduleValidation::today($tenants->timezone($member->tenantId) ?? throw new NotFoundHttpException);
    }

    /**
     * @param  list<WeeklyTemplateView>  $templates
     */
    private static function collection(array $templates): AnonymousResourceCollection
    {
        return WeeklyTemplateResource::collection(array_map(
            static fn (WeeklyTemplateView $template): WeeklyTemplateResource => new WeeklyTemplateResource($template),
            $templates,
        ));
    }
}
