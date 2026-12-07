<?php

namespace App\Modules\Booking\Exceptions;

use App\Modules\Tenants\Data\PublicContacts;
use RuntimeException;

/**
 * Клієнт у чорному списку майстра (арх. 4.5, п. 5; 6.5, крок 3): запис не створюється, клієнт бачить нейтральне
 * «зв'яжіться з майстром» і публічні контакти майстра — без згадки про чорний список.
 */
final class ClientBlocked extends RuntimeException
{
    public function __construct(public readonly PublicContacts $contacts)
    {
        parent::__construct('The client is blocked by the tenant.');
    }
}
