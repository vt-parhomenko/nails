<?php

namespace App\Modules\Ai\Contracts;

/**
 * Клієнтський агент у месенджерах для модуля Messaging (арх. 8.6; задача 2.1.3): чи відповість він на повідомлення
 * клієнта в цьому тенанті й скільки триває тиша AI після відповіді майстра. Викликається в транзакції тенанта (RLS).
 */
interface ClientAgent
{
    /**
     * Агент відповідає клієнтам цього тенанта: увімкнено в налаштуваннях AI тенанта й глобально (арх. 8.6.6). Поки
     * агента немає (задача 2.5.1), завжди false — повідомлення клієнтів ідуть майстру (inbox.attention, арх. 9.3).
     */
    public function available(string $tenantId): bool;

    /** Тиша AI після відповіді майстра, хв (ai_settings.agent_silence_minutes, за замовчуванням 120; арх. 4.7, 8.6.5). */
    public function silenceMinutes(string $tenantId): int;
}
