<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Http\Requests\ClientHistoryRequest;
use App\Modules\Booking\Http\Resources\AppointmentPresentation;
use App\Modules\Booking\Http\Resources\AppointmentResource;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Support\VisibleToActor;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Історія записів клієнта (GET /api/v1/clients/{id}/history, арх. 7.4). Маршрут — у групі клієнтів, а записи —
 * дані модуля Booking, тож і контролер тут; клієнта перевіряє ClientDirectory::visibleTo().
 */
#[Group('Clients')]
final class ClientHistoryController
{
    /**
     * Історія записів клієнта.
     *
     * Усі записи клієнта в будь-якому статусі, від найновішого; курсорні сторінки. Майстер студії бачить лише свої
     * записи цього клієнта; клієнт без записів до нього (і не створений ним) — 404.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(
        string $client,
        ClientHistoryRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientDirectory $clients,
    ): AnonymousResourceCollection {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $summary = $clients->visibleTo($member, $client) ?? throw new NotFoundHttpException;
        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;

        $page = Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->with('items')
            ->where('client_id', $summary->id)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->cursorPaginate($request->perPage());

        $presentation = new AppointmentPresentation($tenant->timezone, $tenant->currency, [$summary->id => $summary]);
        $page->through(fn (Appointment $appointment): AppointmentResource => new AppointmentResource($appointment, $presentation));

        return AppointmentResource::collection($page);
    }
}
