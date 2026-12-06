<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\Audience;
use Carbon\CarbonImmutable;

/**
 * Запит вільних вікон (арх. 6.2): вибір послуг (одна основна послуга чи комбо + додаткові до неї), майстер або
 * «будь-який» (null, арх. 6.4), діапазон локальних дат тенанта (Y-m-d, включно), аудиторія. now передається явно —
 * від нього рахуються мінімальний час, горизонт і ущільнення.
 */
final readonly class AvailabilityQuery
{
    /** Найбільше додаткових послуг в одному записі: захист від запитів із сотнями id. */
    public const int MAX_ADDONS = 10;

    /**
     * @param  list<string>  $addonIds  додаткові послуги до основної (service_addons)
     * @param  list<string>|null  $anyOf  лише для «будь-якого»: обмежити кандидатів цими майстрами (запис бере
     *                                    advisory-lock саме на них, тож і перевіряє лише їх, арх. 6.5)
     */
    public function __construct(
        /** null — «будь-який майстер»: усі активні майстри, що виконують вибір (для CLIENT — і приймають онлайн-запис). */
        public ?string $staffId,
        public string $serviceId,
        public string $from,
        public string $to,
        public Audience $audience,
        public CarbonImmutable $now,
        public array $addonIds = [],
        /** Запис, що переноситься: не займає вікон і не тягне до себе ущільнення (арх. 6.2). */
        public ?string $excludeAppointmentId = null,
        public ?array $anyOf = null,
    ) {}

    public function isAnyStaff(): bool
    {
        return $this->staffId === null;
    }

    /**
     * Той самий запит з іншим now (кеш рахує вікна на початок наступної хвилини, AvailabilityCache).
     */
    public function withNow(CarbonImmutable $now): self
    {
        return new self($this->staffId, $this->serviceId, $this->from, $this->to, $this->audience, $now, $this->addonIds, $this->excludeAppointmentId, $this->anyOf);
    }

    /**
     * Той самий запит на інші дати.
     */
    public function forDates(string $from, string $to): self
    {
        return new self($this->staffId, $this->serviceId, $from, $to, $this->audience, $this->now, $this->addonIds, $this->excludeAppointmentId, $this->anyOf);
    }

    /**
     * Той самий «будь-який» запит, обмежений кандидатами $staffIds.
     *
     * @param  list<string>  $staffIds
     */
    public function restrictedTo(array $staffIds): self
    {
        return new self($this->staffId, $this->serviceId, $this->from, $this->to, $this->audience, $this->now, $this->addonIds, $this->excludeAppointmentId, $staffIds);
    }
}
