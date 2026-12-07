<?php

namespace App\Modules\Messaging\Exceptions;

use App\Modules\Messaging\Enums\ChannelKind;
use RuntimeException;

/**
 * Відповісти клієнтці цим каналом зараз не можна (арх. 7.11 channel_unavailable; задача 2.1.3): $reason — код причини
 * (ReplyChannel::REASON_*, або причина драйвера — bot_blocked, not_started…).
 */
final class ReplyChannelUnavailable extends RuntimeException
{
    public function __construct(public readonly ChannelKind $channel, public readonly string $reason)
    {
        parent::__construct("The {$channel->value} channel is unavailable: {$reason}.");
    }
}
