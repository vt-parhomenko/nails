<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Actions\CompleteAppointment;
use App\Modules\Booking\Actions\ConfirmAppointment;
use App\Modules\Booking\Actions\DeclineAppointment;
use App\Modules\Booking\Actions\MarkAppointmentNoShow;
use App\Modules\Booking\Actions\RescheduleAppointment;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Http\Problems\InvalidStatusTransitionProblem;
use App\Modules\Booking\Http\Problems\OutsideHoursConfirmationRequired;
use App\Modules\Booking\Http\Problems\SlotTaken;
use App\Modules\Booking\Http\Requests\AppointmentDecisionRequest;
use App\Modules\Booking\Http\Requests\CancelAppointmentRequest;
use App\Modules\Booking\Http\Requests\CompleteAppointmentRequest;
use App\Modules\Booking\Http\Requests\RescheduleAppointmentRequest;
use App\Modules\Booking\Http\Resources\AppointmentResource;
use App\Modules\Booking\Policies\AppointmentPolicy;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Дії із записом (арх. 4.6, 7.4; задача 1.2.5): підтвердити, відхилити, скасувати, виконано, не прийшов, перенести.
 *
 * Кожна дія — Action модуля Booking з перевіркою переходу статусу (недозволений чи повторний — 422
 * invalid_status_transition з поточним `appointment_status`), журналами й calendar_version++. Заголовок If-Match необов'язковий:
 * якщо його передано, а запис тим часом змінили — 412 version_mismatch. Запис щойно перенесли паралельно — 409 conflict
 * (перечитати й повторити). Відповідь — запис після дії.
 */
#[Group('Appointments')]
final class AppointmentActionController
{
    /**
     * Підтвердити запис.
     *
     * Лише запис, що чекає рішення (`pending`) → `confirmed`.
     *
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function confirm(string $appointment, AppointmentDecisionRequest $request, ConfirmAppointment $confirm, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            fn (Connection $c, Member $m) => $confirm->handle($c, $m->tenantId, $appointment, AppointmentController::actor($m),
                RequireIfMatch::optionalVersion($request), $request->boolean('notify_client')));
    }

    /**
     * Відхилити запис.
     *
     * Лише запис, що чекає рішення (`pending`) → `declined`; час звільняється.
     *
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function decline(string $appointment, AppointmentDecisionRequest $request, DeclineAppointment $decline, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            fn (Connection $c, Member $m) => $decline->handle($c, $m->tenantId, $appointment, AppointmentController::actor($m),
                RequireIfMatch::optionalVersion($request), $request->boolean('notify_client')));
    }

    /**
     * Скасувати запис.
     *
     * `pending` чи `confirmed` → `cancelled`; час звільняється. Причина — `reason`.
     *
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function cancel(string $appointment, CancelAppointmentRequest $request, CancelAppointment $cancel, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            fn (Connection $c, Member $m) => $cancel->handle($c, $m->tenantId, $appointment, AppointmentController::actor($m),
                $request->reason(), RequireIfMatch::optionalVersion($request), $request->boolean('notify_client')));
    }

    /**
     * Позначити виконаним.
     *
     * `confirmed` → `completed`, лише після початку запису. `final_price_amount` — фактична сума (за замовчуванням —
     * сума запису); за нею рахується виручка. Через 12 год після кінця запис завершується сам.
     *
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function complete(string $appointment, CompleteAppointmentRequest $request, CompleteAppointment $complete, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            fn (Connection $c, Member $m) => $complete->handle($c, $m->tenantId, $appointment, AppointmentController::actor($m),
                RequireIfMatch::optionalVersion($request), $request->finalPriceAmount()));
    }

    /**
     * Клієнт не прийшов.
     *
     * `confirmed` → `no_show`, лише після початку запису.
     *
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function noShow(string $appointment, Request $request, MarkAppointmentNoShow $noShow, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            fn (Connection $c, Member $m) => $noShow->handle($c, $m->tenantId, $appointment, AppointmentController::actor($m),
                RequireIfMatch::optionalVersion($request)));
    }

    /**
     * Перенести запис.
     *
     * Новий час для `pending` чи `confirmed` — той самий запис (з власним старим часом він не конфліктує). Можна
     * заразом змінити майстра (`staff_id`, лише власник) і послуги (`service_id` + `addon_ids`): тоді тривалість і
     * ціна — як у нового вибору в цього майстра, інакше лишаються як були. Час поза графіком — 422
     * `outside_hours_confirmation_required`, доки не передано `outside_hours: true`; перетин з іншим записом — 409
     * `slot_taken` з `alternatives`.
     *
     * @throws SlotTaken
     * @throws OutsideHoursConfirmationRequired
     * @throws InvalidStatusTransitionProblem
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     * @throws ConflictHttpException
     */
    public function reschedule(string $appointment, RescheduleAppointmentRequest $request, RescheduleAppointment $reschedule, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db): AppointmentResource
    {
        $staffId = $request->staffId();

        return $this->run($appointment, $request, $members, $tenants, $clients, $db,
            function (Connection $c, Member $m) use ($request, $reschedule, $appointment, $staffId): void {
                if ($staffId !== null && ! (new AppointmentPolicy)->bookFor($m, $staffId)) {
                    throw new AccessDeniedHttpException;
                }

                $reschedule->handle($c, $m->tenantId, $appointment, $request->reschedule(), AppointmentController::actor($m));
            });
    }

    /**
     * Спільне для дій: учасник бачить запис (інакше 404), дія, доменні винятки → problem+json, запис після дії.
     *
     * @param  Closure(Connection, Member): mixed  $action
     */
    private function run(string $appointment, Request $request, MemberDirectory $members, TenantDirectory $tenants, ClientDirectory $clients, DatabaseManager $db, Closure $action): AppointmentResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = AppointmentController::tenant($tenants, $member);
        AppointmentController::visible($member, $appointment);

        try {
            $action($db->connection(TenantDb::CONNECTION), $member);
        } catch (InvalidStatusTransition $e) {
            throw new InvalidStatusTransitionProblem($e);
        } catch (VersionConflict) {
            throw new VersionMismatch;
        } catch (AppointmentNotFound) {
            throw new NotFoundHttpException;
        } catch (ConcurrentAppointmentChange) {
            throw new ConflictHttpException;
        } catch (InvalidSelection $e) {
            throw ValidationException::withMessages([AppointmentController::field($e->field) => $e->getMessage()]);
        } catch (OutsideWorkingHours) {
            throw new OutsideHoursConfirmationRequired;
        } catch (SlotUnavailable $e) {
            throw new SlotTaken($e->alternatives, $tenant->timezone);
        }

        return AppointmentController::resource(AppointmentController::visible($member, $appointment), $tenant, $clients);
    }
}
