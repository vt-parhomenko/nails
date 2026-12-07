<?php

namespace App\Modules\Messaging\Data;

use Illuminate\Pagination\Cursor;

/**
 * Фільтр скриньки GET /conversations (задача 2.1.3): лише ті, що чекають на майстра; розмови клієнток цього майстра
 * (майстру студії — завжди свій); розмір і курсор сторінки.
 */
final readonly class ConversationFilter
{
    public function __construct(
        public bool $attentionOnly,
        public ?string $staffId,
        public int $perPage,
        public ?Cursor $cursor,
    ) {}
}
