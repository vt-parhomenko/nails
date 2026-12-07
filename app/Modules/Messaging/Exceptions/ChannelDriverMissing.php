<?php

namespace App\Modules\Messaging\Exceptions;

use App\Modules\Messaging\Enums\ChannelKind;
use RuntimeException;

/** Для каналу не зареєстровано драйвера (config/channels.php drivers): канал вимкнено. */
final class ChannelDriverMissing extends RuntimeException
{
    public function __construct(public readonly ChannelKind $channel)
    {
        parent::__construct("No driver is configured for the {$channel->value} channel.");
    }
}
