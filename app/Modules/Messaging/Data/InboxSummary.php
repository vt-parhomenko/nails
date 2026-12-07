<?php

namespace App\Modules\Messaging\Data;

/** Лічильники скриньки для бейджа вкладки «Розмови» (задача 2.1.3): розмови, що чекають на майстра, і з непрочитаним. */
final readonly class InboxSummary
{
    public function __construct(
        public int $attention,
        public int $unread,
    ) {}
}
