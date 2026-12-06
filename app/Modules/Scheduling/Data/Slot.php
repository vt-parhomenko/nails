<?php

namespace App\Modules\Scheduling\Data;

use Carbon\CarbonImmutable;
use LogicException;

/**
 * Вільне вікно: момент початку (UTC) і майстри, які можуть записати на нього, у порядку призначення (арх. 6.4):
 * менший gap, далі менше заброньованих хвилин того дня, далі staff.position. Для одного майстра — список з одного.
 */
final readonly class Slot
{
    /**
     * @param  list<StaffSlot>  $staff  щонайменше один
     */
    public function __construct(
        public CarbonImmutable $start,
        public array $staff,
    ) {
        if ($staff === []) {
            throw new LogicException('A slot needs at least one staff member.');
        }
    }

    /** Кого призначимо на це вікно, якщо записати зараз. */
    public function staffId(): string
    {
        return $this->staff[0]->staffId;
    }

    /** Чи бачать вікно клієнти хоча б з одним із майстрів (для STAFF — зірка recommended). */
    public function recommended(): bool
    {
        foreach ($this->staff as $option) {
            if ($option->recommended) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function staffIds(): array
    {
        return array_map(static fn (StaffSlot $option): string => $option->staffId, $this->staff);
    }
}
