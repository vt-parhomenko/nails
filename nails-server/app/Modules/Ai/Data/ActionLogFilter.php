<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\ActionLogActor;
use Illuminate\Pagination\Cursor;

/**
 * Вибірка журналу дій (GET /action-log, задача 1.6.6): групи акторів, майстер, план, розмір сторінки й курсор.
 * Порожній список акторів — усі.
 */
final readonly class ActionLogFilter
{
    /**
     * @param  list<ActionLogActor>  $actors
     */
    public function __construct(
        public array $actors = [],
        /** Дії цього майстра (сам чи через помічника). */
        public ?string $staffId = null,
        /** Зміни одного плану помічника. */
        public ?string $planId = null,
        public int $perPage = 50,
        public ?Cursor $cursor = null,
    ) {}
}
