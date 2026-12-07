<?php

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Contracts\ChannelAccountResolver;
use App\Platform\Tenancy\ResolvedChannelAccount;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * tenant.channel_account — вебхуки каналів з акаунтом в адресі (/webhooks/{channel}/{account}; арх. 5.5, 13.1; задача
 * 2.1.1): тенант за параметром маршруту {account} через channel_account_route(), коротка транзакція тенанта на запит
 * (як tenant.manage_code: коміт при статусі < 400 — відхилений вебхук нічого не пише в inbound_events). Невідомий
 * акаунт, акаунт іншого каналу чи тенант не активний — 404. Перевірку секрету робить драйвер каналу в контролері.
 */
final class TenantFromChannelAccount
{
    /** Атрибут запиту з акаунтом, знайденим за uuid. */
    public const string ACCOUNT_ATTRIBUTE = 'channel_account.route';

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDb $tenantDb,
        private readonly ChannelAccountResolver $accounts,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->route('account');
        $resolved = is_string($account) && $account !== '' ? $this->accounts->resolve($account) : null;

        if ($resolved === null || ! TenantContext::isValidId($resolved->tenantId) || $resolved->channel !== $request->route('channel')) {
            throw new NotFoundHttpException;
        }

        $request->attributes->set(self::ACCOUNT_ATTRIBUTE, $resolved);
        $tenantId = $resolved->tenantId;

        return $this->context->scope($tenantId, fn (): Response => $this->tenantDb->wrapRequest($tenantId, $request, $next));
    }

    /** Акаунт, знайдений middleware; без middleware на маршруті — помилка розробника. */
    public static function account(Request $request): ResolvedChannelAccount
    {
        $account = $request->attributes->get(self::ACCOUNT_ATTRIBUTE);

        return $account instanceof ResolvedChannelAccount ? $account : throw new LogicException('The route has no tenant.channel_account middleware.');
    }
}
