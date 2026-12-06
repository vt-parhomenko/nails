<?php

namespace App\Platform\Tenancy\Jobs;

/**
 * Задача, що працює з даними одного тенанта (арх. 3.2, 5.5).
 *
 * Тенант — лише явна властивість задачі, задана під час dispatch: не Laravel Context і не стан воркера.
 * RunAsTenant (глобальний пайп Bus) ставить контекст і відкриває транзакцію тенанта навколо handle().
 * Задача з порожнім або некоректним tenantId() не виконується: вона одразу позначається як failed.
 * Задачі з довгими зовнішніми викликами (LLM, STT, Telegram, TurboSMS) позначають #[ManualTenantTransactions].
 */
interface TenantJob
{
    public function tenantId(): ?string;
}
