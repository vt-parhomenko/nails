<?php

namespace App\Modules\Scheduling\Data;

/**
 * Еталонна послуга сітки слотів дня (задача 1.4.13, арх. 7.24): основна послуга чи комбо так, як її виконує майстер.
 */
final readonly class GridService
{
    public function __construct(
        public string $id,
        public string $name,
        /** Тривалість у цього майстра (staff_services) разом з обраними додатковими, хв: кінець кожного слота. */
        public int $durationMin,
    ) {}
}
