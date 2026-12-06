<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Actions\RescheduleAppointment;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Booking\Data\ManagedAppointment;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Booking\Http\Problems\InvalidStatusTransitionProblem;
use App\Modules\Booking\Http\Problems\SlotNotOffered;
use App\Modules\Booking\Http\Problems\SlotTaken;
use App\Modules\Booking\Http\Requests\ManageRescheduleRequest;
use App\Modules\Booking\Http\Resources\ManagedAppointmentResource;
use App\Modules\Booking\Support\ManagedAppointments;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\Middleware\TenantFromManageCode;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Керування записом за посиланням (арх. 7.5, 11.5; задача 1.3.3): /api/public/v1/b/{code} — запис, скасування й
 * перенесення. Код посилання — єдиний доступ (≈ 71 біт): запис і тенанта визначає tenant.manage_code, невідомий чи
 * прострочений код — 404, а всі маршрути /b/{code}* разом мають ліміт 30/хв з IP (перебір кодів). Дії — ті самі
 * Actions, що й у майстра, від імені клієнта (актор client_web): скасування — з причиною client_cancelled, перенесення —
 * лише час, серед вікон клієнта без самого запису (exclude_appointment_id, арх. 6.2).
 */
#[Group('Manage booking')]
final class ManageAppointmentController
{
    /**
     * Запис за посиланням.
     *
     * Що, коли, у кого й скільки, статус і чи можна скасувати чи перенести онлайн (`can_cancel`, `can_reschedule`:
     * запис активний і ще не почався). Невідомий чи прострочений код (кінець візиту + 7 днів) — 404. Обмеження: 30
     * запитів за хвилину з IP на всі адреси `/b/{code}`.
     *
     * @unauthenticated
     *
     * @throws NotFoundHttpException
     */
    public function show(Request $request, TenantContext $context, ManagedAppointments $appointments): ManagedAppointmentResource
    {
        return new ManagedAppointmentResource($this->appointment($request, $context, $appointments));
    }

    /**
     * Скасувати запис.
     *
     * Клієнт може скасувати запис будь-коли до його початку, без мінімального терміну; час звільняється, майстер бачить
     * скасування клієнтом. Уже скасований, завершений чи такий, що почався, — 422 `invalid_status_transition` з
     * поточним `appointment_status`. Відповідь — запис після скасування.
     *
     * @unauthenticated
     *
     * @throws InvalidStatusTransitionProblem
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function cancel(Request $request, TenantContext $context, ManagedAppointments $appointments, CancelAppointment $cancel, DatabaseManager $db): ManagedAppointmentResource
    {
        return $this->act($request, $context, $appointments, $db,
            fn (Connection $c, ManagedAppointment $a, string $tenantId) => $cancel->handle($c, $tenantId, $a->id, self::actor($a), CancelReason::ClientCancelled));
    }

    /**
     * Перенести запис.
     *
     * Новий час для тих самих послуг і майстра — `start` одного з вікон `GET /b/{code}/slots` (вікна пораховано без
     * самого запису). Статус — за правилами нової дати: якщо майстер підтверджує записи вручну, запис знову чекає
     * підтвердження (`pending`). Час щойно зайняли — 409 `slot_taken`; час вільний, але клієнту не пропонується
     * (ущільнення, мінімальний час, горизонт) — 409 `slot_not_offered`; обидва з `alternatives`. Запис скасовано чи
     * він почався — 422 `invalid_status_transition`. Відповідь — запис після перенесення.
     *
     * @unauthenticated
     *
     * @throws SlotTaken
     * @throws SlotNotOffered
     * @throws InvalidStatusTransitionProblem
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function reschedule(ManageRescheduleRequest $request, TenantContext $context, ManagedAppointments $appointments, RescheduleAppointment $reschedule, DatabaseManager $db): ManagedAppointmentResource
    {
        $start = $request->start();

        return $this->act($request, $context, $appointments, $db, function (Connection $c, ManagedAppointment $a, string $tenantId) use ($reschedule, $start): void {
            try {
                $reschedule->handle($c, $tenantId, $a->id, new AppointmentReschedule($start, Audience::Client), self::actor($a));
            } catch (SlotUnavailable $e) {
                throw new SlotTaken($e->alternatives, $a->timezone);
            } catch (TimeNotOffered $e) {
                throw new SlotNotOffered($e->alternatives, $a->timezone);
            }
        });
    }

    /**
     * Спільне для дій: запис за кодом, дія, доменні винятки → problem+json, запис після дії.
     *
     * @param  Closure(Connection, ManagedAppointment, string): mixed  $action
     */
    private function act(Request $request, TenantContext $context, ManagedAppointments $appointments, DatabaseManager $db, Closure $action): ManagedAppointmentResource
    {
        $appointment = $this->appointment($request, $context, $appointments);
        $tenantId = $context->requireTenantId();

        try {
            $action($db->connection(TenantDb::CONNECTION), $appointment, $tenantId);
        } catch (InvalidStatusTransition $e) {
            throw new InvalidStatusTransitionProblem($e);
        } catch (AppointmentNotFound) {
            throw new NotFoundHttpException;
        } catch (ConcurrentAppointmentChange) {
            throw new ConflictHttpException;
        }

        return new ManagedAppointmentResource($appointments->find($tenantId, $appointment->id) ?? throw new NotFoundHttpException);
    }

    private function appointment(Request $request, TenantContext $context, ManagedAppointments $appointments): ManagedAppointment
    {
        return $appointments->find($context->requireTenantId(), TenantFromManageCode::appointmentId($request)) ?? throw new NotFoundHttpException;
    }

    /** Клієнт запису за посиланням (арх. 1.4: client_web, id — клієнт). */
    private static function actor(ManagedAppointment $appointment): AppointmentActor
    {
        return new AppointmentActor(ActorKind::ClientWeb, $appointment->clientId);
    }
}
