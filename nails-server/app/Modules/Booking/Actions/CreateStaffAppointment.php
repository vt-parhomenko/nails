<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\CreatedAppointment;
use App\Modules\Booking\Data\NewAppointment;
use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Clients\Actions\FindOrCreateClientForStaff;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Запис майстром (POST /api/v1/appointments, арх. 6.1, 6.5, 7.4; задача 1.2.5). Ідемпотентність — middleware (7.8).
 *
 * - Вибір (BookingTargets, аудиторія STAFF): основна послуга чи комбо, активна (онлайн-запис не потрібен), додаткові
 *   до неї й майстер — активний і виконує весь вибір; інакше InvalidSelection (422 з полем service_id/addon_ids/staff_id).
 * - Клієнт: наявний живий клієнт тенанта (client_id) або новий з іменем і, можливо, телефоном (за телефоном —
 *   прив'язка до наявного). Клієнт у чорному списку майстра записати можна (арх. 8.5.3: лише попередження агента).
 * - Запис — CreateAppointment з аудиторією STAFF: lock-и, робочий час або явний outside_hours, EXCLUDE, статус
 *   confirmed, джерело staff_app (голосовий агент передаватиме staff_voice), журнали й calendar_version++.
 *
 * Усе — в одній транзакції тенанта запиту (tenant.token): помилка відкочує й створеного клієнта, і ключ ідемпотентності.
 */
#[Scoped]
final readonly class CreateStaffAppointment
{
    public function __construct(
        private BookingTargets $targets,
        private TenantDirectory $tenants,
        private ClientDirectory $clients,
        private FindOrCreateClientForStaff $createClient,
        private CreateAppointment $createAppointment,
    ) {}

    /**
     * @throws InvalidSelection
     * @throws OutsideWorkingHours
     * @throws SlotUnavailable
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, StaffBooking $data, AppointmentActor $actor, AppointmentSource $source = AppointmentSource::StaffApp): CreatedAppointment
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $date = $data->start->setTimezone($timezone)->toDateString();
        $target = $this->targets->resolve(Audience::Staff, $data->serviceId, $data->addonIds, $data->staffId, $date, $date);

        if ($data->clientId !== null) {
            $client = $this->clients->live($data->clientId)
                ?? throw ValidationException::withMessages(['client_id' => __('appointments.client_not_found')]);
            [$clientId, $clientName, $clientPhone] = [$client->id, $client->displayName, $client->phoneE164];
        } else {
            $name = $data->clientName ?? throw new LogicException('A new client needs a name.');
            $clientId = $this->createClient->handle($db, $tenantId, $name, $data->clientPhoneE164, $data->staffId)->id;
            [$clientName, $clientPhone] = [$name, $data->clientPhoneE164];
        }

        return $this->createAppointment->handle($db, $tenantId, new NewAppointment(
            staffId: $data->staffId,
            serviceId: $target->service->id,
            addonIds: $target->addonIds(),
            start: $data->start,
            clientId: $clientId,
            clientName: $clientName,
            clientPhoneE164: $clientPhone,
            source: $source,
            referral: null,
            actor: $actor->kind,
            actorId: $actor->id,
            audience: Audience::Staff,
            outsideHoursConfirmed: $data->outsideHoursConfirmed,
            notifyClient: $data->notifyClient,
            staffNote: $data->staffNote,
            userId: $actor->userId,
        ));
    }
}
