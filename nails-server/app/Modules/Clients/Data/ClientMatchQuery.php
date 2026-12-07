<?php

namespace App\Modules\Clients\Data;

use InvalidArgumentException;

/**
 * Пошук клієнтки агентом майстра (find_clients, арх. 8.5.3, 8.5.5): як її назвали («Лена», «Надя Коваль», «Lena»,
 * останні цифри телефону), «вже була в нас» (hadVisits — лише з виконаним візитом) і «та, що з педикюром» (serviceIds —
 * лише з записом на будь-яку з цих послуг).
 */
final readonly class ClientMatchQuery
{
    public const int MAX_LIMIT = 20;

    /**
     * @param  list<string>  $serviceIds
     */
    public function __construct(
        public string $text,
        public bool $hadVisits = false,
        public array $serviceIds = [],
        public int $limit = 5,
    ) {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('A client match limit must be 1–'.self::MAX_LIMIT.'.');
        }
    }
}
