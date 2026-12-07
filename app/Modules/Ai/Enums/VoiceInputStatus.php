<?php

namespace App\Modules\Ai\Enums;

/**
 * Стан голосового входу (voice_inputs.status, задача 1.5.3): stored — аудіо збережено, ще не розпізнано; transcribed —
 * є текст (від сервера чи пристрою); failed — розпізнати не вдалося (error_code: stt_failed, credits_exhausted,
 * ai_daily_limit, unavailable).
 */
enum VoiceInputStatus: string
{
    case Stored = 'stored';
    case Transcribed = 'transcribed';
    case Failed = 'failed';
}
