<?php

namespace App\Platform\Tenancy\Contracts;

use App\Platform\Tenancy\ResolvedChannelAccount;

/**
 * Акаунт каналу за uuid в адресі вебхука /webhooks/{channel}/{account} (арх. 5.3, 5.5, 13.1; задача 2.1.1): у шляху
 * немає ні slug, ні токена, тож тенанта визначає сам акаунт.
 *
 * Реалізація (Messaging\Support\DatabaseChannelAccountResolver) викликає SECURITY DEFINER-функцію
 * channel_account_route() поза транзакцією тенанта. Без модуля Messaging діє закрита заглушка NoChannelAccounts.
 */
interface ChannelAccountResolver
{
    /** Тенант, канал, хеш секрету вебхука й статус акаунта або null (404): невідомий акаунт чи тенант не активний. */
    public function resolve(string $accountId): ?ResolvedChannelAccount;
}
