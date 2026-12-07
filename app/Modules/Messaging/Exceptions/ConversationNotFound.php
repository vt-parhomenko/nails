<?php

namespace App\Modules\Messaging\Exceptions;

use RuntimeException;

/** Розмови немає в поточному тенанті (або учасник її не бачить — арх. 5.6): API відповідає 404. */
final class ConversationNotFound extends RuntimeException
{
    public function __construct(public readonly string $conversationId)
    {
        parent::__construct('The conversation is not found.');
    }
}
