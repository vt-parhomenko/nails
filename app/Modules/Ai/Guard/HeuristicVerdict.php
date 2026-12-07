<?php

namespace App\Modules\Ai\Guard;

use App\Modules\Ai\Enums\InjectionSignal;

/**
 * Що знайшли евристики етапу 0 у тексті від клієнтки (арх. 8.8.1; задача 1.5.8). Підозрілий — є сильна ознака або дві
 * слабкі. Вердикт не блокує й не звинувачує: він лише вирішує, чи віддати текст моделі й чи позначити його в картці.
 */
final readonly class HeuristicVerdict
{
    /**
     * @param  list<InjectionSignal>  $signals  без повторів, у порядку переліку
     */
    public function __construct(public array $signals) {}

    public function suspicious(): bool
    {
        $weak = 0;

        foreach ($this->signals as $signal) {
            if ($signal->strong()) {
                return true;
            }

            $weak++;
        }

        return $weak >= 2;
    }

    /**
     * @return list<string>
     */
    public function codes(): array
    {
        return array_map(static fn (InjectionSignal $signal): string => $signal->value, $this->signals);
    }
}
