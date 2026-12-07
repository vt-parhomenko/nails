<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/** Ідентичності каналу немає в поточному тенанті. HTTP-шар — 404. */
final class ChannelIdentityNotFound extends RuntimeException
{
    public function __construct(public readonly string $identityId)
    {
        parent::__construct("Channel identity [{$identityId}] is not found.");
    }
}
