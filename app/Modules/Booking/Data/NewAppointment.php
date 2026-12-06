<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\ReferralSource;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;

/**
 * Новий запис (арх. 4.6, 6.5) — вхід CreateAppointment: основна послуга чи комбо + додаткові до неї, майстер або
 * «будь-який» (null — серед кандидатів обирається за арх. 6.4). Вибір уже перевірено (Scheduling BookingTargets).
 * Поки лише клієнтський запис (аудиторія CLIENT: перевірка вікна тим самим рушієм, що показує вікна); запис
 * майстром — задача 1.2.5.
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
    ) {}
}
