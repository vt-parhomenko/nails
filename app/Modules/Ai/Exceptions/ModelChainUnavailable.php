<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;

/**
 * Ланцюжок моделей ролі не можна надіслати з require_parameters: true (арх. 8.2): модель невідома каталогу, не має
 * доступного ZDR-ендпоінта або жоден її ендпоінт не підтримує всіх обов'язкових параметрів. Ловить ai:check-model-params
 * (алерт власнику) ще до запиту.
 */
final class ModelChainUnavailable extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly string $role, public readonly array $problems)
    {
        parent::__construct("Model chain of [{$role}] is not routable: ".implode('; ', $problems));
    }
}
