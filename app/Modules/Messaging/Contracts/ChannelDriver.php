<?php

namespace App\Modules\Messaging\Contracts;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Data\ChannelCapabilities;
use App\Modules\Messaging\Data\Eligibility;
use App\Modules\Messaging\Data\InboundEnvelope;
use App\Modules\Messaging\Data\InboundEvent;
use App\Modules\Messaging\Data\OutgoingMessage;
use App\Modules\Messaging\Data\SendResult;
use App\Modules\Messaging\Data\StoredInboundEvent;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\MessagePurpose;
use App\Modules\Messaging\Exceptions\InvalidInboundPayload;
use App\Modules\Messaging\Exceptions\WebhookRejected;
use App\Platform\Tenancy\ResolvedChannelAccount;
use Illuminate\Http\Request;

/**
 * Єдина абстракція каналу (арх. 13.1; задача 2.1.1): Telegram (2.3), TurboSMS (2.2), Instagram (етап 4), Viber —
 * за рішенням етапу 3. Драйвер без стану: акаунт і ідентичність приходять параметрами, секрети він розшифровує сам у
 * момент виклику API каналу (13.2.1). Реєструється в config/channels.php (drivers) за видом каналу.
 *
 * Вхідний конвеєр: вебхук → verifyWebhook() → envelopes() → inbound_events (дедуплікація) → задача ProcessInboundEvent
 * → parseInbound() → ідентичність, розмова, повідомлення. Відмінність від ескізу 13.1: розбір вебхука розділено на
 * envelopes() (у запиті — лише id події для дедуплікації й сирий payload) і parseInbound() збереженої події (у задачі),
 * а замість моделей ChannelAccount/ChannelIdentity драйвер отримує DTO (межі модулів, арх. 3.2).
 */
interface ChannelDriver
{
    public function kind(): ChannelKind;

    public function capabilities(): ChannelCapabilities;

    /**
     * Справжність вебхука: секрет вебхука Telegram (hash_equals з webhook_secret_hash акаунта), X-Hub-Signature-256
     * Meta, підпис TurboSMS. Акаунт — для каналів з акаунтом в адресі, інакше null.
     *
     * @throws WebhookRejected 401, нічого не пишеться
     */
    public function verifyWebhook(Request $request, ?ResolvedChannelAccount $account): void;

    /**
     * Події вебхука для inbound_events: зовнішній id кожної (дедуплікація повторних доставок), сирий тип і payload.
     *
     * @return list<InboundEnvelope>
     *
     * @throws InvalidInboundPayload тіло не того формату (400)
     */
    public function envelopes(Request $request, ?ResolvedChannelAccount $account): array;

    /**
     * Розбір збереженої події. Події, які конвеєр не обробляє (службові оновлення каналу), — порожній список.
     *
     * @return list<InboundEvent>
     *
     * @throws InvalidInboundPayload подія не того формату: позначається помилкою без повторів
     */
    public function parseInbound(StoredInboundEvent $event): array;

    /** Чи можна зараз написати ідентичності цим каналом із цим призначенням (арх. 9.1, 9.2). */
    public function eligibility(ChannelIdentityView $to, MessagePurpose $purpose): Eligibility;

    /** Відправка; ідемпотентна за $message->idempotencyKey, якщо канал це дозволяє (TurboSMS sequence_id, арх. 9.1). */
    public function send(OutgoingMessage $message, ChannelIdentityView $to): SendResult;
}
