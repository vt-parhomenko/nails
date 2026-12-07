<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\ChannelAccountResolver;
use App\Platform\Tenancy\ResolvedChannelAccount;

/**
 * Закрита заглушка ядра тенантності: жоден акаунт каналу не знайдено (вебхук — 404). Модуль Messaging замінює її
 * пошуком через channel_account_route() (DatabaseChannelAccountResolver, задача 2.1.1).
 */
final class NoChannelAccounts implements ChannelAccountResolver
{
    public function resolve(string $accountId): ?ResolvedChannelAccount
    {
        return null;
    }
}
