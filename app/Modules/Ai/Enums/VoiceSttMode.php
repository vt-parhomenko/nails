<?php

namespace App\Modules\Ai\Enums;

/**
 * Хто розпізнав голосову команду (voice_inputs.stt_mode, арх. 8.3): server — сервер через SttGateway (аудіо в приватному
 * сховищі), device — вбудоване розпізнавання Android (застосунок надсилає лише текст, input = voice_device).
 */
enum VoiceSttMode: string
{
    case Server = 'server';
    case Device = 'device';
}
