<?php

namespace App\Modules\Identity\Listeners;

use App\Modules\Identity\Actions\IssueStaffToken;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Laravel\Sanctum\Events\TokenAuthenticated;

/**
 * Ковзний строк дії токена майстра й обмежене оновлення last_used_at (арх. 7.3, рішення задачі 1.1.8).
 *
 * Стандартне оновлення last_used_at Sanctum вимкнено (sanctum.last_used_at = false): воно писало б у глобальну
 * personal_access_tokens на кожному запиті. Замість нього цей слухач події TokenAuthenticated:
 * - оновлює last_used_at, лише якщо попереднє значення старше за auth.staff_tokens.last_used_resolution_minutes;
 * - коли до кінця строку лишилося менше auth.staff_tokens.renew_below_days (60), ставить expires_at = зараз +
 *   ttl_days (90). Після продовження до кінця знову 90 днів, тож продовження буває не частіше ніж раз на 30 днів —
 *   умова «щонайбільше раз на добу» виконується з запасом.
 *
 * Продовжуються лише токени майстра (ability staff); клієнтські токени Mini App (12 год, етап 2) — ні.
 * Подія настає під час автентифікації, до транзакції тенанта, тож запис комітиться одразу.
 */
final class RenewStaffToken
{
    public function __construct(private readonly Config $config) {}

    public function handle(TokenAuthenticated $event): void
    {
        $token = $event->token;

        if (! in_array(IssueStaffToken::ABILITY, $token->abilities ?? [], true)) {
            return;
        }

        $now = CarbonImmutable::now();
        $changes = [];
        $resolution = (int) $this->config->get('auth.staff_tokens.last_used_resolution_minutes', 15);

        if ($token->last_used_at === null || $token->last_used_at->lessThan($now->subMinutes($resolution))) {
            $changes['last_used_at'] = $now;
        }

        $renewBelow = (int) $this->config->get('auth.staff_tokens.renew_below_days', 60);

        // expires_at у personal_access_tokens обов'язковий (NOT NULL, арх. 4.12).
        if ($token->expires_at->lessThan($now->addDays($renewBelow))) {
            $changes['expires_at'] = $now->addDays((int) $this->config->get('auth.staff_tokens.ttl_days', 90));
        }

        if ($changes === []) {
            return;
        }

        // Як у самому Sanctum: службовий запис не змінює ознаку «з'єднання вже писало» (липкі читання).
        $connection = $token->getConnection();
        $hadModifiedRecords = $connection->hasModifiedRecords();

        $token->forceFill($changes)->save();

        $connection->setRecordModificationState($hadModifiedRecords);
    }
}
