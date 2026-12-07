<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;

/**
 * Новий запис (арх. 4.6, 6.5) — вхід CreateAppointment: основна послуга чи комбо + додаткові до неї, майстер або
 * «будь-який» (null — серед кандидатів обирається за арх. 6.4). Вибір уже перевірено (Scheduling BookingTargets).
 *
 * Аудиторія (арх. 6.1): CLIENT — момент має бути серед вікон клієнта (той самий рушій, що показує вікна); STAFF
 * (задача 1.2.5) — майстер обов'язковий, час довільний, поза робочим часом — лише з outsideHoursConfirmed.
 */
final readonly class NewAppointment
{
    /**
     * @param  list<string>  $addonIds
     */
    public function __construct(
        public ?string $staffId,
        public string $serviceId,
        public array $addonIds,
        public CarbonImmutable $start,
        public string $clientId,
        /** Ім'я з форми: у client_name_snapshot, ім'я клієнта не перезаписує (арх. 4.5). */
        public string $clientName,
        public ?string $clientPhoneE164,
        public AppointmentSource $source,
        public ?ReferralSource $referral,
        public ActorKind $actor,
        public ?string $actorId,
        public Audience $audience = Audience::Client,
        /** STAFF: явне підтвердження запису поза робочим часом. */
        public bool $outsideHoursConfirmed = false,
        /** STAFF: «Повідомити клієнта» — у даних події created; надсилання — з outbox етапу 2. */
        public bool $notifyClient = false,
        public ?string $staffNote = null,
        /** Користувач API майстра (appointments.created_by_user_id, action_log.user_id). */
        public ?string $userId = null,
    ) {}
}
