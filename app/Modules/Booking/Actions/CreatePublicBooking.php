<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\BookedAppointment;
use App\Modules\Booking\Data\NewAppointment;
use App\Modules\Booking\Data\PublicBooking;
use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Exceptions\ClientBlocked;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Actions\FindOrCreateClientByPhone;
use App\Modules\Clients\Actions\RecordClientConsent;
use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Clients\Data\NewClientConsent;
use App\Modules\Clients\Enums\ConsentSource;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\SelectionField;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Запис клієнта зі сторінки запису (POST /api/public/v1/{slug}/bookings, арх. 6.5, 7.5, 11.4).
 *
 * Ідемпотентність (крок 1) і Turnstile (крок 2) вже пройдено до виклику (middleware idempotent, контролер). Далі:
 * - вибір (BookingTargets): послуга чи комбо, доступні онлайн, додаткові до неї і майстер — вказаний, єдиний, що
 *   приймає онлайн-запис, або «будь-який вільний» у студії (арх. 6.4); невідповідний вибір — 422;
 * - згода: клієнт погодився з поточною версією тексту (consent.document_version) — інакше 422;
 * - клієнт за телефоном (знайти або створити, арх. 4.5); у чорному списку — ClientBlocked (422 contact_master),
 *   а спроба пишеться в action_log через pgsql_audit і переживає відкат транзакції запиту;
 * - запис (CreateAppointment: lock-и, повторна перевірка, призначення майстра, вставка, журнали) і згода в
 *   client_consents з id запису.
 *
 * Усе — в одній транзакції тенанта запиту (tenant.slug): помилка відкочує й створеного клієнта, і ключ ідемпотентності.
 */
#[Scoped]
final readonly class CreatePublicBooking
{
    public function __construct(
        private BookingTargets $targets,
        private TenantDirectory $tenants,
        private ConsentTexts $consents,
        private FindOrCreateClientByPhone $clients,
        private RecordClientConsent $recordConsent,
        private CreateAppointment $createAppointment,
        private TenantDb $tenantDb,
    ) {}

    /**
     * @throws SlotUnavailable
     * @throws TimeNotOffered
     * @throws ClientBlocked
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, PublicBooking $data): BookedAppointment
    {
        $tenant = $this->tenants->profile($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $date = $data->start->setTimezone($tenant->timezone)->toDateString();

        try {
            $target = $this->targets->resolve(Audience::Client, $data->serviceId, $data->addonIds, $data->staffId, $date, $date);
        } catch (InvalidSelection $e) {
            throw ValidationException::withMessages([self::field($e->field) => $e->getMessage()]);
        }

        $consent = $this->consents->currentForBooking($tenantId);

        if ($consent === null || $consent->version !== $data->consentVersion) {
            throw ValidationException::withMessages([
                'consent.document_version' => __($consent === null ? 'booking.consent_missing' : 'booking.consent_outdated'),
            ]);
        }

        $client = $this->clients->handle($db, $tenantId, $data->phoneE164, $data->name);

        if ($client->isBlocked) {
            // Окреме з'єднання pgsql_audit: запис журналу комітиться одразу й переживе відкат запиту з 422.
            $this->tenantDb->audit($tenantId, fn (Connection $audit): string => ActionLog::record(
                $audit,
                $tenantId,
                ActorKind::ClientWeb,
                $client->id,
                entityType: 'client',
                entityId: $client->id,
                operation: 'booking.rejected_blocked_client',
                after: [
                    'service_id' => $target->service->id,
                    'staff_id' => $target->staff?->id,
                    'starts_at' => $data->start->toIso8601String(),
                ],
            ));

            throw new ClientBlocked($tenant->contacts);
        }

        $created = $this->createAppointment->handle($db, $tenantId, new NewAppointment(
            staffId: $target->staff?->id,
            serviceId: $target->service->id,
            addonIds: $target->addonIds(),
            start: $data->start,
            clientId: $client->id,
            clientName: $data->name,
            clientPhoneE164: $data->phoneE164,
            source: AppointmentSource::Web,
            referral: $data->referral,
            actor: ActorKind::ClientWeb,
            actorId: $client->id,
        ));

        $this->recordConsent->handle($db, $tenantId, new NewClientConsent(
            clientId: $client->id,
            consent: $consent,
            source: ConsentSource::Web,
            ip: $data->clientIp,
            userAgent: $data->userAgent,
            evidence: ['appointment_id' => $created->id],
        ));

        $staff = $this->tenants->staffMember($created->staffId) ?? throw new LogicException('The booked staff member is not visible.');
        $main = $created->services[0] ?? $target->service;

        return new BookedAppointment(
            publicId: $created->publicId,
            status: $created->status,
            startsAt: $created->startsAt,
            endsAt: $created->endsAt,
            timezone: $tenant->timezone,
            staffId: $staff->id,
            staffName: $staff->displayName,
            serviceId: $main->id,
            serviceName: $main->name,
            addons: array_map(static fn (ServiceDetails $addon): array => ['id' => $addon->id, 'name' => $addon->name], array_slice($created->services, 1)),
            durationMin: $created->durationMin,
            priceAmount: $created->priceAmount,
            currency: $tenant->currency,
            manageCode: $created->manageCode,
        );
    }

    /** Назва поля запиту запису для частини вибору. */
    private static function field(SelectionField $field): string
    {
        return match ($field) {
            SelectionField::Service => 'service_id',
            SelectionField::Addons => 'addon_ids',
            SelectionField::Staff => 'staff_id',
        };
    }
}
