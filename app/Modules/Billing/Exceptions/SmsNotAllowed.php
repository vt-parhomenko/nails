<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * SMS для тенанта вимкнено в ліміті (credit_allowances.sms_enabled, credits:set-allowance --sms=off): ланцюжок каналів
 * пропускає SMS (арх. 9.1).
 */
final class SmsNotAllowed extends RuntimeException
{
    public function __construct(public readonly string $tenantId)
    {
        parent::__construct("SMS are disabled for tenant [{$tenantId}].");
    }
}
