<?php

namespace App\Modules\Ai\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * ai:check-model-params на живому каталозі знайшов ланцюжок, який не можна надіслати з require_parameters: true
 * (арх. 8.2): алерт власнику системи. Проблеми — тексти без ПД (моделі, ролі, id тенанта перевизначення).
 */
final readonly class ModelParamsMismatched implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public array $problems) {}
}
