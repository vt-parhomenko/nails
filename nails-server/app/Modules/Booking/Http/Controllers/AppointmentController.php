<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Actions\CreateStaffAppointment;
use App\Modules\Booking\Actions\UpdateAppointment;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Http\Problems\OutsideHoursConfirmationRequired;
use App\Modules\Booking\Http\Problems\SlotTaken;
use App\Modules\Booking\Http\Requests\CreateAppointmentRequest;
use App\Modules\Booking\Http\Requests\ListAppointmentsRequest;
use App\Modules\Booking\Http\Requests\UpdateAppointmentRequest;
use App\Modules\Booking\Http\Resources\AppointmentPresentation;
use App\Modules\Booking\Http\Resources\AppointmentResource;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Policies\AppointmentPolicy;
use App\Modules\Booking\Support\VisibleToActor;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Enums\SelectionField;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Записи в API майстра (арх. 7.4). Маршрути працюють у транзакції тенанта токена (tenant.token): RLS показує
 * лише записи цього тенанта. Майстер студії бачить і змінює лише свої записи (чужий — 404), власник — усі
 * (AppointmentPolicy і скоуп VisibleToActor, 1.2.9). Дії зі статусом і перенесення — AppointmentActionController.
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

        if ($staffId !== null && ! (new AppointmentPolicy)->list($member, $staffId)) {
            throw new AccessDeniedHttpException;
        }

        $range = $request->dateRange();
        $statuses = $request->statuses();

        $page = Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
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

    /**
     * Запис.
     *
     * Усі дані запису, зокрема поля скасування й `version` для `If-Match`. Статус нагадування з'явиться разом із
     * нагадуваннями (етап 2). Чужий запис для майстра студії — 404.
     *
     * @throws NotFoundHttpException
     */
    public function show(string $appointment, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients): AppointmentResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return self::resource(self::visible($member, $appointment), self::tenant($tenants, $member), $clients);
    }

    /**
     * Створити запис.
     *
     * Запис майстром: на будь-який час (вікна `GET /availability` — підказка, а не обмеження), статус одразу
     * `confirmed`. Клієнт — `client_id` або новий `client` з іменем і, за бажання, телефоном. Час поза графіком
     * майстра — 422 `outside_hours_confirmation_required`, доки не передано `outside_hours: true`. Перетин з іншим
     * записом майстра (з буферами) — 409 `slot_taken` з `alternatives`. Заголовок `Idempotency-Key` (UUID)
     * обов'язковий: повтор повертає збережену відповідь. Майстер студії записує лише до себе (чужий `staff_id` — 403).
     *
     * @throws SlotTaken
     * @throws OutsideHoursConfirmationRequired
     */
    public function store(
        CreateAppointmentRequest $request,
        CreateStaffAppointment $create,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientDirectory $clients,
        DatabaseManager $db,
    ): JsonResponse {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = self::tenant($tenants, $member);
        $staffId = $request->staffId() ?? $member->staffId;

        // Майстер студії записує лише до себе (як і бачить лише свої вікна, GET /availability).
        if (! (new AppointmentPolicy)->bookFor($member, $staffId)) {
            throw new AccessDeniedHttpException;
        }

        try {
            $created = $create->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->booking($staffId), self::actor($member));
        } catch (InvalidSelection $e) {
            throw ValidationException::withMessages([self::field($e->field) => $e->getMessage()]);
        } catch (OutsideWorkingHours) {
            throw new OutsideHoursConfirmationRequired;
        } catch (SlotUnavailable $e) {
            throw new SlotTaken($e->alternatives, $tenant->timezone);
        }

        return self::resource(self::visible($member, $created->id), $tenant, $clients)->response()->setStatusCode(201);
    }

    /**
     * Змінити запис.
     *
     * Нотатка майстра (`staff_note`) і фактична сума виконаного запису (`final_price_amount`); передані поля
     * змінюються, решта лишається. Час, майстер і послуги — `POST …/reschedule`, статус — дії запису. Заголовок
     * `If-Match` — `version` з останньої відповіді: якщо запис тим часом змінили — 412 `version_mismatch`.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(
        string $appointment,
        UpdateAppointmentRequest $request,
        UpdateAppointment $update,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientDirectory $clients,
        DatabaseManager $db,
    ): AppointmentResource {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = self::tenant($tenants, $member);
        self::visible($member, $appointment);

        try {
            $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $appointment, RequireIfMatch::version($request),
                $request->changes(), self::actor($member));
        } catch (VersionConflict) {
            throw new VersionMismatch;
        } catch (AppointmentNotFound) {
            throw new NotFoundHttpException;
        } catch (ConcurrentAppointmentChange) {
            throw new ConflictHttpException;
        }

        return self::resource(self::visible($member, $appointment), $tenant, $clients);
    }

    /** Актор журналів для учасника API майстра. */
    public static function actor(Member $member): AppointmentActor
    {
        return new AppointmentActor(ActorKind::Staff, $member->staffId, $member->userId);
    }

    /**
     * Запис, який учасник може бачити: свій тенант (RLS) і, для майстра студії, лише свій (VisibleToActor). Інакше 404.
     */
    public static function visible(Member $member, string $appointmentId): Appointment
    {
        return Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->with('items')
            ->find($appointmentId) ?? throw new NotFoundHttpException;
    }

    public static function tenant(TenantDirectory $tenants, Member $member): TenantProfile
    {
        return $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
    }

    public static function resource(Appointment $appointment, TenantProfile $tenant, ClientDirectory $clients): AppointmentResource
    {
        return new AppointmentResource($appointment, new AppointmentPresentation(
            $tenant->timezone,
            $tenant->currency,
            $clients->summaries([$appointment->client_id]),
        ));
    }

    /** Назва поля запиту запису для частини вибору. */
    public static function field(SelectionField $field): string
    {
        return match ($field) {
            SelectionField::Service => 'service_id',
            SelectionField::Addons => 'addon_ids',
            SelectionField::Staff => 'staff_id',
        };
    }
}
