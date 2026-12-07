<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;

/**
 * Відкат не виконано (undo_conflict, арх. 7.11, 8.5.6): $reason — not_last, expired, already_reverted, undo_of_undo,
 * not_executed, nothing або conflict (сутність змінено після дії, слот зайнято — пояснення в картці відкату $card).
 */
final class UndoRejected extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $card
     */
    public function __construct(public readonly string $reason, public readonly ?array $card = null)
    {
        parent::__construct("The plan cannot be undone: {$reason}.");
    }
}
