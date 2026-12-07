<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Склейку чи роз'єднання відхилено (арх. 4.5). HTTP-шар — 422 з полем запиту.
 *
 * - same_client — клієнт той самий;
 * - not_live — клієнта вже склеєно з іншим чи стерто;
 * - already_reverted — склейку вже роз'єднано;
 * - changed — після склейки клієнтів змінено так, що роз'єднати неможливо (стерто, склеєно далі);
 * - phone_taken — номер клієнта, якого роз'єднуємо, тим часом отримав інший живий клієнт.
 */
final class ClientMergeRejected extends RuntimeException
{
    public const string SAME_CLIENT = 'same_client';

    public const string NOT_LIVE = 'not_live';

    public const string ALREADY_REVERTED = 'already_reverted';

    public const string CHANGED = 'changed';

    public const string PHONE_TAKEN = 'phone_taken';

    public function __construct(public readonly string $reason, public readonly ?string $clientId = null)
    {
        parent::__construct("Client merge rejected: {$reason}.");
    }
}
