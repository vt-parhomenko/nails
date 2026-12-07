<?php

namespace App\Platform\Realtime;

/**
 * Оновлення для хаба Mercure (арх. 7.7): тип події SSE і JSON-дані. Завжди приватне (private=on): отримає лише
 * підписник, чий токен дозволяє хоча б один із топіків. Перший топік — канонічний, решта — альтернативні (одна
 * публікація замість кількох; кожен адресат бачить ті самі дані, тож у них не буває нічого, що не можна показати
 * будь-кому з адресатів).
 */
final readonly class RealtimeUpdate
{
    /**
     * @param  non-empty-list<string>  $topics
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $topics,
        public string $type,
        public array $data,
    ) {}
}
