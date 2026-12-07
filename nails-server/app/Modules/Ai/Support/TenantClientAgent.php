<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Contracts\ClientAgent;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;

/**
 * Налаштування клієнтського агента з ai_settings (арх. 4.8, 8.6). Рядка налаштувань може не бути — тоді типові значення.
 *
 * available() — false, доки агента немає (задача 2.5.1 замінить на ai_settings.client_agent_enabled, глобальний
 * вимикач і стан OpenRouter, арх. 8.6.6): без агента відповідати клієнтам має майстер, і скринька так і позначає
 * розмови (задача 2.1.3).
 */
final readonly class TenantClientAgent implements ClientAgent
{
    public const int DEFAULT_SILENCE_MINUTES = 120;

    public function __construct(private DatabaseManager $db) {}

    public function available(string $tenantId): bool
    {
        return false;
    }

    public function silenceMinutes(string $tenantId): int
    {
        $minutes = $this->db->connection(TenantDb::CONNECTION)->table('ai_settings')->where('tenant_id', $tenantId)->value('agent_silence_minutes');

        return is_numeric($minutes) ? (int) $minutes : self::DEFAULT_SILENCE_MINUTES;
    }
}
