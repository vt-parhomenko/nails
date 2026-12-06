<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Contracts\CreditUsage;
use App\Modules\Billing\Http\Resources\UsageResource;
use App\Modules\Identity\Contracts\MemberDirectory;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * GET /api/v1/usage (арх. 7.4, 8.9, задача 1.5.1): залишок кредитів AI і SMS у відсотках — для підпису в застосунку
 * «AI і SMS: залишилось 72%». Сум майстер не бачить.
 */
#[Group('Usage')]
final class UsageController
{
    /**
     * Кредити AI і SMS.
     *
     * Залишок кредитів поточного місяця у відсотках (`remaining_percent`, 0 — лише коли кредитів немає), стан
     * (`ok`; `low` — 20 % і менше; `critical` — 5 % і менше; `exhausted` — голосовий помічник і SMS зупинено, ручне
     * керування працює), останній день місяця (`period_ends_on`: 1 числа залишок згорає й нараховується новий обсяг) і чи
     * вичерпано денний ліміт AI (`ai_daily_limit_reached`: оновлюється о 00:00 за Києвом). Кредити спільні на тенант,
     * тож відповідь однакова для всіх учасників студії.
     */
    public function __invoke(MemberDirectory $members, CreditUsage $usage): UsageResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return new UsageResource($usage->summary($member->tenantId, CarbonImmutable::now()));
    }
}
