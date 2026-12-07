<?php

namespace App\Platform\Realtime;

/**
 * Топіки realtime (арх. 7.7). Усі приватні й містять тенанта, тож скоуп токена підписника ізолює тенанти й майстрів
 * (арх. 5.6, 5.7 п. 8):
 * - {base}/rt/t/{tenant}/u/{user} — події користувача в цьому тенанті (ходи агента, службові);
 * - {base}/rt/t/{tenant}/s/{staff} — календар, записи, скринька майстра.
 */
final readonly class RealtimeTopics
{
    public function __construct(private string $base) {}

    public function user(string $tenantId, string $userId): string
    {
        return $this->tenant($tenantId).'/u/'.rawurlencode($userId);
    }

    public function staff(string $tenantId, string $staffId): string
    {
        return $this->tenant($tenantId).'/s/'.rawurlencode($staffId);
    }

    /**
     * URL Pattern топіків усіх майстрів тенанта (власник, арх. 5.6): :staff — рівно один сегмент шляху, тож шаблон не
     * виходить ні за тенанта, ні в топіки користувачів. Майстри, додані пізніше, теж потрапляють під шаблон.
     */
    public function allStaffPattern(string $tenantId): string
    {
        return $this->tenant($tenantId).'/s/:staff';
    }

    private function tenant(string $tenantId): string
    {
        return $this->base.'/rt/t/'.rawurlencode($tenantId);
    }
}
