<?php

namespace App\Modules\Ai\Enums;

/**
 * Чому хід не дав результату (agent_turns.error_code, подія turn.failed {code}, арх. 7.7, 7.11): кожен код має текст
 * для майстра в resources/lang/uk/agent.php (failed.*).
 */
enum AgentTurnError: string
{
    /** Обидві моделі STT не дали тексту (арх. 8.3). */
    case SttFailed = 'stt_failed';
    /** Наступний крок вийшов би за бюджет ходу (арх. 8.9): «Команда вийшла задовгою». */
    case TurnBudgetExceeded = 'turn_budget_exceeded';
    /** Хід не вклався в межу часу (45 с разом з розпізнаванням, арх. 8.2). */
    case TurnTimeout = 'turn_timeout';
    /** Вичерпано кроки й після ескалації на сильнішу модель (арх. 8.4). */
    case TurnStepsExceeded = 'turn_steps_exceeded';
    /** Кредити тенанта за період вичерпано (арх. 8.9). */
    case CreditsExhausted = 'credits_exhausted';
    /** Денний ліміт AI тенанта вичерпано (арх. 8.9). */
    case AiDailyLimit = 'ai_daily_limit';
    /** OpenRouter недоступний, відхилив запит чи не налаштований (арх. 8.2). */
    case AiUnavailable = 'ai_unavailable';
    /** Членство користувача вже не активне (вимкнений майстер, призупинений тенант). */
    case Forbidden = 'forbidden';
    /** Непередбачена помилка сервера (подробиці — лише в журналі). */
    case InternalError = 'internal_error';
    /** Модель повторила canary-токен системного повідомлення — виконала чужу вказівку з даних (арх. 8.8.7, задача 1.5.8). */
    case SecurityBlocked = 'security_blocked';
}
