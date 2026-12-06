<?php

namespace App\Platform\Tenancy\Jobs;

use Attribute;

/**
 * Ручний режим для TenantJob із зовнішніми API (арх. 5.5): RunAsTenant ставить лише контекст тенанта,
 * без транзакції на всю задачу. Задача звертається до БД короткими блоками TenantDb::run(),
 * а LLM, STT, Telegram чи TurboSMS викликає між ними.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ManualTenantTransactions {}
