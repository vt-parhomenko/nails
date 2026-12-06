<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;

/**
 * Новий запис на одну основну послугу (арх. 4.6, 6.5) — вхід CreateAppointment. v0 — лише клієнтський запис
 * (аудиторія CLIENT: перевірка вікна тим самим рушієм, що показує вікна); запис майстром — задача 1.2.5.
 */
final readonly class NewAppointment
{
    public function __construct(
        public string $staffId,
        public ServiceDetails $service,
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
