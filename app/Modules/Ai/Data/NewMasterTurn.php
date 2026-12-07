<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\AgentTurnInput;

/**
 * Нова команда агенту майстра з POST /agent/turns (арх. 8.5.1, крок 2; задача 1.5.5): client_turn_id (UUIDv7, ключ
 * ідемпотентності), спосіб входу, аудіо (voice_server) або текст (voice_device, text), контекст екрана й, для
 * «Виправити», хід, текст якого виправлено.
 */
final readonly class NewMasterTurn
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $clientTurnId,
        public AgentTurnInput $input,
        public array $context,
        public ?string $text = null,
        public ?string $audio = null,
        public ?string $audioMime = null,
        public ?int $audioDurationMs = null,
        public ?string $correctsTurnId = null,
    ) {}
}
