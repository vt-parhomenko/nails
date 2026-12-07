<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;

/**
 * Тип пункту плану (арх. 8.5.3–8.5.4; задача 1.5.6): що він зачіпає, як виглядає в картці й як виконується. Виконує
 * пункт та сама доменна Action, що й ручний інтерфейс (запис, скасування, перенесення, виняток розкладу, клієнт,
 * чорний список), — і в пробному прогоні (у точці збереження, яку відкочують), і після підтвердження.
 */
interface ItemHandler
{
    /**
     * Що пункт зачіпає — для advisory-lock підтвердження (арх. 6.5) і стану передумов (preconditions_hash):
     * [майстер => [дата Y-m-d, …]] і чи змінює пункт розклад цих майстрів.
     *
     * @return array{dates: array<string, list<string>>, schedule: bool}
     */
    public function scope(PlanRun $run, PlanItem $item): array;

    /**
     * Дані для картки (імена, час, послуги, «було → стане»), лише читання; без них пункт показати не можна.
     *
     * @return array<string, mixed>
     *
     * @throws ItemRejected
     */
    public function preview(PlanRun $run, PlanItem $item): array;

    /**
     * Виконати пункт у поточній транзакції (пробний прогін — у точці збереження викликача).
     *
     * @param  array<string, mixed>  $preview
     *
     * @throws ItemRejected
     */
    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome;

    /**
     * Блоки картки пункту (card_schema 1, арх. 8.5.4) — лише з params і preview, без БД.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(PlanItem $item): array;

    /** Одне речення про пункт для моделі, історії сесії й заголовка: «Записати Олену П.: нд, 6 грудня, 15:00». */
    public function summary(PlanItem $item): string;
}
