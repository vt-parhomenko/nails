<?php

namespace App\Modules\Messaging\Jobs;

use App\Modules\Messaging\Support\ReplyDelivery;
use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Доставка відповіді майстра клієнтці драйвером каналу (задача 2.1.3) у черзі default (supervisor fast, timeout 60 с).
 * Ручні транзакції: виклик API каналу — між короткими блоками БД (ReplyDelivery). Одна спроба на задачу: Telegram не має
 * ідемпотентності відправки (арх. 9.1), тож повтор після збою міг би надіслати двічі; «спробуй пізніше» драйвера
 * (429, мережа) ставить нову задачу з затримкою й лічильником спроб. Якщо задачу зупинив таймаут чи падіння воркера,
 * failed() позначає повідомлення недоставленим — майстер бачить це й може написати ще раз.
 *
 * Тимчасово, до outbox (задача 2.1.2: outbound_messages kind = staff_reply, SendOutboundMessage з claim_token).
 */
#[ManualTenantTransactions]
final class DeliverConversationMessage implements ShouldQueue, TenantJob
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $tenant,
        public readonly string $messageId,
        public readonly int $attempt = 1,
    ) {
        $this->onQueue('default');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(ReplyDelivery $delivery): void
    {
        $delivery->deliver($this->tenant, $this->messageId, $this->attempt);
    }

    public function failed(?Throwable $exception): void
    {
        app(ReplyDelivery::class)->abandon($this->tenant, $this->messageId);
    }
}
