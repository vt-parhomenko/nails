<?php

namespace App\Platform\Security;

use RuntimeException;

/**
 * Шифротекст секрету каналу не розшифровується (арх. 13.2.1): пошкоджений, зашифрований ключем, якого вже немає ні в
 * CHANNEL_SECRETS_KEY, ні в CHANNEL_SECRETS_PREVIOUS_KEYS, або скопійований з іншого рядка (aid не збігся з id рядка).
 * Повідомлення не містить ні шифротексту, ні секрету.
 */
final class ChannelSecretUnreadable extends RuntimeException
{
    public const string INVALID = 'invalid';

    public const string FOREIGN_ROW = 'foreign_row';

    public function __construct(public readonly string $reason, public readonly string $accountId)
    {
        parent::__construct(match ($reason) {
            self::FOREIGN_ROW => "The channel secret of account {$accountId} was encrypted for another row.",
            default => "The channel secret of account {$accountId} cannot be decrypted with the configured keys.",
        });
    }
}
