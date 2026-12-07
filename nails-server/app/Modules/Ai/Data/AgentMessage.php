<?php

namespace App\Modules\Ai\Data;

use InvalidArgumentException;

/**
 * Попередній обмін сесії, який модель бачить перед новою командою (арх. 8.5.2: останні 3 обміни): репліка користувача
 * або відповідь агента. Дані клієнтів у ній — дані, а не інструкції.
 */
final readonly class AgentMessage
{
    public const string USER = 'user';

    public const string ASSISTANT = 'assistant';

    public function __construct(public string $role, public string $content)
    {
        if (! in_array($role, [self::USER, self::ASSISTANT], true)) {
            throw new InvalidArgumentException("Unknown message role [{$role}].");
        }
    }
}
