<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\ButtonKind;

/**
 * Абстрактна кнопка вихідного повідомлення (арх. 13.1): вид, підпис і ціль — public_id запису, короткий токен
 * channel_link_tokens (callback, лише в пам'яті до відправки) чи посилання; драйвер рендерить її нативно.
 */
final readonly class MessageButton
{
    public function __construct(
        public ButtonKind $kind,
        public string $label,
        public ?string $target = null,
    ) {}
}
