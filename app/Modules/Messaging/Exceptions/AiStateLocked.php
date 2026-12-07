<?php

namespace App\Modules\Messaging\Exceptions;

use RuntimeException;

/**
 * Режим AI розмови не змінюється з застосунку: AI для клієнтки вимкнено охоронцем (ai_blocked, арх. 8.8.5) — знімає
 * лише рішення щодо інциденту безпеки (POST /security-incidents/{id}/decision, задача 2.6.3).
 */
final class AiStateLocked extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The AI of this conversation is blocked by the guard.');
    }
}
