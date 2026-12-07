<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Modules\Messaging\Actions\RecordInboundEvents;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Exceptions\InvalidInboundPayload;
use App\Modules\Messaging\Exceptions\WebhookRejected;
use App\Modules\Messaging\Jobs\ProcessInboundEvent;
use App\Modules\Messaging\Support\ChannelDrivers;
use App\Platform\Tenancy\Middleware\TenantFromChannelAccount;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Вебхук каналу з акаунтом в адресі: POST /webhooks/{channel}/{account} (арх. 7.6, 13.1; задача 2.1.1) — Telegram
 * (драйвер — задача 2.3.3) і Viber (за рішенням етапу 3).
 *
 * Конвеєр: тенант і акаунт — middleware tenant.channel_account (channel_account_route(), коротка транзакція на запит);
 * канал без драйвера чи відключений акаунт — 404; драйвер перевіряє справжність (секрет — 401, у inbound_events нічого)
 * і віддає події; нові події — в inbound_events (повторна доставка — без змін), задачі ProcessInboundEvent — після
 * коміту; відповідь 200 одразу, обробка — у черзі webhooks.
 */
final class ChannelWebhookController
{
    public function __invoke(Request $request, string $channel, ChannelDrivers $drivers, RecordInboundEvents $record, DatabaseManager $db): JsonResponse
    {
        $account = TenantFromChannelAccount::account($request);
        $kind = ChannelKind::from($channel);
        $driver = $drivers->for($kind);

        if ($driver === null || $account->status === ChannelAccountStatus::Disabled->value) {
            throw new NotFoundHttpException;
        }

        try {
            $driver->verifyWebhook($request, $account);
        } catch (WebhookRejected) {
            throw new HttpException(401);
        }

        try {
            $envelopes = $driver->envelopes($request, $account);
        } catch (InvalidInboundPayload) {
            throw new BadRequestHttpException;
        }

        $created = $record->handle($db->connection(TenantDb::CONNECTION), $account->tenantId, $kind->inboundSource(), $account->accountId, $envelopes);

        foreach ($created as $eventId) {
            ProcessInboundEvent::dispatch($account->tenantId, $eventId);
        }

        return new JsonResponse(['ok' => true]);
    }
}
