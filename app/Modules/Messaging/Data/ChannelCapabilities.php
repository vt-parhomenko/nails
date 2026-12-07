<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\CostModel;

/**
 * Що вміє канал (ChannelDriver::capabilities(), арх. 13.1): писати першим, вікно відповіді (Instagram — 24 год),
 * найдовший текст, кнопки, web_app-кнопки (Mini App), вхідні голосові, модель вартості.
 */
final readonly class ChannelCapabilities
{
    public function __construct(
        public bool $canInitiate,
        public ?int $sessionWindowHours,
        public int $maxText,
        public bool $buttons,
        public bool $webAppButton,
        public bool $voiceIn,
        public CostModel $costModel,
    ) {}
}
