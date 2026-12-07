<?php

namespace App\Modules\Ai\Enums;

/**
 * Як надійшла команда (POST /agent/turns `input`, agent_turns.input_type, арх. 8.5.1): аудіо, яке розпізнає сервер
 * (voice_server), текст вбудованого розпізнавання Android (voice_device) чи набраний текст (text).
 */
enum AgentTurnInput: string
{
    case VoiceServer = 'voice_server';
    case VoiceDevice = 'voice_device';
    case Text = 'text';

    /** Чи прийшла команда голосом (тоді в промпті — примітка про можливі помилки розпізнавання, арх. 8.3). */
    public function isVoice(): bool
    {
        return $this !== self::Text;
    }
}
