<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Http\Requests\ListAppointmentsRequest;
use App\Modules\Booking\Http\Resources\AppointmentPresentation;
use App\Modules\Booking\Http\Resources\AppointmentResource;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Записи в API майстра (арх. 7.4). Маршрути працюють у транзакції тенанта токена (tenant.token): RLS показує
 * лише записи цього тенанта.
 */
#[Group('Appointments')]
final class AppointmentController
{
    /**
     * Список записів.
     *
     * Записи, що починаються в період `from`–`to` (включні дати в поясі тенанта), за зростанням часу початку.
     * Сторінки курсорні: наступна — з `cursor = meta.next_cursor`, доки він не стане `null`.
     * Майстер студії бачить лише свої записи, власник — усі (фільтр `staff`).
     */
    public function index(
        ListAppointmentsRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientDirectory $clients,
    ): AnonymousResourceCollection {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
        $staffId = $request->staffId();

        if ($staffId !== null && ! $member->canSeeStaff($staffId)) {
            throw new AccessDeniedHttpException;
        }

        if (! $member->isOwner()) {
            $staffId = $member->staffId;
        }

        $range = $request->dateRange();
        $statuses = $request->statuses();

        $page = Appointment::query()
            ->with('items')
            // Межі — з явним зсувом: значення не залежить від часового поясу сесії PostgreSQL.
            ->where('starts_at', '>=', $range->startsAt($tenant->timezone)->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $range->endsAt($tenant->timezone)->format('Y-m-d H:i:sP'))
            ->when($staffId !== null, fn ($query) => $query->where('staff_id', $staffId))
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        $presentation = new AppointmentPresentation(
            $tenant->timezone,
            $tenant->currency,
            $clients->summaries(array_values(array_unique($page->getCollection()->pluck('client_id')->all()))),
        );

        $page->through(fn (Appointment $appointment): AppointmentResource => new AppointmentResource($appointment, $presentation));

        return AppointmentResource::collection($page);
    }
}
